<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\CashierShift;
use App\Models\User;
use App\Modules\Sales\Support\CashierShiftSummary;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CloseCashierShift
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CashierShiftSummary $summary
    ) {}

    /**
     * @param  array{counted_cash: numeric, notes?: string|null}  $data
     */
    public function execute(CashierShift $shift, array $data, User $actor): CashierShift
    {
        $closed = DB::transaction(function () use ($shift, $data, $actor): CashierShift {
            $locked = CashierShift::query()
                ->whereKey($shift->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'open') {
                throw ValidationException::withMessages([
                    'status' => 'Shift kasir sudah ditutup.',
                ]);
            }

            $closedAt = now();
            $openingCash = Decimal::money($locked->opening_cash);
            $summary = $this->summary->summarize(
                $locked->branch_id,
                Carbon::parse($locked->opened_at)->toDateTimeString(),
                $closedAt,
                $openingCash
            );
            $countedCash = Decimal::money($data['counted_cash']);
            $variance = Decimal::subtract($countedCash, $summary['expected_cash']);
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : null;

            $locked->fill([
                'status' => 'closed',
                'closed_at' => $closedAt,
                'closed_by' => $actor->id,
                'cash_payments_total' => $summary['cash_payments_total'],
                'transfer_payments_total' => $summary['transfer_payments_total'],
                'qris_payments_total' => $summary['qris_payments_total'],
                'cash_expenses_total' => $summary['cash_expenses_total'],
                'cash_refunds_total' => $summary['cash_refunds_total'],
                'expected_cash' => $summary['expected_cash'],
                'counted_cash' => $countedCash,
                'variance' => $variance,
                'notes' => $notes,
            ]);
            $locked->save();

            $this->audit->record(
                $actor,
                'CASHIER_SHIFT_CLOSE',
                'Menutup shift kasir',
                $locked,
                [
                    'shift_id' => $locked->id,
                    'opening_cash' => $openingCash,
                    'cash_payments_total' => $summary['cash_payments_total'],
                    'transfer_payments_total' => $summary['transfer_payments_total'],
                    'qris_payments_total' => $summary['qris_payments_total'],
                    'cash_expenses_total' => $summary['cash_expenses_total'],
                    'cash_refunds_total' => $summary['cash_refunds_total'],
                    'expected_cash' => $summary['expected_cash'],
                    'counted_cash' => $countedCash,
                    'variance' => $variance,
                    'notes' => $notes,
                ],
                $locked->branch_id,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated($closed->branch_id, $actor);

        return $closed;
    }
}
