<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Support\ProductComposition;
use App\Modules\Catalog\Support\ProductTierRules;
use App\Services\AuditLogger;
use App\Support\CatalogNameConflict;
use App\Support\Decimal;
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
     * @param  array<string, mixed>  $data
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

        $sku = array_key_exists('sku', $data) ? self::normalizeSku($data['sku']) : $product->sku;

        if ($sku !== null) {
            $this->assertSkuAvailable($targetBranchId, $sku, $product->id);
        }

        $this->composition->validate($data, $product, $targetBranchId);

        try {
            $updated = DB::transaction(function () use ($product, $data, $actor, $targetBranchId, $sku): Product {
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
                    'sku' => $sku,
                    'estimated_lead_hours' => array_key_exists('estimated_lead_hours', $data)
                        ? self::nullableInt($data['estimated_lead_hours'])
                        : $product->estimated_lead_hours,
                    'fixed_roll_width' => array_key_exists('fixed_roll_width', $data)
                        ? self::nullableValue($data['fixed_roll_width'])
                        : $product->fixed_roll_width,
                    'min_charge_unit' => array_key_exists('min_charge_unit', $data)
                        ? self::nullableValue($data['min_charge_unit'])
                        : $product->min_charge_unit,
                    'min_charge_mode' => array_key_exists('min_charge_mode', $data)
                        ? $data['min_charge_mode']
                        : $product->min_charge_mode,
                    'min_charge_amount' => array_key_exists('min_charge_amount', $data)
                        ? Decimal::money($data['min_charge_amount'])
                        : Decimal::money($product->min_charge_amount),
                    'setup_fee' => array_key_exists('setup_fee', $data)
                        ? Decimal::money($data['setup_fee'])
                        : Decimal::money($product->setup_fee),
                    'setup_cost' => array_key_exists('setup_cost', $data)
                        ? Decimal::money($data['setup_cost'])
                        : Decimal::money($product->setup_cost),
                    'supports_double_sided' => array_key_exists('supports_double_sided', $data)
                        ? (bool) $data['supports_double_sided']
                        : (bool) $product->supports_double_sided,
                    'double_sided_price_multiplier' => array_key_exists('double_sided_price_multiplier', $data)
                        ? self::decimalOrDefault($data['double_sided_price_multiplier'], '1.0000')
                        : $product->double_sided_price_multiplier,
                    'supports_pages' => array_key_exists('supports_pages', $data)
                        ? (bool) $data['supports_pages']
                        : (bool) $product->supports_pages,
                    'default_pages' => array_key_exists('default_pages', $data) && $data['default_pages'] !== null
                        ? (int) $data['default_pages']
                        : $product->default_pages,
                    'pages_per_sheet' => array_key_exists('pages_per_sheet', $data) && $data['pages_per_sheet'] !== null
                        ? (int) $data['pages_per_sheet']
                        : $product->pages_per_sheet,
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

            try {
                CatalogNameConflict::rethrowSku($exception);
            } catch (Throwable $skuOrOriginal) {
                CatalogNameConflict::rethrow(
                    $skuOrOriginal,
                    'name',
                    'Nama produk sudah digunakan di cabang ini.'
                );
            }
        }

        if ($branchChanged) {
            SafeBroadcast::orderUpdated($oldBranchId, $actor);
        }

        SafeBroadcast::orderUpdated($targetBranchId, $actor);

        return $updated->load([
            'branch',
            'category',
            'materials',
            'attributeTypes',
            'compatibleAttributes.typeInfo',
            'quantityDiscounts',
            'bomItems',
            'variants',
        ]);
    }

    /**
     * @param  array<int, mixed>  $tiers
     */
    private function syncTiers(Product $product, array $tiers): void
    {
        $existing = ProductQuantityDiscount::query()
            ->where('product_id', $product->id)
            ->get()
            ->keyBy('id');
        $defaultBasis = ProductTierRules::defaultBasis($product);
        $normalized = [];

        foreach (array_values($tiers) as $index => $tier) {
            if (! is_array($tier)) {
                continue;
            }

            $id = is_string($tier['id'] ?? null) && $tier['id'] !== '' ? $tier['id'] : null;
            $row = $id !== null ? $existing->get($id) : null;
            $mode = is_string($tier['pricing_mode'] ?? null) && $tier['pricing_mode'] !== ''
                ? $tier['pricing_mode']
                : ($row?->pricing_mode ?: 'percent_discount');
            $basis = is_string($tier['tier_basis'] ?? null) && $tier['tier_basis'] !== ''
                ? $tier['tier_basis']
                : ($row?->tier_basis ?: $defaultBasis);
            $discountPercent = array_key_exists('discount_percent', $tier)
                && $tier['discount_percent'] !== null
                && $tier['discount_percent'] !== ''
                ? $tier['discount_percent']
                : $row?->discount_percent;
            $unitPrice = array_key_exists('unit_price', $tier)
                && $tier['unit_price'] !== null
                && $tier['unit_price'] !== ''
                ? $tier['unit_price']
                : $row?->unit_price;

            ProductTierRules::assertPricingFields([
                'pricing_mode' => $mode,
                'tier_basis' => $basis,
                'discount_percent' => $discountPercent,
                'unit_price' => $unitPrice,
            ], "tiers.{$index}");

            $normalized[] = ProductTierRules::normalizeForStorage($tier, $row, $defaultBasis);
        }

        ProductTierRules::assertConsistency($normalized, 'tiers');

        $keepIds = array_column($normalized, 'id');
        $modifiedIds = [];
        $modifiedRows = [];
        $newRows = [];

        foreach ($normalized as $tier) {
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
                ->update([
                    'discount_percent' => $tier['discount_percent'],
                    'tier_basis' => $tier['tier_basis'],
                    'pricing_mode' => $tier['pricing_mode'],
                    'unit_price' => $tier['unit_price'],
                ]);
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
                'tier_basis' => $tier['tier_basis'],
                'pricing_mode' => $tier['pricing_mode'],
                'unit_price' => $tier['unit_price'],
            ]);
        }

        foreach ($modifiedRows as $tier) {
            ProductQuantityDiscount::query()->forceCreate([
                'id' => $tier['id'],
                'product_id' => $product->id,
                'min_qty' => (int) $tier['min_qty'],
                'discount_percent' => $tier['discount_percent'],
                'tier_basis' => $tier['tier_basis'],
                'pricing_mode' => $tier['pricing_mode'],
                'unit_price' => $tier['unit_price'],
            ]);
        }
    }

    private function assertSkuAvailable(string $branchId, string $sku, string $ignoreProductId): void
    {
        $exists = Product::query()
            ->where('branch_id', $branchId)
            ->where('sku', $sku)
            ->whereNull('deleted_at')
            ->whereKeyNot($ignoreProductId)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'sku' => 'SKU sudah digunakan di cabang ini.',
            ]);
        }
    }

    private static function normalizeSku(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private static function nullableValue(mixed $value): mixed
    {
        return $value === null || $value === '' ? null : $value;
    }

    private static function decimalOrDefault(mixed $value, string $default): mixed
    {
        return $value === null || $value === '' ? $default : $value;
    }
}
