<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

final class ProductTierRules
{
    public static function defaultBasis(Product $product): string
    {
        $basis = $product->quantityDiscounts()
            ->orderBy('min_qty')
            ->value('tier_basis');

        return is_string($basis) && $basis !== '' ? $basis : 'quantity';
    }

    public static function effectiveBasis(
        mixed $submitted,
        ?ProductQuantityDiscount $existing,
        string $default
    ): string {
        if (is_string($submitted) && $submitted !== '') {
            return $submitted;
        }

        $existingBasis = $existing?->tier_basis;

        if (is_string($existingBasis) && $existingBasis !== '') {
            return $existingBasis;
        }

        return $default !== '' ? $default : 'quantity';
    }

    /**
     * @param  array<string, mixed>  $tier
     * @return array{id?: string, min_qty: int, tier_basis: string, pricing_mode: string, discount_percent: string, unit_price: ?string}
     */
    public static function normalizeForStorage(
        array $tier,
        ?ProductQuantityDiscount $existing,
        string $default
    ): array {
        $basis = self::effectiveBasis($tier['tier_basis'] ?? null, $existing, $default);
        $submittedMode = $tier['pricing_mode'] ?? null;

        if (is_string($submittedMode) && $submittedMode !== '') {
            $mode = $submittedMode;
        } elseif (is_string($existing?->pricing_mode) && $existing->pricing_mode !== '') {
            $mode = $existing->pricing_mode;
        } else {
            $mode = 'percent_discount';
        }

        if ($mode === 'fixed_unit_price') {
            $unitPrice = self::hasSubmittedValue($tier, 'unit_price')
                ? $tier['unit_price']
                : ($existing !== null ? $existing->unit_price : null);

            $row = [
                'min_qty' => (int) ($tier['min_qty'] ?? 0),
                'tier_basis' => $basis,
                'pricing_mode' => $mode,
                'discount_percent' => '0.00',
                'unit_price' => is_numeric($unitPrice) ? Decimal::money($unitPrice) : null,
            ];
        } else {
            $discountPercent = self::hasSubmittedValue($tier, 'discount_percent')
                ? $tier['discount_percent']
                : ($existing !== null ? $existing->discount_percent : '0.00');

            $row = [
                'min_qty' => (int) ($tier['min_qty'] ?? 0),
                'tier_basis' => $basis,
                'pricing_mode' => $mode,
                'discount_percent' => Decimal::money($discountPercent),
                'unit_price' => null,
            ];
        }

        if (is_string($tier['id'] ?? null) && $tier['id'] !== '') {
            $row['id'] = $tier['id'];
        }

        /** @var array{id?: string, min_qty: int, tier_basis: string, pricing_mode: string, discount_percent: string, unit_price: ?string} $row */
        return $row;
    }

    /**
     * @param  array<int, array<string, mixed>>  $normalizedTiers
     */
    public static function assertConsistency(array $normalizedTiers, string $field = 'tiers'): string
    {
        $basis = null;

        foreach ($normalizedTiers as $tier) {
            $current = $tier['tier_basis'] ?? null;

            if (! is_string($current) || $current === '') {
                continue;
            }

            if ($basis === null) {
                $basis = $current;

                continue;
            }

            if ($basis !== $current) {
                throw ValidationException::withMessages([
                    $field => 'Basis tier pada satu produk harus sama.',
                ]);
            }
        }

        return $basis ?? 'quantity';
    }

    /**
     * @param  array<string, mixed>  $tier
     */
    public static function assertPricingFields(array $tier, string $fieldPrefix): void
    {
        $mode = $tier['pricing_mode'] ?? 'percent_discount';

        if ($mode === 'fixed_unit_price') {
            $unitPrice = $tier['unit_price'] ?? null;

            if (! is_numeric($unitPrice)
                || (float) $unitPrice < 0
                || (float) $unitPrice > 9999999999.99
            ) {
                $field = $fieldPrefix === '' ? 'unit_price' : $fieldPrefix.'.unit_price';

                throw ValidationException::withMessages([
                    $field => 'Harga satuan tier wajib diisi.',
                ]);
            }

            return;
        }

        if ($mode === 'percent_discount') {
            $discount = $tier['discount_percent'] ?? null;

            if (! is_numeric($discount) || (float) $discount < 0 || (float) $discount > 100) {
                $field = $fieldPrefix === '' ? 'discount_percent' : $fieldPrefix.'.discount_percent';

                throw ValidationException::withMessages([
                    $field => 'Diskon tier harus antara 0 dan 100.',
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $tier
     */
    private static function hasSubmittedValue(array $tier, string $key): bool
    {
        return array_key_exists($key, $tier) && $tier[$key] !== null && $tier[$key] !== '';
    }
}
