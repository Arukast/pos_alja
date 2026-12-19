<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Product;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\CatalogNameConflict;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class RestoreProduct
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Product $product, User $actor): Product
    {
        $collision = Product::query()
            ->where('branch_id', $product->branch_id)
            ->where('name', $product->name)
            ->whereKeyNot($product->id)
            ->exists();

        if ($collision) {
            throw ValidationException::withMessages([
                'name' => 'Produk dengan nama ini sudah ada di cabang.',
            ]);
        }

        try {
            $restored = DB::transaction(function () use ($product, $actor): Product {
                $product->restore();
                $product->loadMissing('category');

                if ($product->category?->is_active === false) {
                    $product->update(['is_active' => false]);
                }

                $this->audit->record(
                    $actor,
                    'RESTORE',
                    "Memulihkan produk: {$product->name}",
                    $product,
                    array_merge($product->toArray(), $product->auditSnapshot()),
                    branchId: $product->branch_id,
                );

                $relations = ['branch', 'category', 'materials', 'attributeTypes', 'compatibleAttributes.typeInfo', 'quantityDiscounts'];

                return $product->fresh($relations) ?? $product->load($relations);
            });
        } catch (Throwable $exception) {
            Log::error('Product restoration failed.', [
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

        SafeBroadcast::orderUpdated($product->branch_id, $actor);

        return $restored;
    }
}
