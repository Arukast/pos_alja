<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replaces the invoice manual discount with an audited Owner/Manager amount.
 *
 * The discount is a total amount over the current item subtotal, so the same
 * action also adjusts or clears an earlier discount before settlement.
 */
final class ApplyInvoiceDiscount
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{discount: numeric, reason: string}  $data
     */
    public function execute(Invoice $invoice, array $data, User $actor): Invoice
    {
        $updated = DB::transaction(function () use ($invoice, $data, $actor): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $orders = $locked->orders()->lockForUpdate()->get();

            if ($locked->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah dibatalkan.',
                ]);
            }

            if ($locked->status === 2) {
                throw ValidationException::withMessages([
                    'invoice' => 'Diskon hanya dapat diatur pada invoice yang belum lunas.',
                ]);
            }

            $itemsSubtotal = round((float) $orders->sum('subtotal'), 2);
            $discountCap = round($itemsSubtotal + (float) $locked->priority_fee, 2);
            $discount = round((float) $data['discount'], 2);

            if ($discount > $discountCap) {
                throw ValidationException::withMessages([
                    'discount' => 'Diskon tidak boleh melebihi subtotal pesanan.',
                ]);
            }

            $deliveryFee = round((float) ($locked->delivery_fee ?? 0), 2);
            $newGrandTotal = round($discountCap + $deliveryFee - $discount, 2);
            $totalPaid = round((float) $locked->payments()->sum('amount'), 2);

            if ($newGrandTotal < $totalPaid) {
                throw ValidationException::withMessages([
                    'invoice' => 'Total setelah diskon tidak boleh lebih kecil dari pembayaran yang sudah diterima.',
                ]);
            }

            $before = [
                'discount' => Decimal::money($locked->discount),
                'grand_total' => Decimal::money($locked->grand_total),
                'total_profit' => Decimal::money($locked->total_profit),
                'accounts_receivable' => Decimal::money($locked->accounts_receivable),
            ];

            $locked->discount = $discount;
            $locked->grand_total = $newGrandTotal;
            $locked->total_profit = round($newGrandTotal - (float) $locked->total_cost, 2);
            $locked->save();

            $locked->recalculatePayments();

            $this->audit->record(
                $actor,
                'INVOICE_DISCOUNT',
                'Mengatur diskon invoice '.$locked->invoice_number
                    .' menjadi '.Decimal::money($discount),
                $locked,
                [
                    'before' => $before,
                    'after' => [
                        'discount' => Decimal::money($locked->discount),
                        'grand_total' => Decimal::money($locked->grand_total),
                        'total_profit' => Decimal::money($locked->total_profit),
                        'accounts_receivable' => Decimal::money($locked->accounts_receivable),
                        'reason' => (string) $data['reason'],
                    ],
                ],
                $locked->branch_id,
            );

            return $locked->load(['customer', 'branch', 'designer', 'orders.invoice', 'payments']);
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $actor);

        return $updated;
    }
}
