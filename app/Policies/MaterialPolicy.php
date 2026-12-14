<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Material;
use App\Models\User;

final class MaterialPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'owner'
            || (in_array($user->role, ['manager', 'production'], true) && $user->branch_id !== null);
    }

    public function create(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function update(User $user, Material $material): bool
    {
        return $user->role === 'owner';
    }

    public function restock(User $user, Material $material): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function adjust(User $user, Material $material): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function activate(User $user, Material $material): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function setMinimumStock(User $user, Material $material): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function updateActive(User $user): bool
    {
        return $user->role === 'owner';
    }

    public function setBranchAvailability(User $user, Material $material): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function updateBranchPrice(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function delete(User $user, Material $material): bool
    {
        return $user->role === 'owner';
    }

    public function restore(User $user, Material $material): bool
    {
        return $user->role === 'owner';
    }

    public function copy(User $user): bool
    {
        return $user->role === 'owner';
    }
}
