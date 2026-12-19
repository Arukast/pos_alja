<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Modules\Sales\Actions\ClaimDesign;
use App\Modules\Sales\Actions\ReleaseDesign;
use App\Modules\Sales\Actions\UpdateDesignStatus;
use App\Modules\Sales\Http\Requests\UpdateDesignStatusRequest;
use App\Modules\Sales\Http\Resources\DesignOrderResource;
use App\Modules\Sales\Http\Resources\OrderResource;
use App\Modules\Sales\Queries\DesignQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class DesignController extends Controller
{
    public function queue(Request $request, DesignQueue $queue): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewDesignQueue', Order::class);

        $validated = $request->validate([
            'status' => ['nullable', 'integer', 'in:0,1,2'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', 'in:priority,deadline,ordered_at,design_status'],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
            'branch_id' => $actor->role === 'owner'
                ? ['nullable', 'string', 'regex:/^(all|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i']
                : ['nullable', 'string', 'max:36'],
        ]);

        return DesignOrderResource::collection($queue->paginate($actor, [
            'branch_id' => $validated['branch_id'] ?? null,
            'status' => isset($validated['status']) ? (int) $validated['status'] : null,
            'search' => $validated['search'] ?? null,
            'sort' => $validated['sort'] ?? null,
            'direction' => $validated['direction'] ?? null,
        ]));
    }

    public function updateStatus(
        UpdateDesignStatusRequest $request,
        Order $order,
        UpdateDesignStatus $action
    ): JsonResponse {
        Gate::authorize('updateDesignStatus', $order);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $validated = $request->validated();

        return response()->json([
            'order' => new OrderResource(
                $action->execute($order, $actor, (int) $validated['status'], $validated['note'] ?? null)
            ),
        ]);
    }

    public function claim(Request $request, Order $order, ClaimDesign $action): JsonResponse
    {
        Gate::authorize('claimDesign', $order);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        return response()->json([
            'order' => new OrderResource($action->execute($order, $actor)),
        ]);
    }

    public function release(Request $request, Order $order, ReleaseDesign $action): JsonResponse
    {
        Gate::authorize('releaseDesign', $order);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        return response()->json([
            'order' => new OrderResource($action->execute($order, $actor)),
        ]);
    }
}
