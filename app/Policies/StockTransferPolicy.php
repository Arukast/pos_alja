<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StockTransfer;
use App\Models\User;

final class StockTransferPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function view(User $user, StockTransfer $transfer): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $this->canManage($user)
            && ($transfer->source_branch_id === $user->branch_id
                || $transfer->destination_branch_id === $user->branch_id);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function receive(User $user, StockTransfer $transfer): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $this->canManage($user)
            && $transfer->destination_branch_id === $user->branch_id;
    }

    public function cancel(User $user, StockTransfer $transfer): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $this->canManage($user)
            && $transfer->source_branch_id === $user->branch_id;
    }

    private function canManage(User $user): bool
    {
        return $user->role === 'owner'
            || ($user->role === 'manager' && $user->branch_id !== null);
    }
}
