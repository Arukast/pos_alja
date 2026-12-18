<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Order;
use App\Models\Payment;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Support\WasteCost;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;

final class NetProfitQuery
{
    /**
     * @return array{revenue: float, cash_collected: float, total_hpp: float, expenses_total: float, refunds_total: float, net_profit: float, margin_rate: float}
     */
    public function totals(?string $branchId, CarbonInterface $start, CarbonInterface $end): array
    {
        $wholeDays = $start->equalTo($start->copy()->startOfDay())
            && $end->equalTo($end->copy()->endOfDay());
        $refundsTotal = (float) $this->refundsInRange($branchId, $start, $end)->sum('amount');
        $cashCollected = (float) $this->paymentsInRange($branchId, $start, $end)->sum('amount') - $refundsTotal;

        return $this->buildTotals(
            (float) $this->invoicesInRange($branchId, $start, $end, $wholeDays)->sum('grand_total'),
            (float) $this->invoicesInRange($branchId, $start, $end, $wholeDays)->sum('total_cost'),
            WasteCost::sum(
                $this->wasteInRange($branchId, $start, $end)
                    ->with($this->wasteMaterialRelations($branchId))
                    ->get()
            ),
            $cashCollected,
            (float) $this->expensesInRange($branchId, $start, $end, $wholeDays)->sum('amount'),
            $refundsTotal,
        );
    }

    /**
     * @return array{revenue: float, cash_collected: float, total_hpp: float, invoice_cost_total: float, wasted_cost_total: float, outsource_cost_total: float, inhouse_cost_total: float, expenses_total: float, refunds_total: float, net_profit: float, margin_rate: float, invoices: Collection<int, Invoice>, wasted_materials: Collection<int, WastedMaterial>, expenses: Collection<int, Expense>}
     */
    public function get(?string $branchId, string $startDate, string $endDate): array
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->endOfDay();

        $invoices = $this->invoicesInRange($branchId, $start, $end, true)
            ->with(['customer', 'branch'])
            ->orderByDesc('created_date')
            ->get();

        $wastedMaterials = $this->wasteInRange($branchId, $start, $end)
            ->with(array_merge($this->wasteMaterialRelations($branchId), ['branch', 'operator']))
            ->orderByDesc('logged_at')
            ->get();

        $expenses = $this->expensesInRange($branchId, $start, $end, true)
            ->with(['branch', 'voidedByUser'])
            ->orderByDesc('incurred_at')
            ->get();

        $refundsTotal = (float) $this->refundsInRange($branchId, $start, $end)->sum('amount');
        $cashCollected = (float) $this->paymentsInRange($branchId, $start, $end)->sum('amount') - $refundsTotal;

        $invoiceCost = (float) $invoices->sum('total_cost');
        $wasteCost = WasteCost::sum($wastedMaterials);
        $outsourceCost = (float) Order::query()
            ->where('is_outsourced', true)
            ->where('status', '!=', 4)
            ->whereIn('invoice_id', $this->invoicesInRange($branchId, $start, $end, true)->select('id'))
            ->sum('cost');
        $inhouseCost = max(0.0, $invoiceCost - $outsourceCost);

