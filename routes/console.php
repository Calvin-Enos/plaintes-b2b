<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| 8 tâches planifiées SLA / conformité (TdR v2.0 §4.4).
| Driver de file : database (PostgreSQL). Pas de Redis en local.
| Le scheduler est lancé par : php artisan schedule:work
|
| W0 : les commandes sont enregistrées en no-op pour que schedule:list
| conserve le contrat des 8 crons. L'implémentation métier arrive en W4.
*/

Artisan::command('sla:assignment-reminder', function () {
    $this->comment('sla:assignment-reminder — no-op W0, implémentation W4.');
})->purpose('Rappel si plainte non assignée');

Artisan::command('sla:internal-follow-up', function () {
    $this->comment('sla:internal-follow-up — no-op W0, implémentation W4.');
})->purpose('Relance SLA interne');

Artisan::command('sla:regulatory-internal-alert', function () {
    $this->comment('sla:regulatory-internal-alert — no-op W0, implémentation W4.');
})->purpose('Alerte réglementaire interne');

Artisan::command('sla:complainant-follow-up', function () {
    $this->comment('sla:complainant-follow-up — no-op W0, implémentation W4.');
})->purpose('Suivi / relance plaignant');

Artisan::command('sla:soft-close', function () {
    $this->comment('sla:soft-close — no-op W0, implémentation W4.');
})->purpose('Clôture douce');

Artisan::command('privacy:purge-retention', function () {
    $this->comment('privacy:purge-retention — no-op W0, implémentation W4.');
})->purpose('Purge / anonymisation');

Artisan::command('drafts:purge-server', function () {
    $this->comment('drafts:purge-server — no-op W0 (brouillons serveur hors V1).');
})->purpose('Brouillons serveur (no-op V1)');

Artisan::command('reports:executive-periodic', function () {
    $this->comment('reports:executive-periodic — no-op W0, implémentation W4.');
})->purpose('Rapport Direction');

Artisan::command('audit:verify-chain', function () {
    $this->comment('audit:verify-chain — no-op W0, implémentation W1/W4.');
})->purpose('Vérification chaîne audit');

Artisan::command('webhooks:deliver', function () {
    $this->comment('webhooks:deliver — no-op W0, implémentation W4.');
})->purpose('Livraison webhooks HMAC');

Schedule::command('sla:assignment-reminder')->hourly()->name('cron-1-rappel-assignation')->withoutOverlapping();
Schedule::command('sla:internal-follow-up')->hourly()->name('cron-2-relance-sla-interne')->withoutOverlapping();
Schedule::command('sla:regulatory-internal-alert')->dailyAt('07:00')->name('cron-3-alerte-delai-reglementaire-interne')->withoutOverlapping();
Schedule::command('sla:complainant-follow-up')->dailyAt('08:00')->name('cron-4-suivi-relance-plaignant')->withoutOverlapping();
Schedule::command('sla:soft-close')->dailyAt('02:00')->name('cron-5-cloture-douce')->withoutOverlapping();
Schedule::command('privacy:purge-retention')->dailyAt('03:00')->name('cron-6-purge-anonymisation')->withoutOverlapping();
Schedule::command('drafts:purge-server')->dailyAt('03:30')->name('cron-7-purge-brouillons-serveur')->withoutOverlapping();
Schedule::command('reports:executive-periodic')->weeklyOn(1, '06:00')->name('cron-8-rapport-direction')->withoutOverlapping();
Schedule::command('audit:verify-chain')->hourly()->name('audit-verify-chain')->withoutOverlapping();
Schedule::command('webhooks:deliver')->everyMinute()->name('webhooks-deliver')->withoutOverlapping();
