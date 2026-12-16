<?php

declare(strict_types=1);

namespace App\Modules\Sales\Support;

use App\Models\Expense;
use App\Models\InvoiceRefund;
use App\Models\Payment;
use App\Support\Decimal;
use App\Support\PaymentMethod;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

final class CashierShiftSummary
{
    /**
     * @return array{cash_payments_total: string, transfer_payments_total: string, qris_payments_total: string, cash_expenses_total: string, cash_refunds_total: string, expected_cash: string}
     */
    public function summarize(
        string $branchId,
        string $openedAt,
        CarbonInterface $windowEnd,
        string $openingCash
    ): array {
        $start = Carbon::parse($openedAt)->format('Y-m-d H:i:s');
        $end = $windowEnd->format('Y-m-d H:i:s');

        $cashPayments = Decimal::money(
            Payment::query()
                ->where('branch_id', $branchId)
                ->where('payment_method', PaymentMethod::CASH)
                ->where('created_at', '>=', $start)
                ->where('created_at', '<=', $end)
                ->sum('amount')
        );
        $transferPayments = Decimal::money(
            Payment::query()
                ->where('branch_id', $branchId)
                ->where('payment_method', 'Transfer')
                ->where('created_at', '>=', $start)
                ->where('created_at', '<=', $end)
                ->sum('amount')
        );
        $qrisPayments = Decimal::money(
            Payment::query()
                ->where('branch_id', $branchId)
                ->where('payment_method', 'QRIS')
                ->where('created_at', '>=', $start)
                ->where('created_at', '<=', $end)
                ->sum('amount')
        );
        $cashExpenses = Decimal::money(
            Expense::query()
                ->where('branch_id', $branchId)
                ->where('payment_method', PaymentMethod::CASH)
                ->notVoided()
                ->where('created_at', '>=', $start)
                ->where('created_at', '<=', $end)
                ->sum('amount')
        );
        $cashRefunds = Decimal::money(
            InvoiceRefund::query()
                ->where('branch_id', $branchId)
                ->where('refund_method', PaymentMethod::CASH)
                ->where('refunded_at', '>=', $start)
                ->where('refunded_at', '<=', $end)
                ->sum('amount')
        );

        $opening = Decimal::money($openingCash);
        $expectedCash = Decimal::subtract(
            Decimal::add($opening, $cashPayments),
            Decimal::add($cashExpenses, $cashRefunds)
        );

        return [
            'cash_payments_total' => $cashPayments,
            'transfer_payments_total' => $transferPayments,
            'qris_payments_total' => $qrisPayments,
            'cash_expenses_total' => $cashExpenses,
            'cash_refunds_total' => $cashRefunds,
            'expected_cash' => $expectedCash,
        ];
    }
}
