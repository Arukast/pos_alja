<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\InvoiceRefund;
use App\Models\Payment;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Actions\ExportReport;
use App\Modules\Reporting\Http\Requests\BaseCostReportRequest;
use App\Modules\Reporting\Http\Requests\CashflowReportRequest;
use App\Modules\Reporting\Http\Requests\DashboardRequest;
use App\Modules\Reporting\Http\Requests\ExpenseReportRequest;
use App\Modules\Reporting\Http\Requests\ExportReportRequest;
use App\Modules\Reporting\Http\Requests\GrossRevenueReportRequest;
use App\Modules\Reporting\Http\Requests\LeaderboardRequest;
use App\Modules\Reporting\Http\Requests\NetProfitReportRequest;
use App\Modules\Reporting\Http\Requests\ReceivablesAgingRequest;
use App\Modules\Reporting\Http\Requests\WasteReportRequest;
use App\Modules\Reporting\Http\Resources\ReceivablesAgingInvoiceResource;
use App\Modules\Reporting\Http\Resources\WasteReportItemResource;
use App\Modules\Reporting\Queries\BaseCostQuery;
use App\Modules\Reporting\Queries\CashflowQuery;
use App\Modules\Reporting\Queries\ExpensesQuery;
use App\Modules\Reporting\Queries\GrossRevenueQuery;
use App\Modules\Reporting\Queries\LeaderboardQuery;
use App\Modules\Reporting\Queries\NetProfitQuery;
use App\Modules\Reporting\Queries\ReceivablesAgingQuery;
use App\Modules\Reporting\Queries\SparklineQuery;
use App\Modules\Reporting\Queries\WasteReportQuery;
use App\Modules\Reporting\Support\ReportPage;
use App\Modules\Reporting\Support\WasteCost;
use App\Modules\Sales\Http\Resources\ExpenseResource;
use App\Modules\Sales\Http\Resources\InvoiceResource;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ReportController extends Controller
{
    public function grossRevenue(
        GrossRevenueReportRequest $request,
        GrossRevenueQuery $query
    ): JsonResponse {
        [$startDate, $endDate] = $request->dateRange();
        $paymentsPagination = $request->sectionPagination('payments');
        $refundsPagination = $request->sectionPagination('refunds');
        $data = $query->paginated(
            $request->resolvedBranchId(),
            $startDate,
            $endDate,
            $paymentsPagination['page'],
            $paymentsPagination['per_page'],
            $refundsPagination['page'],
            $refundsPagination['per_page'],
        );

        $paymentsData = $data['payments']->getCollection()->map(fn (Payment $payment): array => [
            'id' => $payment->id,
            'invoice_number' => $payment->invoice?->invoice_number,
            'customer_name' => $payment->invoice?->customer?->name,
            'branch_name' => $payment->branch?->name,
            'payment_method' => $payment->payment_method,
            'amount' => Decimal::money($payment->amount),
            'created_at' => $payment->created_at,
        ])->values()->all();

        $refundsData = $data['refunds']->getCollection()->map(fn (InvoiceRefund $refund): array => [
            'id' => $refund->id,
            'invoice_number' => $refund->invoice?->invoice_number,
            'customer_name' => $refund->invoice?->customer?->name,
            'branch_name' => $refund->branch?->name,
            'refund_method' => $refund->refund_method,
            'amount' => Decimal::money($refund->amount),
            'reason' => $refund->reason,
            'refunded_at' => $refund->refunded_at,
        ])->values()->all();

        return response()->json([
            'grand_total' => Decimal::money($data['grand_total']),
            'cash_total' => Decimal::money($data['cash_total']),
            'transfer_total' => Decimal::money($data['transfer_total']),
            'qris_total' => Decimal::money($data['qris_total']),
            'refunds_total' => Decimal::money($data['refunds_total']),
            'payments' => ReportPage::fromPaginator($data['payments'], $paymentsData, $request, 'payments_page'),
            'refunds' => ReportPage::fromPaginator($data['refunds'], $refundsData, $request, 'refunds_page'),
        ]);
    }

    public function baseCost(BaseCostReportRequest $request, BaseCostQuery $query): JsonResponse
    {
        [$startDate, $endDate] = $request->dateRange();
        $invoicesPagination = $request->sectionPagination('invoices');
        $wastedPagination = $request->sectionPagination('wasted_materials');
        $data = $query->paginated(
            $request->resolvedBranchId(),
            $startDate,
            $endDate,
            $invoicesPagination['page'],
            $invoicesPagination['per_page'],
            $wastedPagination['page'],
            $wastedPagination['per_page'],
        );

        /** @var array{data?: array<int, mixed>} $invoiceResourceData */
        $invoiceResourceData = InvoiceResource::collection($data['invoices'])->response($request)->getData(true);

        return response()->json([
            'total_hpp' => Decimal::money($data['total_hpp']),
            'invoice_cost_total' => Decimal::money($data['invoice_cost_total']),
            'wasted_cost_total' => Decimal::money($data['wasted_cost_total']),
            'outsource_cost_total' => Decimal::money($data['outsource_cost_total']),
            'inhouse_cost_total' => Decimal::money($data['inhouse_cost_total']),
            'invoices' => ReportPage::fromPaginator($data['invoices'], $invoiceResourceData['data'] ?? [], $request, 'invoices_page'),
            'wasted_materials' => ReportPage::fromPaginator(
                $data['wasted_materials'],
                $this->wastePayload($data['wasted_materials']->getCollection()),
                $request,
                'wasted_materials_page',
            ),
        ]);
    }

    public function netProfit(NetProfitReportRequest $request, NetProfitQuery $query): JsonResponse
    {
        [$startDate, $endDate] = $request->dateRange();
        $invoicesPagination = $request->sectionPagination('invoices');
        $wastedPagination = $request->sectionPagination('wasted_materials');
        $expensesPagination = $request->sectionPagination('expenses');
        $data = $query->paginated(
            $request->resolvedBranchId(),
            $startDate,
            $endDate,
            $invoicesPagination['page'],
            $invoicesPagination['per_page'],
            $wastedPagination['page'],
            $wastedPagination['per_page'],
            $expensesPagination['page'],
            $expensesPagination['per_page'],
        );

        /** @var array{data?: array<int, mixed>} $invoiceResourceData */
        $invoiceResourceData = InvoiceResource::collection($data['invoices'])->response($request)->getData(true);
        /** @var array{data?: array<int, mixed>} $expenseResourceData */
        $expenseResourceData = ExpenseResource::collection($data['expenses'])->response($request)->getData(true);

        return response()->json([
            'net_profit' => Decimal::money($data['net_profit']),
            'revenue' => Decimal::money($data['revenue']),
            'cash_collected' => Decimal::money($data['cash_collected']),
            'total_hpp' => Decimal::money($data['total_hpp']),
            'invoice_cost_total' => Decimal::money($data['invoice_cost_total']),
            'wasted_cost_total' => Decimal::money($data['wasted_cost_total']),
            'outsource_cost_total' => Decimal::money($data['outsource_cost_total']),
            'inhouse_cost_total' => Decimal::money($data['inhouse_cost_total']),
            'expenses_total' => Decimal::money($data['expenses_total']),
            'refunds_total' => Decimal::money($data['refunds_total']),
            'margin_rate' => round($data['margin_rate'], 2),
            'invoices' => ReportPage::fromPaginator($data['invoices'], $invoiceResourceData['data'] ?? [], $request, 'invoices_page'),
            'wasted_materials' => ReportPage::fromPaginator(
                $data['wasted_materials'],
                $this->wastePayload($data['wasted_materials']->getCollection()),
                $request,
                'wasted_materials_page',
            ),
            'expenses' => ReportPage::fromPaginator($data['expenses'], $expenseResourceData['data'] ?? [], $request, 'expenses_page'),
        ]);
    }

    public function expenses(ExpenseReportRequest $request, ExpensesQuery $query): JsonResponse
    {
        [$startDate, $endDate] = $request->dateRange();
        $pagination = $request->sectionPagination('expenses');
        $data = $query->paginated(
            $request->resolvedBranchId(),
            $startDate,
            $endDate,
            $request->expenseFilters(),
            $pagination['page'],
            $pagination['per_page'],
        );

        /** @var array{data?: array<int, mixed>} $expenseResourceData */
        $expenseResourceData = ExpenseResource::collection($data['expenses'])->response($request)->getData(true);

        return response()->json([
            'expenses_total' => Decimal::money($data['expenses_total']),
            'by_category' => collect($data['by_category'])
                ->map(fn (float $total): string => Decimal::money($total))
                ->all(),
            'by_payment_method' => collect($data['by_payment_method'])
                ->map(fn (float $total): string => Decimal::money($total))
                ->all(),
            'expenses' => ReportPage::fromPaginator($data['expenses'], $expenseResourceData['data'] ?? [], $request, 'expenses_page'),
        ]);
    }

    public function cashflow(CashflowReportRequest $request, CashflowQuery $query): JsonResponse
    {
        [$startDate, $endDate] = $request->dateRange();
        $pagination = $request->sectionPagination('entries');
        $data = $query->paginated(
            $request->resolvedBranchId(),
            $startDate,
            $endDate,
            $pagination['page'],
            $pagination['per_page'],
        );

        return response()->json([
            'total_in' => Decimal::money($data['total_in']),
            'total_out' => Decimal::money($data['total_out']),
            'net_cashflow' => Decimal::money($data['net_cashflow']),
            'payments_total' => Decimal::money($data['payments_total']),
            'refunds_total' => Decimal::money($data['refunds_total']),
            'expenses_total' => Decimal::money($data['expenses_total']),
            'direct_purchases_total' => Decimal::money($data['direct_purchases_total']),
            'supplier_payments_total' => Decimal::money($data['supplier_payments_total']),
            'by_method' => collect($data['by_method'])
                ->map(fn (array $method): array => [
                    'in' => Decimal::money($method['in']),
                    'out' => Decimal::money($method['out']),
                    'net' => Decimal::money($method['net']),
                    'refunds' => Decimal::money($method['refunds']),
                    'expenses' => Decimal::money($method['expenses']),
                    'purchases' => Decimal::money($method['purchases']),
                ])
                ->all(),
            'entries' => ReportPage::fromSlice(
                collect($data['entries'])
                    ->map(fn (array $entry): array => [
                        'date' => $entry['date'],
                        'branch_name' => $entry['branch_name'],
                        'direction' => $entry['direction'],
                        'category' => $entry['category'],
                        'reference' => $entry['reference'],
                        'description' => $entry['description'],
                        'payment_method' => $entry['payment_method'],
                        'amount' => Decimal::money($entry['amount']),
                    ])
                    ->values()
                    ->all(),
                $data['entries_total'],
                $pagination['page'],
                $pagination['per_page'],
                $request,
                'entries_page',
            ),
        ]);
    }

    public function receivablesAging(
        ReceivablesAgingRequest $request,
        ReceivablesAgingQuery $query
    ): JsonResponse {
        $filters = array_merge($request->filters(), [
            'sort' => $request->sortColumn(),
            'direction' => $request->sortDirection(),
        ]);
        $page = max(1, (int) $request->query('page', 1));

        $data = $query->get(
            $request->resolvedBranchId(),
            $filters,
            $request->perPage(),
            $page
        );

        /** @var LengthAwarePaginator $paginator */
        $paginator = $data['invoices'];

        $summary = $data['summary'];
        $buckets = [];

        foreach ($summary['buckets'] as $bucket => $stats) {
            $buckets[$bucket] = [
                'count' => (int) $stats['count'],
                'total' => Decimal::money($stats['total']),
            ];
        }

        return response()->json([
            'as_of' => $data['as_of'],
            'summary' => [
                'total_receivable' => Decimal::money($summary['total_receivable']),
                'invoice_count' => (int) $summary['invoice_count'],
                'overdue_count' => (int) $summary['overdue_count'],
                'overdue_total' => Decimal::money($summary['overdue_total']),
                'buckets' => $buckets,
            ],
            'by_customer' => array_map(
                static fn (array $row): array => [
                    ...$row,
                    'total_receivable' => Decimal::money($row['total_receivable']),
                ],
                $data['by_customer']
            ),
            'invoices' => ReceivablesAgingInvoiceResource::collection($paginator)
                ->response($request)
                ->getData(true),
        ]);
    }

    public function waste(WasteReportRequest $request, WasteReportQuery $query): JsonResponse
    {
        $filters = array_merge($request->wasteFilters(), [
            'sort' => $request->sortColumn(),
            'direction' => $request->sortDirection(),
        ]);
        $page = max(1, (int) $request->query('page', 1));
        [$startDate, $endDate] = $request->dateRange();

        $data = $query->get(
            $request->resolvedBranchId(),
            $startDate,
            $endDate,
            $filters,
            $request->perPage(),
            $page
        );

        $summary = $data['summary'];

        return response()->json([
            'summary' => [
                'total_waste_cost' => Decimal::money($summary['total_waste_cost']),
                'total_records' => (int) $summary['total_records'],
                'total_quantity_by_unit' => $summary['total_quantity_by_unit'],
            ],
            'by_material' => array_map(
                static fn (array $row): array => [
                    ...$row,
                    'total_cost' => Decimal::money($row['total_cost']),
                ],
                $data['by_material']
            ),
            'items' => WasteReportItemResource::collection($data['items'])
                ->response($request)
                ->getData(true),
        ]);
    }

    public function sparkline(DashboardRequest $request, SparklineQuery $query): JsonResponse
    {
        Gate::authorize('viewOwnerReports');

        return response()->json(
            $query->get($request->resolvedBranchId(), $request->period())
        );
    }

    public function leaderboard(LeaderboardRequest $request, LeaderboardQuery $query): JsonResponse
    {
        Gate::authorize('viewLeaderboard');

        $pagination = $request->pagination();
        [$startDate, $endDate] = $request->dateRange();
        $data = $query->paginated(
            $request->resolvedBranchId(),
            $startDate,
            $endDate,
            $pagination['page'],
            $pagination['per_page'],
        );

        return response()->json([
            'leaders' => ReportPage::fromSlice(
                $data['leaders'],
                $data['total'],
                $pagination['page'],
                $pagination['per_page'],
                $request,
                'page',
            ),
        ]);
    }

    public function export(
        ExportReportRequest $request,
        ExportReport $export
    ): StreamedResponse|Response {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $reportType = $request->reportType();
        $startDate = '';
        $endDate = '';

        if ($reportType !== 'receivables-aging') {
            [$startDate, $endDate] = $request->dateRange();
        }

        return $export->execute(
            $actor,
            $reportType,
            $request->exportFormat(),
            $request->period(),
            $request->resolvedBranchId(),
            $startDate,
            $endDate,
            $request->reportFilters(),
        );
    }

    /**
     * @param  Collection<int, WastedMaterial>  $wastedMaterials
     * @return array<int, array<string, mixed>>
     */
    private function wastePayload(Collection $wastedMaterials): array
    {
        return $wastedMaterials->map(function (WastedMaterial $waste): array {
            $wastedCost = WasteCost::for($waste);
            $quantity = (float) $waste->quantity;

            return [
                'id' => $waste->id,
                'branch_name' => $waste->branch?->name,
                'material' => $waste->material ? [
                    'id' => $waste->material->id,
                    'name' => $waste->material->name,
                    'unit' => $waste->material->unit,
                    'cost' => Decimal::money($quantity > 0 ? $wastedCost / $quantity : 0.0),
                ] : null,
                'quantity' => $waste->quantity,
                'wasted_cost' => Decimal::money($wastedCost),
                'logged_at' => $waste->logged_at,
                'operator' => $waste->operator?->name,
            ];
        })->values()->all();
    }
}
