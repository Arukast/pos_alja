<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DeleteProductQuantityDiscount
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(ProductQuantityDiscount $tier, User $actor): void
    {
        $product = Product::withTrashed()->findOrFail($tier->product_id);

        try {
            DB::transaction(function () use ($tier, $actor, $product): void {
                $this->audit->record(
                    $actor,
                    AuditLogger::DELETE,
                    "Menghapus tier diskon produk: {$product->name}",
                    $tier,
                    ['type' => 'tier', 'before' => $this->snapshot($tier)],
                    $product->branch_id,
                );

                $tier->delete();
            });
        } catch (Throwable $exception) {
            Log::error('Product quantity tier deletion failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'product_id' => $product->id,
                'tier_id' => $tier->id,
                'exception' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        SafeBroadcast::orderUpdated($product->branch_id, $actor);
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
