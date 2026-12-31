-- =============================================================================
-- Tests de fumée RLS / RBAC / WORM au niveau base (exécutés en CI par un superutilisateur
-- APRÈS 001_schema_rls.sql). Chaque scénario bascule sur le rôle applicatif réel
-- (SET LOCAL ROLE app_runtime / app_worker / app_platform) et pose le contexte via set_config(..., true).
-- Toute assertion en échec lève une exception ⇒ psql -v ON_ERROR_STOP=1 sort en erreur.
-- =============================================================================
\set ON_ERROR_STOP 1
SET client_min_messages = warning;
CREATE SCHEMA IF NOT EXISTS t;
GRANT USAGE ON SCHEMA t TO PUBLIC;

CREATE OR REPLACE FUNCTION t.ctx(p_tenant uuid, p_role text, p_user uuid DEFAULT NULL,
                                 p_clearance boolean DEFAULT false, p_tracking text DEFAULT NULL)
RETURNS void LANGUAGE sql AS $$
  SELECT set_config('app.current_tenant_id', COALESCE(p_tenant::text, ''), true),
         set_config('app.current_role', COALESCE(p_role, ''), true),
         set_config('app.current_user_id', COALESCE(p_user::text, ''), true),
         set_config('app.ethics_clearance', CASE WHEN p_clearance THEN 'on' ELSE 'off' END, true),
         set_config('app.tracking_lookup_hash', COALESCE(p_tracking, ''), true);
$$;

CREATE OR REPLACE FUNCTION t.assert_eq(p_actual bigint, p_expected bigint, p_label text)
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
  IF p_actual IS DISTINCT FROM p_expected THEN
    RAISE EXCEPTION 'ÉCHEC [%] attendu=% obtenu=%', p_label, p_expected, p_actual;
  END IF;
  RAISE NOTICE 'OK   [%]', p_label;
END $$;

CREATE OR REPLACE FUNCTION t.expect_error(p_sql text, p_sqlstate text, p_label text)
RETURNS void LANGUAGE plpgsql AS $$
BEGIN
  BEGIN
    EXECUTE p_sql;
  EXCEPTION WHEN OTHERS THEN
    IF SQLSTATE = p_sqlstate THEN
      RAISE NOTICE 'OK   [%] (% %)', p_label, SQLSTATE, SQLERRM; RETURN;
    END IF;
    RAISE EXCEPTION 'ÉCHEC [%] SQLSTATE attendu=% obtenu=% (%)', p_label, p_sqlstate, SQLSTATE, SQLERRM;
  END;
  RAISE EXCEPTION 'ÉCHEC [%] aucune erreur levée', p_label;
END $$;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA t TO PUBLIC;
SET client_min_messages = notice;

-- ---------------------------------------------------------------------------
-- Jeu de données fictif : tenants A (distributeur de gaz) et B (clinique) via la console éditeur
-- ---------------------------------------------------------------------------
BEGIN;
SET LOCAL ROLE app_platform;
INSERT INTO app.tenants (id, slug, legal_name, display_name) VALUES
  ('11111111-1111-1111-1111-111111111111', 'gaz-cotonou', 'Gaz Cotonou SARL', 'Gaz Cotonou'),
  ('22222222-2222-2222-2222-222222222222', 'clinique-abidjan', 'Clinique Abidjan SA', 'Clinique Abidjan');
INSERT INTO app.tenant_features (tenant_id, feature_key, enabled, updated_by)
SELECT tid, f, true, 'ci'
  FROM unnest(ARRAY['11111111-1111-1111-1111-111111111111', '22222222-2222-2222-2222-222222222222']::uuid[]) tid,
       unnest(ARRAY['module_complaints', 'module_ethics', 'contestation', 'quick_replies']) f
