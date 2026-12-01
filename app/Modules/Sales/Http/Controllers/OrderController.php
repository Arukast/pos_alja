<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Modules\Sales\Actions\UpdateOrderPriority;
use App\Modules\Sales\Http\Requests\UpdateOrderPriorityRequest;
use App\Modules\Sales\Http\Resources\OrderResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class OrderController extends Controller
{
    public function updatePriority(
        UpdateOrderPriorityRequest $request,
        Order $order,
        UpdateOrderPriority $action
    ): JsonResponse {
        Gate::authorize('updatePriority', $order);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        return response()->json([
            'order' => new OrderResource(
                $action->execute($order, $actor, (int) $request->validated('priority'))
            ),
        ]);
    }
}
