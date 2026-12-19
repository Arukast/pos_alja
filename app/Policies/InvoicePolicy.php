<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;

final class InvoicePolicy
{
    private const ROLES = ['owner', 'manager', 'cashier', 'designer', 'production'];

    public function viewAny(User $user): bool
    {
        return in_array($user->role, self::ROLES, true);
    }

    public function create(User $user): bool
    {
        return $user->role === 'designer' && $user->branch_id !== null;
    }

    /** Designers may update invoices only in their assigned branch. */
    public function update(User $user, Invoice $invoice): bool
    {
        return $user->role === 'designer'
            && $user->branch_id !== null
            && $invoice->branch_id === $user->branch_id;
    }

    public function pay(User $user, Invoice $invoice): bool
    {
        return $user->role === 'cashier' && $this->sameBranch($user, $invoice);
    }

    public function pickup(User $user, Invoice $invoice): bool
    {
        return $user->role === 'cashier' && $this->sameBranch($user, $invoice);
    }

    public function cancel(User $user, Invoice $invoice): bool
    {
        if ($this->manageOrders($user, $invoice)) {
            return true;
        }

        return $user->role === 'designer'
            && $user->branch_id !== null
            && $invoice->branch_id === $user->branch_id
            && $invoice->designer_id === $user->id;
    }

    public function followUp(User $user, Invoice $invoice): bool
    {
        return $this->manageOrders($user, $invoice);
    }

    /** Owner and Manager may authorize a commercial DP override before the first payment. */
    public function overrideDp(User $user, Invoice $invoice): bool
    {
        return $this->manageOrders($user, $invoice);
    }

    /** Owner and Manager may grant an audited manual discount before the invoice is settled. */
    public function applyDiscount(User $user, Invoice $invoice): bool
    {
        return $this->manageOrders($user, $invoice);
    }

    /** Owner, own-branch Manager, and own-branch Cashier may update delivery logistics. */
    public function updateDelivery(User $user, Invoice $invoice): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return in_array($user->role, ['manager', 'cashier'], true)
            && $user->branch_id !== null
            && $invoice->branch_id === $user->branch_id;
    }

    public function createQuote(User $user): bool
    {
        return $this->create($user);
    }

    public function viewQuoteOptions(User $user): bool
    {
        return $this->create($user);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->sameBranch($user, $invoice);
    }

    public function ticket(User $user, Invoice $invoice): bool
    {
        return $this->sameBranch($user, $invoice);
    }

    public function receipt(User $user, Invoice $invoice): bool
    {
        return in_array($user->role, ['owner', 'manager', 'cashier'], true)
            && $this->sameBranch($user, $invoice);
    }

    private function sameBranch(User $user, Invoice $invoice): bool
    {
        return in_array($user->role, self::ROLES, true)
            && ($user->role === 'owner'
                || ($user->branch_id !== null && $invoice->branch_id === $user->branch_id));
    }

    /** Owner may manage any branch; a manager only their own. */
    private function manageOrders(User $user, Invoice $invoice): bool
    {
        if ($user->role === 'owner') {
            return true;
        }

        return $user->role === 'manager'
            && $user->branch_id !== null
            && $invoice->branch_id === $user->branch_id;
    }
}
