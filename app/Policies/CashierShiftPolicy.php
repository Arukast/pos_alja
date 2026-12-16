<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CashierShift;
use App\Models\User;

final class CashierShiftPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'owner'
            || (in_array($user->role, ['manager', 'cashier'], true) && $user->branch_id !== null);
    }

    public function viewCurrent(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function open(User $user): bool
    {
        return $user->role === 'cashier' && $user->branch_id !== null;
    }

    public function close(User $user, CashierShift $shift): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return in_array($user->role, ['manager', 'cashier'], true)
            && $user->branch_id !== null
            && $shift->branch_id === $user->branch_id;
    }
}
