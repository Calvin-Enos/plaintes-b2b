<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

class ComplaintPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['agent', 'supervisor', 'executive_auditor'], true);
    }

    public function view(User $user, object $complaint): bool
    {
        if ($user->tenant_id !== $complaint->tenant_id) {
            return false;
        }

        if ($user->role === 'agent') {
            return $complaint->assigned_to === $user->id;
        }

        return in_array($user->role, ['supervisor', 'executive_auditor'], true)
            || ($user->role === 'ethics_officer' && $complaint->origin_ethics_case_id !== null);
    }

    public function transition(User $user, object $complaint): Response|bool
    {
        if (! $this->view($user, $complaint)) {
            return false;
        }

        if ($user->role === 'executive_auditor') {
            return Response::deny('WORKFLOW_TRANSITION_FORBIDDEN');
        }

        return in_array($user->role, ['agent', 'supervisor'], true);
    }

    public function markResolved(User $user, object $complaint): Response|bool
    {
        $base = $this->transition($user, $complaint);
        if ($base !== true) {
            return $base;
        }

        if ($user->role !== 'supervisor') {
            return Response::deny('WORKFLOW_TRANSITION_FORBIDDEN');
        }

        return true;
    }

    public function assign(User $user): bool
    {
        return $user->role === 'supervisor';
    }

    public function manageFeatures(User $user): bool
    {
        return false;
    }
}
