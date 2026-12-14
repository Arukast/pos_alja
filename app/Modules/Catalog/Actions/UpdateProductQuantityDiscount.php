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

final class UpdateProductQuantityDiscount
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{min_qty: int|string, discount_percent: int|float|string}  $data
     */
    public function execute(ProductQuantityDiscount $tier, array $data, User $actor): ProductQuantityDiscount
    {
        $product = Product::withTrashed()->findOrFail($tier->product_id);

        try {
            $updated = DB::transaction(function () use ($tier, $data, $actor, $product): ProductQuantityDiscount {
                $before = $this->snapshot($tier);

                $tier->update([
                    'min_qty' => (int) $data['min_qty'],
                    'discount_percent' => $data['discount_percent'],
                ]);

                $fresh = $tier->fresh() ?? $tier;

                $this->audit->record(
                    $actor,
                    AuditLogger::UPDATE,
                    "Memperbarui tier diskon produk: {$product->name}",
                    $tier,
                    [
                        'type' => 'tier',
                        'before' => $before,
                        'after' => $this->snapshot($fresh),
                    ],
                    $product->branch_id,
                );

                return $fresh;
            });
        } catch (Throwable $exception) {
            Log::error('Product quantity tier update failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'product_id' => $product->id,
                'tier_id' => $tier->id,
                'exception' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        SafeBroadcast::orderUpdated($product->branch_id, $actor);

        return $updated->fresh(['product']) ?? $updated->load('product');
    }

    /**
     * @return array{id: string, product_id: string, min_qty: int, discount_percent: string}
     */
    private function snapshot(ProductQuantityDiscount $tier): array
    {
        return [
            'id' => (string) $tier->id,
            'product_id' => (string) $tier->product_id,
            'min_qty' => (int) $tier->min_qty,
            'discount_percent' => Decimal::money($tier->discount_percent),
        ];
    }
}
