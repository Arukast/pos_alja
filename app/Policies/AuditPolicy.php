<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ActivityLog;
use App\Models\User;

final class AuditPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function view(User $user, ActivityLog $activityLog): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager'
                && $user->branch_id !== null
                && $activityLog->branch_id === $user->branch_id);
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user);
    }
}
