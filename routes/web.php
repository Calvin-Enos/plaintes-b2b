<?php

use App\Http\Middleware\SetTenantRlsContext;
use App\Http\Middleware\ZeroIpAnonymousMiddleware;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
| Les 5 écrans V1 (maquettes) :
| 1. Portail plaignant, formulaire en 4 étapes
| 2. Confirmation et clé de suivi
| 3. Suivi et contestation
| 4. Back-office SAV, fiche 2 colonnes
| 5. Espace Éthique
|
| Ordre du formulaire :
| Étape 1 Votre demande : nature (réclamation / alerte éthique), entreprise, lieu, précision du lieu, date
| Étape 2 Les faits : note vocale, que s'est-il passé, où, quel impact, photo ou PDF
| Étape 3 Identité : rester anonyme / donner mon nom, puis nom, e-mail, téléphone si nominatif
| Étape 4 Vérification : récapitulatif puis envoi
| Côté plaignant : aucun recours externe.
|
| W0 : les GET Inertia sont actifs. Les POST / API restent des stubs 501 jusqu'à W3.
*/

Route::get('/', fn () => Inertia::render('Home'))->name('home');

Route::middleware([ZeroIpAnonymousMiddleware::class])->prefix('p/{slug}')->group(function () {
    Route::get('/', fn (string $slug) => Inertia::render('Portal/Depot', [
        'slug' => $slug,
        'formOrder' => [
            1 => ['nature', 'company', 'place', 'place_free', 'event_date'],
            2 => ['voice_note', 'what', 'where', 'impact', 'proofs'],
            3 => ['mode', 'name', 'email', 'phone'],
            4 => ['summary'],
        ],
        'externalRecourse' => false,
    ]))->name('portal.depot');

    Route::post('/submissions', [\App\Http\Controllers\Public\SubmissionController::class, 'store'])
        ->name('portal.submissions.store');

    Route::get('/confirmation', fn (string $slug) => Inertia::render('Portal/Confirmation', [
        'slug' => $slug,
        'externalRecourse' => false,
    ]))->name('portal.confirmation');

    Route::get('/suivi', fn (string $slug) => Inertia::render('Portal/Suivi', [
        'slug' => $slug,
        'contestationEnabled' => true,
        'trackingPinRequired' => false,
        'externalRecourse' => false,
    ]))->name('portal.suivi');

    Route::post('/suivi/session', [\App\Http\Controllers\Public\TrackingController::class, 'session'])
        ->name('portal.suivi.session');
    Route::post('/suivi/confirm', [\App\Http\Controllers\Public\TrackingController::class, 'confirm'])
        ->name('portal.suivi.confirm');
    Route::post('/suivi/contest', [\App\Http\Controllers\Public\TrackingController::class, 'contest'])
        ->name('portal.suivi.contest');
});

Route::middleware(['auth', 'verified.mfa', SetTenantRlsContext::class])->group(function () {
    Route::get('/backoffice/sav', fn () => Inertia::render('Backoffice/Sav'))
        ->middleware('can:viewAny,App\Models\Complaint')
        ->name('backoffice.sav');

    Route::get('/backoffice/ethique', fn () => Inertia::render('Ethics/Espace'))
        ->middleware('can:viewAny,App\Models\EthicsCase')
        ->name('backoffice.ethique');
});

Route::prefix('api/v1')->group(function () {
    Route::middleware([ZeroIpAnonymousMiddleware::class])->prefix('public/anonymous')->group(function () {
        Route::get('/portals/{slug}', [\App\Http\Controllers\Api\PublicPortalController::class, 'show']);
        Route::post('/portals/{slug}/submissions', [\App\Http\Controllers\Api\PublicPortalController::class, 'store']);
        Route::post('/portals/{slug}/uploads', [\App\Http\Controllers\Api\PublicUploadController::class, 'store']);
        Route::post('/tracking/sessions', [\App\Http\Controllers\Api\TrackingController::class, 'session']);
        Route::get('/tracking/case', [\App\Http\Controllers\Api\TrackingController::class, 'show']);
        Route::get('/tracking/case/receipt', [\App\Http\Controllers\Api\TrackingController::class, 'receipt']);
        Route::post('/tracking/case/messages', [\App\Http\Controllers\Api\TrackingController::class, 'message']);
        Route::post('/tracking/case/confirm-resolution', [\App\Http\Controllers\Api\TrackingController::class, 'confirm']);
        Route::post('/tracking/case/contest', [\App\Http\Controllers\Api\TrackingController::class, 'contest']);
        Route::post('/tracking/case/rating', [\App\Http\Controllers\Api\TrackingController::class, 'rating']);
    });

    Route::middleware(['auth:sanctum', SetTenantRlsContext::class])->group(function () {
        Route::get('/complaints', [\App\Http\Controllers\Api\ComplaintController::class, 'index']);
        Route::get('/complaints/{id}', [\App\Http\Controllers\Api\ComplaintController::class, 'show']);
        Route::post('/complaints/{id}/transitions', [\App\Http\Controllers\Api\ComplaintController::class, 'transition']);
        Route::get('/ethics/cases', [\App\Http\Controllers\Api\EthicsCaseController::class, 'index']);
        Route::get('/ethics/cases/{id}', [\App\Http\Controllers\Api\EthicsCaseController::class, 'show']);
        Route::get('/audit/logs', [\App\Http\Controllers\Api\AuditController::class, 'index']);
        Route::post('/audit/verify', [\App\Http\Controllers\Api\AuditController::class, 'verify']);
        Route::get('/webhooks/endpoints', [\App\Http\Controllers\Api\WebhookController::class, 'index']);
        Route::post('/webhooks/endpoints/{id}/rotate-secret', [\App\Http\Controllers\Api\WebhookController::class, 'rotate']);
    });
});
