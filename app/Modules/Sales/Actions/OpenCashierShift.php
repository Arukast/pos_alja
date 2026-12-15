<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class OpenCashierShift
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{opening_cash: numeric}  $data
     */
    public function execute(array $data, User $actor): CashierShift
    {
        $branchId = $actor->branch_id;

        if ($branchId === null) {
            abort(403);
        }

        $shift = DB::transaction(function () use ($data, $actor, $branchId): CashierShift {
            Branch::query()
                ->whereKey($branchId)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = CashierShift::query()
                ->where('branch_id', $branchId)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                throw new HttpException(409, 'Shift kasir untuk cabang ini sudah dibuka.');
            }

            $openingCash = Decimal::money($data['opening_cash']);

            $shift = CashierShift::create([
                'branch_id' => $branchId,
                'cashier_id' => $actor->id,
                'status' => 'open',
                'opened_at' => now(),
                'opening_cash' => $openingCash,
                'cash_payments_total' => '0.00',
                'transfer_payments_total' => '0.00',
                'qris_payments_total' => '0.00',
                'cash_expenses_total' => '0.00',
                'cash_refunds_total' => '0.00',
                'expected_cash' => '0.00',
            ]);

            $this->audit->record(
                $actor,
                'CASHIER_SHIFT_OPEN',
                'Membuka shift kasir',
                $shift,
                [
                    'shift_id' => $shift->id,
                    'opening_cash' => $openingCash,
                ],
                $branchId,
            );

            return $shift;
        });

        SafeBroadcast::orderUpdated($branchId, $actor);

        return $shift;
    }
}
