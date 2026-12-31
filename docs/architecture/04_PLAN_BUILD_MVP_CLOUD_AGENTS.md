# 04 — Plan de build MVP local (Brique 0 + Brique 1)

Une PR = un agent cloud = un périmètre. Ne pas fusionner sans revue de Calvin.

**Seule information à confirmer avant W0 :** le dépôt GitHub cible. Proposition : créer le dépôt privé `Calvin-Enos/plateforme-plaintes`, ou indiquer un autre nom s'il existe déjà.

Copier ce dossier dans `docs/architecture/` et `scaffold/` dans le squelette Laravel.

## Vagues

| Vague | PR | Périmètre | Dépend de | Acceptation |
|---|---|---|---|---|
| **W0** | PR-00 `chore/laravel-bootstrap` | Laravel 12, Inertia, React, Tailwind, Fortify, PostgreSQL, copie du socle, `docker-compose.yml`, CI | dépôt cible | `docker compose up -d` ; `php artisan serve` ; CI verte sur le squelette |
| **W1** | PR-01 `feat/db-rls-laravel` | SQL 001, connexion `app_user`, `SetTenantRlsContext`, seed démo | PR-00 | smoke SQL 52 assertions |
| W1 ∥ | PR-02 `feat/zero-ip-audit` | `ZeroIpAnonymousMiddleware`, `AuditChainService` | PR-00 | aucune IP conservée ; chaîne vérifiée |
| **W2** ∥ | PR-03 `feat/fortify-2fa-rbac` | Fortify, policies, matrice 403 | PR-01 | RBAC-03/04/05/06 |
| W2 ∥ | PR-04 `feat/ethics-crypto` | `EthicsEncryptionService`, `KeyProvider` local | PR-01 | AAD croisée refusée |
| W2 ∥ | PR-05 `feat/ui-5-ecrans` | 5 pages Inertia, tokens, ordre du formulaire | PR-00 | ordre des 4 étapes ; zéro recours externe |
| **W3** ∥ | PR-06 `feat/public-intake-tracking` | dépôt, clé de suivi, confirmation, suivi, contestation | PR-02, PR-04, PR-05 | dépôt anonyme et nominatif ; contestation ON ; PIN OFF |
| W3 ∥ | PR-07 `feat/media-strip` | upload, strip EXIF/PDF/audio | PR-02 | métadonnées absentes après traitement |
| W3 ∥ | PR-08 `feat/backoffice-sav-ethics` | file SAV, fiche 2 colonnes, Espace Éthique | PR-03, PR-05 | Admin bloqué sur l'Éthique |
| **W4** | PR-09 `feat/sla-scheduler-webhooks` | 8 crons, file database, webhooks HMAC | PR-06, PR-08 | crons listés par `schedule:list` ; signature HMAC vérifiée |
| **W5** | PR-10 `chore/local-demo-readme` | seed, README, parcours démo local | toutes | parcours dépôt → clé → suivi → SAV → Éthique sur le PC de Calvin |

**5 vagues, 11 PR** (PR-00 à PR-10). Parallélisme : 2 agents en W1, 3 en W2, 3 en W3.

## Brief type

```
Dépôt : à confirmer (proposition Calvin-Enos/plateforme-plaintes)
Branche : feat/<lot> depuis main
Lire : docs/architecture/00..04, database/sql/001_schema_rls.sql, scaffold/
Ne pas modifier le dossier NestJS précédent.
Livrer : code + tests du lot. Ouvrir une PR, ne pas fusionner.
```
