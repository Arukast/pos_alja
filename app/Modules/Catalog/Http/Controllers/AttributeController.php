<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\User;
use App\Modules\Catalog\Actions\CopyAttribute;
use App\Modules\Catalog\Actions\CopyAttributeMulti;
use App\Modules\Catalog\Actions\CreateAttribute;
use App\Modules\Catalog\Actions\UpdateAttribute;
use App\Modules\Catalog\Http\Requests\CopyAttributeMultiRequest;
use App\Modules\Catalog\Http\Requests\CopyAttributeRequest;
use App\Modules\Catalog\Http\Requests\ListAttributesRequest;
use App\Modules\Catalog\Http\Requests\StoreAttributeRequest;
use App\Modules\Catalog\Http\Requests\UpdateAttributeRequest;
use App\Modules\Catalog\Http\Resources\AttributeResource;
use App\Modules\Catalog\Queries\CatalogQueries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class AttributeController extends Controller
{
    public function index(ListAttributesRequest $request, CatalogQueries $queries): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $validated = $request->validated();
        $branchId = isset($validated['branch_id']) && is_string($validated['branch_id'])
            ? $validated['branch_id']
            : null;
        $filters = [
            'sort' => $validated['sort'] ?? null,
            'direction' => $validated['direction'] ?? null,
        ];

        $search = isset($validated['search']) && is_string($validated['search'])
            ? trim($validated['search'])
            : null;

        if ($search !== null && $search !== '') {
            $filters['search'] = $search;
        }

        if (isset($validated['type']) && is_string($validated['type']) && $validated['type'] !== '') {
            $filters['type'] = $validated['type'];
        }

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $filters['is_active'] = filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('page', $validated)) {
            $filters['page'] = $validated['page'] === null ? null : (int) $validated['page'];
        }

        if (array_key_exists('per_page', $validated)) {
            $filters['per_page'] = $validated['per_page'] === null ? null : (int) $validated['per_page'];
        }

        return AttributeResource::collection(
            $queries->attributes($actor, $branchId, $filters)
        );
    }

    public function store(StoreAttributeRequest $request, CreateAttribute $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $attribute = $action->execute($request->validated(), $actor);

        return response()->json([
            'attribute' => new AttributeResource($attribute),
        ], 201);
    }

    public function update(
        UpdateAttributeRequest $request,
        Attribute $attribute,
        UpdateAttribute $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $action->execute($attribute, $request->validated(), $actor);

        return response()->json([
            'attribute' => new AttributeResource($updated),
        ]);
    }

    public function copy(
        CopyAttributeRequest $request,
        Attribute $attribute,
        CopyAttribute $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $copy = $action->execute($attribute, (string) $request->validated('branch_id'), $actor);

        return response()->json([
            'attribute' => new AttributeResource($copy),
        ], 201);
    }

    public function copyMulti(
        CopyAttributeMultiRequest $request,
        Attribute $attribute,
        CopyAttributeMulti $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $attributes = $action->execute($attribute, $request->validated(), $actor);

        return response()->json([
            'attributes' => AttributeResource::collection($attributes)->resolve($request),
        ], 201);
    }
}
