<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SettleInvoice
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{payment_method: string, cash_received?: numeric}  $data
     */
    public function execute(Invoice $invoice, array $data, User $cashier): ?Payment
    {
        $payment = DB::transaction(function () use ($invoice, $data, $cashier): ?Payment {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah dibatalkan.',
                ]);
            }

            if ($locked->status === 2) {
                throw ValidationException::withMessages([
                    'amount' => 'Invoice ini sudah lunas.',
                ]);
            }

            $statusBefore = $locked->status;
            $receivableBefore = Decimal::money($locked->accounts_receivable);

            $amount = round((float) $locked->accounts_receivable, 2);

            if (! isset($data['cash_received'])) {
                throw ValidationException::withMessages([
                    'cash_received' => 'Uang diterima wajib diisi.',
                ]);
            }

            $cashReceivedAmount = round((float) $data['cash_received'], 2);

            if ($cashReceivedAmount + 0.001 < $amount) {
                throw ValidationException::withMessages([
                    'cash_received' => 'Uang diterima kurang dari jumlah pelunasan.',
                ]);
            }

            $cashReceived = $data['payment_method'] === 'Cash'
                ? Decimal::money($data['cash_received'])
                : Decimal::money($amount);

            $payment = null;

            if ($amount > 0) {
                $payment = Payment::create([
                    'branch_id' => $locked->branch_id,
                    'invoice_id' => $locked->id,
                    'user_id' => $cashier->id,
                    'amount' => $amount,
                    'cash_received' => $cashReceived,
                    'payment_method' => $data['payment_method'],
                    'type' => 'settlement',
                    'cashier_name' => $cashier->name,
                ]);
            }

            $locked->recalculatePayments();

            $this->audit->record(
                $cashier,
                AuditLogger::PAYMENT,
                'Melunasi invoice '.$locked->invoice_number,
                $payment ?? $locked,
                [
                    'invoice_id' => $locked->id,
                    'amount' => Decimal::money($amount),
                    'method' => $data['payment_method'],
                    'status_before' => $statusBefore,
                    'status_after' => $locked->status,
                    'receivable_before' => $receivableBefore,
                    'receivable_after' => Decimal::money($locked->accounts_receivable),
                ],
                $locked->branch_id,
            );

            return $payment;
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $cashier);

        return $payment;
    }
}
