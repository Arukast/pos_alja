<?php

declare(strict_types=1);

namespace App\Support;

final class WeightedAverageCost
{
    public static function blend(
        float $oldStock,
        float $oldCost,
        float $addedQty,
        float $incomingUnitCost,
    ): ?string {
        if ($incomingUnitCost <= 0 || $addedQty <= 0) {
            return null;
        }

        if ($oldStock > 0 && $oldCost > 0) {
            return Decimal::money(
                (($oldStock * $oldCost) + ($addedQty * $incomingUnitCost)) / ($oldStock + $addedQty)
            );
        }

        return Decimal::money($incomingUnitCost);
    }
}
