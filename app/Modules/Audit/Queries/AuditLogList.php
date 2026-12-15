<?php

declare(strict_types=1);

namespace App\Modules\Audit\Queries;

use App\Models\ActivityLog;
use App\Models\User;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class AuditLogList
{
    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ActivityLog>
     */
    public function query(array $filters, User $actor): Builder
    {
        $query = ActivityLog::query()->with(['branch', 'user']);

        if ($actor->role === 'owner') {
            $branchId = $filters['branch_id'] ?? null;

            if (is_string($branchId) && Str::isUuid($branchId)) {
                $query->where('branch_id', $branchId);
            }
        } else {
            $query->where('branch_id', $actor->branch_id)
                ->whereNotNull('branch_id');
        }

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->whereLike('username', "%{$search}%", false)
                    ->orWhereLike('role', "%{$search}%", false)
                    ->orWhereLike('action', "%{$search}%", false)
                    ->orWhereLike('description', "%{$search}%", false);
            });
        }

        $this->applyDateRange($query, $filters);

        foreach (['action', 'role', 'user_id'] as $column) {
            $value = $filters[$column] ?? null;

            if (is_string($value) && $value !== '') {
                $query->where($column, $value);
            }
        }

        $modelType = $filters['model_type'] ?? null;

        if (is_string($modelType) && $modelType !== '') {
            $fqcn = str_starts_with($modelType, 'App\\Models\\')
                ? $modelType
                : 'App\\Models\\'.$modelType;

            $query->where(function (Builder $query) use ($modelType, $fqcn): void {
                $query->where('model_type', $modelType)
                    ->orWhere('model_type', $fqcn);
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, User $actor, int $perPage = 20): LengthAwarePaginator
    {
        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            ['created_at', 'username', 'role', 'action']
        );

        $query = $this->query($filters, $actor);

        if ($sort === null) {
            $query->orderByDesc('created_at');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @param  Builder<ActivityLog>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyDateRange(Builder $query, array $filters): void
    {
        $timezone = (string) config('app.timezone');

        $from = $filters['from'] ?? null;

        if (is_string($from) && $from !== '') {
            $query->where(
                'created_at',
                '>=',
                Carbon::parse($from, $timezone)
                    ->setTimezone($timezone)
                    ->startOfDay()
                    ->format('Y-m-d H:i:s'),
            );
        }

        $to = $filters['to'] ?? null;

        if (is_string($to) && $to !== '') {
            $query->where(
                'created_at',
                '<=',
                Carbon::parse($to, $timezone)
                    ->setTimezone($timezone)
                    ->setTime(23, 59, 59)
                    ->format('Y-m-d H:i:s'),
            );
        }
    }
}