ON CONFLICT (tenant_id, feature_key) DO UPDATE SET enabled = EXCLUDED.enabled, updated_by = EXCLUDED.updated_by;
INSERT INTO app.users (id, tenant_id, email, display_name, password_hash, role) VALUES
  ('aaaaaaaa-0000-0000-0000-000000000001', '11111111-1111-1111-1111-111111111111', 'admin@gaz.test', 'Admin A', 'x', 'tenant_admin'),
  ('bbbbbbbb-0000-0000-0000-000000000001', '22222222-2222-2222-2222-222222222222', 'admin@clinique.test', 'Admin B', 'x', 'tenant_admin');
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'tenant_admin', 'aaaaaaaa-0000-0000-0000-000000000001');
INSERT INTO app.users (id, email, display_name, password_hash, role, ethics_clearance) VALUES
  ('aaaaaaaa-0000-0000-0000-000000000002', 'agent@gaz.test', 'Agent A', 'x', 'agent', false),
  ('aaaaaaaa-0000-0000-0000-000000000003', 'superviseur@gaz.test', 'Superviseur A', 'x', 'supervisor', false),
  ('aaaaaaaa-0000-0000-0000-000000000004', 'ethique@gaz.test', 'Référent A', 'x', 'ethics_officer', true);
INSERT INTO app.branches (id, code, name) VALUES ('ba000000-0000-0000-0000-000000000001', 'DEP-AKP', 'Dépôt Akpakpa');
SELECT t.expect_error($q$INSERT INTO app.users (email, display_name, password_hash, role, ethics_clearance)
  VALUES ('admin2@gaz.test', 'Admin 2', 'x', 'tenant_admin', true)$q$, '23514', 'DB-00 un tenant_admin ne peut pas être habilité Éthique (CHECK)');
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('22222222-2222-2222-2222-222222222222', 'tenant_admin', 'bbbbbbbb-0000-0000-0000-000000000001');
INSERT INTO app.users (id, email, display_name, password_hash, role) VALUES
  ('bbbbbbbb-0000-0000-0000-000000000002', 'superviseur@clinique.test', 'Superviseur B', 'x', 'supervisor');
COMMIT;

-- Dépôts publics (rôle complainant) : id pré-généré côté API, pas de RETURNING (la lecture exige la clé)
BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'complainant', NULL, false, repeat('a1', 32));
INSERT INTO app.complaints (id, reference, submission_mode, branch_id, title, narrative, urgency)
VALUES ('c0000000-0000-0000-0000-00000000000a', app.next_reference('PL'), 'anonymous',
        'ba000000-0000-0000-0000-000000000001', 'Flamme anormale bouteille 6 kg', 'Flamme à la jonction du brûleur.', 'critical');
INSERT INTO app.tracking_credentials (case_kind, complaint_id, key_lookup_hash)
VALUES ('complaint', 'c0000000-0000-0000-0000-00000000000a', decode(repeat('a1', 32), 'hex'));
SELECT t.assert_eq((SELECT count(*) FROM app.complaints), 1, 'DB-00 plaignant A voit son seul dossier via sa clé');
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'complainant', NULL, false, repeat('e1', 32));
INSERT INTO app.ethics_cases (id, reference, submission_mode, title_enc, narrative_enc, key_version)
VALUES ('e0000000-0000-0000-0000-00000000000a', app.next_reference('ET'), 'anonymous', '\x01deadbeef', '\x01cafebabe', 1);
INSERT INTO app.tracking_credentials (case_kind, ethics_case_id, key_lookup_hash)
VALUES ('ethics', 'e0000000-0000-0000-0000-00000000000a', decode(repeat('e1', 32), 'hex'));
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('22222222-2222-2222-2222-222222222222', 'complainant', NULL, false, repeat('b1', 32));
INSERT INTO app.complaints (id, reference, submission_mode, title, narrative)
VALUES ('c0000000-0000-0000-0000-00000000000b', app.next_reference('PL'), 'nominative', 'Facture erronée', 'Double facturation.');
INSERT INTO app.tracking_credentials (case_kind, complaint_id, key_lookup_hash)
VALUES ('complaint', 'c0000000-0000-0000-0000-00000000000b', decode(repeat('b1', 32), 'hex'));
COMMIT;

-- ---------------------------------------------------------------------------
-- DB-01..03 Isolation inter-tenant
-- ---------------------------------------------------------------------------
BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('22222222-2222-2222-2222-222222222222', 'supervisor', 'bbbbbbbb-0000-0000-0000-000000000002');
SELECT t.assert_eq((SELECT count(*) FROM app.complaints WHERE id = 'c0000000-0000-0000-0000-00000000000a'), 0, 'DB-01 superviseur B ne voit pas le dossier de A');
SELECT t.assert_eq((SELECT count(*) FROM app.complaints), 1, 'DB-01 superviseur B ne voit que les dossiers de B');
SELECT t.assert_eq((SELECT count(*) FROM app.users WHERE tenant_id = '11111111-1111-1111-1111-111111111111'), 0, 'DB-01 aucun utilisateur de A visible depuis B');
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx(NULL, 'supervisor', 'bbbbbbbb-0000-0000-0000-000000000002');
SELECT t.assert_eq((SELECT count(*) FROM app.complaints), 0, 'DB-02 contexte tenant absent ⇒ zéro ligne (fail-closed)');
COMMIT;

