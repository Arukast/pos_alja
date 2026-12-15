<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Exceptions\InvalidVariantSelectionException;
use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Services\QuotePricingService;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SimulateProductPricing
{
    public function __construct(private readonly QuotePricingService $pricing) {}

    /**
     * Price an in-memory product clone for Reguler and Reseller sample quantities without persisting anything.
     *
     * @param  array<string, mixed>  $data
     * @return array{rows: list<array<string, mixed>>, has_negative_margin: bool}
     *
     * @throws ValidationException
     */
    public function execute(Product $product, array $data): array
    {
        $draft = is_array($data['draft'] ?? null) ? $data['draft'] : [];
        $branchId = $product->branch_id !== '' ? $product->branch_id : null;
        $materialId = is_string($data['material_id'] ?? null) && $data['material_id'] !== ''
            ? strtolower($data['material_id'])
            : null;
        $variantId = is_string($data['variant_id'] ?? null) && $data['variant_id'] !== ''
            ? strtolower($data['variant_id'])
            : null;

        $product->loadMissing(['quantityDiscounts', 'bomItems', 'variants']);

        $effective = clone $product;

        foreach ([
            'price',
            'cost',
            'setup_fee',
            'setup_cost',
            'min_charge_amount',
            'min_charge_unit',
            'min_charge_mode',
            'double_sided_price_multiplier',
            'pages_per_sheet',
        ] as $key) {
            if (array_key_exists($key, $draft)) {
                $effective->setAttribute($key, $draft[$key]);
            }
        }

        $effectiveTiers = $this->effectiveTiers($effective, $draft);
        $effective->setRelation('quantityDiscounts', $effectiveTiers);

        $sampleQuantities = $this->sampleQuantities($data, $effectiveTiers);

        $selectedIds = $this->selectedAttributeIds($data['selected_attributes'] ?? []);

        try {
            $attributes = $selectedIds === []
                ? collect()
                : Attribute::query()
                    ->with('material')
                    ->whereIn('id', $selectedIds)
                    ->where('is_active', true)
                    ->get();

            if ($attributes->count() !== count($selectedIds)) {
                throw new InvalidArgumentException('Atribut tidak aktif atau tidak ditemukan.');
            }

            $quantities = AttributeQuantities::normalize(
                $data['attribute_quantities'] ?? [],
                $selectedIds
            );
            $overrides = $this->loadOverrides((string) $effective->id, $selectedIds);

            $variant = $variantId === null
                ? null
                : $this->pricing->resolveVariant($effective, $variantId);

            $resellerPercent = 0.0;

            if ($branchId !== null) {
                $branch = Branch::find($branchId);
                $resellerPercent = $branch?->getResellerDiscountPercent() ?? 0.0;
            }

            if ($resellerPercent < 0 || $resellerPercent > 100) {
                throw new InvalidArgumentException('Persentase diskon reseller harus antara 0 dan 100.');
            }

            $width = (float) ($data['width'] ?? 0);
            $length = (float) ($data['length'] ?? 0);
            $sides = $data['sides'] ?? null;
            $pageCount = $data['page_count'] ?? null;
            $rows = [];
            $hasNegativeMargin = false;

            foreach ($sampleQuantities as $quantity) {
                $baseInput = [
                    'product' => $effective,
                    'material_id' => $materialId,
                    'branch_id' => $branchId,
                    'attributes' => $attributes,
                    'attribute_overrides' => $overrides,
                    'attribute_quantities' => $quantities,
                    'quantity' => $quantity,
                    'width' => $width,
                    'length' => $length,
                    'sides' => $sides,
                    'page_count' => $pageCount,
                    'variant' => $variant,
                    'variant_id' => $variant?->id,
                    'variant_name' => $variant?->name,
                    'tiers' => $effectiveTiers,
                ];

                $regulerCell = $this->cell(
                    $this->pricing->priceLine(array_merge($baseInput, ['reseller_percent' => 0.0]))
                );
                $resellerCell = $this->cell(
                    $this->pricing->priceLine(array_merge($baseInput, ['reseller_percent' => $resellerPercent]))
                );

                if ($regulerCell['negative_margin'] || $resellerCell['negative_margin']) {
                    $hasNegativeMargin = true;
                }

                $rows[] = [
                    'quantity' => $quantity,
                    'reguler' => $regulerCell,
                    'reseller' => $resellerCell,
                ];
            }

            return [
                'rows' => $rows,
                'has_negative_margin' => $hasNegativeMargin,
            ];
        } catch (InvalidVariantSelectionException $exception) {
            throw ValidationException::withMessages([
                'variant_id' => $exception->getMessage(),
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                $this->errorFieldFor($exception->getMessage()) => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return Collection<int, ProductQuantityDiscount>
     */
    private function effectiveTiers(Product $effective, array $draft): Collection
    {
        if (! array_key_exists('tiers', $draft) || ! is_array($draft['tiers'])) {
            return $effective->quantityDiscounts;
        }

        $rows = [];

        foreach (array_values($draft['tiers']) as $tier) {
            if (! is_array($tier)) {
                continue;
            }

            $rows[] = new ProductQuantityDiscount([
                'product_id' => $effective->id,
                'min_qty' => (int) ($tier['min_qty'] ?? 0),
                'discount_percent' => $tier['discount_percent'] ?? 0,
                'tier_basis' => (string) ($tier['tier_basis'] ?? 'quantity'),
                'pricing_mode' => (string) ($tier['pricing_mode'] ?? 'percent_discount'),
                'unit_price' => $tier['unit_price'] ?? null,
            ]);
        }

        return collect($rows);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  iterable<ProductQuantityDiscount>  $tiers
     * @return list<int>
     */
    private function sampleQuantities(array $data, iterable $tiers): array
    {
        if (array_key_exists('sample_quantities', $data) && is_array($data['sample_quantities'])) {
            return array_map(
                static fn (mixed $quantity): int => (int) $quantity,
                array_values($data['sample_quantities'])
            );
        }

        $quantities = [1];

        foreach ($tiers as $tier) {
            $minQty = (int) $tier->min_qty;

            if ($minQty >= 1) {
                $quantities[] = $minQty;
            }
        }

        $quantities = array_values(array_unique($quantities));
        sort($quantities, SORT_NUMERIC);

        return $quantities;
    }

    /**
     * @return list<string>
     */
    private function selectedAttributeIds(mixed $selected): array
    {
        if (! is_array($selected)) {
            return [];
        }

        $ids = [];

        foreach ($selected as $id) {
            if (is_string($id) && $id !== '') {
                $ids[] = strtolower($id);
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<string>  $attributeIds
     * @return array<string, array{pricing_unit: string|null, material_usage_per_unit: string|null}>
     */
    private function loadOverrides(string $productId, array $attributeIds): array
    {
        if ($attributeIds === []) {
            return [];
        }

        $overrides = [];
        $rows = DB::table('attribute_product')
            ->where('product_id', $productId)
            ->whereIn('attribute_id', $attributeIds)
            ->get(['attribute_id', 'pricing_unit', 'material_usage_per_unit']);

        foreach ($rows as $pivot) {
            $overrides[strtolower((string) $pivot->attribute_id)] = [
                'pricing_unit' => is_string($pivot->pricing_unit) ? $pivot->pricing_unit : null,
                'material_usage_per_unit' => $pivot->material_usage_per_unit === null
                    ? null
                    : (string) $pivot->material_usage_per_unit,
            ];
        }

        return $overrides;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{subtotal: string, cost: string, profit: string, margin_percent: string, unit_price: string, negative_margin: bool}
     */
    private function cell(array $line): array
    {
        $subtotal = (float) ($line['subtotal'] ?? 0);
        $cost = (float) ($line['cost'] ?? 0);
        $profit = (float) ($line['profit'] ?? 0);

        return [
            'subtotal' => Decimal::money($subtotal),
            'cost' => Decimal::money($cost),
            'profit' => Decimal::money($profit),
            'margin_percent' => $subtotal > 0 ? Decimal::money(($profit / $subtotal) * 100) : '0.00',
            'unit_price' => Decimal::money($line['applied_unit_price'] ?? 0),
            'negative_margin' => $profit < 0,
        ];
    }

    private function errorFieldFor(string $message): string
    {
        if (str_contains($message, 'Atribut') || str_contains($message, 'atribut') || str_contains($message, 'm2')) {
            return 'selected_attributes';
        }

        if (str_contains($message, 'Lebar')) {
            return 'width';
        }

        if (str_contains($message, 'Panjang')) {
            return 'length';
        }

        if (str_contains($message, 'Jumlah')) {
            return 'sample_quantities';
        }

        if (str_contains($message, 'diskon jumlah') || str_contains($message, 'Tier')) {
            return 'draft.tiers';
        }

        return 'product';
    }
}
