<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Purchase;
use App\Models\User;

final class PurchasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function pay(User $user, Purchase $purchase): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager'
            && $user->branch_id !== null
            && $purchase->branch_id === $user->branch_id;
    }

    public function void(User $user, Purchase $purchase): bool
    {
        return $this->pay($user, $purchase);
    }

    public function returnItems(User $user, Purchase $purchase): bool
    {
        return $this->pay($user, $purchase);
    }
}
