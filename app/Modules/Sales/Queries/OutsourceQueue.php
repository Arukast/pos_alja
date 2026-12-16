<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class OutsourceQueue
{
    /**
     * @param  array{branch_id?: string|null, outsource_status?: string|null, supplier_id?: string|null, search?: string|null, sort?: string|null, direction?: string|null, per_page?: int|null}  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $query = Order::query()
            ->with(['invoice.branch', 'invoice.customer', 'product'])
            ->where('is_outsourced', true)
            ->where('orders.status', '!=', 4)
            ->whereHas('invoice', fn (Builder $query) => $query->where('status', '!=', 3));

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

        $outsourceStatus = $filters['outsource_status'] ?? null;

        if (! is_string($outsourceStatus) || $outsourceStatus === '') {
            $outsourceStatus = 'at_vendor';
        }

        if ($outsourceStatus !== 'all') {
            $query->where('outsource_status', $outsourceStatus);
        }

        $supplierId = $filters['supplier_id'] ?? null;

        if (is_string($supplierId) && $supplierId !== '') {
            $query->where('outsource_supplier_id', $supplierId);
        }

        $search = $filters['search'] ?? null;

        if (is_string($search) && trim($search) !== '') {
            $search = trim($search);

            $query->where(function (Builder $query) use ($search): void {
                $query->whereLike('orders.file_name', "%{$search}%", false)
                    ->orWhereHas('invoice', function (Builder $query) use ($search): void {
                        $query->whereLike('invoice_number', "%{$search}%", false)
                            ->orWhereHas('customer', function (Builder $query) use ($search): void {
                                $query->whereLike('name', "%{$search}%", false)
                                    ->orWhereLike('phone', "%{$search}%", false);
                            });
                    });
            });
        }

        $sortColumns = [
            'outsource_sent_at' => 'orders.outsource_sent_at',
            'ordered_at' => 'orders.ordered_at',
            'file_name' => 'orders.file_name',
        ];
        $sort = $filters['sort'] ?? null;

        if (! is_string($sort) || ! isset($sortColumns[$sort])) {
            $sort = 'outsource_sent_at';
        }

        $direction = $filters['direction'] ?? null;

        if ($direction !== 'asc' && $direction !== 'desc') {
            $direction = $sort === 'outsource_sent_at' ? 'desc' : 'asc';
        }

        $query->orderBy($sortColumns[$sort], $direction)->orderBy('orders.id');

        $perPage = (int) ($filters['per_page'] ?? 20);

        if ($perPage < 1 || $perPage > 100) {
            $perPage = 20;
        }

        return $query->paginate($perPage)->withQueryString();
    }
}
