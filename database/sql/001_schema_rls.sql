-- =============================================================================
-- Plateforme B2B Plaintes & Alertes Éthiques — MVP local Laravel
-- Migration 001 : schéma multi-tenant, RLS stricte, chiffrement Éthique, audit WORM
-- Adapté du socle V1 (NestJS) pour Laravel 12 + Inertia + React + PostgreSQL 16.
-- Cible : PostgreSQL 16. Exécuter en 2 temps :
--   (A) bloc « PROVISIONNEMENT » : par un superutilisateur, une seule fois par cluster ;
--   (B) le reste : par le rôle propriétaire app_owner (migrations Laravel, connexion pgsql_owner).
-- Convention : toute table métier porte tenant_id NOT NULL + UNIQUE (tenant_id, id),
-- et toute FK interne est composite (tenant_id, xxx_id) → (tenant_id, id).
-- =============================================================================

-- -----------------------------------------------------------------------------
-- (A) PROVISIONNEMENT DES RÔLES (superutilisateur). Les mots de passe sont posés
--     hors Git : ALTER ROLE app_runtime PASSWORD :'pw' (secret du coffre).
-- -----------------------------------------------------------------------------
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_owner') THEN
    CREATE ROLE app_owner LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB;
  END IF;
  -- API HTTP historique (socle NestJS) : jamais BYPASSRLS, jamais propriétaire d'objets.
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_runtime') THEN
    CREATE ROLE app_runtime LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB NOINHERIT;
  END IF;
  -- Rôle Laravel (HTTP, queue database, scheduler) : non-superutilisateur, soumis au RLS.
  -- Membre de app_runtime : hérite des GRANT et des policies TO app_runtime.
  -- NOINHERIT sur app_runtime n'empêche pas l'héritage côté membre si app_user est INHERIT.
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
    CREATE ROLE app_user LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB INHERIT;
  END IF;
  -- Workers Laravel (cron SLA/APDP, médias, webhooks, ancrage audit) : NOBYPASSRLS.
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_worker') THEN
    CREATE ROLE app_worker LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB NOINHERIT;
  END IF;
  -- Console éditeur (Calvin / Ops) : tenants + tenant_features uniquement, aucun contenu.
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_platform') THEN
    CREATE ROLE app_platform LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB NOINHERIT;
  END IF;
  -- Propriétaire NOLOGIN des seules fonctions SECURITY DEFINER auditées (chaîne d'audit, compteurs).
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_security_definer') THEN
    CREATE ROLE app_security_definer NOLOGIN NOSUPERUSER BYPASSRLS NOCREATEROLE NOCREATEDB;
  END IF;
END $$;
-- app_owner doit pouvoir transférer la propriété des fonctions SECURITY DEFINER.
GRANT app_security_definer TO app_owner;
GRANT app_runtime TO app_user;
-- À exécuter dans la base cible :
-- GRANT CREATE, CONNECT ON DATABASE plaintes TO app_owner;
-- GRANT CREATE ON SCHEMA public TO app_owner;  -- tables Laravel (sessions, jobs, cache)
-- GRANT CONNECT ON DATABASE plaintes TO app_runtime, app_user, app_worker, app_platform;

-- =============================================================================
-- (B) MIGRATION (rôle app_owner)
-- =============================================================================
BEGIN;

-- Aucune extension requise : sha256() et gen_random_uuid() sont natifs depuis PostgreSQL 13
-- (compatible bases managées et On-Premise sans contrib).

CREATE SCHEMA IF NOT EXISTS app;
GRANT USAGE ON SCHEMA app TO app_runtime, app_worker, app_platform;
GRANT USAGE, CREATE ON SCHEMA app TO app_security_definer;

-- -----------------------------------------------------------------------------
-- 1. Contexte de session (posé par l'API/worker via SET LOCAL dans CHAQUE transaction)
--    app.current_tenant_id   uuid du tenant (résolu depuis le JWT ou le slug du portail)
--    app.current_role        agent | supervisor | ethics_officer | executive_auditor |
--                            tenant_admin | complainant | system | platform
--    app.current_user_id     uuid de l'utilisateur back-office (vide pour plaignant/system)
--    app.ethics_clearance    'on' seulement si rôle habilité + 2FA vérifiée dans la session
--    app.tracking_lookup_hash hex(HMAC-SHA256(pepper, clé de suivi)) pour le plaignant
-- -----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION app.current_tenant_id() RETURNS uuid
  LANGUAGE sql STABLE PARALLEL SAFE AS
$$ SELECT NULLIF(current_setting('app.current_tenant_id', true), '')::uuid $$;

CREATE OR REPLACE FUNCTION app.current_app_role() RETURNS text
  LANGUAGE sql STABLE PARALLEL SAFE AS
$$ SELECT NULLIF(current_setting('app.current_role', true), '') $$;

CREATE OR REPLACE FUNCTION app.current_user_id() RETURNS uuid
  LANGUAGE sql STABLE PARALLEL SAFE AS
$$ SELECT NULLIF(current_setting('app.current_user_id', true), '')::uuid $$;

CREATE OR REPLACE FUNCTION app.ethics_clearance() RETURNS boolean
  LANGUAGE sql STABLE PARALLEL SAFE AS
$$ SELECT COALESCE(current_setting('app.ethics_clearance', true), 'off') = 'on' $$;

CREATE OR REPLACE FUNCTION app.tracking_lookup_hash() RETURNS bytea
  LANGUAGE sql STABLE PARALLEL SAFE AS
$$ SELECT decode(NULLIF(current_setting('app.tracking_lookup_hash', true), ''), 'hex') $$;

CREATE OR REPLACE FUNCTION app.has_role(VARIADIC roles text[]) RETURNS boolean
  LANGUAGE sql STABLE PARALLEL SAFE AS
$$ SELECT app.current_app_role() = ANY (roles) $$;

-- -----------------------------------------------------------------------------
-- 2. Types
-- -----------------------------------------------------------------------------
CREATE TYPE app.user_role AS ENUM
  ('agent', 'supervisor', 'ethics_officer', 'executive_auditor', 'tenant_admin');
CREATE TYPE app.complaint_status AS ENUM
  ('submitted', 'classified_routed', 'in_progress', 'awaiting_customer_info',
   'response_sent', 'escalated_internal', 'resolved', 'closed_archived');
CREATE TYPE app.ethics_status AS ENUM
  ('submitted_sealed', 'admissibility_triage', 'internal_investigation',
   'decision_corrective_action', 'closed_archived');
CREATE TYPE app.urgency_level AS ENUM ('critical', 'high', 'normal', 'low');
CREATE TYPE app.submission_mode AS ENUM ('anonymous', 'nominative');
CREATE TYPE app.case_kind AS ENUM ('complaint', 'ethics');
CREATE TYPE app.feature_kind AS ENUM ('commercial', 'technical');
CREATE TYPE app.media_kind AS ENUM ('photo', 'pdf', 'audio', 'video');
CREATE TYPE app.scan_status AS ENUM ('pending', 'clean', 'infected', 'rejected');
CREATE TYPE app.key_purpose AS ENUM ('ethics', 'pii');
CREATE TYPE app.key_status AS ENUM ('active', 'decrypt_only', 'destroyed');

-- -----------------------------------------------------------------------------
-- 3. Tenants & gouvernance tenant_features
-- -----------------------------------------------------------------------------
CREATE TABLE app.tenants (
  id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  slug               text NOT NULL UNIQUE CHECK (slug ~ '^[a-z0-9][a-z0-9-]{2,40}$'),
  legal_name         text NOT NULL,
  display_name       text NOT NULL,
  country_code       char(2) NOT NULL DEFAULT 'BJ',
  timezone           text NOT NULL DEFAULT 'Africa/Porto-Novo',
  currency           char(3) NOT NULL DEFAULT 'XOF',
  default_locale     text NOT NULL DEFAULT 'fr',
  plan_tier          text NOT NULL DEFAULT 'palier_1_pme'
                     CHECK (plan_tier IN ('palier_1_pme', 'palier_2_multi_agences', 'palier_3_enterprise')),
  deployment_mode    text NOT NULL DEFAULT 'saas' CHECK (deployment_mode IN ('saas', 'dedicated', 'on_prem')),
  data_region        text NOT NULL DEFAULT 'eu-fr',
  brand_primary      text NOT NULL DEFAULT '#1B3F8B' CHECK (brand_primary ~ '^#[0-9A-Fa-f]{6}$'),
  brand_logo_key     text,
  brand_favicon_key  text,
  custom_domain      text UNIQUE CHECK (custom_domain = lower(custom_domain)),
  tracking_pin_required boolean NOT NULL DEFAULT false,
  status             text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'soft_suspended', 'terminated')),
  created_at         timestamptz NOT NULL DEFAULT now(),
  updated_at         timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE app.feature_catalog (
  feature_key     text PRIMARY KEY CHECK (feature_key ~ '^[a-z0-9_]+$'),
  kind            app.feature_kind NOT NULL,
  brique          smallint CHECK (brique BETWEEN 0 AND 5),   -- NULL = option transverse / technique
  available_from  text NOT NULL CHECK (available_from IN ('V1', 'V1.5', 'V2')),
  default_enabled boolean NOT NULL DEFAULT false,
  description     text NOT NULL
);

CREATE TABLE app.tenant_features (
  tenant_id    uuid NOT NULL REFERENCES app.tenants (id) ON DELETE RESTRICT,
  feature_key  text NOT NULL REFERENCES app.feature_catalog (feature_key),
  enabled      boolean NOT NULL,
  config       jsonb NOT NULL DEFAULT '{}'::jsonb,
  valid_from   timestamptz NOT NULL DEFAULT now(),
  valid_until  timestamptz,
  source       text NOT NULL DEFAULT 'contract' CHECK (source IN ('contract', 'trial', 'ops')),
  updated_by   text NOT NULL,             -- identifiant opérateur éditeur
  updated_at   timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (tenant_id, feature_key)
);

CREATE OR REPLACE FUNCTION app.feature_enabled(p_key text) RETURNS boolean
  LANGUAGE sql STABLE AS
$$
  SELECT EXISTS (
    SELECT 1 FROM app.tenant_features tf
     WHERE tf.tenant_id = app.current_tenant_id()
       AND tf.feature_key = p_key
       AND tf.enabled
       AND tf.valid_from <= now()
       AND (tf.valid_until IS NULL OR tf.valid_until > now()))
$$;

INSERT INTO app.feature_catalog (feature_key, kind, brique, available_from, default_enabled, description) VALUES
  ('module_complaints',      'commercial', 0, 'V1',   true,  'Plaintes Clients (Non-satisfaction) : portail 4 étapes, clé de suivi, back-office'),
  ('module_ethics',          'commercial', 0, 'V1',   true,  'Alerte Éthique cloisonnée : chiffrement DEK dédiée, Référent Éthique seul'),
  ('voice_notes',            'commercial', 1, 'V1',   false, 'Note vocale 30–60 s (toute langue locale)'),
  ('quick_replies',          'commercial', 1, 'V1',   false, 'Modèles de réponses rapides SAV'),
  ('contestation',           'commercial', 1, 'V1',   true,  'Parcours Confirmer / Contester avant clôture — activé en V1'),
  ('rating_1click',          'commercial', 1, 'V1',   false, 'Évaluation en 1 clic après résolution'),
  ('reactivity_index',       'commercial', 1, 'V1',   false, 'Indicateur global agrégé de réactivité'),
  ('webhooks',               'commercial', NULL, 'V1', false, 'Webhooks sortants signés HMAC-SHA256 (hors canal Éthique)'),
  ('rbac_6_roles',           'commercial', 2, 'V1.5', false, 'Matrice complète 6 rôles (Direction/Auditeur, périmètres agence)'),
  ('sla_regulatory_alerts',  'commercial', 2, 'V1.5', false, 'Alertes délais réglementaires internes UMOA/ARCEP/SBEE (cron 3)'),
  ('compliance_pdf_export',  'commercial', 2, 'V1.5', false, 'Export PDF horodaté et scellé'),
  ('executive_reports',      'commercial', 2, 'V1.5', false, 'Rapports périodiques Direction (cron 8)'),
  ('ml_urgency',             'commercial', 3, 'V2',   false, 'Classifieur d''urgence ML human-in-the-loop'),
  ('recurrence_detection',   'commercial', 3, 'V2',   false, 'Détection de récurrences par agence/dépôt/lot'),
  ('voice_transcription',    'commercial', 3, 'V2',   false, 'Transcription des notes vocales en back-office'),
  ('whatsapp',               'commercial', 4, 'V2',   false, 'WhatsApp Business API (jamais pour l''anonymat Éthique)'),
  ('sms',                    'commercial', 4, 'V2',   false, 'SMS OTP / alertes payants'),
  ('video_evidence',         'commercial', 4, 'V2',   false, 'Preuves vidéo 10–15 s'),
  ('server_drafts',          'commercial', 4, 'V2',   false, 'Brouillon serveur multi-appareils, purge 7 j (cron 7)'),
  ('public_api',             'commercial', NULL, 'V2', false, 'Clés API / OAuth2 scopées par tenant'),
  ('sso',                    'commercial', NULL, 'V2', false, 'SSO SAML/OIDC pour le personnel'),
  ('kill_switch_public_intake', 'technical', NULL, 'V1', false, 'Ops : coupe le dépôt public (maintenance/abus) sans impact contractuel'),
  ('maintenance_readonly',   'technical', NULL, 'V1', false, 'Ops : back-office en lecture seule'),
  ('soft_suspension',        'technical', NULL, 'V1', false, 'Facturation : suspension douce (lecture seule + export)');

-- -----------------------------------------------------------------------------
-- 4. Référentiels tenant : agences, utilisateurs, sessions, 2FA
-- -----------------------------------------------------------------------------
CREATE TABLE app.branches (
  id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  code        text NOT NULL,
  name        text NOT NULL,
  city        text,
  is_active   boolean NOT NULL DEFAULT true,
  created_at  timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, code)
);

