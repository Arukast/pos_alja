<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\Expense;
use App\Models\InvoiceRefund;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Support\PaymentMethod;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

final class CashflowQuery
{
    /**
     * @return array{
     *     payments_total: float,
     *     refunds_total: float,
     *     expenses_total: float,
     *     direct_purchases_total: float,
     *     supplier_payments_total: float,
     *     total_in: float,
     *     total_out: float,
     *     net_cashflow: float,
     *     by_method: array<string, array{in: float, out: float, net: float, refunds: float, expenses: float, purchases: float}>,
     *     entries: list<array{date: string, branch_name: string, direction: string, category: string, reference: string, description: string, payment_method: string, amount: float}>,
     *     truncated: bool
     * }
     */
    public function get(?string $branchId, string $startDate, string $endDate, int $entryLimit = 500): array
    {
        $paymentQuery = Payment::query()
            ->with(['invoice.customer', 'branch'])
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate);

        $this->scopeBranch($paymentQuery, $branchId);

        $payments = $paymentQuery->get();

        $refundQuery = InvoiceRefund::query()
            ->with(['invoice', 'branch'])
            ->whereDate('refunded_at', '>=', $startDate)
            ->whereDate('refunded_at', '<=', $endDate);

        $this->scopeBranch($refundQuery, $branchId);

        $refunds = $refundQuery->get();

        $expenseQuery = Expense::query()
            ->with('branch')
            ->notVoided()
            ->whereDate('incurred_at', '>=', $startDate)
            ->whereDate('incurred_at', '<=', $endDate);

        $this->scopeBranch($expenseQuery, $branchId);

        $expenses = $expenseQuery->get();

        $purchaseQuery = Purchase::query()
            ->with('branch')
            ->whereNull('voided_at')
            ->whereIn('payment_method', PaymentMethod::VALUES)
            ->whereDate('purchased_at', '>=', $startDate)
            ->whereDate('purchased_at', '<=', $endDate);

        $this->scopeBranch($purchaseQuery, $branchId);

        $purchases = $purchaseQuery->get();

        $supplierPaymentQuery = PurchasePayment::query()
            ->with(['branch', 'purchase'])
            ->whereDate('paid_at', '>=', $startDate)
            ->whereDate('paid_at', '<=', $endDate)
            ->whereHas('purchase', static function ($query): void {
                $query->whereNull('voided_at');
            });

        $this->scopeBranch($supplierPaymentQuery, $branchId);

        $supplierPayments = $supplierPaymentQuery->get();

        $paymentsTotal = (float) $payments->sum('amount');
        $refundsTotal = (float) $refunds->sum('amount');
        $expensesTotal = (float) $expenses->sum('amount');
        $directPurchasesTotal = (float) $purchases->sum('total_amount');
        $supplierPaymentsTotal = (float) $supplierPayments->sum('amount');

        $totalIn = $paymentsTotal;
        $totalOut = $refundsTotal + $expensesTotal + $directPurchasesTotal + $supplierPaymentsTotal;

        $byMethod = [];

        foreach (PaymentMethod::VALUES as $method) {
            $methodIn = (float) $payments->where('payment_method', $method)->sum('amount');
            $methodRefunds = (float) $refunds->where('refund_method', $method)->sum('amount');
            $methodExpenses = (float) $expenses->where('payment_method', $method)->sum('amount');
            $methodDirectPurchases = (float) $purchases->where('payment_method', $method)->sum('total_amount');
            $methodSupplierPayments = (float) $supplierPayments->where('payment_method', $method)->sum('amount');
            $methodPurchases = $methodDirectPurchases + $methodSupplierPayments;
            $methodOut = $methodRefunds + $methodExpenses + $methodPurchases;

            $byMethod[$method] = [
                'in' => $methodIn,
                'out' => $methodOut,
                'net' => $methodIn - $methodOut,
                'refunds' => $methodRefunds,
                'expenses' => $methodExpenses,
                'purchases' => $methodPurchases,
            ];
        }

        $entries = [];

        foreach ($payments as $payment) {
            $invoice = $payment->invoice;

            $entries[] = $this->buildEntry(
                $this->asCarbon($payment->created_at),
                (string) $payment->id,
                (string) ($payment->branch->name ?? ''),
                'in',
                'payment',
                (string) ($invoice->invoice_number ?? ''),
                (string) ($invoice->customer->name ?? 'Pembayaran pelanggan'),
                (string) $payment->payment_method,
                (float) $payment->amount,
            );
        }

        foreach ($refunds as $refund) {
            $entries[] = $this->buildEntry(
                $this->asCarbon($refund->refunded_at),
                (string) $refund->id,
                (string) ($refund->branch->name ?? ''),
                'out',
                'refund',
                (string) ($refund->invoice->invoice_number ?? ''),
                (string) ($refund->reason ?? 'Pengembalian dana'),
                (string) $refund->refund_method,
                (float) $refund->amount,
            );
        }

