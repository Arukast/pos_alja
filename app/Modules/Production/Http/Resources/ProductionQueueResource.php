<?php

declare(strict_types=1);

namespace App\Modules\Production\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
final class ProductionQueueResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $invoiceStatus = $this->invoice?->status;
        $waitingPayment = $invoiceStatus === 0;
        $waitingDesign = (bool) $this->requires_design && $this->design_status !== 2;

        return [
            'id' => $this->id,
            'file_name' => $this->file_name,
            'notes' => $this->notes,
            'area' => $this->area,
            'quantity' => $this->quantity,
            'ordered_at' => $this->ordered_at,
            'status' => $this->status,
            'pickup_status' => $this->pickup_status,
            'priority' => (int) $this->priority,
            'requires_design' => (bool) $this->requires_design,
            'design_status' => (int) $this->design_status,
            'is_actionable' => in_array($invoiceStatus, [1, 2], true) && ! $waitingDesign,
            'blocked_reasons' => array_values(array_filter([
                $waitingPayment ? 'payment' : null,
                $waitingDesign ? 'design' : null,
            ])),
            'has_waste' => (bool) ($this->wasted_materials_exists ?? $this->wastedMaterials()->exists()),
            'invoice' => $this->invoice ? [
                'id' => $this->invoice->id,
                'invoice_number' => $this->invoice->invoice_number,
                'deadline' => $this->invoice->deadline,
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
}
