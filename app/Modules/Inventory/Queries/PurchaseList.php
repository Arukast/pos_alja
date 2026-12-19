<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Models\Purchase;
use App\Models\User;
use App\Support\BranchScope;
use App\Support\Decimal;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;

final class PurchaseList
{
    /** @var list<string> */
    private const SORTABLE = [
        'purchased_at',
        'supplier',
        'total_amount',
        'notes',
        'due_date',
        'payment_status',
        'created_at',
    ];

    /**
     * @var array<string, list<string>>
     */
    private const RESTRICTED = [
        'total_amount' => ['cashier', 'designer', 'production'],
    ];

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(
        User $actor,
        ?string $branchId = null,
        array $filters = []
    ): LengthAwarePaginator {
        $query = $this->filteredQuery($actor, $branchId, $filters)
            ->with(['branch', 'user', 'items.material', 'voidedByUser']);

        $sort = Sorting::resolve($filters, $actor->role, self::SORTABLE, self::RESTRICTED);

        if ($sort === null) {
            $query->orderByDesc('purchased_at')->orderByDesc('created_at');
        } else {
            Sorting::apply($query, $sort);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{total_spend: string, total_paid: string, total_payable: string, overdue_count: int}
     */
    public function summary(User $actor, ?string $branchId, array $filters): array
    {
        $purchases = $this->filteredQuery($actor, $branchId, $filters)
            ->whereNull('voided_at')
            ->get(['total_amount', 'returned_amount', 'paid_amount', 'payment_status', 'due_date']);

        $totalSpend = '0.00';
        $totalPaid = '0.00';
        $totalPayable = '0.00';
        $overdueCount = 0;
        $today = now()->toDateString();

        foreach ($purchases as $purchase) {
            $net = Decimal::max('0.00', Decimal::subtract(
                Decimal::money($purchase->total_amount),
                Decimal::money($purchase->returned_amount),
            ));
            $paid = Decimal::money($purchase->paid_amount);

            $totalSpend = Decimal::add($totalSpend, $net);
            $totalPaid = Decimal::add($totalPaid, $paid);
            $totalPayable = Decimal::add($totalPayable, Decimal::max('0.00', Decimal::subtract($net, $paid)));

            if (in_array($purchase->payment_status, ['unpaid', 'partial'], true)
                && $purchase->due_date !== null
                && $purchase->due_date->toDateString() < $today) {
                $overdueCount++;
            }
        }

        return [
            'total_spend' => $totalSpend,
            'total_paid' => $totalPaid,
            'total_payable' => $totalPayable,
            'overdue_count' => $overdueCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return EloquentCollection<int, Purchase>
     */
    public function exportRows(
        User $actor,
        ?string $branchId,
        array $filters,
        int $limit = 50000
    ): EloquentCollection {
        $query = $this->filteredQuery($actor, $branchId, $filters)->with(['branch']);

        $sort = Sorting::resolve($filters, $actor->role, self::SORTABLE, self::RESTRICTED);

        if ($sort === null) {
            $query->orderByDesc('purchased_at')->orderByDesc('created_at');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->limit($limit)->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Purchase>
     */
    private function filteredQuery(User $actor, ?string $branchId, array $filters): Builder
    {
        $query = Purchase::query();

        if ($actor->role === 'owner') {
            if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } else {
            BranchScope::apply($query, $actor);
        }

        $status = $filters['status'] ?? null;

        if ($status === 'active') {
            $query->whereNull('voided_at');
        } elseif ($status === 'voided') {
            $query->whereNotNull('voided_at');
        }

        $paymentMethod = $filters['payment_method'] ?? null;

        if (is_string($paymentMethod) && $paymentMethod !== '') {
            $query->where('payment_method', $paymentMethod);
        }

        $paymentStatus = $filters['payment_status'] ?? null;

        if ($paymentStatus === 'overdue') {
            $query->whereIn('payment_status', ['unpaid', 'partial'])
                ->whereNull('voided_at')
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<', now()->toDateString());
        } elseif (is_string($paymentStatus) && $paymentStatus !== '') {
            $query->where('payment_status', $paymentStatus);
        }

        $supplierId = $filters['supplier_id'] ?? null;

        if (is_string($supplierId) && $supplierId !== '') {
            $query->where('supplier_id', $supplierId);
        }

        $materialId = $filters['material_id'] ?? null;

        if (is_string($materialId) && $materialId !== '') {
            $query->whereHas(
                'items',
                fn (Builder $itemQuery) => $itemQuery->where('material_id', $materialId)
            );
        }

        $from = $filters['from'] ?? null;

        if (is_string($from) && $from !== '') {
            $query->whereDate('purchased_at', '>=', $from);
        }

        $to = $filters['to'] ?? null;

        if (is_string($to) && $to !== '') {
            $query->whereDate('purchased_at', '<=', $to);
        }

        $search = $filters['search'] ?? null;

        if (is_string($search) && trim($search) !== '') {
            $pattern = '%'.trim($search).'%';

            $query->where(function (Builder $searchQuery) use ($pattern): void {
                $searchQuery->whereLike('supplier', $pattern, false)
                    ->orWhereLike('invoice_number', $pattern, false)
                    ->orWhereLike('notes', $pattern, false);
            });
        }

        return $query;
    }
}