CREATE TABLE app.users (
  id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  email              text NOT NULL CHECK (email = lower(email) AND position('@' IN email) > 1),
  display_name       text NOT NULL,
  password_hash      text NOT NULL,                 -- Argon2id (m=64 MiB, t=3, p=1)
  role               app.user_role NOT NULL,
  ethics_clearance   boolean NOT NULL DEFAULT false,
  totp_secret_enc    bytea,                         -- AES-256-GCM, DEK 'pii', AAD tenant|user|totp_secret
  totp_enabled_at    timestamptz,
  mfa_required       boolean GENERATED ALWAYS AS (role IN ('ethics_officer', 'executive_auditor', 'tenant_admin')) STORED,
  status             text NOT NULL DEFAULT 'active' CHECK (status IN ('invited', 'active', 'disabled')),
  failed_logins      integer NOT NULL DEFAULT 0,
  locked_until       timestamptz,
  last_login_at      timestamptz,
  created_at         timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, email),
  -- Moindre privilège (TdR §4.2) : seuls Référent Éthique et Direction/Auditeur peuvent être habilités.
  CONSTRAINT users_ethics_clearance_roles CHECK (NOT ethics_clearance OR role IN ('ethics_officer', 'executive_auditor')),
  -- Colonnes Laravel Fortify / session « remember me ». Le mot de passe reste password_hash (Argon2id).
  remember_token              varchar(100),
  two_factor_secret           text,
  two_factor_recovery_codes   text,
  two_factor_confirmed_at     timestamptz
);

CREATE TABLE app.user_branch_scopes (
  tenant_id  uuid NOT NULL DEFAULT app.current_tenant_id(),
  user_id    uuid NOT NULL,
  branch_id  uuid NOT NULL,
  PRIMARY KEY (tenant_id, user_id, branch_id),
  FOREIGN KEY (tenant_id, user_id) REFERENCES app.users (tenant_id, id) ON DELETE CASCADE,
  FOREIGN KEY (tenant_id, branch_id) REFERENCES app.branches (tenant_id, id) ON DELETE CASCADE
);

CREATE TABLE app.user_recovery_codes (
  id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   uuid NOT NULL DEFAULT app.current_tenant_id(),
  user_id     uuid NOT NULL,
  code_hash   text NOT NULL,                        -- Argon2id, usage unique
  used_at     timestamptz,
  created_at  timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, user_id) REFERENCES app.users (tenant_id, id) ON DELETE CASCADE
);

CREATE TABLE app.auth_sessions (
  id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          uuid NOT NULL DEFAULT app.current_tenant_id(),
  user_id            uuid NOT NULL,
  refresh_token_hash bytea NOT NULL UNIQUE,         -- SHA-256 du refresh token opaque
  amr                text[] NOT NULL DEFAULT '{pwd}', -- {pwd}, {pwd,otp}, {pwd,otp,stepup}
  mfa_verified_at    timestamptz,
  step_up_at         timestamptz,
  expires_at         timestamptz NOT NULL,
  revoked_at         timestamptz,
  created_at         timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, user_id) REFERENCES app.users (tenant_id, id) ON DELETE CASCADE
);

