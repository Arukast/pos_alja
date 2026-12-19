<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use App\Models\Invoice;
use App\Support\BranchReceiptSettings;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Invoice */
final class InvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $request->user()?->role;
        $showCost = in_array($role, ['owner', 'manager'], true);
        $showDp = in_array($role, ['owner', 'manager', 'cashier'], true);
        $showCancelMoney = in_array($role, ['owner', 'manager', 'cashier'], true);

        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
                'address' => $this->branch->address,
                'phone' => $this->branch->phone,
                'receipt_settings' => BranchReceiptSettings::receipt($this->branch->settings),
            ] : null,
            'customer' => $this->customer ? [
                'id' => $this->customer->id,
                'name' => $this->customer->name,
                'phone' => $this->customer->phone,
                'address' => $this->customer->address,
                'institution' => $this->institution ?? $this->customer->institution,
                'email' => $this->customer->email,
                'type' => $this->customer->type,
            ] : null,
            'designer' => $this->designer ? [
                'id' => $this->designer->id,
                'name' => $this->designer->name,
            ] : null,
            'created_date' => $this->created_date,
            'deadline' => $this->deadline,
            'status' => $this->status,
            'pickup_status' => $this->pickup_status,
            'pickup_date' => $this->pickup_date,
            'follow_up' => (bool) $this->follow_up,
            'follow_up_note' => $this->follow_up_note,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'source' => $this->source,
            'priority' => (int) $this->priority,
            'priority_fee_type' => $this->priority_fee_type,
            'priority_fee_value' => Decimal::money($this->priority_fee_value),
            'priority_fee' => Decimal::money($this->priority_fee),
            'delivery_method' => $this->delivery_method ?? 'pickup',
            'delivery_fee' => Decimal::money($this->delivery_fee ?? 0),
            'delivery_address' => $this->delivery_address,
            'delivery_courier' => $this->delivery_courier,
            'delivery_tracking_number' => $this->delivery_tracking_number,
            'discount' => Decimal::money($this->discount),
            'dp_amount' => Decimal::money($this->dp_amount),
            'accounts_receivable' => Decimal::money($this->accounts_receivable),
            'grand_total' => Decimal::money($this->grand_total),
            'total_cost' => $this->when($showCost, fn (): string => Decimal::money($this->total_cost)),
            'total_profit' => $this->when($showCost, fn (): string => Decimal::money($this->total_profit)),
            'orders' => OrderResource::collection($this->whenLoaded('orders')),
            'payments' => PaymentResource::collection($this->whenLoaded('payments')),
            'effective_min_dp_percent' => $this->when(
                $showDp,
                fn (): string => Decimal::money($this->effectiveMinDpPercent())
            ),
            'min_dp_override_percent' => $this->when(
                $showDp,
                fn (): ?string => $this->min_dp_override_percent === null
                    ? null
                    : Decimal::money($this->min_dp_override_percent)
            ),
            'min_dp_override_reason' => $this->when($showDp, fn (): ?string => $this->min_dp_override_reason),
            'cancel_fault' => $this->when($showCancelMoney, fn (): ?string => $this->cancel_fault),
            'forfeited_amount' => $this->when(
                $showCancelMoney,
                fn (): string => Decimal::money($this->forfeited_amount)
            ),
            'refunded_amount' => $this->when(
                $showCancelMoney,
                fn (): string => Decimal::money($this->refunded_amount)
            ),
            'refunds' => $this->when(
                $showCancelMoney && $this->relationLoaded('refunds'),
                fn (): array => $this->refunds->map(static fn ($refund): array => [
                    'id' => $refund->id,
                    'amount' => Decimal::money($refund->amount),
                    'refund_method' => $refund->refund_method,
                    'refunded_at' => $refund->refunded_at->toIso8601String(),
                    'reason' => $refund->reason,
                    'notes' => $refund->notes,
                ])->all()
            ),
        ];
    }
}
