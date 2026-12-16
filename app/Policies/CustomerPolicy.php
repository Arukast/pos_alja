<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;

final class CustomerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'owner'
            || (in_array($user->role, ['manager', 'cashier', 'designer'], true) && $user->branch_id !== null);
    }

    public function create(User $user): bool
    {
        return $user->role === 'owner'
            || (in_array($user->role, ['manager', 'designer'], true) && $user->branch_id !== null);
    }

    public function update(User $user): bool
    {
        return $user->role === 'owner'
            || (in_array($user->role, ['manager', 'designer'], true) && $user->branch_id !== null);
    }

    public function delete(User $user, Customer $customer): bool
    {
        return $user->role === 'owner';
    }

    public function restore(User $user, Customer $customer): bool
    {
        return $user->role === 'owner';
    }
}
