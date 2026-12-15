<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use App\Modules\Catalog\Actions\CopyProduct;
use App\Modules\Catalog\Actions\CopyProductMulti;
use App\Modules\Catalog\Actions\CreateProduct;
use App\Modules\Catalog\Actions\DeleteProduct;
use App\Modules\Catalog\Actions\RestoreProduct;
use App\Modules\Catalog\Actions\SimulateProductPricing;
use App\Modules\Catalog\Actions\UpdateProduct;
use App\Modules\Catalog\Http\Requests\CopyProductMultiRequest;
use App\Modules\Catalog\Http\Requests\CopyProductRequest;
use App\Modules\Catalog\Http\Requests\SimulateProductPricingRequest;
use App\Modules\Catalog\Http\Requests\StoreProductRequest;
use App\Modules\Catalog\Http\Requests\UpdateProductRequest;
use App\Modules\Catalog\Http\Resources\ProductResource;
use App\Modules\Catalog\Queries\CatalogQueries;
use App\Rules\BranchFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ProductController extends Controller
{
    public function index(Request $request, CatalogQueries $queries): AnonymousResourceCollection
    {
        Gate::authorize('viewProducts', Product::class);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $rules = [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];

        if ($actor->role === 'owner') {
            $rules['branch_id'] = ['nullable', new BranchFilter($actor)];
        }

        $validated = $request->validate($rules);
        $perPage = (int) ($validated['per_page'] ?? 20);
        $branchId = $actor->role === 'owner'
            && isset($validated['branch_id'])
            && is_string($validated['branch_id'])
                ? $validated['branch_id']
                : null;

        $search = trim($request->string('search')->toString());
        $categoryId = $request->query('category_id');
        $rawIsActive = $request->query('is_active');
        $isActive = match (is_string($rawIsActive) ? strtolower(trim($rawIsActive)) : null) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
        $includeDeleted = $actor->role === 'owner'
            && $request->boolean('include_deleted');

        return ProductResource::collection($queries->products($actor, [
            'branch_id' => $branchId,
            'search' => $search === '' ? null : $search,
            'category_id' => is_string($categoryId) && trim($categoryId) !== '' ? trim($categoryId) : null,
            'is_active' => $isActive,
            'include_deleted' => $includeDeleted,
            'per_page' => $perPage,
            'sort' => $request->query('sort'),
            'direction' => $request->query('direction'),
        ]));
    }

    public function store(StoreProductRequest $request, CreateProduct $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $product = $action->execute($request->validated(), $actor);

        return response()->json([
            'product' => new ProductResource($product),
        ], 201);
    }

    public function update(
        UpdateProductRequest $request,
        Product $product,
        UpdateProduct $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $action->execute($product, $request->validated(), $actor);

        return response()->json([
            'product' => new ProductResource($updated),
        ]);
    }

    public function destroy(Request $request, Product $product, DeleteProduct $action): Response
    {
        Gate::authorize('deleteProduct', Product::class);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($product, $actor);

        return response()->noContent();
    }

    public function copy(
        CopyProductRequest $request,
        Product $product,
        CopyProduct $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $copy = $action->execute($product, (string) $request->validated('branch_id'), $actor);

        return response()->json([
            'product' => new ProductResource($copy),
        ], 201);
    }

    public function copyMulti(
        CopyProductMultiRequest $request,
        Product $product,
        CopyProductMulti $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $result = $action->execute($product, $request->validated(), $actor);

        return response()->json([
            'products' => ProductResource::collection($result['products'])->resolve($request),
            'skipped' => $result['skipped'],
        ], 201);
    }

    public function simulate(
        SimulateProductPricingRequest $request,
        Product $product,
        SimulateProductPricing $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        return response()->json($action->execute($product, $request->validated()));
    }

    public function restore(Request $request, string $product, RestoreProduct $action): JsonResponse
    {
        Gate::authorize('restoreProduct', Product::class);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $model = Product::query()->withTrashed()->findOrFail($product);
        $restored = $action->execute($model, $actor);

        return response()->json([
            'product' => new ProductResource($restored),
        ]);
    }
}
