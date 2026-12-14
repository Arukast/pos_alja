<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\StockOpname;
use App\Models\User;
use App\Modules\Inventory\Actions\CancelStockOpname;
use App\Modules\Inventory\Actions\CreateStockOpname;
use App\Modules\Inventory\Actions\FinalizeStockOpname;
use App\Modules\Inventory\Actions\UpdateStockOpname;
use App\Modules\Inventory\Http\Requests\CancelStockOpnameRequest;
use App\Modules\Inventory\Http\Requests\FinalizeStockOpnameRequest;
use App\Modules\Inventory\Http\Requests\ListStockOpnamesRequest;
use App\Modules\Inventory\Http\Requests\StoreStockOpnameRequest;
use App\Modules\Inventory\Http\Requests\UpdateStockOpnameRequest;
use App\Modules\Inventory\Http\Resources\StockOpnameResource;
use App\Modules\Inventory\Queries\StockOpnameList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class StockOpnameController extends Controller
{
    /** @var list<string> */
    private const RELATIONS = [
        'branch',
        'createdBy',
        'finalizedBy',
        'items.material',
    ];

    public function index(ListStockOpnamesRequest $request, StockOpnameList $opnames): AnonymousResourceCollection
    {
        $actor = $this->resolveActor($request);
        Gate::authorize('viewAny', StockOpname::class);

        return StockOpnameResource::collection(
            $opnames->paginate($actor, $request->validated())
        );
    }

    public function show(Request $request, StockOpname $opname): JsonResponse
    {
        $this->resolveActor($request);
        Gate::authorize('view', $opname);

        $loaded = StockOpname::query()
            ->with(self::RELATIONS)
            ->withCount('items')
            ->whereKey($opname->id)
            ->firstOrFail();

        return response()->json([
            'opname' => new StockOpnameResource($loaded),
        ]);
    }

    public function store(StoreStockOpnameRequest $request, CreateStockOpname $action): JsonResponse
    {
        $actor = $this->resolveActor($request);
        $opname = $action->execute($request->validated(), $actor);

        return response()->json([
            'opname' => new StockOpnameResource($opname),
        ], 201);
    }

    public function update(
        UpdateStockOpnameRequest $request,
        StockOpname $opname,
        UpdateStockOpname $action
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $updated = $action->execute($opname, $request->validated(), $actor);

        return response()->json([
            'opname' => new StockOpnameResource($updated),
        ]);
    }

    public function finalize(
        FinalizeStockOpnameRequest $request,
        StockOpname $opname,
        FinalizeStockOpname $action
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $finalized = $action->execute($opname, $actor);

        return response()->json([
            'opname' => new StockOpnameResource($finalized),
        ]);
    }

    public function cancel(
        CancelStockOpnameRequest $request,
        StockOpname $opname,
        CancelStockOpname $action
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $cancelled = $action->execute($opname, $actor);

        return response()->json([
            'opname' => new StockOpnameResource($cancelled),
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
}
