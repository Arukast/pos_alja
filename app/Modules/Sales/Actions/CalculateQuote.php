<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Exceptions\InvalidAttributeSelectionException;
use App\Exceptions\InvalidMaterialSelectionException;
use App\Exceptions\InvalidProductAttributeSelectionException;
use App\Exceptions\InvalidVariantSelectionException;
use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\QuotePricingService;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Menghitung penawaran harga item pesanan berdasarkan konfigurasi katalog dan pelanggan.
 */
final class CalculateQuote
{
    /**
     * Membuat instance aksi kalkulasi penawaran.
     */
    public function __construct(private readonly QuotePricingService $pricingService) {}

    /**
     * Menghitung harga satuan, biaya, luas, subtotal, dan profit dari parameter penawaran.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function execute(array $params): array
    {
        $customerType = $params['customer_type'] ?? null;
        $params['customer_type'] = is_string($customerType) && $customerType !== ''
            ? $customerType
            : 'Reguler';

        // Internal only: never populated from a request.
        $skipCapabilityChecks = ($params['skip_product_capability_checks'] ?? false) === true;

        $branchId = is_string($params['branch_id'] ?? null) && $params['branch_id'] !== ''
            ? $params['branch_id']
            : null;

        $product = Product::query()
            ->with([
                'materials:id',
                'attributeTypes:id,name,slug,allow_multiple',
                'compatibleAttributes:id',
                'variants',
            ])
            ->when(
                $branchId !== null && $branchId !== 'all',
                fn (Builder $query) => $query->where('branch_id', $branchId)
            )
            ->find($params['product_id'] ?? null);

        if (! $product instanceof Product || ! $product->is_active) {
            throw new InvalidArgumentException('Produk tidak aktif atau tidak ditemukan.');
        }

        $materialId = $params['material_id'] ?? null;
        $materialId = is_string($materialId) && $materialId !== '' ? strtolower($materialId) : null;

        // Server-derived list of attribute IDs that an existing invoice may keep unchanged.
        $allowance = $this->normalizeIdList($params['inactive_attribute_allowance'] ?? []);
        $variantAllowance = $this->normalizeIdList($params['inactive_variant_allowance'] ?? []);

        $variantId = is_string($params['variant_id'] ?? null) && $params['variant_id'] !== ''
            ? strtolower($params['variant_id'])
            : null;
        $variant = $variantId === null
            ? null
            : $product->variants->first(
                static fn (ProductVariant $item): bool => strtolower($item->id) === $variantId
            );
        $hasActiveVariant = $product->variants
            ->contains(static fn (ProductVariant $item): bool => (bool) $item->is_active);

        $selected = $params['selected_attributes'] ?? [];
        $selectedIds = is_array($selected) && $selected !== []
            ? $this->normalizeIdList($selected)
            : [];

        if (! $skipCapabilityChecks) {
            if ($product->requires_material && $materialId === null) {
                throw new InvalidMaterialSelectionException('Bahan wajib dipilih untuk produk ini.');
            }

            if (! $product->requires_material && $materialId !== null) {
                throw new InvalidMaterialSelectionException('Produk ini tidak menggunakan bahan.');
            }

            if ($materialId !== null
                && $product->materials->isNotEmpty()
                && ! $product->materials->contains('id', $materialId)) {
                throw new InvalidMaterialSelectionException('Bahan tidak kompatibel dengan produk ini.');
            }

            if (! $product->uses_attributes && $selectedIds !== []) {
                throw new InvalidProductAttributeSelectionException('Produk ini tidak menggunakan atribut.');
            }
        }

        if (! $skipCapabilityChecks) {
            if ($hasActiveVariant) {
                if ($variantId === null) {
                    throw new InvalidVariantSelectionException('Varian wajib dipilih untuk produk ini.');
                }

                if (! $variant instanceof ProductVariant
                    || (! $variant->is_active && ! in_array($variantId, $variantAllowance, true))) {
                    throw new InvalidVariantSelectionException('Varian tidak aktif atau tidak ditemukan.');
                }
            } elseif ($variantId !== null) {
                if (! in_array($variantId, $variantAllowance, true)) {
                    throw new InvalidVariantSelectionException('Produk ini tidak memiliki varian aktif.');
                }

                if (! $variant instanceof ProductVariant
                    || (! $variant->is_active && ! in_array($variantId, $variantAllowance, true))) {
                    throw new InvalidVariantSelectionException('Varian tidak aktif atau tidak ditemukan.');
                }
            }
        } elseif ($variantId !== null) {
            if ((! $variant instanceof ProductVariant && ! in_array($variantId, $variantAllowance, true))
                || ($variant instanceof ProductVariant
                    && ! $variant->is_active
                    && ! in_array($variantId, $variantAllowance, true))) {
                throw new InvalidVariantSelectionException('Varian tidak aktif atau tidak ditemukan.');
            }
        }

        $attributes = collect();

        if ($selectedIds !== []) {
            $attributes = Attribute::query()
                ->whereIn('id', $selectedIds)
                ->with('typeInfo')
                ->where('branch_id', $product->branch_id)
                ->get();

            if ($attributes->count() !== count($selectedIds)) {
                throw new InvalidProductAttributeSelectionException(
                    'Atribut tidak valid untuk cabang produk ini.'
                );
            }

            if (! $skipCapabilityChecks) {
                $hasDuplicateType = $attributes
                    ->groupBy('type')
                    ->contains(static function ($group): bool {
                        $first = $group->first();
                        $allowMultiple = $first instanceof Attribute && $first->typeInfo?->allow_multiple === true;

                        return $group->count() > 1 && ! $allowMultiple;
                    });

                if ($hasDuplicateType) {
                    throw new InvalidAttributeSelectionException(
                        'Setiap item hanya dapat memilih satu opsi per jenis atribut.'
                    );
                }
            }

            $allowedTypeSlugs = $product->attributeTypes->pluck('slug')->all();
            $allowedAttributeIds = $product->compatibleAttributes->pluck('id')->all();

            foreach ($attributes as $attribute) {
                $typeActive = $attribute->typeInfo?->is_active === true;

                if ((! $attribute->is_active || ! $typeActive)
                    && ! in_array($attribute->id, $allowance, true)) {
                    throw new InvalidAttributeSelectionException(
                        'Atribut tidak aktif atau jenis atributnya tidak aktif.'
                    );
                }

                if (! $skipCapabilityChecks) {
                    if ($allowedTypeSlugs !== [] && ! in_array($attribute->type, $allowedTypeSlugs, true)) {
                        throw new InvalidProductAttributeSelectionException(
                            'Atribut tidak diizinkan untuk produk ini.'
                        );
                    }

                    if ($allowedAttributeIds !== [] && ! in_array($attribute->id, $allowedAttributeIds, true)) {
                        throw new InvalidProductAttributeSelectionException(
                            'Atribut tidak diizinkan untuk produk ini.'
                        );
                    }
                }
            }

            $rawQuantities = $params['attribute_quantities'] ?? [];
            $quantities = [];

            if (is_array($rawQuantities)) {
                foreach ($rawQuantities as $attributeId => $count) {
                    if (! is_string($attributeId)
                        || Str::isUuid($attributeId) !== true
                        || ! in_array(strtolower($attributeId), $selectedIds, true)
                        || ! is_int($count)
                        || $count < 1
                        || $count > 1000) {
                        throw new InvalidProductAttributeSelectionException('Jumlah atribut tidak valid.');
                    }

                    $quantities[strtolower($attributeId)] = $count;
                }
            }

            $params['attribute_quantities'] = $quantities;

            $area = $this->areaFor($product, $params);

            if ($area <= 0) {
                $pivots = $product->compatibleAttributes->keyBy(static fn (Attribute $item): string => $item->id);

                foreach ($attributes as $attribute) {
                    $overrideUnit = $pivots->get($attribute->id)?->pivot?->getAttribute('pricing_unit');
                    $unit = AttributeQuantities::effectiveUnit(
                        is_string($overrideUnit) ? $overrideUnit : null,
                        (string) ($attribute->pricing_unit ?: 'per_pcs')
                    );

                    if ($unit === 'per_m2') {
                        throw new InvalidProductAttributeSelectionException(
                            'Atribut per m2 memerlukan lebar dan panjang.'
                        );
                    }
                }
            }

            $params['selected_attributes'] = $selectedIds;
        } else {
            $params['selected_attributes'] = [];
        }

        if (! $skipCapabilityChecks && (bool) $product->uses_attributes) {
            $selectedTypeSlugs = $attributes->pluck('type')->map(static fn (mixed $slug): string => (string) $slug)->all();

            foreach ($product->attributeTypes as $type) {
                $pivot = $type->getRelation('pivot');

                if ($pivot instanceof Pivot && (bool) $pivot->getAttribute('is_required')
                    && ! in_array($type->slug, $selectedTypeSlugs, true)) {
                    throw new InvalidProductAttributeSelectionException(
                        "Tipe atribut {$type->name} wajib dipilih untuk produk ini."
                    );
                }
            }
        }

        $params['variant_id'] = $variantId;
        $params['sides'] = $params['sides'] ?? null;
        $params['page_count'] = $params['page_count'] ?? null;
        $params['inactive_variant_allowance'] = $variantAllowance;

        try {
            return $this->pricingService->calculate($params);
        } catch (InvalidVariantSelectionException $exception) {
            if (! $skipCapabilityChecks || $variantId !== null || ! $hasActiveVariant) {
                throw $exception;
            }

            return $this->calculateForGrandfatheredLine($params, $product, $attributes);
        }
    }

    /**
     * Price an unchanged line that had no variant before the product gained active variants.
     *
     * @param  array<string, mixed>  $params
     * @param  Collection<int, Attribute>  $attributes
     * @return array<string, mixed>
     */
    private function calculateForGrandfatheredLine(array $params, Product $product, Collection $attributes): array
    {
        $product->loadMissing(['quantityDiscounts', 'bomItems']);

        $productId = is_string($params['product_id'] ?? null) && $params['product_id'] !== ''
            ? strtolower($params['product_id'])
            : '';
        $materialId = is_string($params['material_id'] ?? null) && $params['material_id'] !== ''
            ? strtolower($params['material_id'])
            : null;
        $branchId = is_string($params['branch_id'] ?? null) && $params['branch_id'] !== ''
            ? strtolower($params['branch_id'])
            : null;
        $customerType = is_string($params['customer_type'] ?? null) && $params['customer_type'] !== ''
            ? $params['customer_type']
            : 'Reguler';
        $quantity = (float) ($params['quantity'] ?? 1);
        $selectedIds = is_array($params['selected_attributes'] ?? null)
            ? $this->normalizeIdList($params['selected_attributes'])
            : [];
        $quantities = AttributeQuantities::normalize($params['attribute_quantities'] ?? [], $selectedIds);

        $resellerPercent = 0.0;

        if ($customerType === 'Reseller' && $branchId !== null) {
            $branch = Branch::find($branchId);
            $resellerPercent = $branch?->getResellerDiscountPercent() ?? 0.0;
        }

        if ($resellerPercent < 0 || $resellerPercent > 100) {
            throw new InvalidArgumentException('Persentase diskon reseller harus antara 0 dan 100.');
        }

        $line = $this->pricingService->priceLine([
            'product' => $product,
            'material_id' => $materialId,
            'branch_id' => $branchId,
            'attributes' => $attributes,
            'attribute_quantities' => $quantities,
            'quantity' => $quantity,
            'width' => (float) ($params['width'] ?? 0),
            'length' => (float) ($params['length'] ?? 0),
            'sides' => $params['sides'] ?? null,
            'page_count' => $params['page_count'] ?? null,
            'variant' => null,
            'variant_id' => null,
            'variant_name' => null,
            'reseller_percent' => $resellerPercent,
            'tiers' => $product->quantityDiscounts,
        ]);

        return [
            'product_id' => $productId,
            'material_id' => $materialId,
            'customer_type' => $customerType,
            'product_sell' => $line['product_sell'],
            'product_cost' => $line['product_cost'],
            'attribute_charges' => $line['attribute_charges'],
            'charge_multiplier' => $line['charge_multiplier'],
            'unit_price' => $line['unit_price'],
            'unit_cost' => $line['unit_cost'],
            'area' => $line['area'],
            'quantity' => $quantity,
            'reseller_discount_percent' => Decimal::money($resellerPercent),
            'quantity_discount_percent' => Decimal::money($line['tier_percent']),
            'gross_sell' => $line['gross_sell'],
            'subtotal' => $line['subtotal'],
            'cost' => $line['cost'],
            'profit' => $line['profit'],
            'discount_amount' => $line['discount_amount'],
            'applied_unit_price' => $line['applied_unit_price'],
            'setup_fee' => $line['setup_fee'],
            'setup_cost' => $line['setup_cost'],
            'bom_sell' => $line['bom_sell'],
            'bom_cost' => $line['bom_cost'],
            'tier_pricing_mode' => $line['tier_pricing_mode'],
            'min_charge_applied' => $line['min_charge_applied'],
            'sides' => $line['sides'],
            'page_count' => $line['page_count'],
            'variant_id' => $line['variant_id'],
            'variant_name' => $line['variant_name'],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function areaFor(Product $product, array $params): float
    {
        if ($product->selling_unit === 'm2') {
            return (float) ($params['width'] ?? 0) * (float) ($params['length'] ?? 0);
        }

        if ($product->selling_unit === 'meter_lari') {
            $rollWidth = $product->fixed_roll_width;

            return $rollWidth === null
                ? 0.0
                : round((float) ($params['length'] ?? 0) * (float) $rollWidth, 4);
        }

        return 0.0;
    }

    /**
     * @return list<string>
     */
    private function normalizeIdList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
            $raw
        ))));
    }
}
