<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancels an invoice, forfeiting paid DP on customer fault or recording an
 * audited refund on shop fault. Unpaid invoices may still be cancelled after
 * production started, leaving consumed stock honest in the ledger.
 */
final class CancelInvoice
{
    private const FORFEIT_FORBIDDEN_MESSAGE =
        'DP tidak dapat dikembalikan jika pembatalan disebabkan oleh pelanggan.';

    private const DESIGN_GUARD_MESSAGE =
        'Desainer tidak dapat membatalkan invoice yang desainnya sudah disetujui atau sedang dikerjakan desainer lain.';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Invoice $invoice, array $data, User $actor): Invoice
    {
        $cancelled = DB::transaction(function () use ($invoice, $data, $actor): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $orders = $locked->orders()->lockForUpdate()->get();

            if ((int) $locked->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah dibatalkan.',
                ]);
            }

            if ((int) $locked->pickup_status !== 0
                || $orders->contains(static fn (Order $order): bool => (int) $order->pickup_status === 1)) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice yang sudah diambil sebagian atau seluruhnya tidak dapat dibatalkan.',
                ]);
            }

            $totalPaid = round((float) $locked->payments()->sum('amount'), 2);
            $reason = trim((string) ($data['reason'] ?? ''));

            if ($actor->role === 'designer') {
                if ((int) $locked->status !== 0 || $totalPaid > 0) {
                    throw ValidationException::withMessages([
                        'invoice' => 'Desainer hanya dapat membatalkan invoice yang belum dibayar.',
                    ]);
                }

                if ($orders->contains(
                    static fn (Order $order): bool => (int) $order->status !== 0
                        || (bool) $order->is_outsourced
                        || $order->design_approved_at !== null
                        || ((bool) $order->requires_design && (int) $order->design_status === 2)
                        || ($order->designer_id !== null && $order->designer_id !== $actor->id)
                )) {
                    throw ValidationException::withMessages([
                        'invoice' => self::DESIGN_GUARD_MESSAGE,
                    ]);
                }
            }

            $fault = is_string($data['fault'] ?? null) && $data['fault'] !== ''
                ? $data['fault']
                : null;
            $hasRefundAmount = array_key_exists('refund_amount', $data)
                && $data['refund_amount'] !== null
                && $data['refund_amount'] !== '';
            $hasRefundMethod = array_key_exists('refund_method', $data)
                && $data['refund_method'] !== null
                && $data['refund_method'] !== '';

            $forfeitedAmount = Decimal::money(0);
            $refundedAmount = Decimal::money(0);
            $refundMethod = null;
            $refund = null;

            if ($totalPaid <= 0) {
                if ($hasRefundAmount || $hasRefundMethod) {
                    throw ValidationException::withMessages(
                        $this->refundFieldErrors($hasRefundAmount, $hasRefundMethod)
                    );
                }
            } else {
                if (! in_array($fault, ['customer_fault', 'shop_fault'], true)) {
                    throw ValidationException::withMessages([
                        'fault' => 'Pilih pihak penyebab pembatalan untuk invoice yang sudah dibayar.',
                    ]);
                }

                if ($fault === 'customer_fault') {
                    if ($hasRefundAmount || $hasRefundMethod) {
                        throw ValidationException::withMessages(
                            $this->refundFieldErrors($hasRefundAmount, $hasRefundMethod)
                        );
                    }

                    $forfeitedAmount = Decimal::money($totalPaid);
                } else {
                    $method = is_string($data['refund_method'] ?? null)
                        ? trim($data['refund_method'])
                        : '';

                    if (! in_array($method, ['Cash', 'Transfer', 'QRIS'], true)) {
                        throw ValidationException::withMessages([
                            'refund_method' => 'Metode pengembalian dana wajib dipilih.',
                        ]);
                    }

                    $refundAmount = $hasRefundAmount
                        ? round((float) $data['refund_amount'], 2)
                        : $totalPaid;

                    if ($refundAmount <= 0
                        || Decimal::compare(
                            Decimal::money($refundAmount),
                            Decimal::money($totalPaid)
                        ) > 0) {
                        throw ValidationException::withMessages([
                            'refund_amount' => 'Jumlah pengembalian tidak boleh melebihi total pembayaran.',
                        ]);
                    }

                    $refundMethod = $method;
                    $refundedAmount = Decimal::money($refundAmount);
                    $forfeitedAmount = Decimal::money(max(0.0, $totalPaid - $refundAmount));

                    $refund = InvoiceRefund::create([
                        'invoice_id' => $locked->id,
                        'branch_id' => $locked->branch_id,
                        'user_id' => $actor->id,
                        'amount' => Decimal::money($refundAmount),
                        'refund_method' => $refundMethod,
                        'refunded_at' => now(),
                        'reason' => $reason,
                        'notes' => isset($data['refund_notes'])
                            ? (string) $data['refund_notes']
                            : null,
                    ]);
                }
            }

            $before = [
                'status' => $locked->status,
                'cancelled_at' => $locked->cancelled_at?->toIso8601String(),
                'orders' => $orders->map(static fn (Order $order): array => [
                    'id' => $order->id,
                    'status' => $order->status,
                ])->all(),
            ];

            $locked->status = 3;
            $locked->accounts_receivable = 0.0;
            $locked->cancelled_at = now();
            $locked->cancelled_by = $actor->id;
            $locked->cancel_reason = $reason;
            $locked->cancel_fault = $fault;
            $locked->forfeited_amount = $forfeitedAmount;
            $locked->refunded_amount = $refundedAmount;
            $locked->save();

            foreach ($orders as $order) {
                $order->status = 4;

                if ((bool) $order->is_outsourced && $order->outsource_status === 'at_vendor') {
                    $order->outsource_status = 'cancelled';
                }

                $order->save();
            }

            $this->audit->record(
                $actor,
                'CANCEL_INVOICE',
                'Membatalkan invoice '.$locked->invoice_number,
                $locked,
                [
                    'before' => $before,
                    'after' => [
                        'status' => $locked->status,
                        'cancelled_at' => $locked->cancelled_at?->toIso8601String(),
                        'cancel_reason' => $locked->cancel_reason,
                        'orders' => $orders->map(static fn (Order $order): array => [
                            'id' => $order->id,
                            'status' => $order->status,
                        ])->all(),
                    ],
                    'cancel_fault' => $locked->cancel_fault,
                    'forfeited_amount' => Decimal::money($locked->forfeited_amount),
                    'refunded_amount' => Decimal::money($locked->refunded_amount),
                    'refund_method' => $refund?->refund_method,
                    'refund_id' => $refund?->id,
                ],
                $locked->branch_id,
            );

            return $locked->load(['customer', 'branch', 'designer', 'orders.invoice', 'payments', 'refunds']);
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $actor);

        return $cancelled;
    }

    /**
     * @return array<string, string>
     */
    private function refundFieldErrors(bool $amountProvided, bool $methodProvided): array
    {
        $errors = [];

        if ($amountProvided) {
            $errors['refund_amount'] = self::FORFEIT_FORBIDDEN_MESSAGE;
        }

        if ($methodProvided) {
            $errors['refund_method'] = self::FORFEIT_FORBIDDEN_MESSAGE;
        }

        return $errors;
    }
}
