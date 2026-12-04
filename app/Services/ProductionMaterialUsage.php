<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attribute;
use App\Models\Material;
use App\Models\Order;
use App\Models\Product;
use App\Support\AttributeQuantities;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductionMaterialUsage
{
    public function __construct(
        private readonly MaterialAvailability $availability,
    ) {}

    /**
     * Resolve the stock deductions for an order, aggregated by material and sorted by material id.
     *
     * @return list<array{material_id: string, quantity: float}>
     */
    public function usageLines(Order $order, string $branchId): array
    {
        $lines = [];
        $quantity = (float) $order->quantity;
        $area = (float) $order->area;

        $yield = null;

        if ($order->product_id !== null && $order->material_id !== null) {
            $yield = DB::table('material_product')
                ->where('product_id', $order->product_id)
                ->where('material_id', $order->material_id)
                ->value('yield_quantity');
        }

        $yield = AttributeQuantities::safeYield($yield === null ? null : (string) $yield);

        if ($order->material_id !== null) {
            $unit = $order->material?->unit;
            $consumed = $unit === 'm2' && $area > 0
                ? $area * $quantity / $yield
                : $quantity / $yield;

            $this->add($lines, (string) $order->material_id, $consumed);
        }

        $selectedIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
            $order->selected_attributes ?? []
        ))));
        $quantities = $order->attribute_quantities ?? [];

        $overrides = [];
        $product = $order->product;

        if ($product instanceof Product) {
            foreach ($product->compatibleAttributes as $attribute) {
                $overrides[strtolower((string) $attribute->id)] = [
                    'pricing_unit' => $attribute->pivot->getAttribute('pricing_unit'),
                    'material_usage_per_unit' => $attribute->pivot->getAttribute('material_usage_per_unit'),
                ];
            }
        }

        foreach ($selectedIds as $attributeId) {
            $attribute = Attribute::withTrashed()->find($attributeId);

            if (! $attribute instanceof Attribute || $attribute->material_id === null) {
                continue;
            }

            $pivot = $overrides[$attributeId] ?? [];
            $overrideUnit = $pivot['pricing_unit'] ?? null;
            $overrideUsage = $pivot['material_usage_per_unit'] ?? null;
            $unit = AttributeQuantities::effectiveUnit(
                is_string($overrideUnit) ? $overrideUnit : null,
                (string) ($attribute->pricing_unit ?: 'per_pcs')
            );
            $usage = AttributeQuantities::effectiveUsage(
                $overrideUsage === null ? null : (string) $overrideUsage,
                $attribute->material_usage_per_unit
            );

            if ($usage !== null && (float) $usage === 0.0) {
                continue;
            }

            $material = Material::withTrashed()->find($attribute->material_id);

            if ($material === null
                || $material->trashed()
                || ! $this->availability->isAvailable($material, $branchId)
            ) {
                throw ValidationException::withMessages([
                    'attributes' => 'Bahan atribut pada pesanan ini tidak tersedia.',
                ]);
            }

            $count = AttributeQuantities::countFor($attributeId, $quantities);

            $consumed = $usage === null
                ? $count * $quantity
                : (float) $usage
                    * AttributeQuantities::countFactor($unit, $count)
                    * AttributeQuantities::stockMultiplier($unit, $area, $quantity);

            $this->add($lines, (string) $attribute->material_id, $consumed);
        }

        ksort($lines, SORT_STRING);

        $result = [];

        foreach ($lines as $materialId => $quantity) {
            $result[] = ['material_id' => (string) $materialId, 'quantity' => $quantity];
        }

        return $result;
    }

    /**
     * @param  array<string, float>  $lines
     */
    private function add(array &$lines, string $materialId, float $quantity): void
    {
        $lines[$materialId] = ($lines[$materialId] ?? 0.0) + $quantity;
    }
}
