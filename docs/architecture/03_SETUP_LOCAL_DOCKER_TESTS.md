# 03 — Setup local, Docker, files et tests

## 1. Compose léger

`docker-compose.yml` ne lance que :

- `postgres:16-alpine`, port 5432, `shared_buffers=128MB`
- `axllent/mailpit`, UI http://localhost:8025, SMTP 1025

Au premier démarrage, `database/init/10-apply.sh` crée les rôles, dont `app_user` (NOSUPERUSER, NOBYPASSRLS), puis applique `001_schema_rls.sql` en `app_owner`.

```bash
docker compose up -d
docker compose ps
```

RAM attendue des deux conteneurs : environ 200–350 Mo, plus la VM Docker sous Windows.

## 2. Sans Docker

PostgreSQL 16 natif :

```bash
createuser -s postgres   # si besoin
createdb plaintes
psql -d plaintes -v ON_ERROR_STOP=1 -f database/sql/001_schema_rls.sql
```

Le fichier contient le provisionnement des rôles puis la migration. Le découper comme le script d'init si `psql` est lancé en superutilisateur : d'abord les rôles, `GRANT CREATE ON SCHEMA public TO app_owner`, puis la migration avec `SET ROLE app_owner`.

Mailpit peut être omis : `MAIL_MAILER=log`.

## 3. Files et scheduler

```env
QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database
```

```bash
php artisan queue:work --tries=3
php artisan schedule:work
```

Les 8 crons (TdR v2.0 §4.4), dans `scaffold/routes/console.php` :

| # | Commande | Cadence | Rôle |
|---|---|---|---|
| 1 | `sla:assignment-reminder` | horaire | Rappel si plainte non assignée |
| 2 | `sla:internal-follow-up` | horaire | Relance SLA interne, escalade |
| 3 | `sla:regulatory-internal-alert` | 07:00 | Alerte réglementaire **interne seulement** |
| 4 | `sla:complainant-follow-up` | 08:00 | Suivi / relance plaignant |
| 5 | `sla:soft-close` | 02:00 | Clôture douce |
| 6 | `privacy:purge-retention` | 03:00 | Purge / anonymisation |
| 7 | `drafts:purge-server` | 03:30 | Brouillons serveur (Brique 4 ; no-op en V1 locale) |
| 8 | `reports:executive-periodic` | lundi 06:00 | Rapport Direction |

Le cron 7 reste planifié pour ne pas perdre le contrat des 8 tâches, même si les brouillons serveur sont hors V1.

## 4. Tests

| Suite | Commande | Couvre |
|---|---|---|
| SQL | `psql ... -f database/sql/rls_smoke_test.sql` | RLS, isolation Éthique, WORM SHA-256, `app_user`, défauts contestation/PIN |
| Feature | `php artisan test` | RBAC 403, zéro IP, absence de recours externe |
| Front | `npm run build` | pages Inertia et tokens |

## 5. CI

`.github/workflows/ci.yml` : PHP 8.3, service PostgreSQL 16, application du schéma, smoke SQL, `composer install`, `php artisan test`, `npm run build`.

Pas de déploiement, pas de scan d'images, pas d'environnement staging dans ce MVP local.
