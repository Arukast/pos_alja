<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Support;

use App\Models\WastedMaterial;
use App\Support\MaterialPricing;

final class WasteCost
{
    public static function for(WastedMaterial $waste): float
    {
        if ($waste->unit_cost !== null) {
            return (float) $waste->quantity * (float) $waste->unit_cost;
        }

        if ($waste->material === null) {
            return 0.0;
        }

        return (float) $waste->quantity * MaterialPricing::effective(
            (string) $waste->material_id,
            $waste->branch_id,
            true
        )['cost'];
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
