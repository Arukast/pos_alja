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
use App\Support\Decimal;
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

        try {
            $product = DB::transaction(
                fn (): Product => $this->copyIntoBranch($source, $targetBranchId, $actor, $remappedIds)
            );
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

        return $product;
    }

    /**
     * Create and sync the product copy. Must be called inside an active transaction.
     *
     * @param  array<string, string>  $remappedAttributeIds  Source attribute id => target attribute id
     */
    public function copyIntoBranch(
        Product $source,
        string $targetBranchId,
        User $actor,
        array $remappedAttributeIds
    ): Product {
        $before = array_merge($source->toArray(), $source->auditSnapshot());
        $overrides = $this->remappedOverrides($source, $remappedAttributeIds);
        $sku = $this->availableSku($source, $targetBranchId);

        $product = Product::create([
            'name' => $source->name,
            'branch_id' => $targetBranchId,
            'product_category_id' => $source->product_category_id,
            'selling_unit' => $source->selling_unit,
            'price' => $source->price,
            'cost' => $source->cost,
            'sku' => $sku,
            'is_active' => (bool) $source->is_active,
            'requires_material' => (bool) $source->requires_material,
            'requires_design' => (bool) $source->requires_design,
            'uses_attributes' => (bool) $source->uses_attributes,
            'estimated_lead_hours' => $source->estimated_lead_hours,
            'fixed_roll_width' => $source->fixed_roll_width,
            'min_charge_unit' => $source->min_charge_unit,
            'min_charge_mode' => (string) ($source->min_charge_mode ?? 'total'),
            'min_charge_amount' => $source->min_charge_amount,
            'setup_fee' => $source->setup_fee,
            'setup_cost' => $source->setup_cost,
            'supports_double_sided' => (bool) $source->supports_double_sided,
            'double_sided_price_multiplier' => (string) ($source->double_sided_price_multiplier ?? '1.0000'),
            'supports_pages' => (bool) $source->supports_pages,
            'default_pages' => (int) ($source->default_pages ?? 1),
            'pages_per_sheet' => (int) ($source->pages_per_sheet ?? 1),
        ]);

        $this->composition->sync($product, [
            'material_ids' => $source->materials()->pluck('materials.id')->values()->all(),
            'material_yields' => $source->materialYields,
            'attribute_type_ids' => $source->attributeTypes()
                ->pluck('attribute_type_product.attribute_type_id')
                ->values()
                ->all(),
            'required_attribute_type_ids' => $source->attributeTypes()
                ->wherePivot('is_required', true)
                ->pluck('attribute_type_product.attribute_type_id')
                ->values()
                ->all(),
            'attribute_ids' => array_values($remappedAttributeIds),
            'attribute_overrides' => $overrides,
            'bom_items' => $this->bomItemsForCopy($source),
            'variants' => $this->variantsForCopy($source),
        ]);

        foreach ($source->quantityDiscounts()->orderBy('min_qty')->get() as $tier) {
            ProductQuantityDiscount::query()->create([
                'product_id' => $product->id,
                'min_qty' => $tier->min_qty,
                'discount_percent' => $tier->discount_percent,
                'tier_basis' => $tier->tier_basis,
                'pricing_mode' => $tier->pricing_mode,
                'unit_price' => $tier->unit_price,
            ]);
        }

        $this->audit->record(
            $actor,
            AuditLogger::CREATE,
            "Menyalin produk: {$product->name}",
            $product,
            [
                'source_id' => $source->id,
                'before' => $before,
                'after' => array_merge($product->toArray(), $product->auditSnapshot()),
            ],
            $targetBranchId,
        );

        return $product->load([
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
     * @param  array<string, string>  $remappedAttributeIds
     * @return list<array{attribute_id: string, pricing_unit: string|null, material_usage_per_unit: numeric-string|null}>
     */
    private function remappedOverrides(Product $source, array $remappedAttributeIds): array
    {
        $overrides = [];

        foreach ($source->attributeOverrides as $override) {
            $targetAttributeId = $remappedAttributeIds[(string) $override['attribute_id']] ?? null;

            if ($targetAttributeId === null) {
                continue;
            }

            $overrides[] = [
                'attribute_id' => $targetAttributeId,
                'pricing_unit' => $override['pricing_unit'],
                'material_usage_per_unit' => $override['material_usage_per_unit'],
            ];
        }

        return $overrides;
    }

    private function availableSku(Product $source, string $targetBranchId): ?string
    {
        $sku = $source->sku;

        if (! is_string($sku) || $sku === '') {
            return null;
        }

        $exists = Product::query()
            ->where('branch_id', $targetBranchId)
            ->where('sku', $sku)
            ->whereNull('deleted_at')
            ->exists();

        return $exists ? null : $sku;
    }

    /**
     * @return list<array{material_id: string, usage_per_unit: string, usage_basis: string, include_price: bool}>
     */
    private function bomItemsForCopy(Product $source): array
    {
        $items = [];

        foreach ($source->bomItems()->get() as $item) {
            $items[] = [
                'material_id' => (string) $item->material_id,
                'usage_per_unit' => number_format((float) $item->usage_per_unit, 4, '.', ''),
                'usage_basis' => (string) $item->usage_basis,
                'include_price' => (bool) $item->include_price,
            ];
        }

        return $items;
    }

    /**
     * @return list<array{name: string, sku: string|null, price_delta: string, cost_delta: string, material_id: string|null, sort_order: int, is_active: bool}>
     */
    private function variantsForCopy(Product $source): array
    {
        $items = [];

        foreach ($source->variants()->get() as $variant) {
            $items[] = [
                'name' => (string) $variant->name,
                'sku' => is_string($variant->sku) && $variant->sku !== '' ? $variant->sku : null,
                'price_delta' => Decimal::money($variant->price_delta),
                'cost_delta' => Decimal::money($variant->cost_delta),
                'material_id' => is_string($variant->material_id) && $variant->material_id !== ''
                    ? $variant->material_id
                    : null,
                'sort_order' => (int) $variant->sort_order,
                'is_active' => (bool) $variant->is_active,
            ];
        }

        return $items;
    }
}
