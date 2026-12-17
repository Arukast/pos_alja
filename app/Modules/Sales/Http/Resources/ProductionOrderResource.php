<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin Order */
final class ProductionOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product' => $this->product?->name,
            'file_name' => $this->file_name,
            'notes' => $this->notes,
            'area' => $this->area,
            'quantity' => $this->quantity,
            'ordered_at' => $this->ordered_at,
            'deadline' => $this->normalizeDate($this->resource->getAttribute('deadline')),
            'effective_deadline' => $this->effectiveDeadline(),
            'status' => $this->status,
            'priority' => (int) $this->priority,
            'pickup_status' => $this->pickup_status,
            'is_outsourced' => (bool) $this->is_outsourced,
            ...($this->resource->getAttribute('ticket_visibility') === true ? [
                'material' => $this->whenLoaded('material', fn (): ?string => $this->material?->name),
                'width' => $this->dimension($this->resource->getAttribute('width')),
                'length' => $this->dimension($this->resource->getAttribute('length')),
                'selected_attributes' => $this->selected_attributes ?? [],
                'attribute_names' => $this->resource->getAttribute('attribute_names') ?? [],
                'attribute_quantities' => $this->attribute_quantities ?? [],
                'operator' => $this->whenLoaded('operator', fn (): ?array => $this->operator ? [
                    'id' => $this->operator->id,
                    'name' => $this->operator->name,
                ] : null),
            ] : []),
        ];
    }

    private function dimension(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function effectiveDeadline(): ?string
    {
        $deadline = $this->normalizeDate($this->resource->getAttribute('deadline'));

        if ($deadline !== null) {
            return $deadline;
        }

        $invoiceDeadline = $this->relationLoaded('invoice')
            ? $this->invoice?->deadline
            : null;

        return $this->normalizeDate($invoiceDeadline);
    }

    private function normalizeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return Carbon::parse((string) $value)->toDateString();
    }
}
