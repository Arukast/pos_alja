<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\InvoiceRefund;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final class GrossRevenueQuery
{
    /**
     * @return array{grand_total: float, cash_total: float, transfer_total: float, qris_total: float, refunds_total: float, payments: Collection<int, Payment>, refunds: Collection<int, InvoiceRefund>}
     */
    public function get(?string $branchId, string $startDate, string $endDate): array
    {
        $query = Payment::query()
            ->with(['invoice.customer', 'branch'])
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate);

        $this->scopeBranch($query, $branchId);

        $payments = (clone $query)->orderByDesc('created_at')->get();

        $refundQuery = InvoiceRefund::query()
            ->with(['invoice.customer', 'branch'])
            ->whereDate('refunded_at', '>=', $startDate)
            ->whereDate('refunded_at', '<=', $endDate);

        $this->scopeBranch($refundQuery, $branchId);

        $refunds = (clone $refundQuery)->orderByDesc('refunded_at')->get();

        $cash = (float) (clone $query)->where('payment_method', 'Cash')->sum('amount')
            - (float) (clone $refundQuery)->where('refund_method', 'Cash')->sum('amount');
        $transfer = (float) (clone $query)->where('payment_method', 'Transfer')->sum('amount')
            - (float) (clone $refundQuery)->where('refund_method', 'Transfer')->sum('amount');
        $qris = (float) (clone $query)->where('payment_method', 'QRIS')->sum('amount')
            - (float) (clone $refundQuery)->where('refund_method', 'QRIS')->sum('amount');
        $refundsTotal = (float) (clone $refundQuery)->sum('amount');

        return [
            'grand_total' => $cash + $transfer + $qris,
            'cash_total' => $cash,
            'transfer_total' => $transfer,
            'qris_total' => $qris,
            'refunds_total' => $refundsTotal,
            'payments' => $payments,
            'refunds' => $refunds,
        ];
    }

    /**
     * Paginated JSON path: totals stay full-scope, sections page with a
     * deterministic order (timestamp DESC, id ASC).
     *
     * @return array{grand_total: float, cash_total: float, transfer_total: float, qris_total: float, refunds_total: float, payments: LengthAwarePaginator<int, Payment>, refunds: LengthAwarePaginator<int, InvoiceRefund>}
     */
    public function paginated(
        ?string $branchId,
        string $startDate,
        string $endDate,
        int $paymentsPage,
        int $paymentsPerPage,
        int $refundsPage,
        int $refundsPerPage,
    ): array {
        $query = Payment::query()
            ->with(['invoice.customer', 'branch'])
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate);

        $this->scopeBranch($query, $branchId);

        $refundQuery = InvoiceRefund::query()
            ->with(['invoice.customer', 'branch'])
            ->whereDate('refunded_at', '>=', $startDate)
            ->whereDate('refunded_at', '<=', $endDate);

        $this->scopeBranch($refundQuery, $branchId);

        $cash = (float) (clone $query)->where('payment_method', 'Cash')->sum('amount')
            - (float) (clone $refundQuery)->where('refund_method', 'Cash')->sum('amount');
        $transfer = (float) (clone $query)->where('payment_method', 'Transfer')->sum('amount')
            - (float) (clone $refundQuery)->where('refund_method', 'Transfer')->sum('amount');
        $qris = (float) (clone $query)->where('payment_method', 'QRIS')->sum('amount')
            - (float) (clone $refundQuery)->where('refund_method', 'QRIS')->sum('amount');
        $refundsTotal = (float) (clone $refundQuery)->sum('amount');

        return [
            'grand_total' => $cash + $transfer + $qris,
            'cash_total' => $cash,
            'transfer_total' => $transfer,
            'qris_total' => $qris,
            'refunds_total' => $refundsTotal,
            'payments' => (clone $query)->orderByDesc('created_at')->orderBy('id')
                ->paginate($paymentsPerPage, ['*'], 'payments_page', $paymentsPage)->withQueryString(),
            'refunds' => (clone $refundQuery)->orderByDesc('refunded_at')->orderBy('id')
                ->paginate($refundsPerPage, ['*'], 'refunds_page', $refundsPage)->withQueryString(),
        ];
    }

    private function scopeBranch(Builder $query, ?string $branchId): void
    {
        if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }
    }
}
