<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Branch;

final class PriorityPricing
{
    /**
     * @return array{priority_fee_type: ?string, priority_fee_value: string, priority_fee: string}
     */
    public static function forInvoice(Branch $branch, int $priority, float $itemsSubtotal): array
    {
        $surcharge = $branch->getPrioritySurcharge($priority);

        return self::fee($surcharge['type'], $surcharge['value'], $itemsSubtotal);
    }

    /**
     * @return array{priority_fee_type: ?string, priority_fee_value: string, priority_fee: string}
     */
    public static function pinned(string $type, string $value, float $itemsSubtotal): array
    {
        return self::fee($type, (float) $value, $itemsSubtotal);
    }

    /**
     * @return array{priority_fee_type: ?string, priority_fee_value: string, priority_fee: string}
     */
    private static function fee(string $type, float $value, float $itemsSubtotal): array
    {
        $fee = match (true) {
            $value <= 0.0 => null,
            $type === 'percent' => round($itemsSubtotal * $value / 100, 2),
            $type === 'flat' => round($value, 2),
            default => null,
        };

        if ($fee === null) {
            return ['priority_fee_type' => null, 'priority_fee_value' => '0.00', 'priority_fee' => '0.00'];
        }

        return [
            'priority_fee_type' => $type,
            'priority_fee_value' => Decimal::money($value),
            'priority_fee' => Decimal::money($fee),
        ];
    }
}
