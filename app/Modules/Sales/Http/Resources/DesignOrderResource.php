<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use App\Models\Order;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin Order */
final class DesignOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $deadline = $this->normalizeDate($this->resource->getAttribute('deadline'));
        $invoiceDeadline = $this->normalizeDate($this->invoice?->deadline);

        return [
            'id' => $this->id,
            'designer_id' => $this->designer_id,
            'designer' => $this->designer ? [
                'id' => $this->designer->id,
                'name' => $this->designer->name,
            ] : null,
            'invoice_designer' => $this->invoice?->designer ? [
                'id' => $this->invoice->designer->id,
                'name' => $this->invoice->designer->name,
            ] : null,
            'invoice_number' => $this->invoice?->invoice_number,
            'customer_name' => $this->invoice?->customer?->name,
            'customer_phone' => $this->invoice?->customer?->phone,
            'product_name' => $this->product?->name,
            'file_name' => $this->file_name,
            'notes' => $this->notes,
            'area' => $this->area,
            'quantity' => $this->quantity,
            'ordered_at' => $this->ordered_at,
            'status' => (int) $this->status,
            'deadline' => $deadline,
            'effective_deadline' => $deadline ?? $invoiceDeadline,
            'priority' => $this->priority,
            'invoice_status' => $this->invoice?->status,
            'design_status' => $this->design_status,
            'design_mode' => $this->design_mode ?: 'design_service',
            'design_fee' => Decimal::money($this->design_fee),
        ];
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
