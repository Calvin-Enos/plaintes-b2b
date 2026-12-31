<?php

namespace Database\Seeders;

use App\Services\EthicsEncryptionService;
use App\Support\PgBytea;
use App\Support\TenantRlsContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public const DEMO_PASSWORD = 'Demo-Plaintes-2026!';

    /**
     * Deux tenants de démo, comptes Admin et Référent Éthique distincts.
     *
     * @var list<array{slug: string, legal_name: string, display_name: string, country_code: string, timezone: string, branch: array{code: string, name: string, city: string}, users: list<array{email: string, display_name: string, role: string, ethics_clearance: bool}>}>
     */
    private array $tenants = [
        [
            'slug' => 'gaz-cotonou',
            'legal_name' => 'Gaz Cotonou SARL',
            'display_name' => 'Gaz Cotonou',
            'country_code' => 'BJ',
            'timezone' => 'Africa/Porto-Novo',
            'branch' => ['code' => 'DEP-AKP', 'name' => 'Dépôt Akpakpa', 'city' => 'Cotonou'],
            'users' => [
                ['email' => 'admin@gaz.demo', 'display_name' => 'Admin Gaz Cotonou', 'role' => 'tenant_admin', 'ethics_clearance' => false],
                ['email' => 'ethique@gaz.demo', 'display_name' => 'Référent Éthique Gaz Cotonou', 'role' => 'ethics_officer', 'ethics_clearance' => true],
                ['email' => 'superviseur@gaz.demo', 'display_name' => 'Superviseur Gaz Cotonou', 'role' => 'supervisor', 'ethics_clearance' => false],
                ['email' => 'agent@gaz.demo', 'display_name' => 'Agent SAV Gaz Cotonou', 'role' => 'agent', 'ethics_clearance' => false],
            ],
        ],
        [
            'slug' => 'clinique-abidjan',
            'legal_name' => 'Clinique Abidjan SA',
            'display_name' => 'Clinique Abidjan',
            'country_code' => 'CI',
            'timezone' => 'Africa/Abidjan',
            'branch' => ['code' => 'CL-COC', 'name' => 'Clinique Cocody', 'city' => 'Abidjan'],
            'users' => [
                ['email' => 'admin@clinique.demo', 'display_name' => 'Admin Clinique Abidjan', 'role' => 'tenant_admin', 'ethics_clearance' => false],
                ['email' => 'ethique@clinique.demo', 'display_name' => 'Référent Éthique Clinique Abidjan', 'role' => 'ethics_officer', 'ethics_clearance' => true],
                ['email' => 'superviseur@clinique.demo', 'display_name' => 'Superviseur Clinique Abidjan', 'role' => 'supervisor', 'ethics_clearance' => false],
                ['email' => 'agent@clinique.demo', 'display_name' => 'Agent SAV Clinique Abidjan', 'role' => 'agent', 'ethics_clearance' => false],
            ],
        ],
    ];

    public function run(): void
    {
        $password = Hash::make(env('DEMO_PASSWORD', self::DEMO_PASSWORD));
        $platform = DB::connection('pgsql_platform');

        foreach ($this->tenants as $tenant) {
            $existing = $platform->selectOne('SELECT id FROM app.tenants WHERE slug = ?', [$tenant['slug']]);
            $tenantId = $existing->id ?? (string) Str::uuid();

            if ($existing === null) {
                $platform->insert(
                    'INSERT INTO app.tenants (id, slug, legal_name, display_name, country_code, timezone) VALUES (?, ?, ?, ?, ?, ?)',
                    [$tenantId, $tenant['slug'], $tenant['legal_name'], $tenant['display_name'], $tenant['country_code'], $tenant['timezone']]
                );
            }

            $admin = collect($tenant['users'])->firstWhere('role', 'tenant_admin');
            $adminId = $this->ensureAdmin($platform, $tenantId, $tenant['slug'], $admin, $password);

            TenantRlsContext::run([
                'tenant_id' => $tenantId,
                'role' => 'tenant_admin',
                'user_id' => $adminId,
                'ethics_clearance' => false,
            ], function () use ($tenant, $tenantId, $password): void {
                $branch = DB::selectOne('SELECT id FROM app.branches WHERE code = ?', [$tenant['branch']['code']]);
                $branchId = $branch->id ?? (string) Str::uuid();

                if ($branch === null) {
                    DB::insert(
                        'INSERT INTO app.branches (id, tenant_id, code, name, city) VALUES (?, ?, ?, ?, ?)',
                        [$branchId, $tenantId, $tenant['branch']['code'], $tenant['branch']['name'], $tenant['branch']['city']]
                    );
                }

                foreach ($tenant['users'] as $user) {
                    if ($user['role'] === 'tenant_admin') {
                        continue;
                    }

                    $found = DB::selectOne('SELECT id FROM app.users WHERE email = ?', [$user['email']]);
                    if ($found !== null) {
                        continue;
                    }

                    DB::insert(
                        'INSERT INTO app.users (id, tenant_id, email, display_name, password_hash, role, ethics_clearance, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            (string) Str::uuid(),
                            $tenantId,
                            $user['email'],
                            $user['display_name'],
                            $password,
                            $user['role'],
                            $user['ethics_clearance'],
                            'active',
                        ]
                    );
                }

            });

            TenantRlsContext::run([
                'tenant_id' => $tenantId,
                'role' => 'complainant',
                'user_id' => '',
                'ethics_clearance' => false,
                'tracking_lookup_hash' => hash('sha256', 'demo-complaint-'.$tenant['slug']),
            ], function () use ($tenant, $tenantId): void {
                $branch = DB::selectOne('SELECT id FROM app.branches WHERE code = ?', [$tenant['branch']['code']]);
                $complaint = DB::selectOne('SELECT id FROM app.complaints LIMIT 1');
                if ($complaint !== null) {
                    return;
                }

                DB::insert(
                    'INSERT INTO app.complaints (id, tenant_id, reference, submission_mode, branch_id, title, narrative, urgency) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        (string) Str::uuid(),
                        $tenantId,
                        DB::selectOne("SELECT app.next_reference('PL') AS ref")->ref,
                        'anonymous',
                        $branch->id ?? null,
                        'Dossier démo '.$tenant['display_name'],
                        'Jeu de démonstration local pour le tenant '.$tenant['slug'].'.',
                        'normal',
                    ]
                );
            });

            $crypto = app(EthicsEncryptionService::class);
            $crypto->provisionTenantKeys($tenantId);

            $officer = TenantRlsContext::lookupLogin($tenant['slug'], collect($tenant['users'])->firstWhere('role', 'ethics_officer')['email']);
            if ($officer !== null) {
                TenantRlsContext::run([
                    'tenant_id' => $tenantId,
                    'role' => 'ethics_officer',
                    'user_id' => (string) $officer->id,
                    'ethics_clearance' => true,
                ], function () use ($tenant, $tenantId, $crypto): void {
                    $ethics = DB::selectOne('SELECT id FROM app.ethics_cases LIMIT 1');
                    if ($ethics !== null) {
                        return;
                    }

                    $caseId = (string) Str::uuid();
                    $title = $crypto->encryptField(
                        'Signalement démo '.$tenant['display_name'],
                        $tenantId,
                        $caseId,
                        'ethics_cases.title'
                    );
                    $narrative = $crypto->encryptField(
                        'Jeu de démonstration Éthique pour le tenant '.$tenant['slug'].'.',
                        $tenantId,
                        $caseId,
                        'ethics_cases.narrative'
                    );

                    $reference = DB::selectOne("SELECT app.next_reference('ET') AS ref")->ref;
                    DB::insert(
                        'INSERT INTO app.ethics_cases (id, tenant_id, reference, submission_mode, title_enc, narrative_enc, key_version) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [
                            $caseId,
                            $tenantId,
                            $reference,
                            'anonymous',
                            PgBytea::encode($title['blob']),
                            PgBytea::encode($narrative['blob']),
                            $title['key_version'],
                        ]
                    );
                });
            }
        }
    }

    /**
     * @param  array{email: string, display_name: string, role: string, ethics_clearance: bool}  $admin
     */
    private function ensureAdmin($platform, string $tenantId, string $slug, array $admin, string $password): string
    {
        $existing = TenantRlsContext::lookupLogin($slug, $admin['email']);
        if ($existing !== null) {
            return (string) $existing->id;
        }

        $adminId = (string) Str::uuid();
        $platform->insert(
            'INSERT INTO app.users (id, tenant_id, email, display_name, password_hash, role, ethics_clearance, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$adminId, $tenantId, $admin['email'], $admin['display_name'], $password, 'tenant_admin', false, 'active']
        );

        return $adminId;
    }
}
