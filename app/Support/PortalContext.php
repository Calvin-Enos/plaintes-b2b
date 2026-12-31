<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Contexte d'affichage du portail public : marque, agences, drapeaux V1.
 * Lecture seule. Le dépôt et le suivi métier restent en W3.
 */
final class PortalContext
{
    /**
     * @return array{
     *     slug: string,
     *     displayName: string,
     *     legalName: string,
     *     brandPrimary: string,
     *     trackingPinRequired: bool,
     *     contestationEnabled: bool,
     *     voiceNotesEnabled: bool,
     *     ethicsEnabled: bool,
     *     branches: list<array{id: string, code: string, name: string, city: string|null}>
     * }
     */
    public static function forSlug(string $slug): array
    {
        $tenantId = TenantRlsContext::lookupTenantId($slug);
        if ($tenantId === null || $tenantId === '') {
            abort(404);
        }

        $tenant = DB::selectOne(
            'SELECT slug, display_name, legal_name, brand_primary, tracking_pin_required
               FROM app.tenants
              WHERE id = ?',
            [$tenantId]
        );

        if ($tenant === null) {
            abort(404);
        }

        $branches = DB::select(
            'SELECT id, code, name, city
               FROM app.branches
              WHERE is_active = true
              ORDER BY name'
        );

        return [
            'slug' => (string) $tenant->slug,
            'displayName' => (string) $tenant->display_name,
            'legalName' => (string) $tenant->legal_name,
            'brandPrimary' => (string) $tenant->brand_primary,
            'trackingPinRequired' => (bool) $tenant->tracking_pin_required,
            'contestationEnabled' => self::featureEnabled('contestation', true),
            'voiceNotesEnabled' => self::featureEnabled('voice_notes', false),
            'ethicsEnabled' => self::featureEnabled('module_ethics', true),
            'branches' => array_map(static fn (object $branch): array => [
                'id' => (string) $branch->id,
                'code' => (string) $branch->code,
                'name' => (string) $branch->name,
                'city' => $branch->city !== null ? (string) $branch->city : null,
            ], $branches),
        ];
    }

    private static function featureEnabled(string $key, bool $fallback): bool
    {
        $row = DB::selectOne('SELECT app.feature_enabled(?) AS enabled', [$key]);

        if ($row === null || $row->enabled === null) {
            return $fallback;
        }

        return (bool) $row->enabled;
    }
}
