<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Product;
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

        if (array_key_exists('attribute_type_ids', $data)) {
            $product->attributeTypes()->sync(array_values($data['attribute_type_ids']));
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
