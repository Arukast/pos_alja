<?php

declare(strict_types=1);

namespace App\Modules\Identity\Queries;

use App\Models\Branch;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class BranchList
{
    /**
     * @param  array<string, mixed>  $sortFilters
     */
    public function paginate(
        ?string $search,
        bool $includeDeleted,
        string $role,
        array $sortFilters,
        int $perPage = 20
    ): LengthAwarePaginator {
        $sort = Sorting::resolve(
            $sortFilters,
            $role,
            ['name', 'code', 'address', 'phone', 'is_active', 'reseller_discount_percent', 'created_at'],
            ['reseller_discount_percent' => ['manager', 'cashier', 'designer', 'production']]
        );

        $query = Branch::query()
            ->when($includeDeleted, fn (Builder $query) => $query->withTrashed())
            ->when($search, function (Builder $query, string $term): void {
                $query->where(function (Builder $query) use ($term): void {
                    $query->whereLike('name', "%{$term}%", false)
                        ->orWhereLike('code', "%{$term}%", false);
                });
            });

        if ($sort === null) {
            $query->orderBy('name');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate($perPage)->withQueryString();
    }
}
