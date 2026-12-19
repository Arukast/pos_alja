<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Support\WasteCost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;

final class BaseCostQuery
{
    /**
     * @return array{total_hpp: float, invoice_cost_total: float, wasted_cost_total: float, outsource_cost_total: float, inhouse_cost_total: float, invoices: Collection<int, Invoice>, wasted_materials: Collection<int, WastedMaterial>}
     */
    public function get(?string $branchId, string $startDate, string $endDate): array
    {
        $invoiceQuery = Invoice::query()
            ->with(['customer', 'branch'])
            ->whereIn('status', [0, 1, 2])
            ->whereBetween('created_date', [$startDate, $endDate]);

        $this->scopeBranch($invoiceQuery, $branchId);

        $invoices = (clone $invoiceQuery)->orderByDesc('created_date')->get();
        $invoiceCost = (float) (clone $invoiceQuery)->sum('total_cost');
        $outsourceCost = (float) Order::query()
            ->where('is_outsourced', true)
            ->where('status', '!=', 4)
            ->whereIn('invoice_id', (clone $invoiceQuery)->select('id'))
            ->sum('cost');
        $inhouseCost = max(0.0, $invoiceCost - $outsourceCost);

        $wasteBranchId = is_string($branchId) && $branchId !== '' && $branchId !== 'all'
            ? $branchId
            : null;

        $wasteQuery = WastedMaterial::query()
            ->with([
                'material',
                'branch',
                'operator',
                'material.branchStocks' => function (HasMany $query) use ($wasteBranchId): void {
                    if ($wasteBranchId !== null) {
                        $query->where('branch_id', $wasteBranchId);
                    }
                },
            ])
            ->whereDate('logged_at', '>=', $startDate)
            ->whereDate('logged_at', '<=', $endDate);

        $this->scopeBranch($wasteQuery, $branchId);

        $wastedMaterials = $wasteQuery->orderByDesc('logged_at')->get();
        $wastedCost = WasteCost::sum($wastedMaterials);

        return [
            'total_hpp' => $invoiceCost + $wastedCost,
            'invoice_cost_total' => $invoiceCost,
            'wasted_cost_total' => $wastedCost,
            'outsource_cost_total' => $outsourceCost,
            'inhouse_cost_total' => $inhouseCost,
            'invoices' => $invoices,
            'wasted_materials' => $wastedMaterials,
        ];
    }

    /**
     * Paginated JSON path: totals (incl. full-scope waste cost, whose
     * fallback pricing needs every waste row) are page-independent.
     *
     * @return array{total_hpp: float, invoice_cost_total: float, wasted_cost_total: float, outsource_cost_total: float, inhouse_cost_total: float, invoices: LengthAwarePaginator<int, Invoice>, wasted_materials: LengthAwarePaginator<int, WastedMaterial>}
     */
    public function paginated(
        ?string $branchId,
        string $startDate,
        string $endDate,
        int $invoicesPage,
        int $invoicesPerPage,
        int $wastedMaterialsPage,
        int $wastedMaterialsPerPage,
    ): array {
        $invoiceQuery = Invoice::query()
            ->with(['customer', 'branch'])
            ->whereIn('status', [0, 1, 2])
            ->whereBetween('created_date', [$startDate, $endDate]);

        $this->scopeBranch($invoiceQuery, $branchId);

        $invoiceCost = (float) (clone $invoiceQuery)->sum('total_cost');
        $outsourceCost = (float) Order::query()
            ->where('is_outsourced', true)
            ->where('status', '!=', 4)
            ->whereIn('invoice_id', (clone $invoiceQuery)->select('id'))
            ->sum('cost');
        $inhouseCost = max(0.0, $invoiceCost - $outsourceCost);

        $wasteBranchId = is_string($branchId) && $branchId !== '' && $branchId !== 'all'
            ? $branchId
            : null;

        $wasteRelations = [
            'material',
            'branch',
            'operator',
            'material.branchStocks' => function (HasMany $query) use ($wasteBranchId): void {
                if ($wasteBranchId !== null) {
                    $query->where('branch_id', $wasteBranchId);
                }
            },
        ];

        $wasteQuery = WastedMaterial::query()
            ->with($wasteRelations)
            ->whereDate('logged_at', '>=', $startDate)
            ->whereDate('logged_at', '<=', $endDate);

        $this->scopeBranch($wasteQuery, $branchId);

        $wastedCost = WasteCost::sum((clone $wasteQuery)->get());

        return [
            'total_hpp' => $invoiceCost + $wastedCost,
            'invoice_cost_total' => $invoiceCost,
            'wasted_cost_total' => $wastedCost,
            'outsource_cost_total' => $outsourceCost,
            'inhouse_cost_total' => $inhouseCost,
            'invoices' => (clone $invoiceQuery)->orderByDesc('created_date')->orderBy('id')
                ->paginate($invoicesPerPage, ['*'], 'invoices_page', $invoicesPage)->withQueryString(),
            'wasted_materials' => (clone $wasteQuery)->orderByDesc('logged_at')->orderBy('id')
                ->paginate($wastedMaterialsPerPage, ['*'], 'wasted_materials_page', $wastedMaterialsPage)->withQueryString(),
        ];
    }

    private function scopeBranch(Builder $query, ?string $branchId): void
    {
        if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }
    }
}
