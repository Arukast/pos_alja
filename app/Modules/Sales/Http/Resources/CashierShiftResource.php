<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use App\Models\CashierShift;
use App\Modules\Sales\Support\CashierShiftSummary;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin CashierShift */
final class CashierShiftResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $totals = $this->resolveTotals();

        return [
            'id' => $this->id,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null,
            'cashier' => $this->cashier ? [
                'id' => $this->cashier->id,
                'name' => $this->cashier->name,
            ] : null,
            'closed_by' => $this->closedByUser ? [
                'id' => $this->closedByUser->id,
                'name' => $this->closedByUser->name,
            ] : null,
            'status' => $this->status,
            'opened_at' => $this->opened_at->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'opening_cash' => Decimal::money($this->opening_cash),
            'cash_payments_total' => $totals['cash_payments_total'],
            'transfer_payments_total' => $totals['transfer_payments_total'],
            'qris_payments_total' => $totals['qris_payments_total'],
            'cash_expenses_total' => $totals['cash_expenses_total'],
            'cash_refunds_total' => $totals['cash_refunds_total'],
            'expected_cash' => $totals['expected_cash'],
            'counted_cash' => $this->counted_cash === null ? null : Decimal::money($this->counted_cash),
            'variance' => $this->variance === null ? null : Decimal::money($this->variance),
            'notes' => $this->notes,
        ];
    }

    /**
     * @return array{cash_payments_total: string, transfer_payments_total: string, qris_payments_total: string, cash_expenses_total: string, cash_refunds_total: string, expected_cash: string}
     */
    private function resolveTotals(): array
    {
        if ($this->status === 'open') {
            return app(CashierShiftSummary::class)->summarize(
                $this->branch_id,
                Carbon::parse($this->opened_at)->toDateTimeString(),
                now(),
                Decimal::money($this->opening_cash)
            );
        }

        return [
            'cash_payments_total' => Decimal::money($this->cash_payments_total),
            'transfer_payments_total' => Decimal::money($this->transfer_payments_total),
            'qris_payments_total' => Decimal::money($this->qris_payments_total),
            'cash_expenses_total' => Decimal::money($this->cash_expenses_total),
            'cash_refunds_total' => Decimal::money($this->cash_refunds_total),
            'expected_cash' => Decimal::money($this->expected_cash),
        ];
    }
}
