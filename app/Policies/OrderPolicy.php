<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

final class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function viewQueue(User $user): bool
    {
        return $this->hasBranchAccess($user);
    }

    public function viewSummary(User $user): bool
    {
        return $user->role === 'production' && $this->hasBranchAccess($user);
    }

    public function start(User $user, Order $order): bool
    {
        return $user->role === 'production' && $this->sameBranch($user, $order);
    }

    public function complete(User $user, Order $order): bool
    {
        return $user->role === 'production' && $this->sameBranch($user, $order);
    }

    public function fail(User $user, Order $order): bool
    {
        return $user->role === 'production' && $this->sameBranch($user, $order);
    }

    public function reopen(User $user, Order $order): bool
    {
        return $user->role === 'production' && $this->sameBranch($user, $order);
    }

    public function updateDesignStatus(User $user, Order $order): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return in_array($user->role, ['manager', 'designer'], true)
            && $this->sameBranch($user, $order);
    }

    public function updatePriority(User $user, Order $order): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        if (! $this->sameBranch($user, $order)) {
            return false;
        }

        if ($user->role === 'manager') {
            return true;
        }

        return $user->role === 'designer'
            && ($order->designer_id === null || $order->designer_id === $user->id);
    }

    public function claimDesign(User $user, Order $order): bool
    {
        return $user->role === 'designer' && $this->sameBranch($user, $order);
    }

    public function releaseDesign(User $user, Order $order): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        if ($user->role === 'manager') {
            return $this->sameBranch($user, $order);
        }

        return $user->role === 'designer'
            && $this->sameBranch($user, $order)
            && $order->designer_id === $user->id;
    }

    public function viewDesignQueue(User $user): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return in_array($user->role, ['manager', 'designer'], true)
            && $user->branch_id !== null;
    }

    public function viewOutsourceQueue(User $user): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager' && $user->branch_id !== null;
    }

    public function manageOutsource(User $user, Order $order): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        if ($user->role !== 'manager' || $user->branch_id === null) {
            return false;
        }

        return $this->sameBranch($user, $order);
    }

    private function hasBranchAccess(User $user): bool
    {
        return $user->role === 'owner' || filled($user->branch_id);
    }

    private function sameBranch(User $user, Order $order): bool
    {
        return $user->branch_id !== null
            && $order->invoice?->branch_id === $user->branch_id;
    }
}
