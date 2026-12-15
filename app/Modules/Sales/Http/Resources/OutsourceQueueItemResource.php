<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use App\Models\Order;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin Order */
final class OutsourceQueueItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $invoice = $this->invoice;
        $deadline = $this->normalizeDate($this->resource->getAttribute('deadline'))
            ?? $this->normalizeDate($invoice?->deadline);

        return [
            'id' => $this->id,
            'order_id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'invoice_number' => $invoice?->invoice_number,
            'branch' => $invoice?->branch ? [
                'id' => $invoice->branch->id,
                'name' => $invoice->branch->name,
            ] : null,
            'customer' => $invoice?->customer ? [
                'id' => $invoice->customer->id,
                'name' => $invoice->customer->name,
                'phone' => $invoice->customer->phone,
            ] : null,
            'product' => $this->relationLoaded('product') ? $this->product?->name : null,
            'file_name' => $this->file_name,
            'notes' => $this->notes,
            'quantity' => $this->quantity,
            'order_status' => (int) $this->status,
            'outsource_status' => $this->outsource_status,
            'outsource_vendor_name' => $this->outsource_vendor_name,
            'outsource_supplier_id' => $this->outsource_supplier_id,
            'outsource_cost' => $this->outsource_cost === null
                ? null
                : Decimal::money($this->outsource_cost),
            'outsource_sent_at' => $this->outsource_sent_at?->toIso8601String(),
            'outsource_received_at' => $this->outsource_received_at?->toIso8601String(),
            'outsource_notes' => $this->outsource_notes,
            'ordered_at' => $this->ordered_at,
            'effective_deadline' => $deadline,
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
