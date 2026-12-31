<?php

namespace App\Policies;

use App\Models\User;
use App\Support\MfaSession;
use Illuminate\Auth\Access\Response;

/**
 * Séparation stricte : Admin, Agent et Superviseur n'accèdent jamais à l'Espace Éthique.
 * Le Référent Éthique doit avoir ethics_clearance et une 2FA vérifiée dans la session.
 */
class EthicsCasePolicy
{
    public function viewAny(User $user): Response|bool
    {
        return $this->cleared($user);
    }

    public function view(User $user, object $case): Response|bool
    {
        if ($user->tenant_id !== $case->tenant_id) {
            return false;
        }

        return $this->cleared($user);
    }

    public function transition(User $user, object $case): Response|bool
    {
        return $this->view($user, $case);
    }

    public function downloadAttachment(User $user, object $case): Response|bool
    {
        $base = $this->view($user, $case);
        if ($base !== true) {
            return $base;
        }

        if (! session('step_up_at') || now()->diffInMinutes(session('step_up_at')) > 5) {
            return Response::deny('STEP_UP_REQUIRED');
        }

        return true;
    }

    private function cleared(User $user): Response|bool
    {
        if ($user->role === 'tenant_admin') {
            return Response::deny('ETHICS_CLEARANCE_REQUIRED');
        }

        if (! in_array($user->role, ['ethics_officer', 'executive_auditor'], true)) {
            return Response::deny('FORBIDDEN_ROLE');
        }

        if ($user->mfa_required && ! MfaSession::verified()) {
            return Response::deny('MFA_REQUIRED');
        }

        if (! $user->ethics_clearance) {
            return Response::deny('ETHICS_CLEARANCE_REQUIRED');
        }

        return true;
    }
}
