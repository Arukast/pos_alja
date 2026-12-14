<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Material;
use App\Models\User;
use App\Modules\Catalog\Actions\ActivateMaterial;
use App\Modules\Catalog\Actions\CopyMaterial;
use App\Modules\Catalog\Actions\RestockMaterial;
use App\Modules\Catalog\Actions\SetMaterialActive;
use App\Modules\Catalog\Actions\SetMaterialBranchAvailability;
use App\Modules\Catalog\Actions\SetMaterialBranchPrice;
use App\Modules\Catalog\Actions\SetMinimumStock;
use App\Modules\Catalog\Http\Requests\ActivateMaterialRequest;
use App\Modules\Catalog\Http\Requests\AdjustStockRequest;
use App\Modules\Catalog\Http\Requests\CopyMaterialRequest;
use App\Modules\Catalog\Http\Requests\RestockMaterialRequest;
use App\Modules\Catalog\Http\Requests\SetMaterialBranchPriceRequest;
use App\Modules\Catalog\Http\Requests\SetMinimumStockRequest;
use App\Modules\Catalog\Http\Requests\StoreMaterialRequest;
use App\Modules\Catalog\Http\Requests\UpdateMaterialActiveRequest;
use App\Modules\Catalog\Http\Requests\UpdateMaterialBranchAvailabilityRequest;
use App\Modules\Catalog\Http\Resources\MaterialResource;
use App\Modules\Catalog\Http\Resources\ProductionMaterialResource;
use App\Modules\Catalog\Queries\MaterialQueries;
use App\Modules\Inventory\Actions\AdjustStock;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use App\Support\MaterialUnit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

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

    public function store(
        StoreMaterialRequest $request,
        InventoryService $inventory,
        AuditLogger $audit
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $data = $request->validated();
        $initialStock = (float) ($data['initial_stock'] ?? 0);
        $minStock = (float) ($data['min_stock'] ?? 0);

        $material = DB::transaction(function () use ($actor, $data, $inventory, $audit, $initialStock, $minStock): Material {
            $material = $inventory->createGlobalMaterial($data);

            $branches = $actor->role === 'owner'
                ? Branch::query()->get()
                : Branch::query()->whereKey($actor->branch_id)->get();

            foreach ($branches as $branch) {
                $inventory->initializeBranchStock(
                    $material->id,
                    $branch->id,
                    $initialStock,
                    $minStock
                );
            }

            $audit->record(
                $actor,
                'CREATE',
                "Membuat bahan: {$material->name}",
                $material,
                ['after' => $this->snapshot($material)],
            );

            return $material;
        });

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ], 201);
    }

    public function update(Request $request, Material $material, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('update', $material);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'product_category_id' => ['required', 'uuid', 'exists:product_categories,id'],
            'type' => ['nullable', 'string', 'max:50'],
            'dimensions' => ['nullable', 'string', 'max:100'],
            'unit' => ['sometimes', 'string', Rule::in(MaterialUnit::VALUES)],
            'cost' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
            'price' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
        ]);

        DB::transaction(function () use ($material, $data, $actor, $audit): void {
            $before = $this->snapshot($material);

            $material->update($data);

            $audit->record(
                $actor,
                'UPDATE',
                "Memperbarui bahan: {$material->name}",
                $material,
                [
                    'before' => $before,
                    'after' => $this->snapshot($material),
                ],
            );
        });

        return response()->json([
            'material' => new MaterialResource(
                $material->fresh(['category', 'branchStocks.branch'])
            ),
        ]);
    }

    public function destroy(Request $request, Material $material, InventoryService $inventory, AuditLogger $audit): Response
    {
        Gate::authorize('delete', $material);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        DB::transaction(function () use ($material, $inventory, $actor, $audit): void {
            $before = $this->snapshot($material);

            $inventory->deleteGlobalMaterial($material->id);

            $audit->record(
                $actor,
                'DELETE',
                "Menghapus bahan: {$material->name}",
                $material,
                [
                    'before' => $before,
                    'after' => null,
                ],
            );
        });

        return response()->noContent();
    }

    public function restore(Request $request, string $material, AuditLogger $audit): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $model = Material::query()->withTrashed()->findOrFail($material);
        Gate::authorize('restore', $model);

        DB::transaction(function () use ($model, $actor, $audit): void {
            $wasTrashed = $model->trashed();

            $model->restore();

            if ($wasTrashed) {
                $audit->record(
                    $actor,
                    'RESTORE',
                    "Memulihkan bahan: {$model->name}",
                    $model,
                    ['after' => $this->snapshot($model)],
                );
            }
        });

        return response()->json([
            'material' => new MaterialResource(
                $model->fresh(['category', 'branchStocks.branch'])
            ),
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

    /**
     * @return array{
     *     name: string,
     *     product_category_id: string,
     *     type: string|null,
     *     dimensions: string|null,
     *     unit: string,
     *     cost: string,
     *     price: string
     * }
     */
    private function snapshot(Material $material): array
    {
        return [
            'name' => $material->name,
            'product_category_id' => $material->product_category_id,
            'type' => $material->type,
            'dimensions' => $material->dimensions,
            'unit' => $material->unit,
            'cost' => Decimal::money($material->cost),
            'price' => Decimal::money($material->price),
        ];
    }
}
