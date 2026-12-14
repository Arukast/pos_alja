<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Branch;
use App\Models\User;

final class BranchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'owner';
    }

    public function view(User $user, Branch $branch): bool
    {
        return $user->role === 'owner';
    }

    public function create(User $user): bool
    {
        return $user->role === 'owner';
    }

    public function update(User $user, Branch $branch): bool
    {
        return $user->role === 'owner';
    }

    public function delete(User $user, Branch $branch): bool
    {
        return $user->role === 'owner';
    }

    public function manageOwnSettings(User $user): bool
    {
        return $user->role === 'manager' && $user->branch_id !== null;
    }
}
