<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Material;
use App\Models\User;
use App\Modules\Catalog\Actions\ActivateMaterial;
use App\Modules\Catalog\Actions\CopyMaterial;
use App\Modules\Catalog\Actions\CreateMaterial;
use App\Modules\Catalog\Actions\DeleteMaterial;
use App\Modules\Catalog\Actions\RestockMaterial;
use App\Modules\Catalog\Actions\RestoreMaterial;
use App\Modules\Catalog\Actions\SetMaterialActive;
use App\Modules\Catalog\Actions\SetMaterialBranchAvailability;
use App\Modules\Catalog\Actions\SetMaterialBranchPrice;
use App\Modules\Catalog\Actions\SetMinimumStock;
use App\Modules\Catalog\Actions\UpdateMaterial;
use App\Modules\Catalog\Http\Requests\ActivateMaterialRequest;
use App\Modules\Catalog\Http\Requests\AdjustStockRequest;
use App\Modules\Catalog\Http\Requests\CopyMaterialRequest;
use App\Modules\Catalog\Http\Requests\RestockMaterialRequest;
use App\Modules\Catalog\Http\Requests\SetMaterialBranchPriceRequest;
use App\Modules\Catalog\Http\Requests\SetMinimumStockRequest;
use App\Modules\Catalog\Http\Requests\StoreMaterialRequest;
use App\Modules\Catalog\Http\Requests\UpdateMaterialActiveRequest;
use App\Modules\Catalog\Http\Requests\UpdateMaterialBranchAvailabilityRequest;
use App\Modules\Catalog\Http\Requests\UpdateMaterialRequest;
use App\Modules\Catalog\Http\Resources\MaterialResource;
use App\Modules\Catalog\Http\Resources\ProductionMaterialResource;
use App\Modules\Catalog\Queries\MaterialQueries;
use App\Modules\Inventory\Actions\AdjustStock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class MaterialController extends Controller
{
    public function index(Request $request, MaterialQueries $queries): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewAny', Material::class);

        $branchId = $request->query('branch_id');
        $search = trim($request->string('search')->toString());

        $materials = $queries->paginate($actor, [
            'branch_id' => is_string($branchId) ? $branchId : null,
            'search' => $search === '' ? null : $search,
            'include_deleted' => $request->boolean('include_deleted'),
            'low_stock' => $request->boolean('low_stock'),
            'sort' => $request->query('sort'),
            'direction' => $request->query('direction'),
        ]);

        if ($actor->role === 'production') {
            return ProductionMaterialResource::collection($materials);
        }

        return MaterialResource::collection($materials)->additional([
            'available_total' => $queries->availableCount($actor, is_string($branchId) ? $branchId : null),
        ]);
    }

    public function store(StoreMaterialRequest $request, CreateMaterial $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $material = $action->execute($request->validated(), $actor);

        return response()->json([
            'material' => new MaterialResource($material),
        ], 201);
    }

    public function update(
        UpdateMaterialRequest $request,
        Material $material,
        UpdateMaterial $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $action->execute($material, $request->validated(), $actor);

        return response()->json([
            'material' => new MaterialResource($updated),
        ]);
    }

    public function destroy(Request $request, Material $material, DeleteMaterial $action): Response
    {
        Gate::authorize('delete', $material);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($material, $actor);

        return response()->noContent();
    }

    public function restore(Request $request, string $material, RestoreMaterial $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $model = Material::query()->withTrashed()->findOrFail($material);
        Gate::authorize('restore', $model);

        $restored = $action->execute($model, $actor);

        return response()->json([
            'material' => new MaterialResource($restored),
        ]);
    }

    public function stock(
        RestockMaterialRequest $request,
        Material $material,
        RestockMaterial $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($material, $request->validated(), $actor);

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ]);
    }

    public function adjust(
        AdjustStockRequest $request,
        Material $material,
        AdjustStock $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($material, $request->validated(), $actor);

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ]);
    }

    public function activate(
        ActivateMaterialRequest $request,
        Material $material,
        ActivateMaterial $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($material, $request->validated(), $actor);

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ]);
    }

    public function minStock(
        SetMinimumStockRequest $request,
        Material $material,
        SetMinimumStock $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($material, $request->validated(), $actor);

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ]);
    }

    public function active(
        UpdateMaterialActiveRequest $request,
        Material $material,
        SetMaterialActive $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($material, (bool) $request->validated('is_active'), $actor);

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ]);
    }

    public function branchAvailability(
        UpdateMaterialBranchAvailabilityRequest $request,
        Material $material,
        SetMaterialBranchAvailability $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($material, $request->validated(), $actor);

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ]);
    }

    public function branchPrice(
        SetMaterialBranchPriceRequest $request,
        Material $material,
        SetMaterialBranchPrice $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute($material, $request->validated(), $actor);

        $fresh = $material->fresh(['category', 'branchStocks.branch']);

        if ($actor->role === 'owner') {
            $fresh?->setAttribute('resolved_stock_branch_id', (string) $request->validated('branch_id'));
        }

        return response()->json([
            'material' => new MaterialResource($fresh),
        ]);
    }

    public function copy(
        CopyMaterialRequest $request,
        Material $material,
        CopyMaterial $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $action->execute(
            $material,
            (string) $request->validated('source_branch_id'),
            (string) $request->validated('branch_id'),
            $actor,
        );

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ], 201);
    }

    public function similar(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('create', Material::class);

        $name = trim($request->string('name')->toString());

        $materials = Material::query()
            ->with(['category', 'branchStocks.branch'])
            ->when($name !== '', fn ($query) => $query->whereLike('name', "%{$name}%", false))
            ->orderBy('name')
            ->limit(5)
            ->get();

        return MaterialResource::collection($materials);
    }
}
