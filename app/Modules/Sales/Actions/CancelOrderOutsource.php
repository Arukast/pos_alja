<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CancelOrderOutsource
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Order $order, User $actor): Order
    {
        $updated = DB::transaction(function () use ($order, $actor): Order {
            $invoice = Invoice::query()
                ->whereKey($order->invoice_id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $invoice->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice pesanan ini sudah dibatalkan.',
                ]);
            }

            if (! (bool) $lockedOrder->is_outsourced
                || $lockedOrder->outsource_status !== 'at_vendor'
                || (int) $lockedOrder->status !== 1) {
                throw ValidationException::withMessages([
                    'status' => 'Pesanan ini tidak sedang dikirim ke makloon.',
                ]);
            }

            $statusBefore = (int) $lockedOrder->status;
            $restoredCost = Decimal::money(
                $lockedOrder->outsource_original_cost ?? $lockedOrder->cost
            );

            $lockedOrder->cost = (float) $restoredCost;
            $lockedOrder->profit = round(
                (float) $lockedOrder->subtotal - (float) $restoredCost,
                2
            );
            $lockedOrder->status = 0;
            $lockedOrder->is_outsourced = false;
            $lockedOrder->outsource_status = null;
            $lockedOrder->outsource_supplier_id = null;
            $lockedOrder->outsource_vendor_name = null;
            $lockedOrder->outsource_cost = null;
            $lockedOrder->outsource_original_cost = null;
            $lockedOrder->outsource_sent_at = null;
            $lockedOrder->outsource_received_at = null;
            $lockedOrder->outsource_notes = null;
            $lockedOrder->save();

            $this->recalculateInvoiceTotals($invoice);

            OrderStatusLog::create([
                'order_id' => $lockedOrder->id,
                'status' => 0,
                'user_id' => $actor->id,
                'user_name' => $actor->name,
                'notes' => 'Outsource cancelled',
            ]);

            $this->audit->record(
                $actor,
                'ORDER_OUTSOURCE_CANCEL',
                'Membatalkan makloon pesanan '.($lockedOrder->file_name ?? 'item pesanan'),
                $lockedOrder,
                [
                    'status_before' => $statusBefore,
                    'status_after' => 0,
                    'restored_cost' => $restoredCost,
                ],
                $invoice->branch_id,
            );

            return $lockedOrder;
        });

        $updated->load(['invoice', 'product', 'material']);
        SafeBroadcast::orderUpdated($updated->invoice?->branch_id, $actor);

        return $updated;
    }

    private function recalculateInvoiceTotals(Invoice $invoice): void
    {
        $totalCost = round((float) $invoice->orders()->sum('cost'), 2);
        $invoice->total_cost = $totalCost;
        $invoice->total_profit = round((float) $invoice->grand_total - $totalCost, 2);
        $invoice->save();
    }
}
