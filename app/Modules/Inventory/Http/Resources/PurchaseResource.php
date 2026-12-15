<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Resources;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Purchase */
final class PurchaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null,
            'user' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ] : null,
            'purchased_at' => $this->purchased_at->toDateString(),
            'supplier_id' => $this->supplier_id,
            'supplier' => $this->supplier,
            'invoice_number' => $this->invoice_number,
            'payment_method' => $this->payment_method,
            'payment_status' => $this->payment_status,
            'paid_amount' => Decimal::money($this->paid_amount),
            'returned_amount' => Decimal::money($this->returned_amount),
            'due_date' => $this->due_date?->toDateString(),
            'voided_at' => $this->voided_at?->toIso8601String(),
            'voided_by' => $this->voided_by !== null && $this->voidedByUser !== null ? [
                'id' => $this->voidedByUser->id,
                'name' => $this->voidedByUser->name,
            ] : null,
            'void_reason' => $this->void_reason,
            'total_amount' => Decimal::money($this->total_amount),
            'notes' => $this->notes,
            'items' => $this->items
                ->map(fn (PurchaseItem $item): array => [
                    'id' => $item->id,
                    'material' => $item->material ? [
                        'id' => $item->material->id,
                        'name' => $item->material->name,
                        'unit' => $item->material->unit,
                    ] : null,
                    'quantity' => Decimal::money($item->quantity),
                    'unit_cost' => Decimal::money($item->unit_cost),
                    'subtotal' => Decimal::money($item->subtotal),
                    'purchase_unit' => $item->purchase_unit,
                    'purchase_quantity' => $item->purchase_quantity !== null
                        ? Decimal::money($item->purchase_quantity)
                        : null,
                    'purchase_unit_cost' => $item->purchase_unit_cost !== null
                        ? Decimal::money($item->purchase_unit_cost)
                        : null,
                    'conversion_factor' => number_format((float) ($item->conversion_factor ?? 1), 4, '.', ''),
                    'returned_quantity' => Decimal::money($item->returned_quantity),
                ])
                ->values()
                ->all(),
            'created_at' => $this->created_at,
        ];
    }
}
