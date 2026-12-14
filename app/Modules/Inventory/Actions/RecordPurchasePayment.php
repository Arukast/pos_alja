<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordPurchasePayment
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{payment: PurchasePayment, purchase: Purchase}
     */
    public function execute(Purchase $purchase, array $data, User $actor): array
    {
        /** @var array{payment: PurchasePayment, purchase: Purchase} $result */
        $result = DB::transaction(function () use ($purchase, $data, $actor): array {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($locked->voided_at !== null) {
                throw ValidationException::withMessages([
                    'purchase' => 'Pembelian sudah dibatalkan.',
                ]);
            }

            if ($locked->payment_method !== 'Tempo') {
                throw ValidationException::withMessages([
                    'payment_method' => 'Pembayaran hutang hanya untuk pembelian tempo.',
                ]);
            }

            if ($locked->payment_status === 'paid') {
                throw ValidationException::withMessages([
                    'payment_status' => 'Pembelian sudah lunas.',
                ]);
            }

            $paidBefore = Decimal::money($locked->paid_amount);
            $statusBefore = (string) $locked->payment_status;
            $netTotal = Decimal::max('0.00', Decimal::subtract(
                Decimal::money($locked->total_amount),
                Decimal::money($locked->returned_amount),
            ));
            $remaining = Decimal::max('0.00', Decimal::subtract($netTotal, $paidBefore));
            $amount = Decimal::money($data['amount']);

            if (Decimal::compare($amount, $remaining) > 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Jumlah pembayaran melebihi sisa hutang pembelian.',
                ]);
            }

            $paidAtInput = $data['paid_at'] ?? null;
            $paidAt = is_string($paidAtInput) && $paidAtInput !== ''
                ? Carbon::parse($paidAtInput)->toDateString()
                : now()->toDateString();
            $paymentMethod = (string) $data['payment_method'];
            $referenceNumber = is_string($data['reference_number'] ?? null)
                ? $data['reference_number']
                : null;
            $notes = is_string($data['notes'] ?? null) ? $data['notes'] : null;

            $payment = PurchasePayment::create([
                'purchase_id' => $locked->id,
                'branch_id' => $locked->branch_id,
                'user_id' => $actor->id,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'paid_at' => $paidAt,
                'reference_number' => $referenceNumber,
                'notes' => $notes,
            ]);

            $paidAfter = Decimal::add($paidBefore, $amount);
            $remainingAfter = Decimal::max('0.00', Decimal::subtract($netTotal, $paidAfter));
            $statusAfter = Decimal::compare($remainingAfter, '0.00') <= 0 ? 'paid' : 'partial';

            $locked->paid_amount = $paidAfter;
            $locked->payment_status = $statusAfter;
            $locked->save();

            $this->audit->record(
                $actor,
                'PURCHASE_PAYMENT',
                'Mencatat pembayaran pembelian',
                $payment,
                [
                    'purchase_id' => $locked->id,
                    'amount' => $amount,
                    'payment_method' => $paymentMethod,
                    'paid_at' => $paidAt,
                    'reference_number' => $referenceNumber,
                    'notes' => $notes,
                    'paid_amount_before' => $paidBefore,
                    'paid_amount_after' => $paidAfter,
                    'payment_status_before' => $statusBefore,
                    'payment_status_after' => $statusAfter,
                ],
                $locked->branch_id,
            );

            return ['payment' => $payment, 'purchase' => $locked];
        });

        SafeBroadcast::orderUpdated($result['purchase']->branch_id, $actor);

        return [
            'payment' => $result['payment']->load('user'),
            'purchase' => $result['purchase']->load(['branch', 'user', 'items.material']),
        ];
    }
}
