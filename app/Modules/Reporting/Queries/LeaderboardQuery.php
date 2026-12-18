<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\Invoice;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Support\WasteCost;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class LeaderboardQuery
{
    /**
     * @return array{leaders: array<int, array<string, mixed>>}
     */
    public function forScope(?string $branchId, string $startDate, string $endDate): array
    {
        $resolvedBranchId = is_string($branchId) && $branchId !== '' && $branchId !== 'all'
            ? $branchId
            : null;

        $designers = User::query()
            ->where('role', 'designer')
            ->with('branch')
            ->when(
                $resolvedBranchId !== null,
                static fn ($query) => $query->where('branch_id', $resolvedBranchId)
            )
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $invoices = Invoice::query()
            ->when(
                $resolvedBranchId !== null,
                static fn ($query) => $query->where('branch_id', $resolvedBranchId)
            )
            ->whereIn('status', [0, 1, 2])
            ->whereBetween('created_date', [$startDate, $endDate])
            ->get(['designer_id', 'grand_total']);

        $wastes = WastedMaterial::query()
            ->with([
                'material',
                'material.branchStocks' => static function (HasMany $relation) use ($resolvedBranchId): void {
                    if ($resolvedBranchId !== null) {
                        $relation->where('branch_id', $resolvedBranchId);
                    }
                },
            ])
            ->when(
                $resolvedBranchId !== null,
                static fn ($query) => $query->where('branch_id', $resolvedBranchId)
            )
            ->whereDate('logged_at', '>=', $startDate)
            ->whereDate('logged_at', '<=', $endDate)
            ->get();

        $leaders = $designers->map(function (User $designer) use ($invoices, $wastes): array {
            $rows = $invoices->where('designer_id', $designer->id);
            $orderCount = $rows->count();
            $revenue = (float) $rows->sum('grand_total');
            $designerWastes = $wastes->where('designer_id', $designer->id);

            return [
                'id' => $designer->id,
                'name' => $designer->name,
                'branch_name' => $designer->branch?->name,
                'order_count' => $orderCount,
                'revenue' => Decimal::money($revenue),
                'average_order_value' => Decimal::money($orderCount > 0 ? $revenue / $orderCount : 0),
                'waste_count' => $designerWastes->count(),
                'waste_cost' => Decimal::money(WasteCost::sum($designerWastes)),
            ];
        })->values()->all();

        usort($leaders, static function (array $left, array $right): int {
            $revenueComparison = (float) $right['revenue'] <=> (float) $left['revenue'];

            if ($revenueComparison !== 0) {
                return $revenueComparison;
            }

            $nameComparison = strcmp((string) $left['name'], (string) $right['name']);

            if ($nameComparison !== 0) {
                return $nameComparison;
            }

            return strcmp((string) $left['id'], (string) $right['id']);
        });

        return ['leaders' => $leaders];
    }

    /**
     * Paginated JSON path: full deterministic ordering
     * (revenue DESC, name ASC, id ASC) then page slice. The full-array
     * forScope/forManager contracts used by the dashboard are unchanged.
     *
     * @return array{leaders: array<int, array<string, mixed>>, total: int}
     */
    public function paginated(?string $branchId, string $startDate, string $endDate, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $leaders = $this->forScope($branchId, $startDate, $endDate)['leaders'];

        return [
            'leaders' => array_slice($leaders, ($page - 1) * $perPage, $perPage),
            'total' => count($leaders),
        ];
    }

    /**
     * @return array{leaders: array<int, array<string, mixed>>}
     */
    public function forManager(User $actor): array
    {
        if ($actor->branch_id === null) {
            return ['leaders' => []];
        }

        return $this->forScope(
            (string) $actor->branch_id,
            now()->startOfMonth()->toDateString(),
            now()->endOfMonth()->toDateString(),
        );
    }
}
