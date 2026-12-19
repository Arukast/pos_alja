<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Resources;

use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockOpname */
final class StockOpnameResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $itemsCount = $this->resource->getAttribute('items_count');

        return [
            'id' => $this->id,
            'opname_number' => $this->opname_number,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null,
            'status' => $this->status,
            'created_by' => $this->createdBy ? [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ] : null,
            'finalized_by' => $this->finalizedBy ? [
                'id' => $this->finalizedBy->id,
                'name' => $this->finalizedBy->name,
            ] : null,
            'finalized_at' => $this->finalized_at?->toIso8601String(),
            'notes' => $this->notes,
            'total_variance_value' => Decimal::money($this->total_variance_value),
            'items_count' => is_numeric($itemsCount) ? (int) $itemsCount : $this->items->count(),
            'items' => $this->whenLoaded('items', fn (): array => $this->items
                ->map(fn (StockOpnameItem $item): array => [
                    'id' => $item->id,
                    'material' => $item->material ? [
                        'id' => $item->material->id,
                        'name' => $item->material->name,
                        'unit' => $item->material->unit,
                    ] : null,
                    'system_quantity' => Decimal::money($item->system_quantity),
                    'physical_quantity' => $item->physical_quantity === null
                        ? null
                        : Decimal::money($item->physical_quantity),
                    'variance_quantity' => Decimal::money($item->variance_quantity),
                    'unit_cost' => Decimal::money($item->unit_cost),
                    'variance_value' => Decimal::money($item->variance_value),
                    'notes' => $item->notes,
                ])
                ->values()
                ->all()),
        ];
    }
}
