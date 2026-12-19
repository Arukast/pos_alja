<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Customer;
use App\Models\Invoice;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final class CustomerSummaryQuery
{
    /**
     * @return array{
     *     summary: array{
     *         invoice_count: int,
     *         cancelled_count: int,
     *         total_spent: string,
     *         total_paid: string,
     *         outstanding_receivable: string,
     *         last_order_date: string|null
     *     },
     *     recent_invoices: LengthAwarePaginator
     * }
     */
    public function get(
        Customer $customer,
        string $scopeBranchId,
        int $page = 1,
        int $perPage = 10
    ): array {
        $base = Invoice::query()
            ->where('customer_id', $customer->id)
            ->when(
                $scopeBranchId !== 'all',
                fn (Builder $query) => $query->where('branch_id', $scopeBranchId)
            );

        $aggregate = (clone $base)
            ->whereIn('status', [0, 1, 2])
            ->selectRaw(
                'COUNT(*) as invoice_count, '
                .'COALESCE(SUM(grand_total), 0) as total_spent, '
                .'COALESCE(SUM(grand_total - accounts_receivable), 0) as total_paid, '
                .'COALESCE(SUM(accounts_receivable), 0) as outstanding_receivable, '
                .'MAX(created_date) as last_order_date'
            )
            ->first();

        $totals = $aggregate instanceof Invoice ? $aggregate->getAttributes() : [];
        $rawLastOrderDate = $totals['last_order_date'] ?? null;
        $lastOrderDate = is_string($rawLastOrderDate) && $rawLastOrderDate !== ''
            ? Carbon::parse($rawLastOrderDate)->toDateString()
            : null;

        $cancelledCount = (clone $base)->where('status', 3)->count();

        $recentInvoices = (clone $base)
            ->with(['branch', 'customer', 'designer'])
            ->orderByDesc('created_date')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'summary' => [
                'invoice_count' => (int) ($totals['invoice_count'] ?? 0),
                'cancelled_count' => $cancelledCount,
                'total_spent' => Decimal::money($totals['total_spent'] ?? 0),
                'total_paid' => Decimal::money($totals['total_paid'] ?? 0),
                'outstanding_receivable' => Decimal::money($totals['outstanding_receivable'] ?? 0),
                'last_order_date' => $lastOrderDate,
            ],
            'recent_invoices' => $recentInvoices,
        ];
    }
}
