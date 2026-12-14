<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MarkInvoicePickedUp
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Invoice $invoice, User $actor, ?string $pickup_date = null): Invoice
    {
        $updated = DB::transaction(function () use ($invoice, $actor, $pickup_date): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah dibatalkan.',
                ]);
            }

            if ($locked->status !== 2) {
                throw ValidationException::withMessages([
                    'invoice' => 'Hanya invoice yang sudah lunas yang dapat diambil.',
                ]);
            }

            if ($locked->pickup_status !== 0) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah ditandai diambil.',
                ]);
            }

            $orders = $locked->orders()->lockForUpdate()->get();

            if ($orders->isEmpty() || $orders->contains(fn (Order $order): bool => (int) $order->status !== 2)) {
                throw ValidationException::withMessages([
                    'invoice' => 'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.',
                ]);
            }

            $pickupStatusBefore = $locked->pickup_status;
            $pickupDateBefore = $locked->pickup_date;
            $resolved = Carbon::parse($pickup_date ?? now())->timezone(config('app.timezone'));

            $locked->pickup_status = 1;
            $locked->pickup_date = $resolved->toDateTimeString();
            $locked->save();

            // Re-read the stored timestamp so the audit and orders share the database value.
            $locked->refresh();
            $pickupAt = $locked->pickup_date;

            foreach ($orders as $order) {
                /** @var Order $order */
                $order->pickup_status = 1;
                $order->pickup_date = $pickupAt;
                $order->save();
            }

            $this->audit->record(
                $actor,
                'PICKUP',
                'Menandai invoice '.$locked->invoice_number.' sudah diambil',
                $locked,
                [
                    'pickup_status_before' => $pickupStatusBefore,
                    'pickup_status_after' => $locked->pickup_status,
                    'pickup_date_before' => $pickupDateBefore,
                    'pickup_date' => $pickupAt,
                    'order_ids' => $orders->pluck('id')->all(),
                ],
                $locked->branch_id,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $actor);

        return $updated->load(['customer', 'branch', 'designer', 'orders', 'payments']);
    }
}
