<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Support\ProductTierRules;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CreateProductQuantityDiscount
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{product_id: string, min_qty: int|string, discount_percent?: int|float|string|null, tier_basis?: string|null, pricing_mode?: string|null, unit_price?: int|float|string|null}  $data
     */
    public function execute(array $data, User $actor): ProductQuantityDiscount
    {
        $product = Product::withTrashed()->findOrFail($data['product_id']);
        $mode = is_string($data['pricing_mode'] ?? null) && $data['pricing_mode'] !== ''
            ? $data['pricing_mode']
            : 'percent_discount';
        $basis = ProductTierRules::effectiveBasis($data['tier_basis'] ?? null, null, 'quantity');

        ProductTierRules::assertPricingFields([
            'pricing_mode' => $mode,
            'tier_basis' => $basis,
            'discount_percent' => $data['discount_percent'] ?? null,
            'unit_price' => $data['unit_price'] ?? null,
        ], '');

        $normalized = ProductTierRules::normalizeForStorage($data, null, 'quantity');
        $existingBases = ProductQuantityDiscount::query()
            ->where('product_id', $product->id)
            ->orderBy('min_qty')
            ->pluck('tier_basis')
            ->filter(static fn (mixed $value): bool => is_string($value) && $value !== '')
            ->map(static fn (string $value): array => ['tier_basis' => $value])
            ->values()
            ->all();
        $existingBases[] = ['tier_basis' => $normalized['tier_basis']];
        ProductTierRules::assertConsistency($existingBases, 'tier_basis');

        try {
            $tier = DB::transaction(function () use ($normalized, $actor, $product): ProductQuantityDiscount {
                $tier = ProductQuantityDiscount::query()->create([
                    'product_id' => $product->id,
                    'min_qty' => $normalized['min_qty'],
                    'discount_percent' => $normalized['discount_percent'],
                    'tier_basis' => $normalized['tier_basis'],
                    'pricing_mode' => $normalized['pricing_mode'],
                    'unit_price' => $normalized['unit_price'],
                ]);

                $this->audit->record(
                    $actor,
                    AuditLogger::CREATE,
                    "Membuat tier diskon produk: {$product->name}",
                    $tier,
                    ['type' => 'tier', 'after' => $this->snapshot($tier)],
                    $product->branch_id,
                );

                return $tier;
            });
        } catch (Throwable $exception) {
            Log::error('Product quantity tier creation failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'product_id' => $product->id,
                'exception' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        SafeBroadcast::orderUpdated($product->branch_id, $actor);

        return $tier->load('product');
    }

    /**
     * @return array{id: string, product_id: string, min_qty: int, tier_basis: string, pricing_mode: string, discount_percent: string, unit_price: ?string}
     */
    private function snapshot(ProductQuantityDiscount $tier): array
    {
        return [
            'id' => (string) $tier->id,
            'product_id' => (string) $tier->product_id,
            'min_qty' => (int) $tier->min_qty,
            'tier_basis' => (string) ($tier->tier_basis ?? 'quantity'),
            'pricing_mode' => (string) ($tier->pricing_mode ?? 'percent_discount'),
            'discount_percent' => Decimal::money($tier->discount_percent),
            'unit_price' => $tier->unit_price === null ? null : Decimal::money($tier->unit_price),
        ];
    }
}
