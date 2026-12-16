<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Invoice;
use App\Models\User;
use App\Support\BranchScope;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class InvoiceList
{
    /**
     * @param  array{branch_id?: string|null, status?: int|null, pickup_status?: int|string|null, unpaid?: bool|null, follow_up?: bool|null, search?: string|null, sort?: string|null, direction?: string|null}  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $relations = ['customer', 'designer', 'branch', 'orders.invoice'];

        if ($actor->role === 'production') {
            $relations['orders.product'] = fn ($query) => $query->withTrashed();
        }

        $query = Invoice::query()->with($relations);

        if ($actor->role === 'owner') {
            $branchId = $filters['branch_id'] ?? null;

            if (is_string($branchId) && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } else {
            BranchScope::apply($query, $actor);
        }

        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }

        $pickupStatus = $filters['pickup_status'] ?? null;

        if ($pickupStatus !== null) {
            if ($pickupStatus === 'pending') {
                $query->whereIn('pickup_status', [0, 2]);
            } else {
                $query->where('pickup_status', (int) $pickupStatus);
            }
        }

        // `unpaid` and `status` are applied together, so a conflicting pair intersects to no rows.
        if ($filters['unpaid'] ?? false) {
            $query->whereIn('status', [0, 1]);
        }

        if ($filters['follow_up'] ?? false) {
            $query->where('follow_up', true);
        }

        if ($filters['search'] ?? null) {
            $search = $filters['search'];

            $query->where(function (Builder $query) use ($search): void {
                $query->where('invoice_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function (Builder $query) use ($search): void {
                        $query->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            [
                'invoice_number', 'created_date', 'deadline', 'pickup_date',
                'status', 'pickup_status', 'source', 'branch_id', 'customer_id', 'designer_id',
                'discount', 'dp_amount', 'accounts_receivable', 'grand_total', 'total_cost', 'total_profit',
                'created_at', 'priority',
            ],
            [
                'discount' => ['production'],
                'dp_amount' => ['production'],
                'accounts_receivable' => ['production'],
                'grand_total' => ['production'],
                'total_cost' => ['cashier', 'designer', 'production'],
                'total_profit' => ['cashier', 'designer', 'production'],
            ]
        );

        if ($sort !== null && $sort['column'] === 'priority') {
            $direction = $sort['direction'];

            $query->orderByRaw(
                'coalesce((select max(orders.priority) from orders where orders.invoice_id = invoices.id), invoices.priority) '.$direction
            )
                ->orderBy('created_date', $direction)
                ->orderBy('created_at', $direction)
                ->orderBy('id', $direction);
        } elseif ($sort === null) {
            $query->orderByDesc('created_date')->orderByDesc('created_at');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate(20)->withQueryString();
    }
}
