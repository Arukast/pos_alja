<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\CashierShift;
use App\Models\User;
use App\Support\BranchScope;
use Illuminate\Pagination\LengthAwarePaginator;

final class CashierShiftList
{
    /**
     * @param  array{branch_id?: string|null, status?: string|null, from?: string|null, to?: string|null, per_page?: int|null}  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $query = CashierShift::query()->with(['branch', 'cashier', 'closedByUser']);

        if ($actor->role === 'owner') {
            $branchId = $filters['branch_id'] ?? null;

            if (is_string($branchId) && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } else {
            BranchScope::apply($query, $actor);
        }

        $status = $filters['status'] ?? null;

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $from = $filters['from'] ?? null;

        if (is_string($from) && $from !== '') {
            $query->whereDate('opened_at', '>=', $from);
        }

        $to = $filters['to'] ?? null;

        if (is_string($to) && $to !== '') {
            $query->whereDate('opened_at', '<=', $to);
        }

        $perPage = (int) ($filters['per_page'] ?? 20);

        if ($perPage < 1 || $perPage > 100) {
            $perPage = 20;
        }

        $query->orderByDesc('opened_at')->orderByDesc('id');

        return $query->paginate($perPage)->withQueryString();
    }
}
