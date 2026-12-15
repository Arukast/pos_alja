<?php

declare(strict_types=1);

namespace App\Modules\Production\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Modules\Production\Actions\CompleteProduction;
use App\Modules\Production\Actions\FailProduction;
use App\Modules\Production\Actions\ReopenProduction;
use App\Modules\Production\Actions\StartProduction;
use App\Modules\Production\Http\Requests\FailProductionRequest;
use App\Modules\Production\Http\Resources\ProductionQueueResource;
use App\Modules\Production\Queries\ProductionQueue;
use App\Modules\Production\Queries\WasteByUnit;
use App\Rules\BranchFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class ProductionController extends Controller
{
    public function queue(
        Request $request,
        ProductionQueue $queue
    ): AnonymousResourceCollection {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewQueue', Order::class);

        $validated = $request->validate([
            'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($actor)],
            'status' => ['nullable', 'integer', 'in:0,1,3'],
            'search' => ['nullable', 'string', 'max:255'],
            'blocked' => ['nullable', 'boolean'],
        ]);

        return ProductionQueueResource::collection($queue->paginate($actor, [
            'branch_id' => $validated['branch_id'] ?? null,
            'status' => isset($validated['status']) ? (int) $validated['status'] : null,
            'search' => $validated['search'] ?? null,
            'sort' => $request->query('sort'),
            'direction' => $request->query('direction'),
            'blocked' => (bool) ($validated['blocked'] ?? false),
        ]));
    }

    public function start(
        Request $request,
        Order $order,
        StartProduction $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('start', $order);

        return response()->json([
            'order' => new ProductionQueueResource($action->execute($order, $actor)),
        ]);
    }

    public function complete(
        Request $request,
        Order $order,
        CompleteProduction $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('complete', $order);

        return response()->json([
            'order' => new ProductionQueueResource($action->execute($order, $actor)),
        ]);
    }

    public function fail(
        FailProductionRequest $request,
        Order $order,
        FailProduction $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $data = $request->validated();
        $data['note'] = (string) ($data['note'] ?? '');

        return response()->json([
            'order' => new ProductionQueueResource(
                $action->execute($order, $actor, $data)
            ),
        ]);
    }

    public function reopen(
        Request $request,
        Order $order,
        ReopenProduction $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('reopen', $order);

        return response()->json([
            'order' => new ProductionQueueResource($action->execute($order, $actor)),
        ]);
    }

    public function summary(Request $request, WasteByUnit $wasteByUnit): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewSummary', Order::class);

        $branchId = $actor->branch_id;

        $orders = Order::query()
            ->where('orders.is_outsourced', false)
            ->whereHas('invoice', fn (Builder $query) => $query->where('status', '!=', 3));

        if ($branchId === null) {
            $orders->whereRaw('1 = 0');
        } else {
            $orders->whereHas('invoice', fn (Builder $query) => $query->where('branch_id', $branchId));
        }

        $clearedOrders = (clone $orders)
            ->whereHas('invoice', fn (Builder $query) => $query->paymentClearedForProduction());

        $queued = (clone $clearedOrders)
            ->where('status', 0)
            ->where(function (Builder $query): void {
                $query->where('requires_design', false)->orWhere('design_status', 2);
            })
            ->count();
        $waitingPayment = (clone $orders)
            ->where('status', 0)
            ->whereHas('invoice', fn (Builder $query) => $query->waitingPaymentForProduction())
            ->count();
        $waitingDesign = (clone $clearedOrders)
            ->where('status', 0)
            ->where('requires_design', true)
            ->where('design_status', '!=', 2)
            ->count();
        $processing = (clone $clearedOrders)->where('status', 1)->count();
        $completedToday = (clone $clearedOrders)
            ->where('status', 2)
            ->whereDate('updated_at', now()->toDateString())
            ->count();
        $failed = (clone $clearedOrders)->where('status', 3)->count();

        return response()->json([
            'queued' => $queued,
            'waiting_payment' => $waitingPayment,
            'waiting_design' => $waitingDesign,
            'processing' => $processing,
            'completed_today' => $completedToday,
            'failed' => $failed,
            'waste_today_by_unit' => $wasteByUnit->forBranch($branchId),
        ]);
    }
}
