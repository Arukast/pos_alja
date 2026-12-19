<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AttributeType;
use App\Models\User;
use App\Modules\Catalog\Actions\CreateAttributeType;
use App\Modules\Catalog\Actions\UpdateAttributeType;
use App\Modules\Catalog\Http\Requests\ListAttributeTypesRequest;
use App\Modules\Catalog\Http\Requests\StoreAttributeTypeRequest;
use App\Modules\Catalog\Http\Requests\UpdateAttributeTypeRequest;
use App\Modules\Catalog\Http\Resources\AttributeTypeResource;
use App\Modules\Catalog\Queries\CatalogQueries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class AttributeTypeController extends Controller
{
    public function index(ListAttributeTypesRequest $request, CatalogQueries $queries): AnonymousResourceCollection
    {
        $validated = $request->validated();

        return AttributeTypeResource::collection($queries->attributeTypes([
            'sort' => $validated['sort'] ?? null,
            'direction' => $validated['direction'] ?? null,
            'page' => isset($validated['page']) && is_numeric($validated['page']) ? (int) $validated['page'] : null,
            'per_page' => isset($validated['per_page']) && is_numeric($validated['per_page']) ? (int) $validated['per_page'] : null,
        ]));
    }

    public function store(StoreAttributeTypeRequest $request, CreateAttributeType $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $type = $action->execute($request->validated(), $actor);

        return response()->json([
            'attribute_type' => new AttributeTypeResource($type),
        ], 201);
    }

    public function update(
        UpdateAttributeTypeRequest $request,
        AttributeType $type,
        UpdateAttributeType $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $action->execute($type, $request->validated(), $actor);

        return response()->json([
            'attribute_type' => new AttributeTypeResource($updated),
        ]);
    }
}
