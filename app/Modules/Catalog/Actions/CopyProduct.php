<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Attribute;
use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Support\ProductComposition;
use App\Services\AuditLogger;
use App\Support\CatalogNameConflict;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CopyProduct
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProductComposition $composition,
    ) {}

    public function execute(Product $source, string $targetBranchId, User $actor): Product
    {
        if (Product::query()->where('branch_id', $targetBranchId)->where('name', $source->name)->exists()) {
            throw ValidationException::withMessages([
                'branch_id' => 'Produk dengan nama ini sudah ada di cabang tujuan.',
            ]);
        }

        $sourceAttributes = $source->compatibleAttributes()->get();
        $remappedIds = [];
        $missingNames = [];

        foreach ($sourceAttributes as $attribute) {
            $target = Attribute::query()
                ->where('branch_id', $targetBranchId)
                ->where('name', $attribute->name)
                ->where('type', $attribute->type)
                ->where('is_active', true)
                ->first();

            if ($target === null) {
                $missingNames[] = $attribute->name;

                continue;
            }

            $remappedIds[$attribute->id] = $target->id;
        }

        if ($missingNames !== []) {
            throw ValidationException::withMessages([
                'attribute_ids' => 'Atribut tidak ditemukan atau tidak aktif di cabang tujuan: '.implode(', ', array_unique($missingNames)).'.',
            ]);
        }

        $overrides = [];
        foreach ($source->attributeOverrides as $override) {
            $targetAttributeId = $remappedIds[(string) $override['attribute_id']] ?? null;

            if ($targetAttributeId === null) {
                continue;
            }

            $overrides[] = [
                'attribute_id' => $targetAttributeId,
                'pricing_unit' => $override['pricing_unit'],
                'material_usage_per_unit' => $override['material_usage_per_unit'],
            ];
        }

        $before = array_merge($source->toArray(), $source->auditSnapshot());

        try {
            $product = DB::transaction(function () use ($source, $targetBranchId, $actor, $before, $remappedIds, $overrides): Product {
                $product = Product::create([
                    'name' => $source->name,
                    'branch_id' => $targetBranchId,
                    'product_category_id' => $source->product_category_id,
                    'selling_unit' => $source->selling_unit,
                    'price' => $source->price,
                    'cost' => $source->cost,
                    'is_active' => (bool) $source->is_active,
                    'requires_material' => (bool) $source->requires_material,
                    'requires_design' => (bool) $source->requires_design,
                    'uses_attributes' => (bool) $source->uses_attributes,
                ]);

                $this->composition->sync($product, [
                    'material_ids' => $source->materials()->pluck('materials.id')->all(),
                    'attribute_type_ids' => $source->attributeTypes()->pluck('attribute_type_product.attribute_type_id')->all(),
                    'attribute_ids' => array_values($remappedIds),
                    'attribute_overrides' => $overrides,
                    'material_yields' => $source->materialYields,
                ]);

                foreach ($source->quantityDiscounts()->orderBy('min_qty')->get() as $tier) {
                    ProductQuantityDiscount::query()->create([
                        'product_id' => $product->id,
                        'min_qty' => $tier->min_qty,
                        'discount_percent' => $tier->discount_percent,
                    ]);
                }

                $this->audit->record(
                    $actor,
                    'CREATE',
                    "Menyalin produk: {$product->name}",
                    $product,
                    [
                        'source_id' => $source->id,
                        'before' => $before,
                        'after' => array_merge($product->toArray(), $product->auditSnapshot()),
                    ],
                    $targetBranchId,
                );

                return $product;
            });
        } catch (Throwable $exception) {
            Log::error('Product copy failed.', [
                'user_id' => $actor->id,
                'branch_id' => $targetBranchId,
                'exception' => $exception->getMessage(),
            ]);
            CatalogNameConflict::rethrow(
                $exception,
                'branch_id',
                'Nama produk sudah digunakan di cabang tujuan.'
            );
        }

        SafeBroadcast::orderUpdated($targetBranchId, $actor);

        return $product->load([
            'branch',
            'category',
            'materials',
            'attributeTypes',
            'compatibleAttributes.typeInfo',
            'quantityDiscounts',
        ]);
    }
}
