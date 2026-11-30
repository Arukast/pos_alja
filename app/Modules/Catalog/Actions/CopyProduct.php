<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Support\ProductComposition;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CopyProduct
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProductComposition $composition,
    ) {}

    public function execute(Product $source, string $targetBranchId, User $actor): Product
    {
        $before = array_merge($source->toArray(), $source->auditSnapshot());

        try {
            $product = DB::transaction(function () use ($source, $targetBranchId, $actor, $before): Product {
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
                    'attribute_ids' => $source->compatibleAttributes()->pluck('attribute_product.attribute_id')->all(),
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
            throw $exception;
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
