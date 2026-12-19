<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

final class ReportPolicy
{
    public function viewDashboard(User $user): bool
    {
        return in_array($user->role, ['owner', 'manager', 'cashier', 'designer', 'production'], true);
    }

    public function viewOwnerReports(User $user): bool
    {
        return $user->role === 'owner';
    }

    public function viewFinancialReports(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && filled($user->branch_id));
    }

    public function viewLeaderboard(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && filled($user->branch_id));
    }

    public function viewInventoryValuation(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && filled($user->branch_id));
    }
}
