<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Exceptions\InvalidAttributeSelectionException;
use App\Exceptions\InvalidMaterialSelectionException;
use App\Exceptions\InvalidProductAttributeSelectionException;
use App\Models\Attribute;
use App\Models\Product;
use App\Services\QuotePricingService;
use App\Support\AttributeQuantities;
use Illuminate\Database\Eloquent\Builder;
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
            ->with(['materials:id', 'attributeTypes:id,slug', 'compatibleAttributes:id'])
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
        $allowance = $params['inactive_attribute_allowance'] ?? [];
        $allowance = is_array($allowance)
            ? array_values(array_unique(array_filter(array_map(
                static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
                $allowance
            ))))
            : [];

        $selected = $params['selected_attributes'] ?? [];
        $selectedIds = is_array($selected) && $selected !== []
            ? array_values(array_unique(array_filter(array_map(
                static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
                $selected
            ))))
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

            $hasDuplicateType = $attributes
                ->groupBy('type')
                ->contains(static fn ($group): bool => $group->count() > 1);

            if ($hasDuplicateType) {
                throw new InvalidAttributeSelectionException(
                    'Setiap item hanya dapat memilih satu opsi per jenis atribut.'
                );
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

            $area = $product->selling_unit === 'm2'
                ? (float) ($params['width'] ?? 0) * (float) ($params['length'] ?? 0)
                : 0.0;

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
        }

        return $this->pricingService->calculate($params);
    }
}
