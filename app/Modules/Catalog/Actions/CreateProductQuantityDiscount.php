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

final class CreateProductQuantityDiscount
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{product_id: string, min_qty: int|string, discount_percent: int|float|string}  $data
     */
    public function execute(array $data, User $actor): ProductQuantityDiscount
    {
        $product = Product::withTrashed()->findOrFail($data['product_id']);

        try {
            $tier = DB::transaction(function () use ($data, $actor, $product): ProductQuantityDiscount {
                $tier = ProductQuantityDiscount::query()->create([
                    'product_id' => $product->id,
                    'min_qty' => (int) $data['min_qty'],
                    'discount_percent' => $data['discount_percent'],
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
