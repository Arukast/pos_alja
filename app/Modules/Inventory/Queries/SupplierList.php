<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Decimal;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;

final class SupplierList
{
    /**
     * @param  array{
     *     search?: string|null,
     *     is_active?: mixed,
     *     branch_id?: string|null,
     *     per_page?: mixed,
     *     sort?: string|null,
     *     direction?: string|null
     * }  $filters
     */
    public function paginate(User $actor, array $filters, ?string $branchId = null): LengthAwarePaginator
    {
        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            ['name', 'code', 'payment_terms_days', 'is_active', 'created_at']
        );

        $perPage = (int) ($filters['per_page'] ?? 20);
        $search = trim((string) ($filters['search'] ?? ''));
        $isActive = $this->toBoolean($filters['is_active'] ?? null);

        $query = Supplier::query()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $searchQuery) use ($search): void {
                    $searchQuery->whereLike('name', "%{$search}%", false)
                        ->orWhereLike('code', "%{$search}%", false)
                        ->orWhereLike('phone', "%{$search}%", false)
                        ->orWhereLike('email', "%{$search}%", false);
                });
            })
            ->when($isActive !== null, fn (Builder $query) => $query->where('is_active', $isActive));

        if ($sort === null) {
            $query->orderBy('name');
        } else {
            Sorting::apply($query, $sort);
        }

        $paginator = $query->paginate($perPage)->withQueryString();
        $this->decorate($paginator->getCollection(), $actor, $branchId);

        return $paginator;
    }

    /**
     * @param  EloquentCollection<int, Supplier>  $suppliers
     */
    public function decorate(EloquentCollection $suppliers, User $actor, ?string $ownerBranchId = null): void
    {
        if ($suppliers->isEmpty()) {
            return;
        }

        $scopeBranchId = $actor->role === 'owner'
            ? (($ownerBranchId !== null && $ownerBranchId !== '' && $ownerBranchId !== 'all')
                ? $ownerBranchId
                : null)
            : $actor->branch_id;

        if ($actor->role !== 'owner' && $scopeBranchId === null) {
            foreach ($suppliers as $supplier) {
                $supplier->setAttribute('outstanding_payable', '0.00');
                $supplier->setAttribute('purchase_count', 0);
            }

            return;
        }

        $purchases = Purchase::query()
            ->whereIn('supplier_id', $suppliers->pluck('id')->all())
            ->when($scopeBranchId !== null, fn (Builder $query) => $query->where('branch_id', $scopeBranchId))
            ->get([
                'supplier_id',
                'total_amount',
                'returned_amount',
                'paid_amount',
                'payment_method',
                'voided_at',
            ]);

        $grouped = $purchases->groupBy('supplier_id');

        foreach ($suppliers as $supplier) {
            $rows = $grouped->get($supplier->id, collect());
            $payable = '0.00';

            foreach ($rows as $purchase) {
                if ($purchase->voided_at !== null || $purchase->payment_method !== 'Tempo') {
                    continue;
                }

                $remaining = Decimal::max('0.00', Decimal::subtract(
                    Decimal::subtract(
                        Decimal::money($purchase->total_amount),
                        Decimal::money($purchase->returned_amount),
                    ),
                    Decimal::money($purchase->paid_amount),
                ));

                $payable = Decimal::add($payable, $remaining);
            }

            $supplier->setAttribute('outstanding_payable', Decimal::money($payable));
            $supplier->setAttribute('purchase_count', $rows->count());
        }
    }

    private function toBoolean(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        $result = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return is_bool($result) ? $result : null;
    }
}
