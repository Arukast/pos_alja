<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Product;
use InvalidArgumentException;

final class PrintingUnits
{
    public static function effectiveSides(Product $product, mixed $sides): int
    {
        if (! $product->supports_double_sided) {
            return 1;
        }

        return (int) $sides === 2 ? 2 : 1;
    }

    public static function effectivePageCount(Product $product, mixed $pageCount): int
    {
        if (! $product->supports_pages) {
            return 1;
        }

        return max(1, (int) ($pageCount ?? $product->default_pages ?? 1));
    }

    public static function sheetsPerUnit(Product $product, int $sides, int $pageCount): int
    {
        if (! $product->supports_pages) {
            return 1;
        }

        $effectivePagesPerSheet = max(1, (int) $product->pages_per_sheet) * max(1, $sides);

        return (int) ceil(max(1, $pageCount) / $effectivePagesPerSheet);
    }

    public static function minChargeUnit(Product $product): float
    {
        if ($product->min_charge_unit !== null) {
            return (float) $product->min_charge_unit;
        }

        return $product->selling_unit === 'm2' ? 1.0 : 0.0;
    }

    /**
     * @return array{area: float, raw_units: float, charge_multiplier: float, per_piece_unit: float}
     */
    public static function charge(
        Product $product,
        float $width,
        float $length,
        float $quantity,
        ?float $explicitArea = null
    ): array {
        $sellingUnit = $product->selling_unit;

        if ($sellingUnit === 'm2') {
            if ($explicitArea === null && ($width <= 0 || $length <= 0)) {
                throw new InvalidArgumentException('Lebar dan panjang harus lebih besar dari nol untuk perhitungan luas.');
            }

            $area = $explicitArea === null ? $width * $length : $explicitArea;
            $perPieceUnit = $area;
        } elseif ($sellingUnit === 'meter_lari') {
            if ($length <= 0) {
                throw new InvalidArgumentException('Panjang harus lebih besar dari nol untuk perhitungan meter lari.');
            }

            $rollWidth = $product->fixed_roll_width;
            $area = $rollWidth === null ? 0.0 : round($length * (float) $rollWidth, 4);
            $perPieceUnit = $length;
        } else {
            $area = 0.0;
            $perPieceUnit = 1.0;
        }

        $rawUnits = $perPieceUnit * $quantity;
        $minUnit = self::minChargeUnit($product);

        if ($minUnit > 0.0) {
            $chargeMultiplier = $product->min_charge_mode === 'per_piece'
                ? max($perPieceUnit, $minUnit) * $quantity
                : max($rawUnits, $minUnit);
        } else {
            $chargeMultiplier = $rawUnits;
        }

        return [
            'area' => $area,
            'raw_units' => $rawUnits,
            'charge_multiplier' => $chargeMultiplier,
            'per_piece_unit' => $perPieceUnit,
        ];
    }
}
