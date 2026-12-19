<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Expense;
use App\Models\User;

final class ExpensePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'owner'
            || (in_array($user->role, ['manager', 'cashier'], true) && $user->branch_id !== null);
    }

    public function create(User $user): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return in_array($user->role, ['manager', 'cashier'], true) && $user->branch_id !== null;
    }

    public function void(User $user, Expense $expense): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager'
            && $user->branch_id !== null
            && $expense->branch_id !== null
            && $expense->branch_id === $user->branch_id;
    }
}
