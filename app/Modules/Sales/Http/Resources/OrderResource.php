<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use App\Models\Invoice;
use App\Models\Order;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin Order */
final class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $request->user()?->role;
        $roleSell = in_array($role, ['owner', 'manager', 'designer'], true);
        $showCost = in_array($role, ['owner', 'manager'], true);
        $showOutsource = in_array($role, ['owner', 'manager', 'cashier', 'designer'], true);
        $receiptSell = ($this->getAttributes()['receipt_sell_visibility'] ?? false) === true;
        $showSell = $roleSell || $receiptSell;

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product' => $this->when($this->relationLoaded('product'),
                fn (): ?string => $this->product?->name),
            'selling_unit' => $this->when($this->relationLoaded('product'),
                fn (): ?string => $this->product?->selling_unit),
            'material_id' => $this->material_id,
            'material' => $this->when($this->relationLoaded('material'),
                fn (): ?string => $this->material?->name),
            'variant_id' => $this->variant_id,
            'variant_name' => $this->variant_name,
            'customer_type' => $this->customer_type,
            'quantity_discount_percent' => $this->when(
                $roleSell,
                fn (): string => Decimal::money($this->quantity_discount_percent)
            ),
            'discount_amount' => $this->when($roleSell, fn (): string => Decimal::money($this->discount_amount)),
            'file_name' => $this->file_name,
            'notes' => $this->notes,
            'area' => $this->area,
            'width' => $this->width,
            'length' => $this->length,
            'quantity' => $this->quantity,
            'sides' => (int) ($this->sides ?? 1),
            'page_count' => (int) ($this->page_count ?? 1),
            'selected_attributes' => $this->selected_attributes ?? [],
            'attribute_names' => $this->when(
                array_key_exists('attribute_names', $this->getAttributes()),
                fn (): array => $this->attribute_names ?? []
            ),
            'pricing_breakdown' => $this->when(
                array_key_exists('pricing_breakdown', $this->getAttributes()) && $showSell,
                function () use ($showCost) {
                    $breakdown = $this->getAttributes()['pricing_breakdown'] ?? null;

                    if (is_array($breakdown) && ! $showCost) {
                        unset($breakdown['bom_cost']);
                    }

                    return $breakdown;
                }
            ),
            'attribute_quantities' => $this->attribute_quantities ?? [],
            'unit_price' => $this->when($showSell, fn (): string => Decimal::money($this->unit_price)),
            'subtotal' => $this->when($showSell, fn (): string => Decimal::money($this->subtotal)),
            'cost' => $this->when($showCost, fn (): string => Decimal::money($this->cost)),
            'profit' => $this->when($showCost, fn (): string => Decimal::money($this->profit)),
            'ordered_at' => $this->ordered_at,
            'deadline' => $this->normalizeDate($this->resource->getAttribute('deadline')),
            'effective_deadline' => $this->effectiveDeadline(),
            'designer_id' => $this->designer_id,
            'designer' => $this->whenLoaded('designer', fn (): ?array => $this->designer ? [
                'id' => $this->designer->id,
                'name' => $this->designer->name,
            ] : null),
            'status' => $this->status,
            'pickup_status' => $this->pickup_status,
            'design_mode' => $this->design_mode ?: 'design_service',
            'design_fee' => $this->when($showSell, fn (): string => Decimal::money($this->design_fee)),
            'setup_fee' => $this->when($showSell, fn (): string => Decimal::money($this->setup_fee ?? 0)),
            'requires_design' => (bool) $this->requires_design,
            'design_status' => (int) $this->design_status,
            'design_approved_at' => $this->design_approved_at,
            'priority' => (int) $this->priority,
            'is_manual_price' => (bool) $this->is_manual_price,
            'is_outsourced' => $this->when($showOutsource, fn (): bool => (bool) $this->is_outsourced),
            'outsource_status' => $this->when(
                $showOutsource,
                fn (): ?string => $this->outsource_status
            ),
            'outsource_vendor_name' => $this->when(
                $showOutsource,
                fn (): ?string => $this->outsource_vendor_name
            ),
            'outsource_sent_at' => $this->when(
                $showOutsource,
                fn (): ?string => $this->outsource_sent_at?->toIso8601String()
            ),
            'outsource_received_at' => $this->when(
                $showOutsource,
                fn (): ?string => $this->outsource_received_at?->toIso8601String()
            ),
            'outsource_notes' => $this->when($showOutsource, fn (): ?string => $this->outsource_notes),
            'outsource_cost' => $this->when(
                $showCost,
                fn (): ?string => $this->outsource_cost === null
                    ? null
                    : Decimal::money($this->outsource_cost)
            ),
            'outsource_supplier_id' => $this->when(
                $showCost,
                fn (): ?string => $this->outsource_supplier_id
            ),
        ];
    }

    private function effectiveDeadline(): ?string
    {
        $deadline = $this->normalizeDate($this->resource->getAttribute('deadline'));

        if ($deadline !== null) {
            return $deadline;
        }

        $invoiceDeadline = $this->relationLoaded('invoice')
            ? $this->invoice?->deadline
            : Invoice::query()->whereKey($this->invoice_id)->value('deadline');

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
