<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Material;

final class PurchaseUnit
{
    /** @var list<string> */
    public const VALUES = ['m2', 'pcs', 'lembar', 'roll', 'kg', 'liter', 'batang', 'rim', 'box', 'pack'];

    public static function normalizedConversionFactor(
        ?string $purchaseUnit,
        string $materialUnit,
        mixed $requested,
    ): string {
        return self::explicitFactor($requested) ?? '1.0000';
    }

    public static function resolveLineFactor(string $purchaseUnit, Material $material, mixed $requested): string
    {
        $explicit = self::explicitFactor($requested);

        if ($explicit !== null) {
            return $explicit;
        }

        if ($material->purchase_unit === $purchaseUnit) {
            return self::explicitFactor($material->conversion_factor) ?? '1.0000';
        }

        return '1.0000';
    }

    private static function explicitFactor(mixed $requested): ?string
    {
        if (! is_numeric($requested)) {
            return null;
        }

        $value = (float) $requested;

        if (! is_finite($value) || $value <= 0) {
            return null;
        }

        return number_format($value, 4, '.', '');
    }
}
