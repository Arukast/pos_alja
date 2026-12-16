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
     * @param  array{
     *     sort?: string|null,
     *     direction?: string|null,
     *     type?: string|null,
     *     include_archived?: mixed,
     *     per_page?: mixed
     * }  $filters
     */
    public function paginate(
        ?string $search,
        string $role,
        array $filters = []
    ): LengthAwarePaginator {
        $searchTerm = $search === null ? '' : trim($search);
        $type = $filters['type'] ?? null;
        $perPage = (int) ($filters['per_page'] ?? 20);
        $includeArchived = $role === 'owner'
            && $this->toBoolean($filters['include_archived'] ?? null) === true;

        $query = Customer::query()
            ->when($includeArchived, fn (Builder $query) => $query->withTrashed())
            ->when($searchTerm !== '', function (Builder $query) use ($searchTerm): void {
                $query->where(function (Builder $query) use ($searchTerm): void {
                    $query->whereLike('name', "%{$searchTerm}%", false)
                        ->orWhereLike('phone', "%{$searchTerm}%", false)
                        ->orWhereLike('email', "%{$searchTerm}%", false);
                });
            })
            ->when(
                is_string($type) && $type !== '',
                fn (Builder $query) => $query->where('type', $type)
            );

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

        return $query->paginate($perPage)->withQueryString();
    }

    private function toBoolean(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        $result = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return is_bool($result) ? $result : null;
    }
}