-- -----------------------------------------------------------------------------
-- 5. Clés de chiffrement (envelope encryption) : DEK par tenant/usage/version,
--    enveloppée par la KEK du tenant (Vault Transit « tenant-<uuid>-<purpose> »).
-- -----------------------------------------------------------------------------
CREATE TABLE app.tenant_keys (
  id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     uuid NOT NULL REFERENCES app.tenants (id),
  purpose       app.key_purpose NOT NULL,
  version       integer NOT NULL CHECK (version > 0),
  wrapped_dek   bytea NOT NULL,                     -- ciphertext Vault (vault:vN:...) — jamais la DEK en clair
  kek_ref       text NOT NULL,                      -- ex. transit/keys/tenant-<uuid>-ethics
  status        app.key_status NOT NULL DEFAULT 'active',
  created_at    timestamptz NOT NULL DEFAULT now(),
  rotated_at    timestamptz,
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, purpose, version)
);
CREATE UNIQUE INDEX tenant_keys_one_active ON app.tenant_keys (tenant_id, purpose) WHERE status = 'active';

-- Compteurs de références lisibles (PL-2027-000123 / ET-2027-000045), sans exposer les autres dossiers
CREATE TABLE app.tenant_counters (
  tenant_id    uuid NOT NULL REFERENCES app.tenants (id),
  counter_key  text NOT NULL CHECK (counter_key IN ('PL', 'ET')),
  year         integer NOT NULL,
  value        bigint NOT NULL DEFAULT 0,
  PRIMARY KEY (tenant_id, counter_key, year)
);

CREATE OR REPLACE FUNCTION app.next_reference(p_prefix text) RETURNS text
  LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, app AS
$$
DECLARE v bigint; y integer := extract(year FROM now())::integer;
BEGIN
  IF app.current_tenant_id() IS NULL THEN
    RAISE EXCEPTION 'tenant_context_missing' USING ERRCODE = '42501';
  END IF;
  INSERT INTO app.tenant_counters AS c (tenant_id, counter_key, year, value)
  VALUES (app.current_tenant_id(), p_prefix, y, 1)
  ON CONFLICT (tenant_id, counter_key, year) DO UPDATE SET value = c.value + 1
  RETURNING c.value INTO v;
  RETURN p_prefix || '-' || y || '-' || lpad(v::text, 6, '0');
END $$;

-- -----------------------------------------------------------------------------
-- 6. Workflows (référentiel global, non tenant) — appliqués par trigger
-- -----------------------------------------------------------------------------
CREATE TABLE app.workflow_transitions (
  kind          app.case_kind NOT NULL,
  from_status   text NOT NULL,
  to_status     text NOT NULL,
  allowed_roles text[] NOT NULL,
  PRIMARY KEY (kind, from_status, to_status)
);

INSERT INTO app.workflow_transitions (kind, from_status, to_status, allowed_roles) VALUES
  -- Non-satisfaction (8 statuts, boucle de contestation 5 → 6)
  ('complaint', 'submitted',              'classified_routed',      '{system,supervisor}'),
  ('complaint', 'submitted',              'escalated_internal',     '{system,supervisor}'),
  ('complaint', 'classified_routed',      'in_progress',            '{agent,supervisor}'),
  ('complaint', 'classified_routed',      'escalated_internal',     '{system,supervisor}'),
  ('complaint', 'in_progress',            'awaiting_customer_info', '{agent,supervisor}'),
  ('complaint', 'in_progress',            'response_sent',          '{agent,supervisor}'),
  ('complaint', 'in_progress',            'escalated_internal',     '{system,supervisor}'),
  ('complaint', 'awaiting_customer_info', 'in_progress',            '{agent,supervisor,complainant,system}'),
  ('complaint', 'awaiting_customer_info', 'response_sent',          '{agent,supervisor}'),
  ('complaint', 'awaiting_customer_info', 'escalated_internal',     '{system,supervisor}'),
  ('complaint', 'response_sent',          'resolved',               '{complainant,supervisor,system}'),
  ('complaint', 'response_sent',          'escalated_internal',     '{complainant,supervisor,system}'),
  ('complaint', 'escalated_internal',     'in_progress',            '{supervisor}'),
  ('complaint', 'escalated_internal',     'response_sent',          '{supervisor}'),
  ('complaint', 'resolved',               'closed_archived',        '{system,supervisor}'),
  -- Éthique (5 statuts cloisonnés)
  ('ethics', 'submitted_sealed',           'admissibility_triage',       '{ethics_officer}'),
  ('ethics', 'admissibility_triage',       'internal_investigation',     '{ethics_officer}'),
  ('ethics', 'admissibility_triage',       'closed_archived',            '{ethics_officer}'),
  ('ethics', 'internal_investigation',     'decision_corrective_action', '{ethics_officer,executive_auditor}'),
  ('ethics', 'decision_corrective_action', 'closed_archived',            '{ethics_officer}');

CREATE OR REPLACE FUNCTION app.enforce_workflow_transition() RETURNS trigger
  LANGUAGE plpgsql AS
$$
BEGIN
  IF OLD.status = 'closed_archived' AND app.current_app_role() IS DISTINCT FROM 'system' THEN
    RAISE EXCEPTION 'case_locked: dossier clôturé en lecture seule' USING ERRCODE = '42501';
  END IF;
  IF NEW.status IS DISTINCT FROM OLD.status THEN
    IF NOT EXISTS (
      SELECT 1 FROM app.workflow_transitions w
       WHERE w.kind = TG_ARGV[0]::app.case_kind
         AND w.from_status = OLD.status::text
         AND w.to_status = NEW.status::text
         AND app.current_app_role() = ANY (w.allowed_roles)) THEN
      RAISE EXCEPTION 'workflow_transition_forbidden: % -> % pour le rôle %',
        OLD.status, NEW.status, COALESCE(app.current_app_role(), '∅') USING ERRCODE = '42501';
    END IF;
  END IF;
  NEW.updated_at := now();
  RETURN NEW;
END $$;

-- -----------------------------------------------------------------------------
-- 7. Module Plaintes Clients (Non-satisfaction)
-- -----------------------------------------------------------------------------
CREATE TABLE app.sla_rules (
  id                     uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id              uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  case_kind              app.case_kind NOT NULL DEFAULT 'complaint',
  typology               text NOT NULL DEFAULT 'default',   -- ex. facturation, panne, raccordement
  urgency                app.urgency_level,                 -- NULL = toutes urgences
  assign_within          interval NOT NULL DEFAULT '24 hours',
  first_update_within    interval NOT NULL DEFAULT '48 hours',
  resolve_within         interval,
  is_regulatory          boolean NOT NULL DEFAULT false,    -- STRICTEMENT INTERNE (règle d'or B2B)
  regulatory_ref         text,                              -- ex. 'UMOA 005-2026 paiements 10 j', 'ARCEP 30 j'
  created_at             timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id)
);

CREATE TABLE app.complaints (
  id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id            uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  reference            text NOT NULL,                        -- ex. PL-2027-000123 (lisible, non secret)
  status               app.complaint_status NOT NULL DEFAULT 'submitted',
  urgency              app.urgency_level NOT NULL DEFAULT 'normal',
  urgency_source       text NOT NULL DEFAULT 'rules' CHECK (urgency_source IN ('rules', 'supervisor', 'ml')),
  typology             text NOT NULL DEFAULT 'default',
  submission_mode      app.submission_mode NOT NULL,
  branch_id            uuid,
  location_other       text,                                 -- « Autre lieu / en ligne »
  event_date           date,
  title                text NOT NULL CHECK (length(title) <= 140),
  narrative            text NOT NULL CHECK (length(narrative) <= 8000),  -- « Que s'est-il passé ? »
  fact_where           text,                                 -- étape 2 maquette : « Où ? »
  fact_impact          text,                                 -- étape 2 maquette : « Quel impact ? »
  locale               text NOT NULL DEFAULT 'fr',
  contact_enc          bytea,                                -- {name,email,phone} chiffré DEK 'pii' (mode nominatif)
  contact_key_version  integer,
  assigned_to          uuid,
  origin_ethics_case_id uuid,                                -- reclassement Éthique → SAV (hors champ)
  sla_rule_id          uuid,
  assign_due_at        timestamptz,
  update_due_at        timestamptz,
  response_sent_at     timestamptz,
  resolved_at          timestamptz,
  closed_at            timestamptz,
  rating               smallint CHECK (rating BETWEEN 1 AND 5),
  contest_count        smallint NOT NULL DEFAULT 0,
  purge_after          date,                                 -- APDP : 12–24 mois après clôture (cron 6)
  version              integer NOT NULL DEFAULT 1,           -- verrou optimiste (If-Match)
  created_at           timestamptz NOT NULL DEFAULT now(),
  updated_at           timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, reference),
  FOREIGN KEY (tenant_id, branch_id)   REFERENCES app.branches (tenant_id, id),
  FOREIGN KEY (tenant_id, assigned_to) REFERENCES app.users (tenant_id, id),
  FOREIGN KEY (tenant_id, sla_rule_id) REFERENCES app.sla_rules (tenant_id, id),
  CONSTRAINT complaints_contact_only_nominative CHECK (submission_mode = 'nominative' OR contact_enc IS NULL)
);
CREATE INDEX complaints_queue_idx ON app.complaints (tenant_id, status, urgency, update_due_at);
CREATE INDEX complaints_assignee_idx ON app.complaints (tenant_id, assigned_to) WHERE status <> 'closed_archived';
CREATE INDEX complaints_purge_idx ON app.complaints (tenant_id, purge_after) WHERE purge_after IS NOT NULL;

