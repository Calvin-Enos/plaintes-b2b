# MVP local — Plateforme B2B plaintes clients et alertes éthiques

Socle **Laravel 12 (PHP 8.3+) + Inertia + React + Tailwind CSS + PostgreSQL 16**, prévu pour tourner **en local**.

Cette branche pose la vague **W0** (`chore/laravel-bootstrap`) : squelette applicatif, Docker local, copie du socle RLS, CI. Le dossier d'architecture est dans [`docs/architecture/`](docs/architecture/).

## Prérequis

- PHP 8.3+ avec `pdo_pgsql`, `pgsql`, `gd`, `openssl`, `mbstring`
- Composer 2
- Node.js 20+
- Docker Desktop (Windows) **ou** Docker Engine (Linux)

## Démarrage local

### Windows (Docker Desktop)

Dans PowerShell, WSL2 ou Git Bash, à la racine du dépôt :

```powershell
docker compose up -d
copy .env.example .env
composer install
php artisan key:generate
php artisan migrate
npm install
npm run dev
```

Dans un autre terminal :

```powershell
php artisan serve
```

### Linux

```bash
docker compose up -d
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
npm install
npm run dev
```

Dans un autre terminal :

```bash
php artisan serve
```

Files et scheduler (optionnel en W0, utile dès W4) :

```bash
php artisan queue:work --queue=default
php artisan schedule:work
```

Le premier `docker compose up -d` crée les rôles PostgreSQL (`app_owner`, `app_user`, …) et applique `database/sql/001_schema_rls.sql`. L'application se connecte en `app_user` (NOSUPERUSER, NOBYPASSRLS). Les migrations Laravel s'exécutent en `app_owner`.

Générer la clé Éthique locale (32 octets) et la coller dans `.env` :

```bash
php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
```

Sans Docker : PostgreSQL 16 natif, puis appliquer le schéma comme décrit dans [`docs/architecture/03_SETUP_LOCAL_DOCKER_TESTS.md`](docs/architecture/03_SETUP_LOCAL_DOCKER_TESTS.md). Mailpit peut être omis avec `MAIL_MAILER=log`.

## Accès

| Service | URL |
|---|---|
| Application | http://localhost:8000 |
| Portail plaignant | http://localhost:8000/p/gaz-cotonou |
| Mailpit | http://localhost:8025 |
| pgAdmin 4 | http://localhost:5050 (e-mail `admin@plaintes.local`, mot de passe `admin_dev` ; serveur PostgreSQL préconfiguré, mot de passe `postgres_dev`) |
| PostgreSQL | localhost:5432 |

## Tests

```bash
php artisan test
psql -h 127.0.0.1 -U postgres -d plaintes -v ON_ERROR_STOP=1 -f database/sql/rls_smoke_test.sql
npm run build
```

Le smoke SQL vérifie le RLS, l'isolation Éthique, l'audit WORM SHA-256, le rôle `app_user`, la contestation activée et le PIN de suivi désactivé par défaut.

## Contraintes TdR v2.0 (non négociables)

- Multi-tenant `tenant_id` + PostgreSQL RLS
- Tables Éthique séparées
- Comptes Admin et Référent Éthique distincts
- Journal d'audit chaîné SHA-256 WORM
- Aucune IP conservée sur les routes publiques anonymes
- Strip des métadonnées médias
- Contestation activée
- PIN de suivi désactivé par défaut

## État W0 / suite W1

**Actif :** Laravel 12, Inertia + React + Tailwind, Fortify (2FA TOTP), sessions/cache/files `database`, Compose PostgreSQL 16 + pgAdmin + Mailpit, schéma RLS copié, middlewares `ZeroIpAnonymousMiddleware` et `SetTenantRlsContext`, pages des 5 écrans, CI.

**W1 / PR-02 :** `ZeroIpAnonymousMiddleware` est appliqué en tête de pile sur `/p/*` et `/api/v1/public/anonymous/*` (aucune IP en session, journaux, files ou exceptions). `AuditChainService` écrit un journal SHA-256 WORM (`public.audit_logs`) ; `php artisan audit:verify-chain` détecte toute altération.

**Encore ouvert :** connexion `lookup_login`, seed démo, policies RBAC complètes (tests marqués skipped), `EthicsEncryptionService`, `MediaMetadataStripper`, POST/API métier (stubs 501).
