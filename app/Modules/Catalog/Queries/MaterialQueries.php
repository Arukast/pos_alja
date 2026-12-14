<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Queries;

use App\Models\Material;
use App\Models\User;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;

final class MaterialQueries
{
    /**
     * @param  array{branch_id?: string|null, search?: string|null, include_deleted?: bool, low_stock?: bool, sort?: string|null, direction?: string|null}  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            ['name', 'type', 'dimensions', 'unit', 'is_active', 'cost', 'price', 'created_at'],
            ['cost' => ['production'], 'price' => ['production']]
        );

        $branchId = $actor->role === 'owner'
            ? ($filters['branch_id'] ?? 'all')
            : $actor->branch_id;

        if ($actor->role !== 'owner' && $branchId === null) {
            return Material::query()->whereRaw('1 = 0')->paginate(20);
        }

        $resolvedBranchId = is_string($branchId) && $branchId !== '' && $branchId !== 'all'
            ? $branchId
            : null;
        $lowStock = $filters['low_stock'] ?? false;

        $query = Material::query()->with([
            'category',
            'branchStocks' => function (HasMany $query) use ($resolvedBranchId): void {
                if ($resolvedBranchId !== null) {
                    $query->where('branch_id', $resolvedBranchId);
                }

                $query->with('branch');
            },
        ]);

        if ($actor->role !== 'production' && ($filters['include_deleted'] ?? false)) {
            $query->withTrashed();
        }

        if ($filters['search'] ?? null) {
            $query->whereLike('name', '%'.$filters['search'].'%', false);
        }

        if ($resolvedBranchId !== null || $lowStock) {
            $query->whereHas(
                'branchStocks',
                function (Builder $query) use ($resolvedBranchId, $lowStock): void {
                    if ($resolvedBranchId !== null) {
                        $query->where('branch_id', $resolvedBranchId);
                    }

                    if ($lowStock) {
                        $query->whereColumn('current_stock', '<=', 'min_stock');
                    }
                }
            );
        }

        if ($sort === null) {
            $query->orderBy('name');
        } else {
            Sorting::apply($query, $sort);
        }

        $materials = $query->paginate(20)->withQueryString();

        foreach ($materials->items() as $material) {
            $material->setAttribute('resolved_stock_branch_id', $resolvedBranchId ?? 'all');
        }

        return $materials;
    }

    /**
     * Counts globally active materials available to the actor's resolved branch.
     */
    public function availableCount(User $actor, ?string $requestedBranchId = null): int
    {
        $branchId = $actor->role === 'owner' ? $requestedBranchId : $actor->branch_id;

        $resolvedBranchId = is_string($branchId) && $branchId !== '' && $branchId !== 'all'
            ? $branchId
            : null;

        if ($actor->role !== 'owner' && $resolvedBranchId === null) {
            return 0;
        }

        $query = Material::query()->availableInBranch($resolvedBranchId);

        return $query->count();
    }
}
