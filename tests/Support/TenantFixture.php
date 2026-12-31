<?php

namespace Tests\Support;

use App\Support\TenantRlsContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;

final class TenantFixture
{
    public string $tenantId;

    public string $slug;

    public string $adminId;

    public string $supervisorId;

    public string $agentId;

    public string $ethicsOfficerId;

    public string $complaintId;

    public string $ethicsCaseId;

    public string $password = 'Demo-Plaintes-2026!';

    public static function create(string $slugPrefix): self
    {
        $fx = new self;
        $fx->slug = $slugPrefix.'-'.Str::lower(Str::random(6));
        $fx->tenantId = (string) Str::uuid();
        $fx->adminId = (string) Str::uuid();
        $fx->supervisorId = (string) Str::uuid();
        $fx->agentId = (string) Str::uuid();
        $fx->ethicsOfficerId = (string) Str::uuid();
        $fx->complaintId = (string) Str::uuid();
        $fx->ethicsCaseId = (string) Str::uuid();

        $platform = DB::connection('pgsql_platform');
        $platform->insert(
            'INSERT INTO app.tenants (id, slug, legal_name, display_name) VALUES (?, ?, ?, ?)',
            [$fx->tenantId, $fx->slug, 'Fixture '.$fx->slug, 'Fixture '.$fx->slug]
        );

        $hash = Hash::make($fx->password);
        $platform->insert(
            'INSERT INTO app.users (id, tenant_id, email, display_name, password_hash, role, ethics_clearance, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$fx->adminId, $fx->tenantId, 'admin@'.$fx->slug.'.test', 'Admin '.$fx->slug, $hash, 'tenant_admin', false, 'active']
        );

        TenantRlsContext::run([
            'tenant_id' => $fx->tenantId,
            'role' => 'tenant_admin',
            'user_id' => $fx->adminId,
        ], function () use ($fx, $hash): void {
            DB::insert(
                'INSERT INTO app.users (id, tenant_id, email, display_name, password_hash, role, ethics_clearance, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$fx->supervisorId, $fx->tenantId, 'superviseur@'.$fx->slug.'.test', 'Superviseur '.$fx->slug, $hash, 'supervisor', false, 'active']
            );
            DB::insert(
                'INSERT INTO app.users (id, tenant_id, email, display_name, password_hash, role, ethics_clearance, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$fx->agentId, $fx->tenantId, 'agent@'.$fx->slug.'.test', 'Agent '.$fx->slug, $hash, 'agent', false, 'active']
            );
            DB::insert(
                'INSERT INTO app.users (id, tenant_id, email, display_name, password_hash, role, ethics_clearance, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$fx->ethicsOfficerId, $fx->tenantId, 'ethique@'.$fx->slug.'.test', 'Référent '.$fx->slug, $hash, 'ethics_officer', true, 'active']
            );
        });

        TenantRlsContext::run([
            'tenant_id' => $fx->tenantId,
            'role' => 'complainant',
            'tracking_lookup_hash' => hash('sha256', 'complaint-'.$fx->slug),
        ], function () use ($fx): void {
            DB::insert(
                'INSERT INTO app.complaints (id, tenant_id, reference, submission_mode, title, narrative) VALUES (?, ?, ?, ?, ?, ?)',
                [
                    $fx->complaintId,
                    $fx->tenantId,
                    DB::selectOne("SELECT app.next_reference('PL') AS ref")->ref,
                    'anonymous',
                    'Plainte '.$fx->slug,
                    'Narrative '.$fx->slug,
                ]
            );
        });

        TenantRlsContext::run([
            'tenant_id' => $fx->tenantId,
            'role' => 'complainant',
            'tracking_lookup_hash' => hash('sha256', 'ethics-'.$fx->slug),
        ], function () use ($fx): void {
            DB::insert(
                'INSERT INTO app.ethics_cases (id, tenant_id, reference, submission_mode, title_enc, narrative_enc, key_version) VALUES (?, ?, ?, ?, decode(?, \'hex\'), decode(?, \'hex\'), ?)',
                [
                    $fx->ethicsCaseId,
                    $fx->tenantId,
                    DB::selectOne("SELECT app.next_reference('ET') AS ref")->ref,
                    'anonymous',
                    '01aa',
                    '01bb',
                    1,
                ]
            );
        });

        return $fx;
    }

    public function assignComplaintToAgent(): void
    {
        TenantRlsContext::run([
            'tenant_id' => $this->tenantId,
            'role' => 'supervisor',
            'user_id' => $this->supervisorId,
        ], function (): void {
            DB::update(
                'UPDATE app.complaints SET assigned_to = ? WHERE id = ?',
                [$this->agentId, $this->complaintId]
            );
        });
    }

    public function enableTwoFactor(string $userId, string $secret, array $recoveryCodes): void
    {
        $encrypter = Fortify::currentEncrypter();

        TenantRlsContext::run([
            'tenant_id' => $this->tenantId,
            'role' => 'tenant_admin',
            'user_id' => $this->adminId,
        ], function () use ($userId, $secret, $recoveryCodes, $encrypter): void {
            DB::update(
                'UPDATE app.users SET two_factor_secret = ?, two_factor_recovery_codes = ?, two_factor_confirmed_at = now() WHERE id = ?',
                [
                    $encrypter->encrypt($secret),
                    $encrypter->encrypt(json_encode($recoveryCodes)),
                    $userId,
                ]
            );
        });
    }
}