        foreach ($expenses as $expense) {
            $entries[] = $this->buildEntry(
                $this->asCarbon($expense->incurred_at),
                (string) $expense->id,
                (string) ($expense->branch->name ?? ''),
                'out',
                'expense',
                (string) $expense->category,
                (string) ($expense->description ?? $expense->category),
                (string) $expense->payment_method,
                (float) $expense->amount,
            );
        }

        foreach ($purchases as $purchase) {
            $entries[] = $this->buildEntry(
                $this->asCarbon($purchase->purchased_at),
                (string) $purchase->id,
                (string) ($purchase->branch->name ?? ''),
                'out',
                'purchase',
                (string) ($purchase->invoice_number ?? $purchase->supplier ?? ''),
                (string) ($purchase->supplier ?? 'Pembelian bahan'),
                (string) $purchase->payment_method,
                (float) $purchase->total_amount,
            );
        }

        foreach ($supplierPayments as $supplierPayment) {
            $parentPurchase = $supplierPayment->purchase;

            $entries[] = $this->buildEntry(
                $this->asCarbon($supplierPayment->paid_at),
                (string) $supplierPayment->id,
                (string) ($supplierPayment->branch->name ?? ''),
                'out',
                'supplier_payment',
                (string) ($parentPurchase->invoice_number ?? $parentPurchase->supplier ?? $supplierPayment->reference_number ?? ''),
                (string) ($parentPurchase->supplier ?? 'Pembayaran pemasok'),
                (string) $supplierPayment->payment_method,
                (float) $supplierPayment->amount,
            );
        }

        usort($entries, static function (array $left, array $right): int {
            $timestampComparison = $right['_timestamp'] <=> $left['_timestamp'];

            return $timestampComparison !== 0
                ? $timestampComparison
                : strcmp($left['_id'], $right['_id']);
        });

        $truncated = count($entries) > $entryLimit;

        $entries = array_map(static function (array $entry): array {
            unset($entry['_timestamp'], $entry['_id']);

            return $entry;
        }, array_slice($entries, 0, max(0, $entryLimit)));

        return [
            'payments_total' => $paymentsTotal,
            'refunds_total' => $refundsTotal,
            'expenses_total' => $expensesTotal,
            'direct_purchases_total' => $directPurchasesTotal,
            'supplier_payments_total' => $supplierPaymentsTotal,
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            'net_cashflow' => $totalIn - $totalOut,
            'by_method' => $byMethod,
            'entries' => $entries,
            'truncated' => $truncated,
        ];
    }

    /**
     * Paginated JSON path: entries are merged and deterministically
     * sorted (timestamp DESC, id ASC) over the full scope, then sliced
     * for the requested page. Totals/by_method stay full-scope and no
     * JSON entry cap applies (the export 50,000 cap lives in get()).
     *
     * @return array{
     *     payments_total: float,
     *     refunds_total: float,
     *     expenses_total: float,
     *     direct_purchases_total: float,
     *     supplier_payments_total: float,
     *     total_in: float,
     *     total_out: float,
     *     net_cashflow: float,
     *     by_method: array<string, array{in: float, out: float, net: float, refunds: float, expenses: float, purchases: float}>,
     *     entries: list<array{date: string, branch_name: string, direction: string, category: string, reference: string, description: string, payment_method: string, amount: float}>,
     *     entries_total: int
     * }
     */
    public function paginated(?string $branchId, string $startDate, string $endDate, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $data = $this->get($branchId, $startDate, $endDate, PHP_INT_MAX);
        $entries = $data['entries'];

        return [
            'payments_total' => $data['payments_total'],
            'refunds_total' => $data['refunds_total'],
            'expenses_total' => $data['expenses_total'],
            'direct_purchases_total' => $data['direct_purchases_total'],
            'supplier_payments_total' => $data['supplier_payments_total'],
            'total_in' => $data['total_in'],
            'total_out' => $data['total_out'],
            'net_cashflow' => $data['net_cashflow'],
            'by_method' => $data['by_method'],
            'entries' => array_slice($entries, ($page - 1) * $perPage, $perPage),
            'entries_total' => count($entries),
        ];
    }

    /**
     * @return array{
     *     date: string,
     *     branch_name: string,
     *     direction: string,
     *     category: string,
     *     reference: string,
     *     description: string,
     *     payment_method: string,
     *     amount: float,
     *     _timestamp: float,
     *     _id: string
     * }
     */
    private function buildEntry(
        Carbon $timestamp,
        string $id,
        string $branchName,
        string $direction,
        string $category,
        string $reference,
        string $description,
        string $paymentMethod,
        float $amount,
    ): array {
        return [
            'date' => $timestamp->toIso8601String(),
            'branch_name' => $branchName,
            'direction' => $direction,
            'category' => $category,
            'reference' => $reference,
            'description' => $description,
            'payment_method' => $paymentMethod,
            'amount' => $amount,
            '_timestamp' => (float) $timestamp->format('U.u'),
            '_id' => $id,
        ];
    }

    private function asCarbon(mixed $value): Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        return Carbon::parse(is_string($value) ? $value : now());
    }

    private function scopeBranch(Builder $query, ?string $branchId): void
    {
        if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }
    }
}
