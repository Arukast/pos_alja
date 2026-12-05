<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Order;
use App\Models\User;
use App\Support\OrderDeadlineSort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class DesignQueue
{
    /**
     * @param  array{branch_id?: string|null, status?: int|null, search?: string|null, sort?: string|null, direction?: string|null}  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $query = Order::query()
            ->with(['invoice.customer', 'product', 'designer', 'invoice.designer'])
            ->where('requires_design', true)
            ->where('design_mode', 'design_service')
            ->whereIn('status', [0, 1, 3])
            ->whereHas('invoice', fn (Builder $query) => $query->where('status', '!=', 3));

        if (($filters['status'] ?? null) !== null) {
            $query->where('design_status', $filters['status']);
        } else {
            $query->whereIn('design_status', [0, 1]);
        }

        if (($filters['search'] ?? null) !== null && $filters['search'] !== '') {
            $search = $filters['search'];

            $query->where(function (Builder $query) use ($search): void {
                $query->where('file_name', 'like', "%{$search}%")
                    ->orWhereHas('invoice', function (Builder $query) use ($search): void {
                        $query->where('invoice_number', 'like', "%{$search}%")
                            ->orWhereHas('customer', function (Builder $query) use ($search): void {
                                $query->where('name', 'like', "%{$search}%");
                            });
                    });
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

        $sort = $filters['sort'] ?? null;
        $direction = ($filters['direction'] ?? null) === 'desc' ? 'desc' : 'asc';

        if ($sort === null) {
            $query->orderByDesc('orders.priority');
            OrderDeadlineSort::applyDeadline($query, 'asc');
            $query->orderBy('orders.ordered_at');
        } elseif ($sort === 'deadline') {
            OrderDeadlineSort::applyDeadline($query, $direction);
        } else {
            $columns = [
                'priority' => 'orders.priority',
                'ordered_at' => 'orders.ordered_at',
                'design_status' => 'orders.design_status',
            ];

            if (isset($columns[$sort])) {
                $query->orderBy($columns[$sort], $direction);
            } else {
                $query->orderByDesc('orders.priority');
                OrderDeadlineSort::applyDeadline($query, 'asc');
                $query->orderBy('orders.ordered_at');
            }
        }

        return $query->orderBy('orders.id')->paginate(20)->withQueryString();
    }
}
