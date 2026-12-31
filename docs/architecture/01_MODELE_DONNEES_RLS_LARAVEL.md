# 01 — Modèle de données multi-tenant, RLS et Laravel

Fichiers : `database/sql/001_schema_rls.sql`, `database/sql/rls_smoke_test.sql`.

Vérifié sur PostgreSQL **16.2** : migration appliquée, **52 assertions OK, 0 échec**.

## 1. Rôles

| Rôle | LOGIN | Superuser | BYPASSRLS | Usage |
|---|---|---|---|---|
| `app_owner` | oui | non | non | Migrations |
| `app_user` | oui | non | non | Laravel HTTP, et lecture applicative. Membre de `app_runtime` |
| `app_runtime` | oui | non | non | Rôle historique des policies `TO app_runtime` |
| `app_worker` | oui | non | non | Queue et scheduler (purges) |
| `app_platform` | oui | non | non | Création de tenants et `tenant_features`, sans lecture du contenu |
| `app_security_definer` | non | non | oui | Chaîne d'audit, compteurs, seed des features, `lookup_login` |

Laravel se connecte en `app_user`. Le contexte est posé dans **chaque** transaction par `SetTenantRlsContext` :

```sql
SELECT set_config('app.current_tenant_id', ?, true),
       set_config('app.current_role', ?, true),
       set_config('app.current_user_id', ?, true),
       set_config('app.ethics_clearance', ?, true),
       set_config('app.tracking_lookup_hash', ?, true);
```

Contexte absent ⇒ zéro ligne.

## 2. Tables métier (schéma `app`)

Inchangées par rapport au socle V1, plus deux colonnes de formulaire sur `complaints` : `fact_where` (« Où ? ») et `fact_impact` (« Quel impact ? »).

| Domaine | Tables |
|---|---|
| Gouvernance | `tenants`, `feature_catalog`, `tenant_features`, `tenant_counters` |
| Comptes | `branches`, `users`, `user_branch_scopes`, `user_recovery_codes`, `auth_sessions` |
| Clés | `tenant_keys` |
| Plaintes | `sla_rules`, `complaints`, `complaint_events`, `attachments`, `response_templates` |
| Éthique | `ethics_cases`, `ethics_messages`, `ethics_attachments` |
| Suivi | `tracking_credentials` |
| Intégrations | `outbox_events`, `webhook_endpoints`, `webhook_deliveries` |
| Audit | `audit_chain_heads`, `audit_logs`, `audit_checkpoints` |

## 3. Tables Laravel (schéma `public`)

| Table | Rôle |
|---|---|
| `sessions` | Sessions. **Pas de colonne `ip_address`** |
| `jobs`, `job_batches`, `failed_jobs` | File `database` |
| `cache`, `cache_locks` | Cache `database` |
| `password_reset_tokens` | Réinitialisation Fortify |
| `migrations` | Historique des migrations Laravel |

Il n'y a **pas** de `public.users`. Le modèle `App\Models\User` pointe sur `app.users`.

Colonnes ajoutées sur `app.users` pour Fortify : `remember_token`, `two_factor_secret`, `two_factor_recovery_codes`, `two_factor_confirmed_at`. Le mot de passe reste `password_hash` ; le modèle surcharge `getAuthPassword()`.

La connexion ne peut pas lire `app.users` avant le contexte tenant. La fonction `app.lookup_login(slug, email)` (SECURITY DEFINER) fait cette lecture, limitée au slug demandé.

## 4. Admin et Référent Éthique

- Rôles distincts : `tenant_admin` et `ethics_officer`.
- CHECK : `ethics_clearance` seulement pour `ethics_officer` et `executive_auditor`.
- RLS : Admin, même avec une clearance forcée, voit 0 dossier Éthique.
- Le Référent ne voit les dossiers que si `app.ethics_clearance = on`, posé seulement après 2FA vérifiée.

## 5. tenant_features

À la création d'un tenant, le trigger `tenants_seed_features` insère les défauts V1 :

| Clé | Défaut MVP |
|---|---|
| `module_complaints` | activé |
| `module_ethics` | activé |
| `contestation` | **activé** |
| `voice_notes`, `quick_replies`, `rating_1click`, `reactivity_index`, `webhooks` | selon le catalogue |

`tenants.tracking_pin_required` reste **false** par défaut.

Seul `app_platform` écrit `tenant_features`. Un admin tenant ne s'auto-active pas un module.

## 6. Chiffrement Éthique

Même format que le socle V1 :

```
0x01 | key_version (4 octets) | nonce (12) | ciphertext | tag (16)
AES-256-GCM
AAD = tenant_id | ethics_case_id | table.champ
```

En local, `LocalMasterKeyProvider` dérive une KEK par tenant et par usage depuis `ETHICS_MASTER_KEY` (HKDF-SHA256) et enveloppe la DEK stockée dans `tenant_keys.wrapped_dek`.

En production, `KmsKeyProvider` remplace ce fournisseur. Les champs déjà chiffrés restent lisibles si la DEK déballée est la même.

Champs : `ethics_cases.title_enc`, `narrative_enc`, `contact_enc`, `ethics_messages.body_enc`.

## 7. Audit SHA-256 WORM

La chaîne est calculée en base. UPDATE, DELETE et TRUNCATE sont bloqués par trigger, y compris pour un superutilisateur. Une falsification après désactivation des triggers est détectée par `app.audit_verify_chain()`.

`AuditChainService` insère l'événement et retire du payload les clés IP et PII.
