<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Attribute;
use App\Models\Material;
use App\Models\Order;
use App\Support\AttributeQuantities;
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

        if ($order->material_id !== null) {
            $unit = $order->material?->unit;
            $quantity = $unit === 'm2'
                ? (float) $order->area * (float) $order->quantity
                : (float) $order->quantity;

            $this->add($lines, (string) $order->material_id, $quantity);
        }

        $selectedIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
            $order->selected_attributes ?? []
        ))));
        $quantities = $order->attribute_quantities ?? [];

        foreach ($selectedIds as $attributeId) {
            $attribute = Attribute::withTrashed()->find($attributeId);

            if (! $attribute instanceof Attribute || $attribute->material_id === null) {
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

            // The count is per banner: scale by line quantity, never by m2 area.
            $this->add(
                $lines,
                (string) $attribute->material_id,
                (float) AttributeQuantities::countFor($attributeId, $quantities) * (float) $order->quantity
            );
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
