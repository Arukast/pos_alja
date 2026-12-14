<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sets or clears the audited per-invoice minimum DP override.
 *
 * Commercial authorization only: a Cashier still collects the payment, and the
 * override stops applying once the invoice has any payment or production started.
 */
final class OverrideInvoiceDp
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{min_dp_percent?: numeric|null, reason?: string|null}  $data
     */
    public function execute(Invoice $invoice, array $data, User $actor): Invoice
    {
        $updated = DB::transaction(function () use ($invoice, $data, $actor): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $orders = $locked->orders()->lockForUpdate()->get();

            if ($locked->status !== 0 || $locked->payments()->exists()) {
                throw ValidationException::withMessages([
                    'invoice' => 'Minimal DP hanya dapat diatur pada invoice yang belum dibayar.',
                ]);
            }

            $percent = $data['min_dp_percent'] ?? null;
            $effectiveBefore = $locked->effectiveMinDpPercent();
            $effectiveAfter = $percent === null
                ? (float) ($locked->branch->min_dp_percent ?? 70.0)
                : (float) $percent;

            if ($effectiveAfter > 0
                && $orders->contains(static fn (Order $order): bool => $order->status !== 0)) {
                throw ValidationException::withMessages([
                    'invoice' => 'Minimal DP tidak dapat dinaikkan setelah produksi dimulai.',
                ]);
            }

            $overrideBefore = $locked->min_dp_override_percent === null
                ? null
                : Decimal::money($locked->min_dp_override_percent);

            $locked->min_dp_override_percent = $percent === null ? null : (float) $percent;
            $locked->min_dp_override_reason = $percent === null ? null : (string) ($data['reason'] ?? '');
            $locked->min_dp_override_by = $percent === null ? null : $actor->id;
            $locked->save();

            $this->audit->record(
                $actor,
                'DP_OVERRIDE',
                ($percent === null ? 'Menghapus' : 'Mengatur')
                    .' minimal DP invoice '.$locked->invoice_number
                    .($percent === null ? '' : ' menjadi '.Decimal::money($effectiveAfter).'%'),
                $locked,
                [
                    'before' => [
                        'min_dp_override_percent' => $overrideBefore,
                        'effective_min_dp_percent' => Decimal::money($effectiveBefore),
                    ],
                    'after' => [
                        'min_dp_override_percent' => $locked->min_dp_override_percent === null
                            ? null
                            : Decimal::money($locked->min_dp_override_percent),
                        'effective_min_dp_percent' => Decimal::money($effectiveAfter),
                        'min_dp_override_reason' => $locked->min_dp_override_reason,
                    ],
                ],
                $locked->branch_id,
            );

            return $locked->load(['customer', 'branch', 'designer', 'orders', 'payments']);
        });

        SafeBroadcast::orderUpdated($invoice->branch_id, $actor);

        return $updated;
    }
}