BEGIN;
SET LOCAL ROLE app_worker;
SELECT t.ctx('22222222-2222-2222-2222-222222222222', 'system');
SELECT t.expect_error($q$INSERT INTO app.complaint_events (tenant_id, complaint_id, event_type, visibility, actor_type)
  VALUES ('22222222-2222-2222-2222-222222222222', 'c0000000-0000-0000-0000-00000000000a', 'note_internal', 'internal', 'system')$q$,
  '23503', 'DB-03 FK composite (tenant_id, complaint_id) bloque le rattachement inter-tenant');
COMMIT;

-- ---------------------------------------------------------------------------
-- DB-04..08 Cloisonnement Éthique
-- ---------------------------------------------------------------------------
BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'agent', 'aaaaaaaa-0000-0000-0000-000000000002');
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 0, 'DB-04 Agent SAV : zéro dossier Éthique');
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'supervisor', 'aaaaaaaa-0000-0000-0000-000000000003');
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 0, 'DB-04 Superviseur : zéro dossier Éthique');
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'tenant_admin', 'aaaaaaaa-0000-0000-0000-000000000001', true);
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 0, 'DB-05 Admin entreprise (même avec clearance forcée) : zéro dossier Éthique');
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'ethics_officer', 'aaaaaaaa-0000-0000-0000-000000000004', false);
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 0, 'DB-06 Référent sans 2FA vérifiée (clearance off) : zéro dossier');
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'ethics_officer', 'aaaaaaaa-0000-0000-0000-000000000004', true);
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 1, 'DB-07 Référent habilité + 2FA : accès à son espace');
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'complainant', NULL, false, repeat('ff', 32));
SELECT t.assert_eq((SELECT count(*) FROM app.complaints) + (SELECT count(*) FROM app.ethics_cases), 0, 'DB-08 clé inconnue ⇒ aucun dossier');
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'complainant', NULL, false, repeat('a1', 32));
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 0, 'DB-08 clé d''un dossier SAV ⇒ aucun accès Éthique');
COMMIT;

-- ---------------------------------------------------------------------------
-- DB-09..11 Workflow appliqué en base (42501 ⇒ HTTP 403 côté API)
-- ---------------------------------------------------------------------------
BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'supervisor', 'aaaaaaaa-0000-0000-0000-000000000003');
UPDATE app.complaints SET status = 'classified_routed', assigned_to = 'aaaaaaaa-0000-0000-0000-000000000002'
 WHERE id = 'c0000000-0000-0000-0000-00000000000a';
SELECT t.expect_error($q$UPDATE app.complaints SET status = 'resolved' WHERE id = 'c0000000-0000-0000-0000-00000000000a'$q$,
  '42501', 'DB-09 classified_routed → resolved interdit');
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'agent', 'aaaaaaaa-0000-0000-0000-000000000002');
UPDATE app.complaints SET status = 'in_progress' WHERE id = 'c0000000-0000-0000-0000-00000000000a';
UPDATE app.complaints SET status = 'response_sent' WHERE id = 'c0000000-0000-0000-0000-00000000000a';
SELECT t.expect_error($q$UPDATE app.complaints SET status = 'resolved' WHERE id = 'c0000000-0000-0000-0000-00000000000a'$q$,
  '42501', 'DB-10 l''Agent ne peut pas confirmer la résolution à la place du plaignant');
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'complainant', NULL, false, repeat('a1', 32));
UPDATE app.complaints SET status = 'escalated_internal', contest_count = contest_count + 1
 WHERE id = 'c0000000-0000-0000-0000-00000000000a';
SELECT t.assert_eq((SELECT count(*) FROM app.complaints WHERE status = 'escalated_internal'), 1, 'DB-11 contestation 5 → 6 par le plaignant');
COMMIT;

