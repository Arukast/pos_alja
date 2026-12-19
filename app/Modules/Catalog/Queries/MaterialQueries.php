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
     * @param  array{
     *     branch_id?: string|null,
     *     search?: string|null,
     *     category_id?: string|null,
     *     is_active?: mixed,
     *     unassigned?: mixed,
     *     include_deleted?: mixed,
     *     low_stock?: mixed,
     *     per_page?: mixed,
     *     sort?: string|null,
     *     direction?: string|null
     * }  $filters
     */
    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            ['name', 'type', 'dimensions', 'unit', 'is_active', 'cost', 'price', 'created_at'],
            ['cost' => ['production'], 'price' => ['production']]
        );

        $perPage = (int) ($filters['per_page'] ?? 20);

        $branchId = $actor->role === 'owner'
            ? ($filters['branch_id'] ?? 'all')
            : $actor->branch_id;

        if ($actor->role !== 'owner' && $branchId === null) {
            return Material::query()->whereRaw('1 = 0')->paginate($perPage)->withQueryString();
        }

        $resolvedBranchId = is_string($branchId) && $branchId !== '' && $branchId !== 'all'
            ? $branchId
            : null;
        $lowStock = $this->toBoolean($filters['low_stock'] ?? null) ?? false;
        $unassigned = $this->toBoolean($filters['unassigned'] ?? null) ?? false;
        $unassignedMode = $unassigned && $actor->role === 'manager' && $resolvedBranchId !== null;
        $isActive = $this->toBoolean($filters['is_active'] ?? null);
        $categoryId = $filters['category_id'] ?? null;
        $search = $filters['search'] ?? null;

        $query = Material::query()->with([
            'category',
            'branchStocks' => function (HasMany $query) use ($resolvedBranchId): void {
                if ($resolvedBranchId !== null) {
                    $query->where('branch_id', $resolvedBranchId);
                }

                $query->with('branch');
            },
        ]);

        if ($actor->role !== 'production'
            && ($this->toBoolean($filters['include_deleted'] ?? null) ?? false)) {
            $query->withTrashed();
        }

        if (is_string($search) && $search !== '') {
            $query->whereLike('name', '%'.$search.'%', false);
        }

        if (is_string($categoryId) && $categoryId !== '') {
            $query->where('product_category_id', $categoryId);
        }

        if ($unassignedMode) {
            $query->where('materials.is_active', true)
                ->whereDoesntHave(
                    'branchStocks',
                    fn (Builder $stockQuery) => $stockQuery->where('branch_id', $resolvedBranchId)
                );
        } elseif ($resolvedBranchId !== null || $lowStock) {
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

        if ($isActive !== null && ! $unassignedMode) {
            if ($resolvedBranchId === null) {
                $query->where('materials.is_active', $isActive);
            } elseif ($isActive) {
                $query->where('materials.is_active', true)
                    ->whereHas(
                        'branchStocks',
                        fn (Builder $stockQuery) => $stockQuery
                            ->where('branch_id', $resolvedBranchId)
                            ->where('is_active', true)
                    );
            } else {
                $query->where(function (Builder $statusQuery) use ($resolvedBranchId): void {
                    $statusQuery->where('materials.is_active', false)
                        ->orWhereHas(
                            'branchStocks',
                            fn (Builder $stockQuery) => $stockQuery
                                ->where('branch_id', $resolvedBranchId)
                                ->where('is_active', false)
                        );
                });
            }
        }

        if ($sort === null) {
            $query->orderBy('name');
        } else {
            Sorting::apply($query, $sort);
        }

        $materials = $query->paginate($perPage)->withQueryString();

        foreach ($materials->items() as $material) {
            $material->setAttribute('resolved_stock_branch_id', $resolvedBranchId ?? 'all');
        }

        return $materials;
    }

    private function toBoolean(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, ['1', 'true'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'false'], true)) {
                return false;
            }
        }

        return null;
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
