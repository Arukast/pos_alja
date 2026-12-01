<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Customer;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class CustomerList
{
    /**
     * @param  array{sort?: string|null, direction?: string|null}  $filters
     */
    public function paginate(
        ?string $search,
        string $role,
        array $filters = []
    ): LengthAwarePaginator {
        $query = Customer::query()
            ->when($search, function (Builder $query, string $term): void {
                $query->where(function (Builder $query) use ($term): void {
                    $query->whereLike('name', "%{$term}%", false)
                        ->orWhere('phone', 'like', "%{$term}%");
                });
            });

        $sort = Sorting::resolve(
            $filters,
            $role,
            ['name', 'phone', 'email', 'address', 'institution', 'type', 'created_at']
        );

        if ($sort === null) {
            $query->orderBy('name');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate(20)->withQueryString();
    }
}
