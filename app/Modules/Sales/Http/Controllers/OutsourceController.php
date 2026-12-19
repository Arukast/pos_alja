<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Modules\Sales\Actions\AssignOrderOutsource;
use App\Modules\Sales\Actions\CancelOrderOutsource;
use App\Modules\Sales\Actions\ReceiveOrderOutsource;
use App\Modules\Sales\Http\Requests\AssignOutsourceRequest;
use App\Modules\Sales\Http\Requests\ReceiveOutsourceRequest;
use App\Modules\Sales\Http\Resources\OrderResource;
use App\Modules\Sales\Http\Resources\OutsourceQueueItemResource;
use App\Modules\Sales\Queries\OutsourceQueue;
use App\Rules\BranchFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class OutsourceController extends Controller
{
    public function queue(Request $request, OutsourceQueue $queue): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewOutsourceQueue', Order::class);

        $validated = $request->validate([
            'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($actor)],
            'outsource_status' => ['nullable', 'string', 'in:at_vendor,received,all'],
            'supplier_id' => ['bail', 'nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'string', 'in:outsource_sent_at,ordered_at,file_name'],
            'direction' => ['nullable', 'string', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return OutsourceQueueItemResource::collection($queue->paginate($actor, [
            'branch_id' => $validated['branch_id'] ?? null,
            'outsource_status' => $validated['outsource_status'] ?? null,
            'supplier_id' => $validated['supplier_id'] ?? null,
            'search' => $validated['search'] ?? null,
            'sort' => $validated['sort'] ?? null,
            'direction' => $validated['direction'] ?? null,
            'per_page' => isset($validated['per_page']) ? (int) $validated['per_page'] : null,
        ]));
    }

    public function assign(
        AssignOutsourceRequest $request,
        Order $order,
        AssignOrderOutsource $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('manageOutsource', $order);

        return response()->json([
            'order' => new OrderResource($action->execute($order, $request->validated(), $actor)),
        ], 201);
    }

    public function receive(
        ReceiveOutsourceRequest $request,
        Order $order,
        ReceiveOrderOutsource $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('manageOutsource', $order);

        return response()->json([
            'order' => new OrderResource($action->execute($order, $request->validated(), $actor)),
        ]);
    }

    public function cancel(
        Request $request,
        Order $order,
        CancelOrderOutsource $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('manageOutsource', $order);

        return response()->json([
            'order' => new OrderResource($action->execute($order, $actor)),
        ]);
    }
}