-- ---------------------------------------------------------------------------
-- DB-12..13 Gouvernance tenant_features
-- ---------------------------------------------------------------------------
BEGIN;
SET LOCAL ROLE app_platform;
UPDATE app.tenant_features SET enabled = false, updated_by = 'ci'
 WHERE tenant_id = '22222222-2222-2222-2222-222222222222' AND feature_key = 'module_ethics';
COMMIT;
BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('22222222-2222-2222-2222-222222222222', 'complainant', NULL, false, repeat('b2', 32));
SELECT t.expect_error($q$INSERT INTO app.ethics_cases (reference, submission_mode, title_enc, narrative_enc, key_version)
  VALUES ('ET-X', 'anonymous', '\x01', '\x01', 1)$q$, '42501', 'DB-12 module_ethics désactivé ⇒ refus RLS');
COMMIT;
BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('22222222-2222-2222-2222-222222222222', 'tenant_admin', 'bbbbbbbb-0000-0000-0000-000000000001');
SELECT t.expect_error($q$UPDATE app.tenant_features SET enabled = true WHERE feature_key = 'module_ethics'$q$,
  '42501', 'DB-13 un tenant_admin ne peut pas s''auto-activer un module');
COMMIT;

-- ---------------------------------------------------------------------------
-- DB-14..18 Journal d'audit chaîné + WORM
-- ---------------------------------------------------------------------------
BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'ethics_officer', 'aaaaaaaa-0000-0000-0000-000000000004', true);
INSERT INTO app.audit_logs (scope, actor_type, actor_id, action, target_type, target_id, payload) VALUES
  ('ethics', 'user', 'aaaaaaaa-0000-0000-0000-000000000004', 'ethics.case.viewed', 'ethics_case', 'e0000000-0000-0000-0000-00000000000a', '{"fields":["narrative"]}'),
  ('ethics', 'user', 'aaaaaaaa-0000-0000-0000-000000000004', 'ethics.case.status_changed', 'ethics_case', 'e0000000-0000-0000-0000-00000000000a', '{"from":"submitted_sealed","to":"admissibility_triage"}'),
  ('auth', 'user', 'aaaaaaaa-0000-0000-0000-000000000004', 'auth.2fa.verified', 'user', 'aaaaaaaa-0000-0000-0000-000000000004', '{}');
SELECT t.assert_eq((SELECT count(*) FROM app.audit_logs), 2, 'DB-14 le Référent ne lit que les entrées scope=ethics');
SET LOCAL ROLE app_worker;   -- la vérification complète de chaîne est un job système
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'system');
SELECT t.assert_eq((SELECT max(seq) FROM app.audit_logs), 3, 'DB-14 séquence chaînée 1..3');
SELECT t.assert_eq((SELECT count(*) FROM app.audit_verify_chain() WHERE ok), 1, 'DB-14 chaîne SHA-256 vérifiée de bout en bout');
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'ethics_officer', 'aaaaaaaa-0000-0000-0000-000000000004', true);
SELECT t.expect_error($q$UPDATE app.audit_logs SET action = 'x' WHERE seq = 1$q$, '42501', 'DB-15 UPDATE audit refusé (aucun privilège)');
SELECT t.expect_error($q$DELETE FROM app.audit_logs WHERE seq = 1$q$, '42501', 'DB-15 DELETE audit refusé (aucun privilège)');
COMMIT;

-- DB-16 : exécuté en SUPERUTILISATEUR (contourne RLS) — seul le trigger WORM protège encore la table
BEGIN;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'system');
SELECT t.expect_error($q$UPDATE app.audit_logs SET action = 'falsifié' WHERE tenant_id = '11111111-1111-1111-1111-111111111111' AND seq = 2$q$,
  '42501', 'DB-16 UPDATE bloqué par le trigger WORM (même superutilisateur)');
SELECT t.expect_error($q$DELETE FROM app.audit_logs WHERE tenant_id = '11111111-1111-1111-1111-111111111111'$q$,
  '42501', 'DB-16 DELETE bloqué par le trigger WORM (même superutilisateur)');
SELECT t.expect_error($q$TRUNCATE app.audit_logs$q$, '42501', 'DB-16 TRUNCATE bloqué par le trigger WORM');
COMMIT;