CREATE TRIGGER complaints_workflow BEFORE UPDATE ON app.complaints
  FOR EACH ROW EXECUTE FUNCTION app.enforce_workflow_transition('complaint');

CREATE TABLE app.complaint_events (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id      uuid NOT NULL DEFAULT app.current_tenant_id(),
  complaint_id   uuid NOT NULL,
  event_type     text NOT NULL CHECK (event_type IN (
                   'submitted', 'status_changed', 'assigned', 'urgency_changed', 'message_public',
                   'note_internal', 'complainant_reply', 'contested', 'resolution_confirmed',
                   'rated', 'attachment_added', 'sla_breached')),
  from_status    app.complaint_status,
  to_status      app.complaint_status,
  visibility     text NOT NULL CHECK (visibility IN ('internal', 'complainant')),
  actor_type     text NOT NULL CHECK (actor_type IN ('user', 'complainant', 'system')),
  actor_user_id  uuid,
  body           text CHECK (length(body) <= 8000),
  metadata       jsonb NOT NULL DEFAULT '{}'::jsonb,
  created_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, complaint_id)  REFERENCES app.complaints (tenant_id, id),
  FOREIGN KEY (tenant_id, actor_user_id) REFERENCES app.users (tenant_id, id)
);
CREATE INDEX complaint_events_timeline_idx ON app.complaint_events (tenant_id, complaint_id, created_at);

CREATE TABLE app.attachments (
  id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          uuid NOT NULL DEFAULT app.current_tenant_id(),
  complaint_id       uuid NOT NULL,
  event_id           uuid,
  uploaded_by        text NOT NULL CHECK (uploaded_by IN ('complainant', 'user')),
  media_kind         app.media_kind NOT NULL,
  mime_type          text NOT NULL,                        -- MIME réel (magic bytes) après ré-encodage
  size_bytes         bigint NOT NULL CHECK (size_bytes > 0),
  duration_seconds   numeric(5,1),
  sha256             bytea,                                -- empreinte du fichier NETTOYÉ
  quarantine_key     text,                                 -- objet brut (bucket quarantine), supprimé après traitement
  object_key         text,                                 -- objet nettoyé : <tenant>/<uuid aléatoire> (bucket media)
  scan_status        app.scan_status NOT NULL DEFAULT 'pending',
  metadata_stripped  boolean NOT NULL DEFAULT false,
  sanitizer_version  text,
  purge_after        date,
  created_at         timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, complaint_id) REFERENCES app.complaints (tenant_id, id),
  FOREIGN KEY (tenant_id, event_id)     REFERENCES app.complaint_events (tenant_id, id),
  CONSTRAINT attachments_ready_requires_clean CHECK (object_key IS NULL OR (scan_status = 'clean' AND metadata_stripped))
);

CREATE TABLE app.response_templates (                      -- Brique 1 : réponses rapides
  id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  locale      text NOT NULL DEFAULT 'fr',
  title       text NOT NULL,
  body        text NOT NULL CHECK (length(body) <= 4000),
  is_active   boolean NOT NULL DEFAULT true,
  created_at  timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id)
);

-- -----------------------------------------------------------------------------
-- 8. Espace Éthique cloisonné (tables physiquement séparées + chiffrement applicatif)
--    Format de chaque champ *_enc : 0x01 | key_version(int32 BE) | nonce(12) | ciphertext | tag(16)
--    AES-256-GCM, AAD = tenant_id || '|' || ethics_case_id || '|' || '<table>.<champ>'
-- -----------------------------------------------------------------------------
CREATE TABLE app.ethics_cases (
  id                    uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id             uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  reference             text NOT NULL,                     -- ex. ET-2027-000045
  status                app.ethics_status NOT NULL DEFAULT 'submitted_sealed',
  severity              app.urgency_level NOT NULL DEFAULT 'normal',
  submission_mode       app.submission_mode NOT NULL,
  branch_id             uuid,
  event_date            date,
  title_enc             bytea NOT NULL,
  narrative_enc         bytea NOT NULL,
  contact_enc           bytea,
  key_version           integer NOT NULL,
  assigned_officer_id   uuid,
  admissibility         text CHECK (admissibility IN ('admissible', 'out_of_scope_reclassified', 'dismissed', 'bad_faith')),
  reclassified_complaint_id uuid,
  purge_after           date,                              -- APDP : 3–5 ans après clôture
  version               integer NOT NULL DEFAULT 1,
  created_at            timestamptz NOT NULL DEFAULT now(),
  updated_at            timestamptz NOT NULL DEFAULT now(),
  closed_at             timestamptz,
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, reference),
  FOREIGN KEY (tenant_id, branch_id)                 REFERENCES app.branches (tenant_id, id),
  FOREIGN KEY (tenant_id, assigned_officer_id)       REFERENCES app.users (tenant_id, id),
  FOREIGN KEY (tenant_id, reclassified_complaint_id) REFERENCES app.complaints (tenant_id, id),
  CONSTRAINT ethics_contact_only_nominative CHECK (submission_mode = 'nominative' OR contact_enc IS NULL)
);
ALTER TABLE app.complaints
  ADD CONSTRAINT complaints_origin_ethics_fk FOREIGN KEY (tenant_id, origin_ethics_case_id)
  REFERENCES app.ethics_cases (tenant_id, id);

CREATE TRIGGER ethics_cases_workflow BEFORE UPDATE ON app.ethics_cases
  FOR EACH ROW EXECUTE FUNCTION app.enforce_workflow_transition('ethics');

CREATE TABLE app.ethics_messages (
  id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        uuid NOT NULL DEFAULT app.current_tenant_id(),
  ethics_case_id   uuid NOT NULL,
  direction        text NOT NULL CHECK (direction IN ('to_reporter', 'from_reporter', 'internal_note', 'status_note')),
  author_user_id   uuid,
  body_enc         bytea NOT NULL,
  key_version      integer NOT NULL,
  created_at       timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, ethics_case_id) REFERENCES app.ethics_cases (tenant_id, id),
  FOREIGN KEY (tenant_id, author_user_id) REFERENCES app.users (tenant_id, id)
);

CREATE TABLE app.ethics_attachments (
  id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          uuid NOT NULL DEFAULT app.current_tenant_id(),
  ethics_case_id     uuid NOT NULL,
  message_id         uuid,
  media_kind         app.media_kind NOT NULL,
  mime_type          text NOT NULL,
  size_bytes         bigint NOT NULL CHECK (size_bytes > 0),
  duration_seconds   numeric(5,1),
  sha256             bytea,
  quarantine_key     text,
  object_key         text,                                 -- objet nettoyé ET chiffré (clé fichier enveloppée)
  wrapped_file_key   bytea,                                -- clé fichier AES-256-GCM enveloppée par la KEK Éthique
  scan_status        app.scan_status NOT NULL DEFAULT 'pending',
  metadata_stripped  boolean NOT NULL DEFAULT false,
  sanitizer_version  text,
  purge_after        date,
  created_at         timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, ethics_case_id) REFERENCES app.ethics_cases (tenant_id, id),
  FOREIGN KEY (tenant_id, message_id)     REFERENCES app.ethics_messages (tenant_id, id),
  CONSTRAINT ethics_attachments_ready CHECK (object_key IS NULL OR (scan_status = 'clean' AND metadata_stripped AND wrapped_file_key IS NOT NULL))
);

-- -----------------------------------------------------------------------------
-- 9. Clés de suivi plaignant (>= 128 bits ; seul le HMAC est stocké)
-- -----------------------------------------------------------------------------
CREATE TABLE app.tracking_credentials (
  id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id        uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  case_kind        app.case_kind NOT NULL,
  complaint_id     uuid,
  ethics_case_id   uuid,
  key_lookup_hash  bytea NOT NULL,                         -- HMAC-SHA256(pepper Vault, clé normalisée)
  pin_hash         text,                                   -- Argon2id, seulement si tenants.tracking_pin_required
  failed_attempts  integer NOT NULL DEFAULT 0,
  locked_until     timestamptz,
  revoked_at       timestamptz,
  created_at       timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, key_lookup_hash),
  FOREIGN KEY (tenant_id, complaint_id)   REFERENCES app.complaints (tenant_id, id),
  FOREIGN KEY (tenant_id, ethics_case_id) REFERENCES app.ethics_cases (tenant_id, id),
  CONSTRAINT tracking_exactly_one_case CHECK (
    (case_kind = 'complaint' AND complaint_id IS NOT NULL AND ethics_case_id IS NULL) OR
    (case_kind = 'ethics' AND ethics_case_id IS NOT NULL AND complaint_id IS NULL))
);

