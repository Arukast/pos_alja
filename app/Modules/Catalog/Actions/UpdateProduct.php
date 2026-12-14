<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Order;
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

final class UpdateProduct
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProductComposition $composition,
    ) {}

    /**
     * @param  array{name: string, branch_id?: string, product_category_id: string, selling_unit?: string, price?: string, cost?: string, is_active?: bool, requires_material?: bool, requires_design?: bool, uses_attributes?: bool, material_ids?: array<int, string>, attribute_type_ids?: array<int, string>, attribute_ids?: array<int, string>, tiers?: array<int, array{id?: string, min_qty: int, discount_percent: string}>}  $data
     */
    public function execute(Product $product, array $data, User $actor): Product
    {
        $oldBranchId = (string) $product->branch_id;
        $targetBranchId = (string) ($data['branch_id'] ?? $product->branch_id);
        $branchChanged = $targetBranchId !== $oldBranchId;

        if ($branchChanged) {
            if ($actor->role !== 'owner') {
                abort(403);
            }

            if (Order::query()->where('product_id', $product->id)->exists()) {
                throw ValidationException::withMessages([
                    'branch_id' => 'Produk yang sudah memiliki pesanan tidak dapat dipindah cabang.',
                ]);
            }

            // Stored attribute IDs belong to the old branch; the SPA reloads them after a branch change.
            $data['attribute_ids'] ??= [];
        }

        if (Product::query()
            ->where('branch_id', $targetBranchId)
            ->where('name', $data['name'])
            ->whereKeyNot($product->id)
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'name' => 'Produk dengan nama ini sudah ada di cabang.',
            ]);
        }

        $this->composition->validate($data, $product, $targetBranchId);

        try {
            $updated = DB::transaction(function () use ($product, $data, $actor, $targetBranchId): Product {
                $before = array_merge($product->toArray(), $product->auditSnapshot());

                $product->update([
                    'name' => $data['name'],
                    'branch_id' => $targetBranchId,
                    'product_category_id' => $data['product_category_id'],
                    'selling_unit' => array_key_exists('selling_unit', $data)
                        ? $data['selling_unit']
                        : $product->selling_unit,
                    'price' => array_key_exists('price', $data)
                        ? $data['price']
                        : $product->price,
                    'cost' => array_key_exists('cost', $data)
                        ? $data['cost']
                        : $product->cost,
                    'is_active' => array_key_exists('is_active', $data)
                        ? (bool) $data['is_active']
                        : (bool) $product->is_active,
                    'requires_material' => array_key_exists('requires_material', $data)
                        ? (bool) $data['requires_material']
                        : (bool) $product->requires_material,
                    'requires_design' => array_key_exists('requires_design', $data)
                        ? (bool) $data['requires_design']
                        : (bool) $product->requires_design,
                    'uses_attributes' => array_key_exists('uses_attributes', $data)
                        ? (bool) $data['uses_attributes']
                        : (bool) $product->uses_attributes,
                ]);

                if (array_key_exists('tiers', $data)) {
                    $this->syncTiers($product, $data['tiers']);
                }

                $this->composition->sync($product, $data);

                $fresh = $product->fresh() ?? $product;
                $after = array_merge($fresh->toArray(), $fresh->auditSnapshot());

                $this->audit->record(
                    $actor,
                    AuditLogger::UPDATE,
                    "Memperbarui produk: {$product->name}",
                    $product,
                    [
                        'before' => $before,
                        'after' => $after,
                    ],
                    branchId: $product->branch_id,
                );

                return $product;
            });
        } catch (Throwable $exception) {
            Log::error('Product update failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'product_id' => $product->id,
                'exception' => $exception->getMessage(),
            ]);
            CatalogNameConflict::rethrow(
                $exception,
                'name',
                'Nama produk sudah digunakan di cabang ini.'
            );
        }

        if ($branchChanged) {
            SafeBroadcast::orderUpdated($oldBranchId, $actor);
        }

        SafeBroadcast::orderUpdated($targetBranchId, $actor);

        return $updated->load(['branch', 'category', 'materials', 'attributeTypes', 'compatibleAttributes.typeInfo', 'quantityDiscounts']);
    }

    /**
     * @param  array<int, array{id?: string, min_qty: int, discount_percent: string}>  $tiers
     */
    private function syncTiers(Product $product, array $tiers): void
    {
        $existing = ProductQuantityDiscount::query()
            ->where('product_id', $product->id)
            ->get()
            ->keyBy('id');

        $keepIds = array_filter(array_column($tiers, 'id'));
        $modifiedIds = [];
        $modifiedRows = [];
        $newRows = [];

        foreach ($tiers as $tier) {
            $id = $tier['id'] ?? null;
            $row = $id !== null ? $existing->get($id) : null;

            if ($row === null) {
                $newRows[] = $tier;

                continue;
            }

            if ((int) $tier['min_qty'] !== (int) $row->min_qty) {
                $modifiedIds[] = $id;
                $modifiedRows[] = $tier;

                continue;
            }

            ProductQuantityDiscount::query()
                ->whereKey($id)
                ->where('product_id', $product->id)
                ->update(['discount_percent' => $tier['discount_percent']]);
        }

        // Removed tiers plus retained tiers whose min_qty moved are deleted before any insert,
        // so the unique (product_id, min_qty) index is never transiently violated.
        ProductQuantityDiscount::query()
            ->where('product_id', $product->id)
            ->whereNotIn('id', $keepIds)
            ->delete();

        if ($modifiedIds !== []) {
            ProductQuantityDiscount::query()
                ->where('product_id', $product->id)
                ->whereIn('id', $modifiedIds)
                ->delete();
        }

        foreach ($newRows as $tier) {
            ProductQuantityDiscount::query()->create([
                'product_id' => $product->id,
                'min_qty' => (int) $tier['min_qty'],
                'discount_percent' => $tier['discount_percent'],
            ]);
        }

        foreach ($modifiedRows as $tier) {
            ProductQuantityDiscount::query()->forceCreate([
                'id' => $tier['id'],
                'product_id' => $product->id,
                'min_qty' => (int) $tier['min_qty'],
                'discount_percent' => $tier['discount_percent'],
            ]);
        }
    }
}