BEGIN;
ALTER TABLE app.audit_logs DISABLE TRIGGER audit_logs_worm;
UPDATE app.audit_logs SET payload_canonical = '{"fields":["contact"]}'
 WHERE tenant_id = '11111111-1111-1111-1111-111111111111' AND seq = 1;
ALTER TABLE app.audit_logs ENABLE TRIGGER audit_logs_worm;
SET LOCAL ROLE app_worker;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'system');
SELECT t.assert_eq((SELECT first_broken_seq FROM app.audit_verify_chain()), 1, 'DB-17 falsification superutilisateur détectée au seq 1');
ROLLBACK;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'tenant_admin', 'aaaaaaaa-0000-0000-0000-000000000001');
SELECT t.assert_eq((SELECT count(*) FROM app.audit_logs WHERE scope = 'ethics'), 0, 'DB-18 Admin : 0 entrée d''audit Éthique');
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'agent', 'aaaaaaaa-0000-0000-0000-000000000002');
SELECT t.assert_eq((SELECT count(*) FROM app.audit_logs), 0, 'DB-18 Agent : aucun accès au journal');
COMMIT;

-- ---------------------------------------------------------------------------
-- DB-19 Webhooks : aucun événement Éthique ; DB-20 Agent limité à ses dossiers
-- ---------------------------------------------------------------------------
BEGIN;
SET LOCAL ROLE app_platform;
INSERT INTO app.tenant_features (tenant_id, feature_key, enabled, updated_by)
VALUES ('11111111-1111-1111-1111-111111111111', 'webhooks', true, 'ci')
ON CONFLICT (tenant_id, feature_key) DO UPDATE SET enabled = true, updated_by = 'ci';
COMMIT;
BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'tenant_admin', 'aaaaaaaa-0000-0000-0000-000000000001');
SELECT t.expect_error($q$INSERT INTO app.webhook_endpoints (url, event_types, secret_current_enc)
  VALUES ('https://erp.example.test/hooks', ARRAY['ethics.case.created'], '\x01')$q$, '23514', 'DB-19 abonnement ethics.* refusé (CHECK)');
INSERT INTO app.webhook_endpoints (url, event_types, secret_current_enc)
VALUES ('https://erp.example.test/hooks', ARRAY['complaint.created', 'sla.breached'], '\x01');
SELECT t.assert_eq((SELECT count(*) FROM app.webhook_endpoints), 1, 'DB-19 abonnement complaint.* accepté');
COMMIT;

BEGIN;
SET LOCAL ROLE app_runtime;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'agent', 'aaaaaaaa-0000-0000-0000-000000000002');
SELECT t.assert_eq((SELECT count(*) FROM app.complaints), 1, 'DB-20 Agent : uniquement le dossier qui lui est assigné');
COMMIT;


-- ---------------------------------------------------------------------------
-- LV-01..08 Adaptation Laravel : rôle app_user, défauts V1, tables framework
-- ---------------------------------------------------------------------------
BEGIN;
SELECT t.assert_eq((
  SELECT count(*) FROM pg_roles
   WHERE rolname = 'app_user' AND NOT rolsuper AND NOT rolbypassrls AND rolcanlogin
), 1, 'LV-01 app_user existe, LOGIN, NOSUPERUSER, NOBYPASSRLS');
SELECT t.assert_eq((
  SELECT count(*) FROM pg_auth_members m
  JOIN pg_roles r ON r.oid = m.roleid
  JOIN pg_roles u ON u.oid = m.member
  WHERE r.rolname = 'app_runtime' AND u.rolname = 'app_user'
), 1, 'LV-01 app_user est membre de app_runtime');
COMMIT;

BEGIN;
SET LOCAL ROLE app_user;
SELECT t.ctx('22222222-2222-2222-2222-222222222222', 'supervisor', 'bbbbbbbb-0000-0000-0000-000000000002');
SELECT t.assert_eq((SELECT count(*) FROM app.complaints WHERE id = 'c0000000-0000-0000-0000-00000000000a'), 0, 'LV-02 app_user : superviseur B ne voit pas le dossier de A');
SELECT t.assert_eq((SELECT count(*) FROM app.complaints), 1, 'LV-02 app_user : superviseur B ne voit que B');
SELECT t.ctx(NULL, 'supervisor', 'bbbbbbbb-0000-0000-0000-000000000002');
SELECT t.assert_eq((SELECT count(*) FROM app.complaints), 0, 'LV-02 app_user : contexte absent ⇒ zéro ligne');
COMMIT;

