<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ProductCategory;
use App\Models\User;
use App\Modules\Catalog\Actions\CreateCategory;
use App\Modules\Catalog\Actions\UpdateCategory;
use App\Modules\Catalog\Http\Requests\ListCategoriesRequest;
use App\Modules\Catalog\Http\Requests\StoreCategoryRequest;
use App\Modules\Catalog\Http\Requests\UpdateCategoryRequest;
use App\Modules\Catalog\Http\Resources\CategoryResource;
use App\Modules\Catalog\Queries\CatalogQueries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class CategoryController extends Controller
{
    public function index(ListCategoriesRequest $request, CatalogQueries $queries): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $validated = $request->validated();
        $filters = [
            'sort' => $validated['sort'] ?? null,
            'direction' => $validated['direction'] ?? null,
            'page' => isset($validated['page']) && is_numeric($validated['page']) ? (int) $validated['page'] : null,
            'per_page' => isset($validated['per_page']) && is_numeric($validated['per_page']) ? (int) $validated['per_page'] : null,
        ];

        $search = isset($validated['search']) && is_string($validated['search'])
            ? trim($validated['search'])
            : null;

        if ($search !== null && $search !== '') {
            $filters['search'] = $search;
        }

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $filters['is_active'] = filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return CategoryResource::collection($queries->categories($actor, $filters));
    }

    public function store(StoreCategoryRequest $request, CreateCategory $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $category = $action->execute($request->validated(), $actor);

        return response()->json([
            'category' => new CategoryResource($category),
        ], 201);
    }

    public function update(
        UpdateCategoryRequest $request,
        ProductCategory $category,
        UpdateCategory $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $action->execute($category, $request->validated(), $actor);

        return response()->json([
            'category' => new CategoryResource($updated),
        ]);
    }
}
