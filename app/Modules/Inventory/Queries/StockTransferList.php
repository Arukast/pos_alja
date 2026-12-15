<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Models\StockTransfer;
use App\Models\User;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class StockTransferList
{
    /** @var list<string> */
    private const SORTABLE = [
        'transfer_number',
        'status',
        'sent_at',
        'received_at',
        'created_at',
    ];

    /** @var list<string> */
    private const RELATIONS = [
        'sourceBranch',
        'destinationBranch',
        'createdBy',
        'receivedBy',
        'cancelledBy',
        'items.material',
    ];

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(User $actor, array $filters = []): LengthAwarePaginator
    {
        $query = StockTransfer::query()->with(self::RELATIONS);

        $branchId = is_string($filters['branch_id'] ?? null) ? $filters['branch_id'] : null;

        if ($actor->role === 'owner') {
            if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
                $query->where(function (Builder $branchQuery) use ($branchId): void {
                    $branchQuery->where('source_branch_id', $branchId)
                        ->orWhere('destination_branch_id', $branchId);
                });
            }
        } elseif ($actor->branch_id === null) {
            $query->whereRaw('1 = 0');
        } else {
            $ownBranchId = $actor->branch_id;
            $query->where(function (Builder $branchQuery) use ($ownBranchId): void {
                $branchQuery->where('source_branch_id', $ownBranchId)
                    ->orWhere('destination_branch_id', $ownBranchId);
            });
        }

        $status = $filters['status'] ?? null;

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $sort = Sorting::resolve($filters, $actor->role, self::SORTABLE);

        if ($sort === null) {
            $query->orderByDesc('sent_at')->orderByDesc('id');
        } else {
            Sorting::apply($query, $sort);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));

        return $query->paginate($perPage)->withQueryString();
    }
}