CREATE OR REPLACE FUNCTION app.tracking_owns(p_kind app.case_kind, p_tenant uuid, p_case uuid) RETURNS boolean
  LANGUAGE sql STABLE AS
$$
  SELECT app.current_app_role() = 'complainant'
     AND app.tracking_lookup_hash() IS NOT NULL
     AND EXISTS (
       SELECT 1 FROM app.tracking_credentials t
        WHERE t.tenant_id = p_tenant
          AND t.key_lookup_hash = app.tracking_lookup_hash()
          AND t.revoked_at IS NULL
          AND ((p_kind = 'complaint' AND t.complaint_id = p_case) OR
               (p_kind = 'ethics' AND t.ethics_case_id = p_case)))
$$;

-- -----------------------------------------------------------------------------
-- 10. Webhooks & outbox transactionnelle (jamais d'événement ethics.*)
-- -----------------------------------------------------------------------------
CREATE TABLE app.webhook_endpoints (
  id                     uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id              uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  url                    text NOT NULL CHECK (url ~ '^https://'),
  description            text,
  event_types            text[] NOT NULL,
  secret_current_enc     bytea NOT NULL,                   -- whsec_… chiffré DEK 'pii'
  secret_previous_enc    bytea,
  previous_valid_until   timestamptz,                      -- période de grâce double secret (24 h)
  is_active              boolean NOT NULL DEFAULT true,
  consecutive_failures   integer NOT NULL DEFAULT 0,
  disabled_reason        text,
  created_at             timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  CONSTRAINT webhook_events_allowed CHECK (
    event_types <@ ARRAY['complaint.created', 'complaint.status_changed', 'complaint.escalated',
                         'complaint.contested', 'complaint.resolved', 'complaint.closed', 'sla.breached']::text[])
);

CREATE TABLE app.outbox_events (
  id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id     uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  event_type    text NOT NULL,
  aggregate_id  uuid NOT NULL,
  payload       jsonb NOT NULL,                            -- sans PII (ids, statuts, horodatages)
  created_at    timestamptz NOT NULL DEFAULT now(),
  published_at  timestamptz,
  UNIQUE (tenant_id, id),
  CONSTRAINT outbox_no_ethics CHECK (event_type NOT LIKE 'ethics.%')
);
CREATE INDEX outbox_unpublished_idx ON app.outbox_events (created_at) WHERE published_at IS NULL;

CREATE TABLE app.webhook_deliveries (
  id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),   -- = X-Delivery-Id
  tenant_id        uuid NOT NULL DEFAULT app.current_tenant_id(),
  endpoint_id      uuid NOT NULL,
  outbox_event_id  uuid NOT NULL,
  event_type       text NOT NULL,
  attempt          integer NOT NULL DEFAULT 0,
  status           text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'succeeded', 'failed', 'dead')),
  next_attempt_at  timestamptz,
  last_http_status integer,
  last_error       text,
  created_at       timestamptz NOT NULL DEFAULT now(),
  delivered_at     timestamptz,
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, endpoint_id)     REFERENCES app.webhook_endpoints (tenant_id, id),
  FOREIGN KEY (tenant_id, outbox_event_id) REFERENCES app.outbox_events (tenant_id, id)
);

-- -----------------------------------------------------------------------------
-- 11. Journal d'audit chaîné SHA-256 + WORM (Brique 0)
--     entry_hash = SHA-256( hex(prev_hash) | tenant_id | seq | occurred_at(UTC ISO µs)
--                           | actor_type:actor_id | action | payload_canonical )
-- -----------------------------------------------------------------------------
CREATE TABLE app.audit_chain_heads (
  tenant_id   uuid PRIMARY KEY REFERENCES app.tenants (id),
  last_seq    bigint NOT NULL DEFAULT 0,
  last_hash   bytea NOT NULL DEFAULT decode(repeat('00', 32), 'hex')
);

CREATE TABLE app.audit_logs (
  tenant_id          uuid NOT NULL DEFAULT app.current_tenant_id() REFERENCES app.tenants (id),
  seq                bigint NOT NULL,
  occurred_at        timestamptz NOT NULL,
  scope              text NOT NULL CHECK (scope IN ('auth', 'admin', 'complaint', 'ethics', 'export', 'security', 'platform')),
  actor_type         text NOT NULL CHECK (actor_type IN ('user', 'complainant', 'system', 'platform')),
  actor_id           uuid,                                 -- jamais d'IP, jamais d'identité plaignant
  action             text NOT NULL,                        -- ex. ethics.case.viewed, rbac.role.changed
  target_type        text,
  target_id          uuid,
  payload            jsonb NOT NULL DEFAULT '{}'::jsonb,   -- SANS PII
  payload_canonical  text NOT NULL,
  payload_hash       bytea NOT NULL,
  prev_hash          bytea NOT NULL,
  entry_hash         bytea NOT NULL,
  PRIMARY KEY (tenant_id, seq)
);
CREATE INDEX audit_logs_target_idx ON app.audit_logs (tenant_id, target_type, target_id);

CREATE TABLE app.audit_checkpoints (
  id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          uuid NOT NULL REFERENCES app.tenants (id),
  up_to_seq          bigint NOT NULL,
  entry_hash         bytea NOT NULL,
  verified_from_seq  bigint NOT NULL,
  object_key         text NOT NULL,                        -- s3://audit-worm/<tenant>/<date>/<seq>.json (Object Lock COMPLIANCE)
  object_version_id  text,
  created_at         timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, up_to_seq)
);

CREATE OR REPLACE FUNCTION app.audit_logs_chain() RETURNS trigger
  LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, app AS
$$
DECLARE
  v_head app.audit_chain_heads%ROWTYPE;
  v_ts   text;
