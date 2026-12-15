<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductVariant;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProductComposition
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function validate(array $data, ?Product $product = null, ?string $branchId = null): void
    {
        $branchId ??= $product->branch_id ?? ($data['branch_id'] ?? null);
        $sameBranch = $product === null
            || ($branchId !== null && (string) $branchId === (string) $product->branch_id);

        $existingTypeIds = $product?->attributeTypes()->pluck('attribute_type_product.attribute_type_id')->all() ?? [];
        $existingAttributeIds = $sameBranch
            ? ($product?->compatibleAttributes()->pluck('attribute_product.attribute_id')->all() ?? [])
            : [];

        $finalTypeIds = array_key_exists('attribute_type_ids', $data)
            ? array_values($data['attribute_type_ids'])
            : $existingTypeIds;

        foreach (array_values($data['attribute_type_ids'] ?? []) as $typeId) {
            if (in_array($typeId, $existingTypeIds, true)) {
                continue;
            }

            if (! AttributeType::query()->whereKey($typeId)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    'attribute_type_ids' => 'Tipe atribut baru tidak aktif.',
                ]);
            }
        }

        $attributeIds = array_key_exists('attribute_ids', $data)
            ? array_values($data['attribute_ids'])
            : $existingAttributeIds;
        $attributes = Attribute::query()
            ->with('typeInfo')
            ->whereIn('id', $attributeIds)
            ->get()
            ->keyBy('id');

        foreach ($attributeIds as $attributeId) {
            $attribute = $attributes->get((string) $attributeId);
            $type = $attribute?->typeInfo;

            if ($finalTypeIds !== [] && ($type === null || ! in_array($type->id, $finalTypeIds, true))) {
                throw ValidationException::withMessages([
                    'attribute_ids' => 'Atribut harus berada dalam tipe yang diizinkan.',
                ]);
            }

            if (in_array($attributeId, $existingAttributeIds, true)) {
                continue;
            }

            if ($attribute === null
                || ! (bool) $attribute->is_active
                || $type === null
                || ! (bool) $type->is_active
            ) {
                throw ValidationException::withMessages([
                    'attribute_ids' => 'Atribut baru harus aktif dan berada dalam tipe yang diizinkan.',
                ]);
            }

            if ($branchId !== null && (string) $attribute->branch_id !== (string) $branchId) {
                throw ValidationException::withMessages([
                    'attribute_ids' => 'Atribut harus berasal dari cabang produk yang sama.',
                ]);
            }
        }

        if (array_key_exists('required_attribute_type_ids', $data)) {
            $finalTypeIdStrings = array_map('strval', $finalTypeIds);

            foreach ((array) $data['required_attribute_type_ids'] as $requiredTypeId) {
                if (! is_string($requiredTypeId) || ! in_array($requiredTypeId, $finalTypeIdStrings, true)) {
                    throw ValidationException::withMessages([
                        'required_attribute_type_ids' => 'Tipe atribut wajib harus termasuk tipe atribut produk.',
                    ]);
                }
            }
        }

        if ($product !== null && array_key_exists('variants', $data) && is_array($data['variants'])) {
            foreach (array_values($data['variants']) as $index => $variant) {
                if (! is_array($variant)) {
                    continue;
                }

                $variantId = $variant['id'] ?? null;

                if (! is_string($variantId) || $variantId === '') {
                    continue;
                }

                if (! Str::isUuid($variantId)) {
                    throw ValidationException::withMessages([
                        "variants.{$index}.id" => 'Varian tidak ditemukan pada produk ini.',
                    ]);
                }

                $owned = ProductVariant::query()
                    ->whereKey($variantId)
                    ->where('product_id', $product->id)
                    ->exists();

                if (! $owned) {
                    throw ValidationException::withMessages([
                        "variants.{$index}.id" => 'Varian tidak ditemukan pada produk ini.',
                    ]);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $attributeOverrides
     * @param  array<int, array<string, mixed>>  $materialYields
     */
    public function sync(
        Product $product,
        array $data,
        array $attributeOverrides = [],
        array $materialYields = [],
    ): void {
        $hasOverrides = array_key_exists('attribute_overrides', $data) || $attributeOverrides !== [];
        $hasYields = array_key_exists('material_yields', $data) || $materialYields !== [];

        $attributeOverrides = $attributeOverrides !== []
            ? $attributeOverrides
            : ($data['attribute_overrides'] ?? []);
        $materialYields = $materialYields !== [] ? $materialYields : ($data['material_yields'] ?? []);

        $yields = [];
        foreach ($materialYields as $yield) {
            if (! is_numeric($yield['yield_quantity'] ?? null) || (float) $yield['yield_quantity'] <= 0) {
                throw ValidationException::withMessages([
                    'material_yields' => 'Hasil bahan harus lebih dari nol.',
                ]);
            }

            $yields[(string) $yield['material_id']] = (string) $yield['yield_quantity'];
        }

        if (array_key_exists('material_ids', $data)) {
            $materialIds = array_values($data['material_ids']);
            $product->materials()->sync($materialIds);

            if ($hasYields) {
                foreach ($materialIds as $materialId) {
                    $product->materials()->updateExistingPivot($materialId, [
                        'yield_quantity' => $yields[(string) $materialId] ?? '1.0000',
                    ]);
                }
            }
        } elseif ($hasYields) {
            $attachedMaterialIds = $product->materials()->pluck('materials.id')->all();

            foreach ($attachedMaterialIds as $materialId) {
                $product->materials()->updateExistingPivot($materialId, [
                    'yield_quantity' => $yields[(string) $materialId] ?? '1.0000',
                ]);
            }
        }

        if (array_key_exists('attribute_type_ids', $data) || array_key_exists('required_attribute_type_ids', $data)) {
            $existingTypes = $product->attributeTypes()->get();
            $existingTypeIds = $existingTypes->pluck('id')->map(static fn ($id): string => (string) $id)->all();
            $existingRequired = $existingTypes
                ->mapWithKeys(static function (AttributeType $type): array {
                    $pivot = $type->getRelation('pivot');

                    return [
                        (string) $type->id => $pivot instanceof Pivot
                            && (bool) $pivot->getAttribute('is_required'),
                    ];
                })
                ->all();

            $typeIds = array_key_exists('attribute_type_ids', $data)
                ? array_values($data['attribute_type_ids'])
                : $existingTypeIds;

            $requiredLookup = array_key_exists('required_attribute_type_ids', $data)
                ? array_fill_keys(
                    array_map('strval', (array) $data['required_attribute_type_ids']),
                    true
                )
                : $existingRequired;

            $sync = [];
            foreach ($typeIds as $typeId) {
                $key = (string) $typeId;
                $sync[$key] = ['is_required' => (bool) ($requiredLookup[$key] ?? false)];
            }

            $product->attributeTypes()->sync($sync);
        }

        if (array_key_exists('bom_items', $data)) {
            $items = is_array($data['bom_items']) ? $data['bom_items'] : [];
            $existingBom = $product->bomItems()->get()->keyBy('material_id');
            $submittedMaterialIds = [];

            foreach ($items as $item) {
                if (! is_array($item) || ! is_string($item['material_id'] ?? null)) {
                    continue;
                }

                $materialId = $item['material_id'];
                $submittedMaterialIds[] = $materialId;
                $payload = [
                    'usage_per_unit' => number_format((float) ($item['usage_per_unit'] ?? 0), 4, '.', ''),
                    'usage_basis' => is_string($item['usage_basis'] ?? null) && $item['usage_basis'] !== ''
                        ? $item['usage_basis']
                        : 'per_unit',
                    'include_price' => (bool) ($item['include_price'] ?? false),
                ];

                $existingRow = $existingBom->get($materialId);

                if ($existingRow instanceof ProductBomItem) {
                    $existingRow->update($payload);
                } else {
                    ProductBomItem::query()->create([
                        'product_id' => $product->id,
                        'material_id' => $materialId,
                        'usage_per_unit' => $payload['usage_per_unit'],
                        'usage_basis' => $payload['usage_basis'],
                        'include_price' => $payload['include_price'],
                    ]);
                }
            }

            if ($submittedMaterialIds === []) {
                ProductBomItem::query()->where('product_id', $product->id)->delete();
            } else {
                ProductBomItem::query()
                    ->where('product_id', $product->id)
                    ->whereNotIn('material_id', $submittedMaterialIds)
                    ->delete();
            }
        }

        if (array_key_exists('variants', $data)) {
            $items = is_array($data['variants']) ? $data['variants'] : [];
            $existingVariants = $product->variants()->get()->keyBy('id');
            $submittedIds = [];

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $variantId = $item['id'] ?? null;

                if (is_string($variantId) && $variantId !== '' && $existingVariants->has($variantId)) {
                    $submittedIds[] = $variantId;
                }
            }

            $removedIds = $existingVariants->keys()
                ->reject(static fn (string $id): bool => in_array($id, $submittedIds, true))
                ->values()
                ->all();

            if ($removedIds !== []) {
                if (Order::query()->whereIn('variant_id', $removedIds)->exists()) {
                    throw ValidationException::withMessages([
                        'variants' => 'Varian yang sudah digunakan pada pesanan tidak dapat dihapus. Nonaktifkan saja.',
                    ]);
                }

                ProductVariant::query()
                    ->where('product_id', $product->id)
                    ->whereIn('id', $removedIds)
                    ->delete();
            }

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $variantId = $item['id'] ?? null;
                $existingRow = is_string($variantId) && $variantId !== ''
                    ? $existingVariants->get($variantId)
                    : null;
                $payload = [
                    'name' => (string) ($item['name'] ?? ''),
                    'sku' => is_string($item['sku'] ?? null) && $item['sku'] !== '' ? $item['sku'] : null,
                    'price_delta' => Decimal::money($item['price_delta'] ?? '0'),
                    'cost_delta' => Decimal::money($item['cost_delta'] ?? '0'),
                    'material_id' => is_string($item['material_id'] ?? null) && $item['material_id'] !== ''
                        ? $item['material_id']
                        : null,
                    'sort_order' => (int) ($item['sort_order'] ?? 0),
                    'is_active' => array_key_exists('is_active', $item) ? (bool) $item['is_active'] : true,
                ];

                if ($existingRow instanceof ProductVariant) {
                    $existingRow->update($payload);
                } else {
                    ProductVariant::query()->create([
                        'product_id' => $product->id,
                        'name' => $payload['name'],
                        'sku' => $payload['sku'],
                        'price_delta' => $payload['price_delta'],
                        'cost_delta' => $payload['cost_delta'],
                        'material_id' => $payload['material_id'],
                        'sort_order' => $payload['sort_order'],
                        'is_active' => $payload['is_active'],
                    ]);
                }
            }
        }

        if (array_key_exists('attribute_ids', $data)) {
            $attributeIds = array_values($data['attribute_ids']);
            $product->compatibleAttributes()->sync($attributeIds);
        } elseif ($hasOverrides) {
            $attributeIds = $product->compatibleAttributes()
                ->pluck('attribute_product.attribute_id')
                ->all();
        } else {
            $attributeIds = [];
        }

        if ($hasOverrides && $attributeIds !== []) {
            $overrides = [];
            foreach ($attributeOverrides as $override) {
                $overrides[(string) $override['attribute_id']] = [
                    'pricing_unit' => $override['pricing_unit'] ?? null,
                    'material_usage_per_unit' => $override['material_usage_per_unit'] ?? null,
                ];
            }

            foreach ($attributeIds as $attributeId) {
                $product->compatibleAttributes()->updateExistingPivot(
                    $attributeId,
                    $overrides[(string) $attributeId] ?? [
                        'pricing_unit' => null,
                        'material_usage_per_unit' => null,
                    ],
                );
            }
        }
    }
}
