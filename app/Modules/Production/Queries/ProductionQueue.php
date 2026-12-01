<?php

declare(strict_types=1);

namespace App\Modules\Production\Queries;

use App\Models\Order;
use App\Models\User;
use App\Support\OrderDeadlineSort;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

final class ProductionQueue
{
    /**
     * @param  array{branch_id?: string|null, status?: int|null, search?: string|null, sort?: string|null, direction?: string|null, blocked?: bool}  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $blocked = (bool) ($filters['blocked'] ?? false);

        $query = Order::query()
            ->with(['invoice.customer', 'invoice.designer', 'operator'])
            ->withExists('wastedMaterials')
            ->whereIn('status', [0, 1, 3])
            ->whereHas('invoice', fn (Builder $query) => $query->where('status', '!=', 3));

        if ($blocked) {
            $query->where(function (Builder $query): void {
                $query->whereHas('invoice', fn (Builder $query) => $query->where('status', 0))
                    ->orWhere(function (Builder $query): void {
                        $query->where('requires_design', true)
                            ->where('design_status', '!=', 2)
                            ->whereHas('invoice', fn (Builder $query) => $query->whereIn('status', [1, 2]));
                    });
            });
        } else {
            $query->whereHas('invoice', fn (Builder $query) => $query->whereIn('status', [1, 2]))
                ->where(function (Builder $query): void {
                    $query->where('requires_design', false)->orWhere('design_status', 2);
                });
        }

        if (($filters['status'] ?? null) !== null) {
            $query->where('status', $filters['status']);
        }

        if (($filters['search'] ?? null) !== null && $filters['search'] !== '') {
            $search = $filters['search'];

            $query->where(function (Builder $query) use ($search): void {
                $query->where('file_name', 'like', "%{$search}%")
                    ->orWhereHas('invoice', function (Builder $query) use ($search): void {
                        $query->where('invoice_number', 'like', "%{$search}%");
                    });

                // PostgreSQL rejects a non-UUID value in the UUID id column.
                if (Str::isUuid($search)) {
                    $query->orWhere('id', $search);
                }
            });
        }

        if ($actor->role === 'owner') {
            $branchId = $filters['branch_id'] ?? null;

            if (is_string($branchId) && $branchId !== '' && $branchId !== 'all') {
                $query->whereHas(
                    'invoice',
                    fn (Builder $query) => $query->where('branch_id', $branchId)
                );
            }
        } elseif ($actor->branch_id === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->whereHas(
                'invoice',
                fn (Builder $query) => $query->where('branch_id', $actor->branch_id)
            );
        }

        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            [
                'file_name',
                'notes',
                'area',
                'quantity',
                'ordered_at',
                'status',
                'pickup_status',
                'created_at',
                'priority',
                'deadline',
            ]
        );

        if ($sort === null) {
            $query->orderByDesc('orders.priority');
            OrderDeadlineSort::applyDeadline($query, 'asc');
            $query->orderBy('orders.created_at')->orderBy('orders.id');
        } elseif ($sort['column'] === 'deadline') {
            OrderDeadlineSort::applyDeadline($query, $sort['direction']);
            $query->orderBy('orders.id');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate(20)->withQueryString();
    }
}
