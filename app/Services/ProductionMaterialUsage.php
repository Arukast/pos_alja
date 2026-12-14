<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attribute;
use App\Models\Material;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\AttributeQuantities;
use App\Support\PrintingUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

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
        $product = $order->product;
        $pageCount = 1;
        $sheetsPerUnit = 1;

        if ($product instanceof Product) {
            $sides = PrintingUnits::effectiveSides($product, $order->sides);
            $pageCount = PrintingUnits::effectivePageCount($product, $order->page_count);
            $sheetsPerUnit = PrintingUnits::sheetsPerUnit($product, $sides, $pageCount);
        }

        if ($order->material_id !== null) {
            $material = Material::withTrashed()->find($order->material_id);

            if (! $this->availability->isAvailable($material, $branchId)) {
                throw ValidationException::withMessages([
                    'materials' => 'Bahan pada pesanan ini tidak tersedia.',
                ]);
            }

            $yield = DB::table('material_product')
                ->where('product_id', $order->product_id)
                ->where('material_id', $order->material_id)
                ->value('yield_quantity');
            $yield = AttributeQuantities::safeYield($yield === null ? null : (string) $yield);
            $unit = $material?->unit;
            $isMeterLari = $product instanceof Product && $product->selling_unit === 'meter_lari';

            if ($isMeterLari) {
                if ($unit === 'm2') {
                    $rollWidth = $product->fixed_roll_width;

                    if ($rollWidth !== null) {
                        $consumed = ((float) $order->length * (float) $rollWidth) * $quantity / $yield;
                    } elseif ($area > 0) {
                        $consumed = $area * $quantity * $sheetsPerUnit / $yield;
                    } else {
                        $consumed = $quantity * $sheetsPerUnit / $yield;
                    }
                } else {
                    $consumed = (float) $order->length * $quantity / $yield;
                }
            } elseif ($unit === 'm2' && $area > 0) {
                $consumed = $area * $quantity * $sheetsPerUnit / $yield;
            } else {
                $consumed = $quantity * $sheetsPerUnit / $yield;
            }

            $this->add($lines, (string) $order->material_id, $consumed);
        }

        if ($product instanceof Product) {
            $isAreaOrMeterLari = in_array($product->selling_unit, ['m2', 'meter_lari'], true);
            $rawUnits = $isAreaOrMeterLari
                ? ($product->selling_unit === 'm2'
                    ? $area * $quantity
                    : (float) $order->length * $quantity)
                : $quantity;

            foreach ($product->bomItems as $bom) {
                $this->assertAvailableMaterial((string) $bom->material_id, $branchId);
                $usagePerUnit = (float) $bom->usage_per_unit;
                $bomQuantity = match ($bom->usage_basis) {
                    'per_unit' => $usagePerUnit * $rawUnits,
                    'per_page' => $usagePerUnit * $pageCount * $quantity,
                    'per_sheet' => $usagePerUnit * $sheetsPerUnit * $quantity,
                    'flat' => $usagePerUnit,
                    default => throw new InvalidArgumentException('Basis penggunaan BOM tidak valid.'),
                };
                $this->add($lines, (string) $bom->material_id, $bomQuantity);
            }
        }

        $variant = $order->variant;

        if ($variant instanceof ProductVariant
            && is_string($variant->material_id)
            && $variant->material_id !== '') {
            $this->assertAvailableMaterial($variant->material_id, $branchId);
            $this->add($lines, $variant->material_id, $quantity);
        }

        $selectedIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
            $order->selected_attributes ?? []
        ))));
        $quantities = $order->attribute_quantities ?? [];

        $overrides = [];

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

            $consumed = (float) ($usage ?? 1.0)
                * AttributeQuantities::countFactor($unit, $count)
                * AttributeQuantities::stockMultiplier($unit, $area, $quantity, $sheetsPerUnit);

            $this->add($lines, (string) $attribute->material_id, $consumed);
        }

        ksort($lines, SORT_STRING);

        $result = [];

        foreach ($lines as $materialId => $quantity) {
            $result[] = ['material_id' => (string) $materialId, 'quantity' => $quantity];
        }

        return $result;
    }

    private function assertAvailableMaterial(string $materialId, string $branchId): void
    {
        $material = Material::withTrashed()->find($materialId);

        if (! $this->availability->isAvailable($material, $branchId)) {
            throw ValidationException::withMessages([
                'materials' => 'Bahan pada pesanan ini tidak tersedia.',
            ]);
        }
    }

    /**
     * @param  array<string, float>  $lines
     */
    private function add(array &$lines, string $materialId, float $quantity): void
    {
        $lines[$materialId] = ($lines[$materialId] ?? 0.0) + $quantity;
    }
}
