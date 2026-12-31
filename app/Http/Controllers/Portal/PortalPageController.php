<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Support\PortalContext;
use Inertia\Inertia;
use Inertia\Response;

class PortalPageController extends Controller
{
    /**
     * @return array<int, list<string>>
     */
    public static function formOrder(): array
    {
        return [
            1 => ['nature', 'company', 'place', 'place_free', 'event_date'],
            2 => ['voice_note', 'what', 'where', 'impact', 'proofs'],
            3 => ['mode', 'name', 'email', 'phone'],
            4 => ['summary'],
        ];
    }

    public function depot(string $slug): Response
    {
        $portal = PortalContext::forSlug($slug);

        return Inertia::render('Portal/Depot', [
            'slug' => $slug,
            'portal' => $portal,
            'formOrder' => self::formOrder(),
            'externalRecourse' => false,
        ]);
    }

    public function confirmation(string $slug): Response
    {
        $portal = PortalContext::forSlug($slug);

        return Inertia::render('Portal/Confirmation', [
            'slug' => $slug,
            'portal' => $portal,
            'trackingKey' => (string) session('portal.tracking_key', ''),
            'reference' => (string) session('portal.reference', ''),
            'externalRecourse' => false,
        ]);
    }

    public function suivi(string $slug): Response
    {
        $portal = PortalContext::forSlug($slug);

        return Inertia::render('Portal/Suivi', [
            'slug' => $slug,
            'portal' => $portal,
            'contestationEnabled' => true,
            'trackingPinRequired' => (bool) $portal['trackingPinRequired'],
            'externalRecourse' => false,
        ]);
    }
}
