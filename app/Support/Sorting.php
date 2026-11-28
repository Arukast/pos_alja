<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final class Sorting
{
    /**
     * An absent or empty `sort` means "no sort"; `direction` is ignored in that case because
     * the frontend omits empty query values.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $allowed
     * @param  list<string>|array<string, list<string>>  $restricted  Flat column list, or column => roles that cannot see it.
     * @param  string  $defaultDirection  Used when a valid sort has no direction.
     * @return array{column: string, direction: 'asc'|'desc'}|null
     */
    public static function resolve(
        array $filters,
        string $role,
        array $allowed,
        array $restricted = [],
        string $defaultDirection = 'asc'
    ): ?array {
        $column = $filters['sort'] ?? null;

        if ($column === null || $column === '') {
            return null;
        }

        if (! in_array($column, $allowed, true)) {
            throw ValidationException::withMessages(['sort' => 'Invalid sort column.']);
        }

        if (in_array($column, $restricted, true) || in_array($role, $restricted[$column] ?? [], true)) {
            throw ValidationException::withMessages(['sort' => 'Sort column is not available for this role.']);
        }

        $direction = $filters['direction'] ?? $defaultDirection;

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw ValidationException::withMessages(['direction' => 'Invalid sort direction.']);
        }

        return ['column' => $column, 'direction' => $direction];
    }

    /**
     * @param  Builder<*>  $query
     * @param  array{column: string, direction: 'asc'|'desc'}|null  $sort
     * @param  list<string>  $tiebreakers
     * @return Builder<*>
     */
    public static function apply(Builder $query, ?array $sort, array $tiebreakers = ['id']): Builder
    {
        if ($sort === null) {
            return $query;
        }

        $query->orderBy($sort['column'], $sort['direction']);

        foreach ($tiebreakers as $tiebreaker) {
            $query->orderBy($tiebreaker, $sort['direction']);
        }

        return $query;
    }
}
