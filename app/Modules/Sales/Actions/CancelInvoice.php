<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Cancels an unpaid invoice before any order enters production. */
final class CancelInvoice
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Invoice $invoice, string $reason, User $actor): Invoice
    {
        $cancelled = DB::transaction(function () use ($invoice, $reason, $actor): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $orders = $locked->orders()->lockForUpdate()->get();

            if ($locked->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah dibatalkan.',
                ]);
            }

            if ($locked->status !== 0) {
                throw ValidationException::withMessages([
                    'invoice' => 'Hanya invoice yang belum dibayar yang dapat dibatalkan.',
                ]);
            }

            if ($locked->payments()->exists()) {
                throw ValidationException::withMessages([
                    'invoice' => 'Hanya invoice yang belum dibayar yang dapat dibatalkan.',
                ]);
            }

            if ($orders->contains(static fn (Order $order): bool => $order->status !== 0)) {
                throw ValidationException::withMessages([
                    'invoice' => 'Pesanan sudah diproses dan tidak dapat dibatalkan.',
                ]);
            }

            if ($actor->role === 'designer' && $orders->contains(
                static fn (Order $order): bool => $order->design_approved_at !== null
                    || ((bool) $order->requires_design && (int) $order->design_status === 2)
                    || ($order->designer_id !== null && $order->designer_id !== $actor->id)
            )) {
                throw ValidationException::withMessages([
                    'invoice' => 'Desainer tidak dapat membatalkan invoice yang desainnya sudah disetujui atau sedang dikerjakan desainer lain.',
                ]);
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
            $locked->cancelled_at = now();
            $locked->cancelled_by = $actor->id;
            $locked->cancel_reason = $reason;
            $locked->save();

            foreach ($orders as $order) {
                $order->status = 4;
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
                ],
                $locked->branch_id,
            );

            return $locked->load(['customer', 'branch', 'designer', 'orders', 'payments']);
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $actor);

        return $cancelled;
    }
}
