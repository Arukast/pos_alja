<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Resources;

use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockTransfer */
final class StockTransferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'transfer_number' => $this->transfer_number,
            'source_branch' => $this->sourceBranch ? [
                'id' => $this->sourceBranch->id,
                'name' => $this->sourceBranch->name,
            ] : null,
            'destination_branch' => $this->destinationBranch ? [
                'id' => $this->destinationBranch->id,
                'name' => $this->destinationBranch->name,
            ] : null,
            'status' => $this->status,
            'created_by' => $this->createdBy ? [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ] : null,
            'received_by' => $this->receivedBy ? [
                'id' => $this->receivedBy->id,
                'name' => $this->receivedBy->name,
            ] : null,
            'cancelled_by' => $this->cancelledBy ? [
                'id' => $this->cancelledBy->id,
                'name' => $this->cancelledBy->name,
            ] : null,
            'sent_at' => $this->sent_at->toIso8601String(),
            'received_at' => $this->received_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'notes' => $this->notes,
            'cancel_reason' => $this->cancel_reason,
            'items' => $this->items
                ->map(fn (StockTransferItem $item): array => [
                    'id' => $item->id,
                    'material' => $item->material ? [
                        'id' => $item->material->id,
                        'name' => $item->material->name,
                        'unit' => $item->material->unit,
                    ] : null,
                    'quantity' => Decimal::money($item->quantity),
                    'unit_cost' => Decimal::money($item->unit_cost),
                ])
                ->values()
                ->all(),
        ];
    }
}
