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

final class ReceiveOrderOutsource
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Order $order, array $data, User $actor): Order
    {
        $updated = DB::transaction(function () use ($order, $data, $actor): Order {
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
            $costBefore = Decimal::money($lockedOrder->cost);
            $hasActualCost = array_key_exists('actual_cost', $data)
                && $data['actual_cost'] !== null
                && $data['actual_cost'] !== '';

            if ($hasActualCost) {
                $actualCost = Decimal::money($data['actual_cost']);
                $lockedOrder->outsource_cost = $actualCost;
                $lockedOrder->cost = (float) $actualCost;
                $lockedOrder->profit = round(
                    (float) $lockedOrder->subtotal - (float) $actualCost,
                    2
                );
            }

            if (array_key_exists('notes', $data)
                && is_string($data['notes'])
                && trim($data['notes']) !== '') {
                $lockedOrder->outsource_notes = trim($data['notes']);
            }

            $lockedOrder->outsource_status = 'received';
            $lockedOrder->outsource_received_at = now();
            $lockedOrder->status = 2;
            $lockedOrder->save();

            if ($hasActualCost) {
                $this->recalculateInvoiceTotals($invoice);
            }

            OrderStatusLog::create([
                'order_id' => $lockedOrder->id,
                'status' => 2,
                'user_id' => $actor->id,
                'user_name' => $actor->name,
                'notes' => 'Outsource received',
            ]);

            $this->audit->record(
                $actor,
                'ORDER_OUTSOURCE_RECEIVE',
                'Menerima pesanan '.($lockedOrder->file_name ?? 'item pesanan').' dari makloon',
                $lockedOrder,
                [
                    'cost_before' => $costBefore,
                    'cost_after' => Decimal::money($lockedOrder->cost),
                    'actual_cost' => $hasActualCost ? Decimal::money($data['actual_cost']) : null,
                    'status_before' => $statusBefore,
                    'status_after' => 2,
                    'outsource_notes' => $lockedOrder->outsource_notes,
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