        return [
            ...$this->buildTotals(
                (float) $invoices->sum('grand_total'),
                $invoiceCost,
                $wasteCost,
                $cashCollected,
                (float) $expenses->sum('amount'),
                $refundsTotal,
            ),
            'invoice_cost_total' => $invoiceCost,
            'wasted_cost_total' => $wasteCost,
            'outsource_cost_total' => $outsourceCost,
            'inhouse_cost_total' => $inhouseCost,
            'invoices' => $invoices,
            'wasted_materials' => $wastedMaterials,
            'expenses' => $expenses,
        ];
    }

    /**
     * Paginated JSON path: totals are full-scope aggregates computed
     * independently of the requested pages; sections page with
     * deterministic order (timestamp DESC, id ASC).
     *
     * @return array{revenue: float, cash_collected: float, total_hpp: float, invoice_cost_total: float, wasted_cost_total: float, outsource_cost_total: float, inhouse_cost_total: float, expenses_total: float, refunds_total: float, net_profit: float, margin_rate: float, invoices: LengthAwarePaginator<int, Invoice>, wasted_materials: LengthAwarePaginator<int, WastedMaterial>, expenses: LengthAwarePaginator<int, Expense>}
     */
    public function paginated(
        ?string $branchId,
        string $startDate,
        string $endDate,
        int $invoicesPage,
        int $invoicesPerPage,
        int $wastedMaterialsPage,
        int $wastedMaterialsPerPage,
        int $expensesPage,
        int $expensesPerPage,
    ): array {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->endOfDay();

        $invoiceQuery = $this->invoicesInRange($branchId, $start, $end, true);
        $wasteQuery = $this->wasteInRange($branchId, $start, $end);
        $expenseQuery = $this->expensesInRange($branchId, $start, $end, true);

        $revenue = (float) (clone $invoiceQuery)->sum('grand_total');
        $invoiceCost = (float) (clone $invoiceQuery)->sum('total_cost');
        $wasteCost = WasteCost::sum(
            (clone $wasteQuery)->with($this->wasteMaterialRelations($branchId))->get()
        );
        $expensesTotal = (float) (clone $expenseQuery)->sum('amount');

        $refundsTotal = (float) $this->refundsInRange($branchId, $start, $end)->sum('amount');
        $cashCollected = (float) $this->paymentsInRange($branchId, $start, $end)->sum('amount') - $refundsTotal;

        $outsourceCost = (float) Order::query()
            ->where('is_outsourced', true)
            ->where('status', '!=', 4)
            ->whereIn('invoice_id', (clone $invoiceQuery)->select('id'))
            ->sum('cost');
        $inhouseCost = max(0.0, $invoiceCost - $outsourceCost);

        return [
            ...$this->buildTotals($revenue, $invoiceCost, $wasteCost, $cashCollected, $expensesTotal, $refundsTotal),
            'invoice_cost_total' => $invoiceCost,
            'wasted_cost_total' => $wasteCost,
            'outsource_cost_total' => $outsourceCost,
            'inhouse_cost_total' => $inhouseCost,
            'invoices' => (clone $invoiceQuery)->with(['customer', 'branch'])
                ->orderByDesc('created_date')->orderBy('id')
                ->paginate($invoicesPerPage, ['*'], 'invoices_page', $invoicesPage)->withQueryString(),
            'wasted_materials' => (clone $wasteQuery)
                ->with(array_merge($this->wasteMaterialRelations($branchId), ['branch', 'operator']))
                ->orderByDesc('logged_at')->orderBy('id')
                ->paginate($wastedMaterialsPerPage, ['*'], 'wasted_materials_page', $wastedMaterialsPage)->withQueryString(),
            'expenses' => (clone $expenseQuery)->with(['branch', 'voidedByUser'])
                ->orderByDesc('incurred_at')->orderBy('id')
                ->paginate($expensesPerPage, ['*'], 'expenses_page', $expensesPage)->withQueryString(),
        ];
    }

    /**
     * @return array{revenue: float, cash_collected: float, total_hpp: float, expenses_total: float, refunds_total: float, net_profit: float, margin_rate: float}
     */
    private function buildTotals(
        float $revenue,
        float $invoiceCost,
        float $wasteCost,
        float $cashCollected,
        float $expensesTotal,
        float $refundsTotal = 0.0
    ): array {
        $totalHpp = $invoiceCost + $wasteCost;
        $netProfit = $revenue - $totalHpp - $expensesTotal;

        return [
            'revenue' => $revenue,
            'cash_collected' => $cashCollected,
            'total_hpp' => $totalHpp,
            'expenses_total' => $expensesTotal,
            'refunds_total' => $refundsTotal,
            'net_profit' => $netProfit,
            'margin_rate' => $revenue > 0 ? ($netProfit / $revenue) * 100 : 0.0,
        ];
    }

    /**
     * @return Builder<Invoice>
     */
    private function invoicesInRange(
        ?string $branchId,
        CarbonInterface $start,
        CarbonInterface $end,
        bool $wholeDays
    ): Builder {
        $query = Invoice::query()->whereIn('status', [0, 1, 2]);

        if ($wholeDays) {
            $query->whereBetween('created_date', [$start->toDateString(), $end->toDateString()]);
        } else {
            $query->whereBetween('created_date', [$start, $end]);
        }

        $this->scopeBranch($query, $branchId);

        return $query;
    }

    /**
     * @return Builder<WastedMaterial>
     */
    private function wasteInRange(?string $branchId, CarbonInterface $start, CarbonInterface $end): Builder
    {
        $query = WastedMaterial::query()->whereBetween('logged_at', [$start, $end]);

        $this->scopeBranch($query, $branchId);

        return $query;
    }

    /**
     * @return Builder<Payment>
     */
    private function paymentsInRange(?string $branchId, CarbonInterface $start, CarbonInterface $end): Builder
    {
        $query = Payment::query()->whereBetween('created_at', [$start, $end]);

        $this->scopeBranch($query, $branchId);

        return $query;
    }

    /**
     * @return Builder<InvoiceRefund>
     */
    private function refundsInRange(?string $branchId, CarbonInterface $start, CarbonInterface $end): Builder
    {
        $query = InvoiceRefund::query()->whereBetween('refunded_at', [$start, $end]);

        $this->scopeBranch($query, $branchId);

        return $query;
    }

    /**
     * @return Builder<Expense>
     */
    private function expensesInRange(
        ?string $branchId,
        CarbonInterface $start,
        CarbonInterface $end,
        bool $wholeDays
    ): Builder {
        $query = Expense::query()->notVoided();

        if ($wholeDays) {
            $query->whereDate('incurred_at', '>=', $start->toDateString())
                ->whereDate('incurred_at', '<=', $end->toDateString());
        } else {
            $query->whereBetween('incurred_at', [$start, $end]);
        }

        $this->scopeBranch($query, $branchId);

        return $query;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function wasteMaterialRelations(?string $branchId): array
    {
        $wasteBranchId = is_string($branchId) && $branchId !== '' && $branchId !== 'all'
            ? $branchId
            : null;

        return [
            'material',
            'material.branchStocks' => function (HasMany $query) use ($wasteBranchId): void {
                if ($wasteBranchId !== null) {
                    $query->where('branch_id', $wasteBranchId);
                }
            },
        ];
    }

    private function scopeBranch(Builder $query, ?string $branchId): void
    {
        if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }
    }
}
