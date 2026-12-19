<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Support\ProductComposition;
use App\Modules\Catalog\Support\ProductTierRules;
use App\Services\AuditLogger;
use App\Support\BranchScope;
use App\Support\CatalogNameConflict;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CreateProduct
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProductComposition $composition,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, User $actor): Product
    {
        if ($actor->role === 'manager'
            && ($data['branch_id'] ?? null) !== null
            && (string) $data['branch_id'] !== (string) $actor->branch_id
        ) {
            abort(403);
        }

        $branchId = BranchScope::writeBranchId($actor, $data['branch_id'] ?? null);

        if (Product::query()->where('branch_id', $branchId)->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages([
                'name' => 'Produk dengan nama ini sudah ada di cabang.',
            ]);
        }

        $sku = self::normalizeSku($data['sku'] ?? null);

        if ($sku !== null) {
            $this->assertSkuAvailable($branchId, $sku);
        }

        $this->composition->validate($data, null, $branchId);

        $normalizedTiers = $this->normalizeTiers($data['tiers'] ?? []);

        try {
            $product = DB::transaction(function () use ($data, $actor, $branchId, $sku, $normalizedTiers): Product {
                $product = Product::create([
                    'name' => $data['name'],
                    'branch_id' => $branchId,
                    'product_category_id' => $data['product_category_id'],
                    'selling_unit' => $data['selling_unit'],
                    'price' => $data['price'] ?? '0.00',
                    'cost' => $data['cost'] ?? '0.00',
                    'sku' => $sku,
                    'estimated_lead_hours' => self::nullableInt($data['estimated_lead_hours'] ?? null),
                    'fixed_roll_width' => self::nullableValue($data['fixed_roll_width'] ?? null),
                    'min_charge_unit' => self::nullableValue($data['min_charge_unit'] ?? null),
                    'min_charge_mode' => is_string($data['min_charge_mode'] ?? null) && $data['min_charge_mode'] !== ''
                        ? $data['min_charge_mode']
                        : 'total',
                    'min_charge_amount' => Decimal::money($data['min_charge_amount'] ?? 0),
                    'setup_fee' => Decimal::money($data['setup_fee'] ?? 0),
                    'setup_cost' => Decimal::money($data['setup_cost'] ?? 0),
                    'supports_double_sided' => (bool) ($data['supports_double_sided'] ?? false),
                    'double_sided_price_multiplier' => self::decimalOrDefault(
                        $data['double_sided_price_multiplier'] ?? null,
                        '1.0000'
                    ),
                    'supports_pages' => (bool) ($data['supports_pages'] ?? false),
                    'default_pages' => array_key_exists('default_pages', $data) && $data['default_pages'] !== null
                        ? (int) $data['default_pages']
                        : 1,
                    'pages_per_sheet' => array_key_exists('pages_per_sheet', $data) && $data['pages_per_sheet'] !== null
                        ? (int) $data['pages_per_sheet']
                        : 1,
                    'is_active' => (bool) ($data['is_active'] ?? true),
                    'requires_material' => (bool) ($data['requires_material'] ?? true),
                    'requires_design' => (bool) ($data['requires_design'] ?? true),
                    'uses_attributes' => (bool) ($data['uses_attributes'] ?? true),
                ]);

                $this->composition->sync($product, $data);

                foreach ($normalizedTiers as $tier) {
                    ProductQuantityDiscount::query()->create([
                        'product_id' => $product->id,
                        'min_qty' => $tier['min_qty'],
                        'discount_percent' => $tier['discount_percent'],
                        'tier_basis' => $tier['tier_basis'],
                        'pricing_mode' => $tier['pricing_mode'],
                        'unit_price' => $tier['unit_price'],
                    ]);
                }

                $this->audit->record(
                    $actor,
                    'CREATE',
                    "Membuat produk: {$product->name}",
                    $product,
                    array_merge($product->toArray(), $product->auditSnapshot()),
                    branchId: $product->branch_id,
                );

                return $product;
            });
        } catch (Throwable $exception) {
            Log::error('Product creation failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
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

        SafeBroadcast::orderUpdated($product->branch_id, $actor);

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
     * @param  array<int, mixed>  $tiers
     * @return list<array{id?: string, min_qty: int, tier_basis: string, pricing_mode: string, discount_percent: string, unit_price: ?string}>
     */
    private function normalizeTiers(array $tiers): array
    {
        $normalized = [];

        foreach (array_values($tiers) as $index => $tier) {
            if (! is_array($tier)) {
                continue;
            }

            $mode = is_string($tier['pricing_mode'] ?? null) && $tier['pricing_mode'] !== ''
                ? $tier['pricing_mode']
                : 'percent_discount';
            $basis = is_string($tier['tier_basis'] ?? null) && $tier['tier_basis'] !== ''
                ? $tier['tier_basis']
                : 'quantity';

            ProductTierRules::assertPricingFields([
                'pricing_mode' => $mode,
                'tier_basis' => $basis,
                'discount_percent' => $tier['discount_percent'] ?? null,
                'unit_price' => $tier['unit_price'] ?? null,
            ], "tiers.{$index}");

            $normalized[] = ProductTierRules::normalizeForStorage($tier, null, 'quantity');
        }

        ProductTierRules::assertConsistency($normalized, 'tiers');

        return $normalized;
    }

    private function assertSkuAvailable(string $branchId, string $sku): void
    {
        $exists = Product::query()
            ->where('branch_id', $branchId)
            ->where('sku', $sku)
            ->whereNull('deleted_at')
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