BEGIN
  IF NEW.tenant_id IS NULL OR NEW.tenant_id IS DISTINCT FROM app.current_tenant_id() THEN
    RAISE EXCEPTION 'audit_tenant_mismatch' USING ERRCODE = '42501';
  END IF;
  INSERT INTO app.audit_chain_heads (tenant_id) VALUES (NEW.tenant_id) ON CONFLICT DO NOTHING;
  SELECT * INTO v_head FROM app.audit_chain_heads WHERE tenant_id = NEW.tenant_id FOR UPDATE;

  NEW.seq               := v_head.last_seq + 1;
  NEW.occurred_at       := date_trunc('microseconds', clock_timestamp());
  NEW.payload_canonical := NEW.payload::text;            -- représentation jsonb déterministe
  NEW.payload_hash      := sha256(convert_to(NEW.payload_canonical, 'UTF8'));
  NEW.prev_hash         := v_head.last_hash;
  v_ts := to_char(NEW.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"');
  NEW.entry_hash := sha256(convert_to(
        encode(NEW.prev_hash, 'hex') || '|' || NEW.tenant_id::text || '|' || NEW.seq::text || '|' || v_ts
        || '|' || NEW.actor_type || ':' || COALESCE(NEW.actor_id::text, '-')
        || '|' || NEW.action || '|' || NEW.payload_canonical, 'UTF8'));

  UPDATE app.audit_chain_heads SET last_seq = NEW.seq, last_hash = NEW.entry_hash
   WHERE tenant_id = NEW.tenant_id;
  RETURN NEW;
END $$;
ALTER FUNCTION app.audit_logs_chain() OWNER TO app_security_definer;
ALTER FUNCTION app.next_reference(text) OWNER TO app_security_definer;

CREATE TRIGGER audit_logs_chain BEFORE INSERT ON app.audit_logs
  FOR EACH ROW EXECUTE FUNCTION app.audit_logs_chain();

CREATE OR REPLACE FUNCTION app.worm_block() RETURNS trigger
  LANGUAGE plpgsql AS
$$
BEGIN
  RAISE EXCEPTION 'worm_violation: % interdit sur %', TG_OP, TG_TABLE_NAME USING ERRCODE = '42501';
END $$;

CREATE TRIGGER audit_logs_worm BEFORE UPDATE OR DELETE ON app.audit_logs
  FOR EACH ROW EXECUTE FUNCTION app.worm_block();
CREATE TRIGGER audit_logs_worm_truncate BEFORE TRUNCATE ON app.audit_logs
  FOR EACH STATEMENT EXECUTE FUNCTION app.worm_block();
CREATE TRIGGER audit_checkpoints_worm BEFORE UPDATE OR DELETE ON app.audit_checkpoints
  FOR EACH ROW EXECUTE FUNCTION app.worm_block();
CREATE TRIGGER audit_checkpoints_worm_truncate BEFORE TRUNCATE ON app.audit_checkpoints
  FOR EACH STATEMENT EXECUTE FUNCTION app.worm_block();

-- Vérification de chaîne (job périodique + endpoint POST /api/v1/audit/verify)
CREATE OR REPLACE FUNCTION app.audit_verify_chain(p_from_seq bigint DEFAULT 1, p_to_seq bigint DEFAULT NULL)
  RETURNS TABLE (ok boolean, checked bigint, first_broken_seq bigint)
  LANGUAGE plpgsql STABLE AS
$$
DECLARE
  r        record;
  v_prev   bytea;
  v_calc   bytea;
  v_n      bigint := 0;
BEGIN
  IF p_from_seq <= 1 THEN
    v_prev := decode(repeat('00', 32), 'hex');
  ELSE
    SELECT a.entry_hash INTO v_prev FROM app.audit_logs a
     WHERE a.tenant_id = app.current_tenant_id() AND a.seq = p_from_seq - 1;
  END IF;
  FOR r IN SELECT * FROM app.audit_logs a
            WHERE a.tenant_id = app.current_tenant_id()
              AND a.seq >= GREATEST(p_from_seq, 1)
              AND (p_to_seq IS NULL OR a.seq <= p_to_seq)
            ORDER BY a.seq LOOP
    v_calc := sha256(convert_to(
        encode(v_prev, 'hex') || '|' || r.tenant_id::text || '|' || r.seq::text || '|'
        || to_char(r.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')
        || '|' || r.actor_type || ':' || COALESCE(r.actor_id::text, '-')
        || '|' || r.action || '|' || r.payload_canonical, 'UTF8'));
    IF r.prev_hash IS DISTINCT FROM v_prev OR r.entry_hash IS DISTINCT FROM v_calc
       OR r.payload_hash IS DISTINCT FROM sha256(convert_to(r.payload_canonical, 'UTF8')) THEN
      RETURN QUERY SELECT false, v_n, r.seq; RETURN;
    END IF;
    v_prev := r.entry_hash; v_n := v_n + 1;
  END LOOP;
  RETURN QUERY SELECT true, v_n, NULL::bigint;
END $$;

-- -----------------------------------------------------------------------------
-- 12. ROW-LEVEL SECURITY : ENABLE + FORCE partout (même le propriétaire y est soumis)
-- -----------------------------------------------------------------------------
DO $$
DECLARE t text;
BEGIN
  FOREACH t IN ARRAY ARRAY[
    'tenants', 'tenant_features', 'branches', 'users', 'user_branch_scopes', 'user_recovery_codes',
    'auth_sessions', 'tenant_keys', 'sla_rules', 'complaints', 'complaint_events', 'attachments',
    'response_templates', 'ethics_cases', 'ethics_messages', 'ethics_attachments',
    'tracking_credentials', 'webhook_endpoints', 'outbox_events', 'webhook_deliveries',
    'audit_chain_heads', 'audit_logs', 'audit_checkpoints', 'tenant_counters']
  LOOP
    EXECUTE format('ALTER TABLE app.%I ENABLE ROW LEVEL SECURITY', t);
    EXECUTE format('ALTER TABLE app.%I FORCE ROW LEVEL SECURITY', t);
  END LOOP;
END $$;

-- Prédicat tenant réutilisé : tenant_id = app.current_tenant_id() (NULL ⇒ aucune ligne)

-- tenants
CREATE POLICY tenants_self_read ON app.tenants FOR SELECT TO app_runtime, app_worker
  USING (id = app.current_tenant_id());
CREATE POLICY tenants_admin_update ON app.tenants FOR UPDATE TO app_runtime
  USING (id = app.current_tenant_id() AND app.has_role('tenant_admin'))
  WITH CHECK (id = app.current_tenant_id());
CREATE POLICY tenants_platform_all ON app.tenants FOR ALL TO app_platform USING (true) WITH CHECK (true);

-- tenant_features : lecture par le tenant, écriture EXCLUSIVE console éditeur
CREATE POLICY tf_tenant_read ON app.tenant_features FOR SELECT TO app_runtime, app_worker
  USING (tenant_id = app.current_tenant_id());
CREATE POLICY tf_platform_all ON app.tenant_features FOR ALL TO app_platform USING (true) WITH CHECK (true);

-- branches, sla_rules, response_templates : lecture tenant ; écriture tenant_admin (et supervisor pour templates)
CREATE POLICY branches_read ON app.branches FOR SELECT TO app_runtime, app_worker
  USING (tenant_id = app.current_tenant_id());
CREATE POLICY branches_admin_write ON app.branches FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'));

CREATE POLICY sla_rules_read ON app.sla_rules FOR SELECT TO app_runtime, app_worker
  USING (tenant_id = app.current_tenant_id() AND NOT app.has_role('complainant'));
CREATE POLICY sla_rules_admin_write ON app.sla_rules FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'));

CREATE POLICY templates_read ON app.response_templates FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('agent', 'supervisor', 'tenant_admin'));
CREATE POLICY templates_write ON app.response_templates FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('supervisor', 'tenant_admin'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('supervisor', 'tenant_admin')
              AND app.feature_enabled('quick_replies'));

-- users & sécurité de compte
CREATE POLICY users_read ON app.users FOR SELECT TO app_runtime, app_worker
  USING (tenant_id = app.current_tenant_id() AND NOT app.has_role('complainant'));
CREATE POLICY users_self_update ON app.users FOR UPDATE TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND (id = app.current_user_id() OR app.has_role('tenant_admin')))
  WITH CHECK (tenant_id = app.current_tenant_id());
CREATE POLICY users_admin_insert ON app.users FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'));
CREATE POLICY users_platform_bootstrap ON app.users FOR INSERT TO app_platform WITH CHECK (role = 'tenant_admin');

CREATE POLICY ubs_read ON app.user_branch_scopes FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id());
CREATE POLICY ubs_admin_write ON app.user_branch_scopes FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'));

CREATE POLICY recovery_self ON app.user_recovery_codes FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND user_id = app.current_user_id())
  WITH CHECK (tenant_id = app.current_tenant_id() AND user_id = app.current_user_id());

CREATE POLICY sessions_self ON app.auth_sessions FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND user_id = app.current_user_id())
  WITH CHECK (tenant_id = app.current_tenant_id() AND user_id = app.current_user_id());

-- tenant_keys : lecture des DEK enveloppées par l'API/worker du tenant ; création/rotation par worker & plateforme
CREATE POLICY keys_read ON app.tenant_keys FOR SELECT TO app_runtime, app_worker
  USING (tenant_id = app.current_tenant_id());
CREATE POLICY keys_rotate ON app.tenant_keys FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));
CREATE POLICY keys_platform_provision ON app.tenant_keys FOR INSERT TO app_platform WITH CHECK (true);

-- complaints (Non-satisfaction) — TdR §4.2
CREATE POLICY complaints_staff_read ON app.complaints FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND (
           (app.has_role('agent') AND assigned_to = app.current_user_id())
        OR (app.has_role('supervisor') AND (
              NOT EXISTS (SELECT 1 FROM app.user_branch_scopes s
                           WHERE s.tenant_id = complaints.tenant_id AND s.user_id = app.current_user_id())
              OR branch_id IN (SELECT s.branch_id FROM app.user_branch_scopes s
                                WHERE s.tenant_id = complaints.tenant_id AND s.user_id = app.current_user_id())))
        OR app.has_role('executive_auditor')
        OR (app.has_role('ethics_officer') AND origin_ethics_case_id IS NOT NULL)));
CREATE POLICY complaints_complainant_read ON app.complaints FOR SELECT TO app_runtime
  USING (app.tracking_owns('complaint', tenant_id, id));
CREATE POLICY complaints_intake ON app.complaints FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id()
              AND (app.has_role('complainant') OR (app.has_role('ethics_officer') AND app.ethics_clearance()))
              AND app.feature_enabled('module_complaints')
              AND NOT app.feature_enabled('kill_switch_public_intake'));
CREATE POLICY complaints_staff_update ON app.complaints FOR UPDATE TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND (
           (app.has_role('agent') AND assigned_to = app.current_user_id())
        OR app.has_role('supervisor')))
  WITH CHECK (tenant_id = app.current_tenant_id() AND NOT app.feature_enabled('maintenance_readonly'));
CREATE POLICY complaints_complainant_update ON app.complaints FOR UPDATE TO app_runtime
  USING (app.tracking_owns('complaint', tenant_id, id))
  WITH CHECK (app.tracking_owns('complaint', tenant_id, id));
CREATE POLICY complaints_system ON app.complaints FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

-- complaint_events : visibilité calquée sur le dossier ; le plaignant ne voit que visibility='complainant'
CREATE POLICY cevents_staff ON app.complaint_events FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND NOT app.has_role('complainant') AND EXISTS (
           SELECT 1 FROM app.complaints c WHERE c.tenant_id = complaint_events.tenant_id AND c.id = complaint_events.complaint_id));
