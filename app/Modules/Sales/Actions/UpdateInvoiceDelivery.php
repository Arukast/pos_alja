<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Updates non-money delivery logistics without touching invoice totals or fees. */
final class UpdateInvoiceDelivery
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{delivery_method?: string|null, delivery_address?: string|null, delivery_courier?: string|null, delivery_tracking_number?: string|null}  $data
     */
    public function execute(Invoice $invoice, array $data, User $actor): Invoice
    {
        $updated = DB::transaction(function () use ($invoice, $data, $actor): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah dibatalkan.',
                ]);
            }

            $storedMethod = (string) ($locked->delivery_method ?: 'pickup');
            $method = array_key_exists('delivery_method', $data) && is_string($data['delivery_method'])
                ? $data['delivery_method']
                : $storedMethod;

            $effectiveCourier = array_key_exists('delivery_courier', $data)
                ? $this->normalizeOptionalText($data['delivery_courier'])
                : $this->normalizeOptionalText($locked->delivery_courier);
            $effectiveTracking = array_key_exists('delivery_tracking_number', $data)
                ? $this->normalizeOptionalText($data['delivery_tracking_number'])
                : $this->normalizeOptionalText($locked->delivery_tracking_number);
            $effectiveAddress = array_key_exists('delivery_address', $data)
                ? $this->normalizeOptionalText($data['delivery_address'])
                : $this->normalizeOptionalText($locked->delivery_address);

            if ($method === 'pickup') {
                $errors = [];
                $submittedCourier = array_key_exists('delivery_courier', $data)
                    ? $this->normalizeOptionalText($data['delivery_courier'])
                    : null;
                $submittedTracking = array_key_exists('delivery_tracking_number', $data)
                    ? $this->normalizeOptionalText($data['delivery_tracking_number'])
                    : null;

                if ($submittedCourier !== null) {
                    $errors['delivery_courier'] = 'Kurir dan nomor resi tidak dapat diisi untuk metode pengambilan.';
                }

                if ($submittedTracking !== null) {
                    $errors['delivery_tracking_number'] = 'Kurir dan nomor resi tidak dapat diisi untuk metode pengambilan.';
                }

                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }

                $address = null;
                $courier = null;
                $tracking = null;
            } else {
                $address = $effectiveAddress;
                $courier = $effectiveCourier;
                $tracking = $effectiveTracking;
            }

            $before = [
                'delivery_method' => $storedMethod,
                'delivery_address' => $locked->delivery_address,
                'delivery_courier' => $locked->delivery_courier,
                'delivery_tracking_number' => $locked->delivery_tracking_number,
            ];

            $locked->delivery_method = $method;
            $locked->delivery_address = $address;
            $locked->delivery_courier = $courier;
            $locked->delivery_tracking_number = $tracking;
            $locked->save();

            $this->audit->record(
                $actor,
                'INVOICE_DELIVERY',
                'Memperbarui pengiriman invoice '.$locked->invoice_number,
                $locked,
                [
                    'before' => $before,
                    'after' => [
                        'delivery_method' => $locked->delivery_method,
                        'delivery_address' => $locked->delivery_address,
                        'delivery_courier' => $locked->delivery_courier,
                        'delivery_tracking_number' => $locked->delivery_tracking_number,
                    ],
                ],
                $locked->branch_id,
            );

            return $locked->load(['customer', 'branch', 'designer', 'orders.invoice', 'payments', 'refunds']);
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $actor);

        return $updated;
    }

    private function normalizeOptionalText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
