<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Actions\CreateProductQuantityDiscount;
use App\Modules\Catalog\Actions\DeleteProductQuantityDiscount;
use App\Modules\Catalog\Actions\UpdateProductQuantityDiscount;
use App\Modules\Catalog\Http\Requests\StoreProductQuantityDiscountRequest;
use App\Modules\Catalog\Http\Requests\UpdateProductQuantityDiscountRequest;
use App\Modules\Catalog\Http\Resources\ProductQuantityDiscountResource;
use App\Support\Sorting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ProductQuantityDiscountController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewProductQuantityDiscounts', ProductQuantityDiscount::class);

        $sort = Sorting::resolve(
            $request->only(['sort', 'direction']),
            $actor->role,
            ['product_id', 'min_qty', 'discount_percent', 'created_at'],
            ['discount_percent' => ['cashier', 'designer', 'production']]
        );

        $query = ProductQuantityDiscount::query()->with('product');

        if ($actor->role !== 'owner') {
            $query->whereHas('product', static fn ($productQuery) => $productQuery->where('branch_id', $actor->branch_id));
        }

        if ($sort === null) {
            $query->orderBy('product_id')->orderBy('min_qty');
        } else {
            Sorting::apply($query, $sort);
        }

        return ProductQuantityDiscountResource::collection($query->paginate(20)->withQueryString());
    }

    public function store(
        StoreProductQuantityDiscountRequest $request,
        CreateProductQuantityDiscount $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $tier = $action->execute($request->validated(), $actor);

        return response()->json([
            'tier' => new ProductQuantityDiscountResource($tier),
        ], 201);
    }

    public function update(
        UpdateProductQuantityDiscountRequest $request,
        ProductQuantityDiscount $tier,
        UpdateProductQuantityDiscount $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $action->execute($tier, $request->validated(), $actor);

        return response()->json([
            'tier' => new ProductQuantityDiscountResource($updated),
        ]);
    }

    public function destroy(
        Request $request,
        ProductQuantityDiscount $tier,
        DeleteProductQuantityDiscount $action
    ): Response {
        $product = Product::withTrashed()->find($tier->product_id);

        if ($product === null) {
            abort(403);
        }

        Gate::authorize('manageProductQuantityDiscounts', $product);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($tier, $actor);

        return response()->noContent();
    }
}