CREATE POLICY cevents_staff_insert ON app.complaint_events FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('agent', 'supervisor')
              AND actor_user_id = app.current_user_id() AND EXISTS (
           SELECT 1 FROM app.complaints c WHERE c.tenant_id = complaint_events.tenant_id AND c.id = complaint_events.complaint_id));
CREATE POLICY cevents_complainant_read ON app.complaint_events FOR SELECT TO app_runtime
  USING (visibility = 'complainant' AND app.tracking_owns('complaint', tenant_id, complaint_id));
CREATE POLICY cevents_complainant_insert ON app.complaint_events FOR INSERT TO app_runtime
  WITH CHECK (actor_type = 'complainant' AND visibility = 'complainant' AND actor_user_id IS NULL
              AND app.tracking_owns('complaint', tenant_id, complaint_id));
CREATE POLICY cevents_system ON app.complaint_events FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

-- attachments : agents ne voient que les médias propres (scan OK + métadonnées nettoyées)
CREATE POLICY attach_staff_read ON app.attachments FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND NOT app.has_role('complainant')
         AND scan_status = 'clean' AND metadata_stripped AND EXISTS (
           SELECT 1 FROM app.complaints c WHERE c.tenant_id = attachments.tenant_id AND c.id = attachments.complaint_id));
CREATE POLICY attach_complainant ON app.attachments FOR ALL TO app_runtime
  USING (uploaded_by = 'complainant' AND app.tracking_owns('complaint', tenant_id, complaint_id))
  WITH CHECK (uploaded_by = 'complainant' AND app.tracking_owns('complaint', tenant_id, complaint_id));
CREATE POLICY attach_intake ON app.attachments FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('complainant') AND uploaded_by = 'complainant'
              AND (media_kind <> 'audio' OR app.feature_enabled('voice_notes'))
              AND (media_kind <> 'video' OR app.feature_enabled('video_evidence')));
CREATE POLICY attach_system ON app.attachments FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

-- ESPACE ÉTHIQUE : rôle habilité + clearance (2FA vérifiée) OBLIGATOIRES ; SAV/Superviseur/Admin ⇒ 0 ligne
CREATE POLICY ethics_officer_rw ON app.ethics_cases FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('ethics_officer') AND app.ethics_clearance())
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('ethics_officer') AND app.ethics_clearance());
CREATE POLICY ethics_exec_read ON app.ethics_cases FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('executive_auditor') AND app.ethics_clearance());
CREATE POLICY ethics_exec_decide ON app.ethics_cases FOR UPDATE TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('executive_auditor') AND app.ethics_clearance()
         AND status = 'internal_investigation')
  WITH CHECK (tenant_id = app.current_tenant_id());
CREATE POLICY ethics_intake ON app.ethics_cases FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('complainant')
              AND app.feature_enabled('module_ethics') AND NOT app.feature_enabled('kill_switch_public_intake'));
CREATE POLICY ethics_complainant_read ON app.ethics_cases FOR SELECT TO app_runtime
  USING (app.tracking_owns('ethics', tenant_id, id));
CREATE POLICY ethics_system ON app.ethics_cases FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

CREATE POLICY emsg_officer ON app.ethics_messages FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('ethics_officer', 'executive_auditor') AND app.ethics_clearance())
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('ethics_officer') AND app.ethics_clearance());
CREATE POLICY emsg_complainant_read ON app.ethics_messages FOR SELECT TO app_runtime
  USING (direction IN ('to_reporter', 'from_reporter', 'status_note') AND app.tracking_owns('ethics', tenant_id, ethics_case_id));
CREATE POLICY emsg_complainant_insert ON app.ethics_messages FOR INSERT TO app_runtime
  WITH CHECK (direction = 'from_reporter' AND author_user_id IS NULL AND app.tracking_owns('ethics', tenant_id, ethics_case_id));
CREATE POLICY emsg_intake ON app.ethics_messages FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('complainant') AND direction = 'from_reporter');
CREATE POLICY emsg_system ON app.ethics_messages FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

CREATE POLICY eatt_officer ON app.ethics_attachments FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('ethics_officer', 'executive_auditor') AND app.ethics_clearance()
         AND scan_status = 'clean' AND metadata_stripped);
CREATE POLICY eatt_complainant ON app.ethics_attachments FOR ALL TO app_runtime
  USING (app.tracking_owns('ethics', tenant_id, ethics_case_id))
  WITH CHECK (app.tracking_owns('ethics', tenant_id, ethics_case_id));
CREATE POLICY eatt_intake ON app.ethics_attachments FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('complainant'));
CREATE POLICY eatt_system ON app.ethics_attachments FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

-- tracking_credentials : résolution UNIQUEMENT par le hash présenté (pas de listing possible)
CREATE POLICY tracking_resolve ON app.tracking_credentials FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('complainant')
         AND key_lookup_hash = app.tracking_lookup_hash());
CREATE POLICY tracking_issue ON app.tracking_credentials FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('complainant')
              AND key_lookup_hash = app.tracking_lookup_hash());
CREATE POLICY tracking_attempts ON app.tracking_credentials FOR UPDATE TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('complainant')
         AND key_lookup_hash = app.tracking_lookup_hash())
  WITH CHECK (tenant_id = app.current_tenant_id());
CREATE POLICY tracking_system ON app.tracking_credentials FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

-- webhooks (module 'webhooks' requis) et outbox
CREATE POLICY wh_admin ON app.webhook_endpoints FOR ALL TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin') AND app.feature_enabled('webhooks'));
CREATE POLICY wh_system ON app.webhook_endpoints FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));
CREATE POLICY whd_admin_read ON app.webhook_deliveries FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND app.has_role('tenant_admin'));
CREATE POLICY whd_system ON app.webhook_deliveries FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));
CREATE POLICY outbox_write ON app.outbox_events FOR INSERT TO app_runtime
  WITH CHECK (tenant_id = app.current_tenant_id());
CREATE POLICY outbox_system ON app.outbox_events FOR ALL TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'))
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

-- audit : insertion par tout acteur du tenant ; lecture admin/direction ; scope 'ethics' ⇒ clearance
CREATE POLICY audit_insert ON app.audit_logs FOR INSERT TO app_runtime, app_worker
  WITH CHECK (tenant_id = app.current_tenant_id());
CREATE POLICY audit_read ON app.audit_logs FOR SELECT TO app_runtime
  USING (tenant_id = app.current_tenant_id() AND (
           (scope <> 'ethics' AND app.has_role('tenant_admin', 'executive_auditor'))
        OR (scope = 'ethics' AND app.has_role('ethics_officer', 'executive_auditor') AND app.ethics_clearance())));
CREATE POLICY audit_system_read ON app.audit_logs FOR SELECT TO app_worker
  USING (tenant_id = app.current_tenant_id() AND app.has_role('system'));
CREATE POLICY audit_heads_definer ON app.audit_chain_heads FOR ALL TO app_security_definer USING (true) WITH CHECK (true);
CREATE POLICY counters_definer ON app.tenant_counters FOR ALL TO app_security_definer USING (true) WITH CHECK (true);
CREATE POLICY checkpoints_read ON app.audit_checkpoints FOR SELECT TO app_runtime, app_worker
  USING (tenant_id = app.current_tenant_id());
CREATE POLICY checkpoints_insert ON app.audit_checkpoints FOR INSERT TO app_worker
  WITH CHECK (tenant_id = app.current_tenant_id() AND app.has_role('system'));

-- -----------------------------------------------------------------------------
-- 13. GRANTS minimaux (aucun DELETE sauf purges worker ; aucun accès audit en UPDATE/DELETE)
-- -----------------------------------------------------------------------------
REVOKE ALL ON ALL TABLES IN SCHEMA app FROM PUBLIC;
GRANT SELECT ON app.feature_catalog, app.workflow_transitions TO app_runtime, app_user, app_worker, app_platform;
GRANT SELECT, UPDATE ON app.tenants TO app_runtime;
GRANT SELECT ON app.tenants, app.tenant_features TO app_worker;
GRANT SELECT ON app.tenant_features TO app_runtime;
GRANT SELECT, INSERT, UPDATE ON app.tenants, app.tenant_features TO app_platform;
GRANT INSERT ON app.tenant_keys, app.users TO app_platform;   -- création du 1er tenant_admin uniquement, sans lecture
GRANT SELECT, INSERT, UPDATE ON
  app.branches, app.users, app.sla_rules, app.complaints, app.complaint_events, app.attachments,
  app.response_templates, app.ethics_cases, app.ethics_messages, app.ethics_attachments,
  app.tracking_credentials, app.webhook_endpoints, app.auth_sessions, app.user_recovery_codes
  TO app_runtime;
