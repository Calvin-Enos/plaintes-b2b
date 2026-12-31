# 00 — Décisions d'architecture du MVP local

Statut : **tranché par Calvin pour le MVP**. Stack : monolithe Laravel + Inertia + React + Tailwind, PostgreSQL 16, exécution locale.

## ADR-L1 — Stack applicative

**Décision : Laravel 12 (compatible Laravel 11) + PHP 8.3+ + Inertia + React + Tailwind CSS, monolithe.**

| Besoin | Choix MVP local |
|---|---|
| HTTP, validation, policies | Laravel |
| 2FA | Laravel Fortify (TOTP + codes de secours) |
| Files et 8 crons SLA | Laravel Queues + Scheduler, driver `database` sur PostgreSQL |
| RBAC | Policies + middleware |
| UI des 5 écrans V1 | Inertia + React + Tailwind, tokens des maquettes V1 |
| Base | PostgreSQL 16, RLS forcé |
| E-mail de dev | Mailpit |

NestJS/Fastify, BullMQ, Redis, Vault et l'hébergement UE ne font pas partie de ce MVP local.

## ADR-L2 — Exécution locale

**Décision : PC de Calvin, pas de cloud, pas de démarche APDP pour cette phase.**

Compose minimal : `postgres:16-alpine` + `axllent/mailpit`. Les médias restent sur le disque local (`storage/app`), après strip des métadonnées.

## Ce qui change par rapport au dossier NestJS/UE

| Sujet | Dossier `architecture-plateforme-plaintes-v1` | MVP Laravel local |
|---|---|---|
| Backend | NestJS + Fastify, Node 22 | Laravel 12, PHP 8.3+ |
| Front | React + Vite séparés (portail / back-office) | Inertia + React dans le monolithe |
| Files | Redis + BullMQ | `QUEUE_CONNECTION=database` |
| Clés | Vault Transit | `ETHICS_MASTER_KEY` locale, interface `KeyProvider` prête pour KMS |
| Proxy zéro IP | nginx + njs | `ZeroIpAnonymousMiddleware` ; nginx seulement en prod |
| Hébergement | UE (France) | Local |
| Rôle SQL HTTP | `app_runtime` | `app_user`, membre de `app_runtime`, NOSUPERUSER, NOBYPASSRLS |
| CI | 3 environnements, Trivy, staging | CI légère : schéma, smoke RLS, `php artisan test`, build Vite |
| Contestation | catalogue `default_enabled = false` | **activée en V1** (`default_enabled = true` + seed à la création du tenant) |
| PIN de suivi | désactivé par défaut | inchangé : `tracking_pin_required = false` |

## Ce qui ne change pas

- `tenant_id` + RLS ENABLE + FORCE.
- Contexte `SET LOCAL` : `app.current_tenant_id`, `app.current_role`, `app.current_user_id`, `app.ethics_clearance`, `app.tracking_lookup_hash`.
- Tables Éthique séparées : `ethics_cases`, `ethics_messages`, `ethics_attachments`.
- Admin et Référent Éthique distincts. Un `tenant_admin` ne peut pas recevoir `ethics_clearance` (CHECK).
- Audit chaîné SHA-256, triggers WORM anti UPDATE/DELETE/TRUNCATE.
- Zéro IP sur les routes publiques anonymes.
- Strip des métadonnées médias.
- Contestation activée en V1, PIN de suivi optionnel désactivé par défaut.
- Ordre du formulaire des maquettes V1.
- Zéro recours externe côté plaignant.

## Trajectoire vers la production, sans réécriture

1. **Clés** : remplacer `LocalMasterKeyProvider` par un `KmsKeyProvider` (KMS cloud ou Vault Transit). Le format des blobs AES-256-GCM + AAD ne change pas. Ré-envelopper les DEK, ne pas rechiffrer les champs.
2. **Files** : passer `QUEUE_CONNECTION=redis` et Horizon si le volume l'exige. Les jobs et les 8 commandes planifiées restent les mêmes.
3. **Zéro IP** : ajouter nginx devant Laravel pour couper les en-têtes avant PHP et désactiver les access logs sur `/p/` et `/api/v1/public/anonymous/`. Le middleware reste en défense en profondeur.
4. **Médias** : passer le disque local à S3 compatible, garder le strip avant stockage durable.
5. **Audit** : ajouter l'ancrage externe (Object Lock) via le job `audit:verify-chain`, sans modifier la chaîne en base.
6. **Hébergement** : le choix UE vs Afrique se rouvre au moment du pilote hébergé. Le schéma et les policies ne dépendent pas de la région.
7. **APDP** : hors périmètre du MVP local ; à traiter avant toute mise en ligne de données réelles.
