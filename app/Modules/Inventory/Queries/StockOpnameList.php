<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Models\StockOpname;
use App\Models\User;
use App\Support\Sorting;
use Illuminate\Pagination\LengthAwarePaginator;

final class StockOpnameList
{
    /** @var list<string> */
    private const SORTABLE = [
        'opname_number',
        'status',
        'created_at',
        'finalized_at',
    ];

    /** @var list<string> */
    private const RELATIONS = [
        'branch',
        'createdBy',
        'finalizedBy',
    ];

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(User $actor, array $filters = []): LengthAwarePaginator
    {
        $query = StockOpname::query()
            ->with(self::RELATIONS)
            ->withCount('items');

        $branchId = is_string($filters['branch_id'] ?? null) ? $filters['branch_id'] : null;

        if ($actor->role === 'owner') {
            if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } elseif ($actor->branch_id === null) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('branch_id', $actor->branch_id);
        }

        $status = $filters['status'] ?? null;

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $sort = Sorting::resolve($filters, $actor->role, self::SORTABLE);

        if ($sort === null) {
            $query->orderByDesc('created_at')->orderByDesc('id');
        } else {
            Sorting::apply($query, $sort);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));

        return $query->paginate($perPage)->withQueryString();
    }
}
