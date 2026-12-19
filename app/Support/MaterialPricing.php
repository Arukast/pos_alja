<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Material;
use App\Models\MaterialBranchStock;

final class MaterialPricing
{
    /**
     * Resolve the authoritative money for a material in a branch.
     *
     * @return array{price: float, cost: float}
     */
    public static function effective(string $materialId, ?string $branchId, bool $includeTrashed = false): array
    {
        $query = $includeTrashed ? Material::withTrashed() : Material::query();
        $material = $query->findOrFail($materialId);

        return self::effectiveForMaterial($material, $branchId);
    }

    /**
     * Resolve effective money from an already-loaded material, using branchStocks when preloaded.
     *
     * @return array{price: float, cost: float}
     */
    public static function effectiveForMaterial(Material $material, ?string $branchId): array
    {
        $price = (float) $material->price;
        $cost = (float) $material->cost;

        if (is_string($branchId) && $branchId !== '' && $branchId !== 'all') {
            $stock = $material->relationLoaded('branchStocks')
                ? $material->branchStocks->firstWhere('branch_id', $branchId)
                : $material->branchStocks()->where('branch_id', $branchId)->first();

            if ($stock instanceof MaterialBranchStock) {
                $price = $stock->price === null ? $price : (float) $stock->price;
                $cost = $stock->cost === null ? $cost : (float) $stock->cost;
            }
        }

        return ['price' => $price, 'cost' => $cost];
    }
}
