<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\Inventory\Actions\CreateSupplier;
use App\Modules\Inventory\Actions\DeleteSupplier;
use App\Modules\Inventory\Actions\RestoreSupplier;
use App\Modules\Inventory\Actions\ToggleSupplierStatus;
use App\Modules\Inventory\Actions\UpdateSupplier;
use App\Modules\Inventory\Http\Requests\ListSuppliersRequest;
use App\Modules\Inventory\Http\Requests\StoreSupplierRequest;
use App\Modules\Inventory\Http\Requests\UpdateSupplierRequest;
use App\Modules\Inventory\Http\Resources\SupplierResource;
use App\Modules\Inventory\Queries\SupplierList;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class SupplierController extends Controller
{
    public function index(ListSuppliersRequest $request, SupplierList $suppliers): AnonymousResourceCollection
    {
        $actor = $this->resolveActor($request);
        $filters = $request->validated();
        $branchId = is_string($filters['branch_id'] ?? null) ? $filters['branch_id'] : null;
        $search = trim((string) ($filters['search'] ?? ''));
        $filters['search'] = $search === '' ? null : $search;

        return SupplierResource::collection(
            $suppliers->paginate($actor, $filters, $branchId)
        );
    }

    public function show(Request $request, Supplier $supplier, SupplierList $suppliers): JsonResponse
    {
        $actor = $this->resolveActor($request);
        Gate::authorize('view', $supplier);

        $this->decorateOne($supplier, $actor, $suppliers);

        return response()->json([
            'supplier' => new SupplierResource($supplier),
        ]);
    }

    public function store(
        StoreSupplierRequest $request,
        CreateSupplier $action,
        SupplierList $suppliers,
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $supplier = $action->execute($request->validated(), $actor);

        $this->decorateOne($supplier, $actor, $suppliers);

        return response()->json([
            'supplier' => new SupplierResource($supplier),
        ], 201);
    }

    public function update(
        UpdateSupplierRequest $request,
        Supplier $supplier,
        UpdateSupplier $action,
        SupplierList $suppliers,
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $updated = $action->execute($supplier, $request->validated(), $actor);

        $this->decorateOne($updated, $actor, $suppliers);

        return response()->json([
            'supplier' => new SupplierResource($updated),
        ]);
    }

    public function status(
        Request $request,
        Supplier $supplier,
        ToggleSupplierStatus $action,
        SupplierList $suppliers,
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        Gate::authorize('toggleStatus', $supplier);
        $updated = $action->execute($supplier, $actor);

        $this->decorateOne($updated, $actor, $suppliers);

        return response()->json([
            'supplier' => new SupplierResource($updated),
        ]);
    }

    public function destroy(
        Request $request,
        Supplier $supplier,
        DeleteSupplier $action,
    ): Response {
        $actor = $this->resolveActor($request);
        Gate::authorize('delete', $supplier);
        $action->execute($supplier, $actor);

        return response()->noContent();
    }

    public function restore(
        Request $request,
        string $supplier,
        RestoreSupplier $action,
        SupplierList $suppliers,
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $model = Supplier::query()->withTrashed()->findOrFail($supplier);
        Gate::authorize('restore', $model);

        $restored = $action->execute($model, $actor);
        $this->decorateOne($restored, $actor, $suppliers);

        return response()->json([
            'supplier' => new SupplierResource($restored),
        ]);
    }

    private function resolveActor(Request $request): User
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        return $actor;
    }

    private function decorateOne(Supplier $supplier, User $actor, SupplierList $suppliers): void
    {
        $suppliers->decorate(new EloquentCollection([$supplier]), $actor);
    }
}
