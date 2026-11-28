<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Models\Purchase;
use App\Models\User;
use App\Support\BranchScope;
use App\Support\Sorting;
use Illuminate\Pagination\LengthAwarePaginator;

final class PurchaseList
{
    /**
     * @param  array{sort?: string|null, direction?: string|null}  $filters
     */
    public function paginate(
        User $actor,
        ?string $branchId = null,
        array $filters = []
    ): LengthAwarePaginator {
        $query = Purchase::query()->with(['branch', 'user', 'items.material']);

        if ($actor->role === 'owner') {
            if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } else {
            BranchScope::apply($query, $actor);
        }

        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            ['purchased_at', 'supplier', 'total_amount', 'notes', 'created_at'],
            ['total_amount' => ['cashier', 'designer', 'production']]
        );

        if ($sort === null) {
            $query->orderByDesc('purchased_at')->orderByDesc('created_at');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate(20)->withQueryString();
    }
}
