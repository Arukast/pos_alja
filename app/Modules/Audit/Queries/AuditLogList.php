<?php

declare(strict_types=1);

namespace App\Modules\Audit\Queries;

use App\Models\ActivityLog;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class AuditLogList
{
    /**
     * @param  array{branch_id?: string|null, search?: string|null, sort?: string|null, direction?: string|null}  $filters
     */
    public function paginate(array $filters, string $role): LengthAwarePaginator
    {
        $sort = Sorting::resolve(
            $filters,
            $role,
            ['created_at', 'username', 'role', 'action']
        );

        $query = ActivityLog::query()
            ->with(['branch', 'user'])
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereLike('username', "%{$search}%", false)
                        ->orWhereLike('role', "%{$search}%", false)
                        ->orWhereLike('action', "%{$search}%", false)
                        ->orWhereLike('description', "%{$search}%", false);
                });
            });

        $branchId = $filters['branch_id'] ?? null;

        if (is_string($branchId) && $branchId !== '' && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }

        if ($sort === null) {
            $query->orderByDesc('created_at');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate(20)->withQueryString();
    }
}
