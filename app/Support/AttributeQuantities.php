<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class AttributeQuantities
{
    /**
     * Canonicalize the client-supplied count map to selected attributes only.
     *
     * @param  array<array-key, mixed>  $selectedIds
     * @return array<string, int>
     */
    public static function normalize(mixed $raw, array $selectedIds): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $allowed = [];

        foreach ($selectedIds as $id) {
            if (is_string($id) && $id !== '') {
                $allowed[strtolower($id)] = true;
            }
        }

        $quantities = [];

        foreach ($raw as $attributeId => $count) {
            if (! is_string($attributeId) || ! is_int($count) || $count < 1 || $count > 1000) {
                continue;
            }

            $key = strtolower($attributeId);

            if (isset($allowed[$key])) {
                $quantities[$key] = $count;
            }
        }

        return $quantities;
    }

    /**
     * @param  array<string, int>  $quantities
     */
    public static function countFor(string $attributeId, array $quantities): int
    {
        return $quantities[$attributeId] ?? 1;
    }

    public static function effectiveUnit(?string $override, string $default): string
    {
        return $override ?? $default;
    }

    public static function effectiveUsage(?string $override, ?string $default): ?string
    {
        return $override ?? $default;
    }

    public static function multiplier(string $unit, float $area, int|float $qty): float
    {
        return match ($unit) {
            'per_pcs', 'per_sheet' => (float) $qty,
            'per_m2' => max($area * $qty, 1.0),
            'flat' => 1.0,
            default => throw new InvalidArgumentException("Unsupported pricing unit: {$unit}"),
        };
    }

    public static function pricingMultiplier(
        string $unit,
        float $area,
        int|float $qty,
        int $sheetsPerUnit = 1,
        ?float $minUnit = null,
        string $minChargeMode = 'total'
    ): float {
        if ($unit === 'per_m2') {
            $minimum = $minUnit ?? 1.0;

            if ($minChargeMode === 'per_piece') {
                return $minimum > 0.0
                    ? max($area, $minimum) * (float) $qty
                    : $area * (float) $qty;
            }

            return $minimum > 0.0
                ? max($area * (float) $qty, $minimum)
                : $area * (float) $qty;
        }

        return match ($unit) {
            'per_pcs' => (float) $qty,
            'per_sheet' => (float) $qty * $sheetsPerUnit,
            'flat' => 1.0,
            default => throw new InvalidArgumentException("Unsupported pricing unit: {$unit}"),
        };
    }

    public static function stockMultiplier(
        string $unit,
        float $area,
        int|float $qty,
        int $sheetsPerUnit = 1
    ): float {
        return match ($unit) {
            'per_pcs' => (float) $qty,
            'per_sheet' => (float) $qty * $sheetsPerUnit,
            'per_m2' => $area * $qty,
            'flat' => 1.0,
            default => throw new InvalidArgumentException("Unsupported pricing unit: {$unit}"),
        };
    }

    public static function countFactor(string $unit, int $count): int
    {
        return $unit === 'flat' ? 1 : $count;
    }

    public static function safeYield(?string $yield): float
    {
        $value = $yield === null ? 0.0 : (float) $yield;

        return $value > 0 ? $value : 1.0;
    }

    public static function area(float $width, float $length): float
    {
        return $width * $length;
    }
}
