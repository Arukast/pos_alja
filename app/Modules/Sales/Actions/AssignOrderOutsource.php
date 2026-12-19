<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AssignOrderOutsource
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

            if (! $invoice->isPaymentClearedForProduction()) {
                throw ValidationException::withMessages([
                    'invoice' => 'Pesanan belum memiliki DP atau pembayaran lunas.',
                ]);
            }

            if ((bool) $lockedOrder->requires_design && (int) $lockedOrder->design_status !== 2) {
                throw ValidationException::withMessages([
                    'design_status' => 'Desain belum disetujui customer.',
                ]);
            }

            if ((int) $lockedOrder->status !== 0 || (bool) $lockedOrder->is_outsourced) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya pesanan berstatus menunggu yang dapat dikirim ke makloon.',
                ]);
            }

            $supplierId = is_string($data['supplier_id'] ?? null) && $data['supplier_id'] !== ''
                ? $data['supplier_id']
                : null;
            $supplier = $supplierId !== null
                ? Supplier::query()->whereKey($supplierId)->first()
                : null;
            $vendorName = $supplier !== null
                ? $supplier->name
                : trim((string) ($data['vendor_name'] ?? ''));
            $outsourceCost = Decimal::money($data['outsource_cost']);
            $originalCost = Decimal::money($lockedOrder->cost);
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : null;
            $statusBefore = (int) $lockedOrder->status;

            $lockedOrder->is_outsourced = true;
            $lockedOrder->outsource_status = 'at_vendor';
            $lockedOrder->outsource_supplier_id = $supplier?->id;
            $lockedOrder->outsource_vendor_name = $vendorName;
            $lockedOrder->outsource_cost = $outsourceCost;
            $lockedOrder->outsource_original_cost = $originalCost;
            $lockedOrder->outsource_sent_at = now();
            $lockedOrder->outsource_notes = $notes;
            $lockedOrder->status = 1;
            $lockedOrder->cost = (float) $outsourceCost;
            $lockedOrder->profit = round(
                (float) $lockedOrder->subtotal - (float) $outsourceCost,
                2
            );
            $lockedOrder->save();

            $this->recalculateInvoiceTotals($invoice);

            OrderStatusLog::create([
                'order_id' => $lockedOrder->id,
                'status' => 1,
                'user_id' => $actor->id,
                'user_name' => $actor->name,
                'notes' => 'Outsource assigned',
            ]);

            $this->audit->record(
                $actor,
                'ORDER_OUTSOURCE',
                'Mengirim pesanan '.($lockedOrder->file_name ?? 'item pesanan').' ke makloon',
                $lockedOrder,
                [
                    'vendor_name' => $vendorName,
                    'supplier_id' => $supplier?->id,
                    'cost' => $outsourceCost,
                    'original_cost' => $originalCost,
                    'status_before' => $statusBefore,
                    'status_after' => 1,
                    'outsource_notes' => $notes,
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
