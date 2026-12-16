<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\Backup;
use App\Models\BackupSetting;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductQuantityDiscount;
use App\Models\StockLedger;
use App\Models\User;
use App\Modules\Catalog\Http\Resources\StockLedgerResource;
use App\Modules\Catalog\Queries\MaterialQueries;
use App\Modules\Production\Http\Resources\ProductionQueueResource;
use App\Modules\Production\Queries\ProductionQueue;
use App\Modules\Production\Queries\WasteByUnit;
use App\Modules\Sales\Http\Resources\ExpenseResource;
use App\Modules\Sales\Http\Resources\InvoiceResource;
use App\Support\Decimal;

final class DashboardQuery
{
    public function __construct(
        private readonly NetProfitQuery $netProfit,
        private readonly SparklineQuery $sparkline,
        private readonly LeaderboardQuery $leaderboard,
        private readonly ProductionQueue $productionQueue,
        private readonly WasteByUnit $wasteByUnit,
        private readonly MaterialQueries $materials,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(User $actor, string $period = 'daily', string $branchId = 'all'): array
    {
        return match ($actor->role) {
            'owner' => $this->owner($period, $branchId),
            'manager' => $this->manager($actor, $period),
            'cashier' => $this->cashier($actor),
            'designer' => $this->designer($actor),
            'production' => $this->production($actor),
            default => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function owner(string $period, string $branchId): array
    {
        $period = in_array($period, ['daily', 'weekly', 'monthly'], true) ? $period : 'daily';

        $range = $this->range($period);
        $finance = $this->netProfit->get($branchId, $range['start'], $range['end']);
        $orders = $this->orderSummary($branchId, $range['start'], $range['end']);

        return [
            'role' => 'owner',
            'period' => $period,
            'finance' => [
                'revenue' => Decimal::money($finance['revenue']),
                'cash_collected' => Decimal::money($finance['cash_collected']),
                'refunds_total' => Decimal::money($finance['refunds_total']),
                'total_cost' => Decimal::money($finance['total_hpp']),
                'net_profit' => Decimal::money($finance['net_profit']),
                'expenses' => Decimal::money($finance['expenses_total']),
                'receivables' => $this->receivables($branchId),
            ],
            'order_count' => $orders['order_count'],
            'production' => $orders['production'],
            'sparkline' => $this->sparkline->get($branchId, $period),
            ...$this->inventoryLowStock($branchId),
            'backup_alert' => $this->backupAlert(),
        ];
    }

    /**
     * @return array{
     *     backup_id: string,
     *     status: string,
     *     trigger: string,
     *     created_at: string|null,
     *     stale: bool,
     *     error: string|null
     * }|null
     */
    private function backupAlert(): ?array
    {
        $settings = BackupSetting::query()->first();

        $localEnabled = $settings instanceof BackupSetting
            ? (bool) $settings->local_enabled
            : (bool) config('backup.schedule.local.enabled');
        $remoteEnabled = $settings instanceof BackupSetting
            ? (bool) $settings->remote_enabled
            : (bool) config('backup.schedule.remote.enabled');

        if (! $localEnabled && ! $remoteEnabled) {
            return null;
        }

        $backup = Backup::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if (! $backup instanceof Backup) {
            return null;
        }

        $stale = false;

        if (in_array($backup->status, ['queued', 'running'], true)) {
            $anchor = $backup->started_at ?? $backup->created_at;
            $stale = $anchor !== null
                && $anchor->lt(now()->subMinutes((int) config('backup.stale_minutes', 30)));

            if (! $stale) {
                return null;
            }
        } elseif (! in_array($backup->status, ['failed', 'partial'], true)) {
            return null;
        }

        return [
            'backup_id' => $backup->id,
            'status' => $backup->status,
            'trigger' => $backup->trigger,
            'created_at' => $backup->created_at?->toIso8601String(),
            'stale' => $stale,
            'error' => $backup->error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function manager(User $actor, string $period): array
    {
        $period = in_array($period, ['daily', 'weekly', 'monthly'], true) ? $period : 'daily';
        $branchId = $actor->branch_id;
        $range = $this->range($period);

        $finance = $branchId === null
            ? ['revenue' => 0.0, 'cash_collected' => 0.0, 'refunds_total' => 0.0, 'expenses_total' => 0.0]
            : $this->netProfit->get($branchId, $range['start'], $range['end']);

        $orders = $branchId === null
            ? [
                'order_count' => 0,
                'production' => [
                    'queued' => 0,
                    'processing' => 0,
                    'completed' => 0,
                    'failed' => 0,
                    'outsourced_active' => 0,
                ],
            ]
            : $this->orderSummary($branchId, $range['start'], $range['end']);

        $counts = [
            'materials' => $this->materials->availableCount($actor, null),
            'staff' => $branchId === null ? 0 : User::query()
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->whereIn('role', ['cashier', 'designer', 'production'])
                ->count(),
            'product_quantity_discounts' => $branchId === null
                ? 0
                : ProductQuantityDiscount::query()
                    ->whereHas('product', static fn ($productQuery) => $productQuery->where('branch_id', $branchId))
                    ->count(),
        ];

        $stockLedgers = $branchId === null
            ? StockLedger::query()->whereRaw('1 = 0')->get()
            : StockLedger::query()
                ->with(['material', 'branch', 'user'])
                ->where('branch_id', $branchId)
                ->orderByDesc('logged_at')
                ->limit(8)
                ->get();

        $expenses = $branchId === null
            ? Expense::query()->whereRaw('1 = 0')->get()
            : Expense::query()
                ->notVoided()
                ->with(['branch', 'voidedByUser'])
                ->where('branch_id', $branchId)
                ->orderByDesc('incurred_at')
                ->limit(8)
                ->get();

        $leaders = array_slice($this->leaderboard->forManager($actor)['leaders'], 0, 3);

        return [
            'role' => 'manager',
            'period' => $period,
            'finance' => [
                'revenue' => Decimal::money($finance['revenue']),
                'cash_collected' => Decimal::money($finance['cash_collected']),
                'refunds_total' => Decimal::money($finance['refunds_total']),
                'expenses' => Decimal::money($finance['expenses_total']),
                'receivables' => $branchId === null ? '0.00' : $this->receivables($branchId),
            ],
            'order_count' => $orders['order_count'],
            'production' => $orders['production'],
            'counts' => $counts,
            'stock_ledgers' => StockLedgerResource::collection($stockLedgers),
            'expenses' => ExpenseResource::collection($expenses),
            'leaderboard' => $leaders,
            ...$this->inventoryLowStock($branchId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cashier(User $actor): array
    {
        $branchId = $actor->branch_id;

        $active = $branchId === null
            ? Invoice::query()->whereRaw('1 = 0')->get()
            : Invoice::query()
                ->with(['customer', 'branch'])
                ->where('branch_id', $branchId)
                ->whereIn('status', [0, 1])
                ->orderByDesc('created_at')
                ->limit(8)
                ->get();

        $pickup = $branchId === null
            ? Invoice::query()->whereRaw('1 = 0')->get()
            : Invoice::query()
                ->with(['customer', 'branch'])
                ->where('branch_id', $branchId)
                ->where('status', 2)
                ->whereIn('pickup_status', [0, 2])
                ->orderBy('payment_date')
                ->limit(8)
                ->get();

        $expenses = $branchId === null
            ? Expense::query()->whereRaw('1 = 0')->get()
            : Expense::query()
                ->notVoided()
                ->with(['branch', 'voidedByUser'])
                ->where('branch_id', $branchId)
                ->orderByDesc('incurred_at')
                ->limit(10)
                ->get();

        $stats = [
            'awaiting_checkout' => $branchId === null ? 0 : Invoice::query()
                ->where('branch_id', $branchId)
                ->where('status', 0)
                ->count(),
            'dp_collected_today' => $branchId === null ? '0.00' : Decimal::money(
                Payment::query()
                    ->where('branch_id', $branchId)
                    ->where('type', 'down_payment')
                    ->whereDate('created_at', now()->toDateString())
                    ->sum('amount')
            ),
            'settlements_today' => $branchId === null ? '0.00' : Decimal::money(
                Payment::query()
                    ->where('branch_id', $branchId)
                    ->where('type', 'settlement')
                    ->whereDate('created_at', now()->toDateString())
                    ->sum('amount')
            ),
            'expenses_today' => $branchId === null ? '0.00' : Decimal::money(
                Expense::query()
                    ->notVoided()
                    ->where('branch_id', $branchId)
                    ->whereDate('incurred_at', now()->toDateString())
                    ->sum('amount')
            ),
        ];

        return [
            'role' => 'cashier',
            'stats' => $stats,
            'billing_queue' => InvoiceResource::collection($active),
            'pickup_queue' => InvoiceResource::collection($pickup),
            'expenses' => ExpenseResource::collection($expenses),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function designer(User $actor): array
    {
        $branchId = $actor->branch_id;

        $todayQuery = Invoice::query()
            ->where('branch_id', $branchId)
            ->where('designer_id', $actor->id)
            ->whereIn('status', [0, 1, 2])
            ->whereDate('created_date', now()->toDateString());

        $recent = Invoice::query()
            ->with(['customer', 'branch'])
            ->where('branch_id', $branchId)
            ->where('designer_id', $actor->id)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        return [
            'role' => 'designer',
            'stats' => [
                'invoices_today' => (clone $todayQuery)->count(),
                'grand_total_today' => Decimal::money((clone $todayQuery)->sum('grand_total')),
            ],
            'recent_invoices' => InvoiceResource::collection($recent),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function production(User $actor): array
    {
        $branchId = $actor->branch_id;

        $orders = Order::query()
            ->where('orders.is_outsourced', false)
            ->whereHas(
                'invoice',
                fn ($query) => $query->where('status', '!=', 3)
            );

        if ($branchId === null) {
            $orders->whereRaw('1 = 0');
        } else {
            $orders->whereHas(
                'invoice',
                fn ($query) => $query->where('branch_id', $branchId)
            );
        }

        $clearedOrders = (clone $orders)
            ->whereHas('invoice', fn ($query) => $query->paymentClearedForProduction());

        return [
            'role' => 'production',
            'queued' => (clone $clearedOrders)
                ->where('status', 0)
                ->where(function ($query): void {
                    $query->where('requires_design', false)->orWhere('design_status', 2);
                })
                ->count(),
            'waiting_payment' => (clone $orders)
                ->where('status', 0)
                ->whereHas('invoice', fn ($query) => $query->waitingPaymentForProduction())
                ->count(),
            'waiting_design' => (clone $clearedOrders)
                ->where('status', 0)
                ->where('requires_design', true)
                ->where('design_status', '!=', 2)
                ->count(),
            'processing' => (clone $clearedOrders)->where('status', 1)->count(),
            'completed_today' => (clone $clearedOrders)
                ->where('status', 2)
                ->whereDate('updated_at', now()->toDateString())
                ->count(),
            'waste_today_by_unit' => $this->wasteByUnit->forBranch($branchId),
            'queue' => ProductionQueueResource::collection($this->productionQueue->paginate($actor, [])),
        ];
    }

    /**
     * @return array{
     *     low_stock_count: int,
     *     low_stock_items: list<array{
     *         material_id: string,
     *         material_name: string,
     *         unit: string,
     *         branch_id: string,
     *         branch_name: string,
     *         current_stock: string,
     *         min_stock: string
     *     }>
     * }
     */
    private function inventoryLowStock(?string $branchId): array
    {
        if ($branchId === null || $branchId === '') {
            return ['low_stock_count' => 0, 'low_stock_items' => []];
        }

        $query = MaterialBranchStock::query()
            ->join('materials', 'materials.id', '=', 'material_branch_stock.material_id')
            ->join('branches', 'branches.id', '=', 'material_branch_stock.branch_id')
            ->where('materials.is_active', true)
            ->whereNull('materials.deleted_at')
            ->where('material_branch_stock.is_active', true)
            ->where('branches.is_active', true)
            ->whereNull('branches.deleted_at')
            ->whereColumn('material_branch_stock.current_stock', '<=', 'material_branch_stock.min_stock')
            ->where(function ($query): void {
                $query->where('material_branch_stock.min_stock', '>', 0)
                    ->orWhere('material_branch_stock.current_stock', '<', 0);
            })
            ->select([
                'material_branch_stock.material_id',
                'materials.name as material_name',
                'materials.unit as unit',
                'material_branch_stock.branch_id',
                'branches.name as branch_name',
                'material_branch_stock.current_stock',
                'material_branch_stock.min_stock',
            ]);

        if ($branchId !== 'all') {
            $query->where('material_branch_stock.branch_id', $branchId);
        }

        $items = [];

        foreach ($query->get() as $record) {
            $row = $record->getAttributes();
            $unit = $row['unit'] ?? null;

            $items[] = [
                'material_id' => (string) ($row['material_id'] ?? ''),
                'material_name' => (string) ($row['material_name'] ?? ''),
                'unit' => is_string($unit) && $unit !== '' ? $unit : '-',
                'branch_id' => (string) ($row['branch_id'] ?? ''),
                'branch_name' => (string) ($row['branch_name'] ?? ''),
                'current_stock' => Decimal::money($row['current_stock'] ?? 0),
                'min_stock' => Decimal::money($row['min_stock'] ?? 0),
            ];
        }

        usort($items, static function (array $left, array $right): int {
            $difference = Decimal::compare(
                Decimal::subtract($left['current_stock'], $left['min_stock']),
                Decimal::subtract($right['current_stock'], $right['min_stock'])
            );

            return $difference
                ?: strcmp($left['material_name'], $right['material_name'])
                ?: strcmp($left['branch_name'], $right['branch_name'])
                ?: strcmp($left['material_id'], $right['material_id'])
                ?: strcmp($left['branch_id'], $right['branch_id']);
        });

        return [
            'low_stock_count' => count($items),
            'low_stock_items' => array_slice($items, 0, 5),
        ];
    }

    /**
     * @return array{start: string, end: string}
     */
    private function range(string $period): array
    {
        return match ($period) {
            'weekly' => [
                'start' => now()->startOfWeek()->toDateString(),
                'end' => now()->endOfWeek()->toDateString(),
            ],
            'monthly' => [
                'start' => now()->startOfMonth()->toDateString(),
                'end' => now()->endOfMonth()->toDateString(),
            ],
            default => [
                'start' => now()->toDateString(),
                'end' => now()->toDateString(),
            ],
        };
    }

    private function receivables(?string $branchId): string
    {
        $query = Invoice::query()->whereIn('status', [0, 1]);

        if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }

        return Decimal::money($query->sum('accounts_receivable'));
    }

    /**
     * @return array{order_count: int, production: array{queued: int, processing: int, completed: int, failed: int, outsourced_active: int}}
     */
    private function orderSummary(?string $branchId, string $startDate, string $endDate): array
    {
        // Both metrics mirror the production gate, so a zero effective minimum DP clears an unpaid invoice.
        $onClearedInvoicesInRange = function ($query) use ($branchId, $startDate, $endDate): void {
            $query->whereBetween('created_date', [$startDate, $endDate]);
            $query->paymentClearedForProduction();

            if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        };

        $allRows = Order::query()
            ->selectRaw('status, count(*) as total')
            ->whereHas('invoice', $onClearedInvoicesInRange)
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $rows = Order::query()
            ->selectRaw('status, count(*) as total')
            ->where('orders.is_outsourced', false)
            ->whereHas('invoice', $onClearedInvoicesInRange)
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $queued = Order::query()
            ->where('orders.is_outsourced', false)
            ->where('status', 0)
            ->where(function ($query): void {
                $query->where('requires_design', false)->orWhere('design_status', 2);
            })
            ->whereHas('invoice', $onClearedInvoicesInRange)
            ->count();

        $outsourcedActive = Order::query()
            ->where('orders.is_outsourced', true)
            ->where('orders.outsource_status', 'at_vendor')
            ->where('orders.status', '!=', 4)
            ->whereHas('invoice', function ($query) use ($branchId, $startDate, $endDate): void {
                $query->whereBetween('created_date', [$startDate, $endDate]);
                $query->where('status', '!=', 3);

                if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
                    $query->where('branch_id', $branchId);
                }
            })
            ->count();

        $processing = (int) ($rows[1] ?? 0);
        $completed = (int) ($rows[2] ?? 0);
        $failed = (int) ($rows[3] ?? 0);
        $orderCount = (int) ($allRows[0] ?? 0)
            + (int) ($allRows[1] ?? 0)
            + (int) ($allRows[2] ?? 0)
            + (int) ($allRows[3] ?? 0);

        return [
            'order_count' => $orderCount,
            'production' => [
                'queued' => $queued,
                'processing' => $processing,
                'completed' => $completed,
                'failed' => $failed,
                'outsourced_active' => $outsourcedActive,
            ],
        ];
    }
}
