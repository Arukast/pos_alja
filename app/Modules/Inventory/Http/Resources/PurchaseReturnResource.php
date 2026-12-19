<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Resources;

use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PurchaseReturn */
final class PurchaseReturnResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'purchase_id' => $this->purchase_id,
            'branch_id' => $this->branch_id,
            'returned_at' => $this->returned_at->toDateString(),
            'total_amount' => Decimal::money($this->total_amount),
            'reason' => $this->reason,
            'notes' => $this->notes,
            'user' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ] : null,
            'items' => $this->items
                ->map(fn (PurchaseReturnItem $item): array => [
                    'id' => $item->id,
                    'purchase_item_id' => $item->purchase_item_id,
                    'material_id' => $item->material_id,
                    'quantity' => Decimal::money($item->quantity),
                    'unit_cost' => Decimal::money($item->unit_cost),
                    'subtotal' => Decimal::money($item->subtotal),
                ])
                ->values()
                ->all(),
        ];
    }
}
