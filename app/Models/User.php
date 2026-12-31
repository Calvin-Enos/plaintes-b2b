<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * Comptes back-office : table app.users (pas de public.users).
 * Le mot de passe reste password_hash. La lecture avant contexte tenant
 * passe par app.lookup_login.
 */
class User extends Authenticatable
{
    use HasFactory, HasUuids, Notifiable, TwoFactorAuthenticatable;

    protected $table = 'app.users';

    public $incrementing = false;

    protected $keyType = 'string';

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'email',
        'display_name',
        'password_hash',
        'role',
        'ethics_clearance',
        'status',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password_hash',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'totp_secret_enc',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ethics_clearance' => 'boolean',
            'mfa_required' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function getAuthPassword(): string
    {
        return (string) $this->password_hash;
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function requiresMfa(): bool
    {
        return (bool) $this->mfa_required;
    }

    public function isEthicsRole(): bool
    {
        return in_array($this->role, ['ethics_officer', 'executive_auditor'], true);
    }
}
