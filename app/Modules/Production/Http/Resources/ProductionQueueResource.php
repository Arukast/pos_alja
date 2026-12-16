<?php

declare(strict_types=1);

namespace App\Modules\Production\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin Order */
final class ProductionQueueResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $paymentCleared = (bool) $this->invoice?->isPaymentClearedForProduction();
        $waitingDesign = (bool) $this->requires_design && $this->design_status !== 2;
        $deadline = $this->normalizeDate($this->resource->getAttribute('deadline'));
        $invoiceDeadline = $this->normalizeDate($this->invoice?->deadline);

        return [
            'id' => $this->id,
            'file_name' => $this->file_name,
            'notes' => $this->notes,
            'area' => $this->area,
            'quantity' => $this->quantity,
            'material_id' => $this->material_id,
            'material' => $this->material?->name,
            'ordered_at' => $this->ordered_at,
            'deadline' => $deadline,
            'effective_deadline' => $deadline ?? $invoiceDeadline,
            'status' => $this->status,
            'pickup_status' => $this->pickup_status,
            'priority' => (int) $this->priority,
            'is_outsourced' => (bool) $this->is_outsourced,
            'requires_design' => (bool) $this->requires_design,
            'design_status' => (int) $this->design_status,
            'is_actionable' => $paymentCleared && ! $waitingDesign,
            'blocked_reasons' => array_values(array_filter([
                $paymentCleared ? null : 'payment',
                $waitingDesign ? 'design' : null,
            ])),
            'has_waste' => (bool) ($this->wasted_materials_exists ?? $this->wastedMaterials()->exists()),
            'invoice' => $this->invoice ? [
                'id' => $this->invoice->id,
                'invoice_number' => $this->invoice->invoice_number,
                'deadline' => $invoiceDeadline,
                'pickup_status' => $this->invoice->pickup_status,
                'customer' => $this->invoice->customer ? [
                    'id' => $this->invoice->customer->id,
                    'name' => $this->invoice->customer->name,
                ] : null,
                'designer' => $this->invoice->designer ? [
                    'id' => $this->invoice->designer->id,
                    'name' => $this->invoice->designer->name,
                ] : null,
            ] : null,
            'operator' => $this->operator ? [
                'id' => $this->operator->id,
                'name' => $this->operator->name,
            ] : null,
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
