<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MarkInvoicePickedUp
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>|null  $orderIds
     */
    public function execute(
        Invoice $invoice,
        User $actor,
        ?string $pickupDate = null,
        ?array $orderIds = null
    ): Invoice {
        $updated = DB::transaction(function () use ($invoice, $actor, $pickupDate, $orderIds): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $orders = $locked->orders()->lockForUpdate()->get();

            if ((int) $locked->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah dibatalkan.',
                ]);
            }

            if ((int) $locked->status !== 2) {
                throw ValidationException::withMessages([
                    'invoice' => 'Hanya invoice yang sudah lunas yang dapat diambil.',
                ]);
            }

            if ((int) $locked->pickup_status === 1) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah ditandai diambil.',
                ]);
            }

            if ($orders->isEmpty()) {
                throw ValidationException::withMessages([
                    'invoice' => 'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.',
                ]);
            }

            $pickupStatusBefore = (int) $locked->pickup_status;
            $pickupDateBefore = $locked->pickup_date;
            $resolved = Carbon::parse($pickupDate ?? now())->timezone(config('app.timezone'));
            $pickupAt = $resolved->toDateTimeString();
            $isPartial = $orderIds !== null;

            if ($orderIds === null) {
                /** @var Collection<int, Order> $newlyPicked */
                $newlyPicked = $orders
                    ->filter(fn (Order $order): bool => (int) $order->pickup_status === 0)
                    ->values();

                if ($newlyPicked->contains(fn (Order $order): bool => (int) $order->status !== 2)) {
                    throw ValidationException::withMessages([
                        'invoice' => 'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.',
                    ]);
                }

                $finalPickup = true;
            } else {
                $ordersByLowerId = $orders->keyBy(
                    fn (Order $order): string => strtolower((string) $order->id)
                );
                $targets = [];

                foreach ($orderIds as $orderId) {
                    $order = $ordersByLowerId->get(strtolower((string) $orderId));

                    if (! $order instanceof Order) {
                        throw ValidationException::withMessages([
                            'invoice' => 'Item pesanan tidak ditemukan pada invoice ini.',
                        ]);
                    }

                    if ((int) $order->pickup_status !== 0) {
                        throw ValidationException::withMessages([
                            'invoice' => 'Item pesanan sudah diambil sebelumnya.',
                        ]);
                    }

                    if ((int) $order->status !== 2) {
                        throw ValidationException::withMessages([
                            'invoice' => 'Hanya item yang sudah selesai diproduksi yang dapat diambil.',
                        ]);
                    }

                    $targets[(string) $order->id] = $order;
                }

                $newlyPicked = collect(array_values($targets));
                $pickedIds = array_fill_keys(array_keys($targets), true);
                $finalPickup = $orders->every(
                    fn (Order $order): bool => (int) $order->pickup_status === 1
                        || isset($pickedIds[(string) $order->id])
                );
            }

            if ($finalPickup) {
                $locked->pickup_status = 1;
                $locked->pickup_date = $pickupAt;
                $locked->save();

                // Re-read the stored timestamp so the audit and orders share the database value.
                $locked->refresh();
                $pickupAt = $locked->pickup_date;
            } else {
                $locked->pickup_status = 2;
                $locked->pickup_date = null;
                $locked->save();
            }

            foreach ($newlyPicked as $order) {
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
                    'partial' => $isPartial,
                    'pickup_status_before' => $pickupStatusBefore,
                    'pickup_status_after' => (int) $locked->pickup_status,
                    'pickup_date_before' => $pickupDateBefore,
                    'pickup_date' => $pickupAt,
                    'order_ids' => $newlyPicked->pluck('id')->all(),
                ],
                $locked->branch_id,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $actor);

        return $updated->load(['customer', 'branch', 'designer', 'orders.invoice', 'payments']);
    }
}
