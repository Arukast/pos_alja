<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Support;

use App\Models\Material;
use App\Models\WastedMaterial;
use App\Support\MaterialPricing;

final class WasteCost
{
    public static function unitCost(WastedMaterial $waste): float
    {
        if ($waste->unit_cost !== null) {
            return (float) $waste->unit_cost;
        }

        $material = $waste->material;

        if (! $material instanceof Material) {
            return 0.0;
        }

        $branchId = $waste->branch_id;

        return (float) MaterialPricing::effectiveForMaterial(
            $material,
            is_string($branchId) ? $branchId : null,
        )['cost'];
    }

    public static function for(WastedMaterial $waste): float
    {
        return (float) $waste->quantity * self::unitCost($waste);
    }

    /**
     * @param  iterable<WastedMaterial>  $wastes
     */
    public static function sum(iterable $wastes): float
    {
        $total = 0.0;

        foreach ($wastes as $waste) {
            $total += self::for($waste);
        }

        return $total;
    }
}
