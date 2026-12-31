# 02 — Routes Inertia, API `/api/v1` et sécurité

## 1. Les 5 écrans V1

Source : maquette « UI/UX V1 · Plateforme B2B de gestion des plaintes ».

| # | Écran maquette | Page Inertia | Route |
|---|---|---|---|
| 1 | Portail Plaignant mobile, étape 2 (le parcours démarre à l'étape 1) | `Portal/Depot` | `GET /p/{slug}` |
| 2 | Confirmation et carte clé de suivi | `Portal/Confirmation` | `GET /p/{slug}/confirmation` |
| 3 | Suivi Plaignant, contestation avant clôture | `Portal/Suivi` | `GET /p/{slug}/suivi` |
| 4 | Back-office SAV, fiche dossier 2 colonnes | `Backoffice/Sav` | `GET /backoffice/sav` |
| 5 | Espace Éthique et conformité | `Ethics/Espace` | `GET /backoffice/ethique` |

Les routes `/p/*` passent par `ZeroIpAnonymousMiddleware`.

## 2. Ordre du formulaire (maquette V1)

Quatre étapes : **Votre demande**, **Les faits**, **Identité**, **Vérification**.

**Étape 1 — Votre demande**
1. Que voulez-vous signaler ? Réclamation client, ou Alerte éthique (bandeau prune `#3B2A4A`, dépôt anonyme forcé).
2. Entreprise (préremplie, marque blanche).
3. Lieu (agences, plus « Autre lieu / en ligne »).
4. Précisez le lieu, si « autre ».
5. Date de l'événement.

**Étape 2 — Les faits**
1. Note vocale, 60 s maximum.
2. Que s'est-il passé ?
3. Où ?
4. Quel impact ?
5. Photo ou PDF (upload en 6 états).

**Étape 3 — Identité**
1. Rester anonyme, ou Donner mon nom.
2. Si nominatif : Nom, E-mail, Téléphone.

**Étape 4 — Vérification**
Récapitulatif : Nature, Lieu, faits, Identité, pièces. Boutons Modifier, puis Envoyer.

Côté plaignant :
- contestation **activée** en V1 (« Confirmer la résolution » / « Contester la réponse ») ;
- PIN de suivi **désactivé** par défaut ;
- **aucun recours externe** ;
- aucun délai réglementaire affiché (règle d'or B2B).

## 3. Contrat `/api/v1`

Préfixe conservé pour les intégrations. Les écrans Inertia appellent les mêmes contrôleurs.

| Domaine | Méthode et chemin | Accès |
|---|---|---|
| Portail | GET `/api/v1/public/anonymous/portals/{slug}` | public, zéro IP |
| Dépôt | POST `/api/v1/public/anonymous/portals/{slug}/submissions` | public, zéro IP |
| Upload | POST `/api/v1/public/anonymous/portals/{slug}/uploads` | public, zéro IP |
| Suivi | POST `/api/v1/public/anonymous/tracking/sessions` | clé ; PIN seulement si le tenant l'exige |
| Suivi | GET `/api/v1/public/anonymous/tracking/case` | jeton de suivi |
| Suivi | POST `.../tracking/case/confirm-resolution` · `.../contest` · `.../rating` | jeton + feature |
| Plaintes | GET `/api/v1/complaints` · GET `/api/v1/complaints/{id}` | agent, superviseur, auditeur |
| Plaintes | POST `/api/v1/complaints/{id}/transitions` | agent assigné, superviseur |
| Éthique | GET `/api/v1/ethics/cases` · GET `/api/v1/ethics/cases/{id}` | Référent + 2FA + clearance |
| Audit | GET `/api/v1/audit/logs` · POST `/api/v1/audit/verify` | admin hors scope ethics, Référent pour scope ethics |
| Webhooks | GET `/api/v1/webhooks/endpoints` · POST `.../{id}/rotate-secret` | admin + 2FA + feature `webhooks` |

Auth back-office : routes Fortify `/login`, `/two-factor-challenge`, `/user/two-factor-authentication`. Session Laravel, pas de JWT obligatoire en local.

## 4. Webhooks HMAC-SHA256

Événements autorisés : `complaint.created`, `complaint.status_changed`, `complaint.escalated`, `complaint.contested`, `complaint.resolved`, `complaint.closed`, `sla.breached`. Jamais `ethics.*` (CHECK en base).

```
X-Signature-256: v1=<hex>
signature = HMAC_SHA256(secret, X-Timestamp + "." + X-Delivery-Id + "." + raw_body)
```

Rejet si l'écart d'horloge dépasse 300 s. Comparaison en temps constant. Livraison par la file `database`, backoff jusqu'à environ 24 h, puis `dead`.

## 5. Fortify 2FA

- TOTP obligatoire pour `ethics_officer`, `executive_auditor`, `tenant_admin` (`users.mfa_required`).
- Session : `mfa_verified` après le challenge.
- `ethics_clearance` SQL n'est `on` que si le rôle est habilité, `users.ethics_clearance` est vrai, et la 2FA est vérifiée.
- Codes de secours Fortify, stockés chiffrés dans `two_factor_recovery_codes`.

## 6. Zéro IP

`ZeroIpAnonymousMiddleware` retire `REMOTE_ADDR`, `X-Forwarded-For`, `X-Real-IP`, `Forwarded`, `CF-Connecting-IP`, `True-Client-IP`, `User-Agent` et `Referer` sur `/p/*` et `/api/v1/public/anonymous/*`.

La table `sessions` n'a pas de colonne `ip_address`. Les logs Laravel ne doivent pas écrire l'IP de ces routes.

## 7. Strip des métadonnées

`MediaMetadataStripper` :
- image : ré-encodage JPEG via GD, sans EXIF/GPS ;
- PDF : retrait `/Info`, XMP, pièces jointes, JavaScript ;
- audio : `ffmpeg -map_metadata -1` si présent.

Un média n'est lisible par le back-office que si `scan_status = clean` et `metadata_stripped`.

## 8. Matrice RBAC négative

| Id | Cas | Attendu |
|---|---|---|
| RBAC-01 | Superviseur du tenant B lit un dossier du tenant A | 404 |
| RBAC-03 | Agent : `GET /api/v1/ethics/cases` | 403 |
| RBAC-04 | Superviseur : `/backoffice/ethique` | 403 |
| RBAC-05 | Admin + 2FA : dossier Éthique | 403 `ETHICS_CLEARANCE_REQUIRED` |
| RBAC-06 | Référent sans OTP | 403 `MFA_REQUIRED` |
| RBAC-08 | Admin sans 2FA sur le back-office | 403 |
| RBAC-12 | Agent non assigné : transition | 404 |
| RBAC-13 | Agent : passage à `resolved` | 403 |
| RBAC-14 | Admin : écriture `tenant_features` | 403 / refus SQL |
| RBAC-16 | UPDATE/DELETE audit | 42501 |

Fichier de référence : `scaffold/tests/Feature/RbacNegativeMatrixTest.php`. Les cas y sont décrits ; le branchement des factories se fait dans le dépôt applicatif.