BEGIN;
SET LOCAL ROLE app_user;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'tenant_admin', 'aaaaaaaa-0000-0000-0000-000000000001', true);
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 0, 'LV-03 app_user Admin : zéro dossier Éthique');
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'agent', 'aaaaaaaa-0000-0000-0000-000000000002');
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 0, 'LV-03 app_user Agent : zéro dossier Éthique');
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'ethics_officer', 'aaaaaaaa-0000-0000-0000-000000000004', true);
SELECT t.assert_eq((SELECT count(*) FROM app.ethics_cases), 1, 'LV-03 app_user Référent habilité + 2FA : 1 dossier Éthique');
COMMIT;

BEGIN;
SET LOCAL ROLE app_user;
SELECT t.ctx('11111111-1111-1111-1111-111111111111', 'ethics_officer', 'aaaaaaaa-0000-0000-0000-000000000004', true);
SELECT t.expect_error($q$UPDATE app.audit_logs SET action = 'x' WHERE seq = 1$q$, '42501', 'LV-04 app_user UPDATE audit refusé');
SELECT t.expect_error($q$DELETE FROM app.audit_logs WHERE seq = 1$q$, '42501', 'LV-04 app_user DELETE audit refusé');
COMMIT;

BEGIN;
SET LOCAL ROLE app_platform;
INSERT INTO app.tenants (id, slug, legal_name, display_name)
VALUES ('33333333-3333-3333-3333-333333333333', 'demo-laravel', 'Demo Laravel SARL', 'Demo Laravel');
SELECT t.assert_eq((
  SELECT count(*) FROM app.tenant_features
   WHERE tenant_id = '33333333-3333-3333-3333-333333333333'
     AND feature_key = 'contestation' AND enabled
), 1, 'LV-05 contestation activée par défaut à la création du tenant');
SELECT t.assert_eq((
  SELECT count(*) FROM app.tenants
   WHERE id = '33333333-3333-3333-3333-333333333333' AND tracking_pin_required = false
), 1, 'LV-06 PIN de suivi désactivé par défaut');
SELECT t.assert_eq((
  SELECT count(*) FROM app.tenant_features
   WHERE tenant_id = '33333333-3333-3333-3333-333333333333'
     AND feature_key IN ('module_complaints', 'module_ethics') AND enabled
), 2, 'LV-05 modules Plaintes et Éthique activés par défaut');
COMMIT;

BEGIN;
SELECT t.assert_eq((
  SELECT count(*) FROM information_schema.tables
   WHERE table_schema = 'public'
     AND table_name IN ('sessions', 'jobs', 'failed_jobs', 'cache', 'cache_locks', 'job_batches', 'password_reset_tokens', 'migrations')
), 8, 'LV-07 tables Laravel présentes dans public');
SELECT t.assert_eq((
  SELECT count(*) FROM information_schema.columns
   WHERE table_schema = 'public' AND table_name = 'sessions' AND column_name = 'ip_address'
), 0, 'LV-07 sessions Laravel sans colonne ip_address');
SELECT t.assert_eq((
  SELECT count(*) FROM information_schema.tables
   WHERE table_schema = 'public' AND table_name = 'users'
), 0, 'LV-07 pas de public.users : les comptes restent app.users');
SELECT t.assert_eq((
  SELECT count(*) FROM information_schema.columns
   WHERE table_schema = 'app' AND table_name = 'users'
     AND column_name IN ('two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'remember_token', 'password_hash')
), 5, 'LV-07 colonnes Fortify sur app.users');
COMMIT;

BEGIN;
SET LOCAL ROLE app_user;
SELECT t.assert_eq((
  SELECT count(*) FROM app.lookup_login('gaz-cotonou', 'ethique@gaz.test')
   WHERE role = 'ethics_officer'
), 1, 'LV-08 lookup_login retrouve le Référent avant contexte tenant');
SELECT t.assert_eq((
  SELECT count(*) FROM app.lookup_login('gaz-cotonou', 'admin@clinique.test')
), 0, 'LV-08 lookup_login ne mélange pas les tenants');
COMMIT;

\echo '=== Tous les tests RLS/RBAC/WORM base de données sont passés ==='

