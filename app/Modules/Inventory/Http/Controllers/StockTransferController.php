<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\StockTransfer;
use App\Models\User;
use App\Modules\Inventory\Actions\CancelStockTransfer;
use App\Modules\Inventory\Actions\CreateStockTransfer;
use App\Modules\Inventory\Actions\ReceiveStockTransfer;
use App\Modules\Inventory\Http\Requests\CancelStockTransferRequest;
use App\Modules\Inventory\Http\Requests\ListStockTransfersRequest;
use App\Modules\Inventory\Http\Requests\ReceiveStockTransferRequest;
use App\Modules\Inventory\Http\Requests\StoreStockTransferRequest;
use App\Modules\Inventory\Http\Resources\StockTransferResource;
use App\Modules\Inventory\Queries\StockTransferList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class StockTransferController extends Controller
{
    /** @var list<string> */
    private const RELATIONS = [
        'sourceBranch',
        'destinationBranch',
        'createdBy',
        'receivedBy',
        'cancelledBy',
        'items.material',
    ];

    public function index(ListStockTransfersRequest $request, StockTransferList $transfers): AnonymousResourceCollection
    {
        $actor = $this->resolveActor($request);
        Gate::authorize('viewAny', StockTransfer::class);

        return StockTransferResource::collection(
            $transfers->paginate($actor, $request->validated())
        );
    }

    public function branchOptions(Request $request): JsonResponse
    {
        $this->resolveActor($request);
        Gate::authorize('viewAny', StockTransfer::class);

        $branches = Branch::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(fn (Branch $branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
            ])
            ->values()
            ->all();

        return response()->json($branches);
    }

    public function show(Request $request, StockTransfer $transfer): JsonResponse
    {
        $this->resolveActor($request);
        Gate::authorize('view', $transfer);

        $transfer->load(self::RELATIONS);

        return response()->json([
            'transfer' => new StockTransferResource($transfer),
        ]);
    }

    public function store(StoreStockTransferRequest $request, CreateStockTransfer $action): JsonResponse
    {
        $actor = $this->resolveActor($request);
        $transfer = $action->execute($request->validated(), $actor);

        return response()->json([
            'transfer' => new StockTransferResource($transfer),
        ], 201);
    }

    public function receive(
        ReceiveStockTransferRequest $request,
        StockTransfer $transfer,
        ReceiveStockTransfer $action
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $updated = $action->execute($transfer, $actor);

        return response()->json([
            'transfer' => new StockTransferResource($updated),
        ]);
    }

    public function cancel(
        CancelStockTransferRequest $request,
        StockTransfer $transfer,
        CancelStockTransfer $action
    ): JsonResponse {
        $actor = $this->resolveActor($request);
        $reason = (string) $request->validated()['reason'];
        $updated = $action->execute($transfer, $reason, $actor);

        return response()->json([
            'transfer' => new StockTransferResource($updated),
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