GRANT DELETE ON app.user_branch_scopes, app.response_templates, app.branches TO app_runtime;
GRANT SELECT, INSERT ON app.user_branch_scopes, app.outbox_events TO app_runtime;
GRANT SELECT ON app.tenant_keys, app.webhook_deliveries, app.audit_checkpoints TO app_runtime;
GRANT SELECT, INSERT ON app.audit_logs TO app_runtime, app_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON
  app.complaints, app.complaint_events, app.attachments, app.ethics_cases, app.ethics_messages,
  app.ethics_attachments, app.tracking_credentials, app.webhook_endpoints, app.webhook_deliveries,
  app.outbox_events TO app_worker;
GRANT SELECT, INSERT, UPDATE ON app.tenant_keys TO app_worker;
GRANT SELECT ON app.users, app.branches, app.sla_rules TO app_worker;
GRANT SELECT, INSERT ON app.audit_checkpoints TO app_worker;
GRANT SELECT, INSERT, UPDATE ON app.audit_chain_heads, app.tenant_counters TO app_security_definer;
REVOKE EXECUTE ON FUNCTION app.next_reference(text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION app.next_reference(text) TO app_runtime, app_worker;
-- audit_logs / audit_checkpoints : jamais UPDATE, DELETE ni TRUNCATE pour quiconque hors propriétaire,
-- et le propriétaire lui-même est bloqué par les triggers WORM.


-- -----------------------------------------------------------------------------
-- 13. Adaptation Laravel : tables du framework, défauts tenant_features, login
-- -----------------------------------------------------------------------------

-- Tables Laravel dans le schéma public. Pas de colonne ip_address sur sessions
-- (zéro IP : une session anonyme ne doit jamais persister REMOTE_ADDR).
CREATE TABLE IF NOT EXISTS public.migrations (
  id        serial PRIMARY KEY,
  migration varchar(255) NOT NULL,
  batch     integer NOT NULL
);

CREATE TABLE IF NOT EXISTS public.password_reset_tokens (
  email      varchar(255) PRIMARY KEY,
  token      varchar(255) NOT NULL,
  created_at timestamp NULL
);

CREATE TABLE IF NOT EXISTS public.sessions (
  id            varchar(255) PRIMARY KEY,
  user_id       uuid NULL,
  user_agent    text NULL,
  payload       text NOT NULL,
  last_activity integer NOT NULL
);
CREATE INDEX IF NOT EXISTS sessions_user_id_index ON public.sessions (user_id);
CREATE INDEX IF NOT EXISTS sessions_last_activity_index ON public.sessions (last_activity);

CREATE TABLE IF NOT EXISTS public.cache (
  key        varchar(255) PRIMARY KEY,
  value      text NOT NULL,
  expiration bigint NOT NULL
);
CREATE INDEX IF NOT EXISTS cache_expiration_index ON public.cache (expiration);

CREATE TABLE IF NOT EXISTS public.cache_locks (
  key        varchar(255) PRIMARY KEY,
  owner      varchar(255) NOT NULL,
  expiration bigint NOT NULL
);
CREATE INDEX IF NOT EXISTS cache_locks_expiration_index ON public.cache_locks (expiration);

CREATE TABLE IF NOT EXISTS public.jobs (
  id           bigserial PRIMARY KEY,
  queue        varchar(255) NOT NULL,
  payload      text NOT NULL,
  attempts     smallint NOT NULL,
  reserved_at  integer NULL,
  available_at integer NOT NULL,
  created_at   integer NOT NULL
);
CREATE INDEX IF NOT EXISTS jobs_queue_index ON public.jobs (queue);

CREATE TABLE IF NOT EXISTS public.job_batches (
  id             varchar(255) PRIMARY KEY,
  name           varchar(255) NOT NULL,
  total_jobs     integer NOT NULL,
  pending_jobs   integer NOT NULL,
  failed_jobs    integer NOT NULL,
  failed_job_ids text NOT NULL,
  options        text NULL,
  cancelled_at   integer NULL,
  created_at     integer NOT NULL,
  finished_at    integer NULL
);

CREATE TABLE IF NOT EXISTS public.failed_jobs (
  id         bigserial PRIMARY KEY,
  uuid       varchar(255) NOT NULL UNIQUE,
  connection text NOT NULL,
  queue      text NOT NULL,
  payload    text NOT NULL,
  exception  text NOT NULL,
  failed_at  timestamp NOT NULL DEFAULT now()
);

-- Laravel authentifie sur app.users (modèle User, table app.users, colonne password_hash).
-- public.users n'est volontairement pas créé, pour éviter deux tables de comptes.

-- Défauts V1 à la création d'un tenant : modules B0, contestation ON.
-- Le PIN de suivi reste tenants.tracking_pin_required = false.
CREATE OR REPLACE FUNCTION app.seed_tenant_feature_defaults() RETURNS trigger
  LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, app AS
$$
BEGIN
  INSERT INTO app.tenant_features (tenant_id, feature_key, enabled, updated_by)
  SELECT NEW.id, c.feature_key, c.default_enabled, 'tenant-defaults'
    FROM app.feature_catalog c
   WHERE c.feature_key IN (
     'module_complaints', 'module_ethics', 'contestation',
     'voice_notes', 'quick_replies', 'rating_1click', 'reactivity_index', 'webhooks'
   )
  ON CONFLICT (tenant_id, feature_key) DO NOTHING;
  RETURN NEW;
END $$;
ALTER FUNCTION app.seed_tenant_feature_defaults() OWNER TO app_security_definer;
GRANT SELECT ON app.feature_catalog TO app_security_definer;
GRANT SELECT, INSERT ON app.tenant_features TO app_security_definer;
GRANT SELECT ON app.users, app.tenants TO app_security_definer;

CREATE TRIGGER tenants_seed_features
  AFTER INSERT ON app.tenants
  FOR EACH ROW EXECUTE FUNCTION app.seed_tenant_feature_defaults();

-- Recherche de connexion avant que le contexte tenant soit posé.
-- SECURITY DEFINER : le RLS masquerait app.users tant que app.current_tenant_id est vide.
-- Ne renvoie jamais totp en clair ; two_factor_secret est déjà chiffré par Fortify.
CREATE OR REPLACE FUNCTION app.lookup_login(p_slug text, p_email text)
RETURNS TABLE (
  id uuid,
  tenant_id uuid,
  email text,
  display_name text,
  password_hash text,
  role app.user_role,
  ethics_clearance boolean,
  status text,
  failed_logins integer,
  locked_until timestamptz,
  two_factor_secret text,
  two_factor_confirmed_at timestamptz,
  mfa_required boolean
)
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, app
AS $$
  SELECT u.id, u.tenant_id, u.email, u.display_name, u.password_hash, u.role,
         u.ethics_clearance, u.status, u.failed_logins, u.locked_until,
         u.two_factor_secret, u.two_factor_confirmed_at, u.mfa_required
    FROM app.users u
    JOIN app.tenants t ON t.id = u.tenant_id
   WHERE t.slug = lower(p_slug)
     AND u.email = lower(p_email)
     AND t.status = 'active'
   LIMIT 1;
$$;
ALTER FUNCTION app.lookup_login(text, text) OWNER TO app_security_definer;
REVOKE EXECUTE ON FUNCTION app.lookup_login(text, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION app.lookup_login(text, text) TO app_user, app_runtime;

-- Droits Laravel
GRANT USAGE ON SCHEMA public TO app_user, app_owner, app_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON
  public.sessions, public.cache, public.cache_locks, public.jobs,
  public.job_batches, public.failed_jobs, public.password_reset_tokens
  TO app_user, app_worker;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO app_user, app_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON public.migrations TO app_owner;
GRANT USAGE, SELECT ON SEQUENCE public.migrations_id_seq TO app_owner;

-- app_user hérite de app_runtime, mais on répète les droits utiles au cas où
-- un environnement créerait app_user sans héritage.
GRANT USAGE ON SCHEMA app TO app_user;
GRANT SELECT, UPDATE ON app.tenants TO app_user;
GRANT SELECT ON app.tenant_features, app.tenant_keys, app.webhook_deliveries, app.audit_checkpoints TO app_user;
GRANT SELECT, INSERT, UPDATE ON
  app.branches, app.users, app.sla_rules, app.complaints, app.complaint_events, app.attachments,
  app.response_templates, app.ethics_cases, app.ethics_messages, app.ethics_attachments,
  app.tracking_credentials, app.webhook_endpoints, app.auth_sessions, app.user_recovery_codes
  TO app_user;
GRANT DELETE ON app.user_branch_scopes, app.response_templates, app.branches TO app_user;
GRANT SELECT, INSERT ON app.user_branch_scopes, app.outbox_events, app.audit_logs TO app_user;
GRANT EXECUTE ON FUNCTION app.next_reference(text) TO app_user;


COMMIT;
