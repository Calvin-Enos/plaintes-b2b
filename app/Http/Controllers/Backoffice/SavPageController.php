<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SavPageController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $tenant = $user === null ? null : DB::selectOne(
            'SELECT slug, display_name FROM app.tenants WHERE id = ?',
            [$user->tenant_id]
        );

        return Inertia::render('Backoffice/Sav', [
            'viewer' => [
                'name' => (string) ($user->display_name ?? ''),
                'role' => (string) ($user->role ?? ''),
            ],
            'tenant' => [
                'slug' => (string) ($tenant->slug ?? ''),
                'displayName' => (string) ($tenant->display_name ?? ''),
            ],
        ]);
    }
}
