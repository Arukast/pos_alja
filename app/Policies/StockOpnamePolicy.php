<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StockOpname;
use App\Models\User;

final class StockOpnamePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function view(User $user, StockOpname $opname): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $this->canManage($user)
            && $opname->branch_id === $user->branch_id;
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, StockOpname $opname): bool
    {
        return $this->view($user, $opname);
    }

    public function finalize(User $user, StockOpname $opname): bool
    {
        return $this->view($user, $opname);
    }

    public function cancel(User $user, StockOpname $opname): bool
    {
        return $this->view($user, $opname);
    }

    private function canManage(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }
}
