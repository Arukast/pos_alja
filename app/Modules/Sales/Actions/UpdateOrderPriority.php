<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Order;
use App\Models\User;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;

final class UpdateOrderPriority
{
    public function execute(Order $order, User $actor, int $priority): Order
    {
        $branchId = null;

        $updated = DB::transaction(function () use ($order, $priority, &$branchId): Order {
            $locked = Order::query()
                ->with('invoice')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->priority = $priority;
            $locked->save();

            $branchId = $locked->invoice?->branch_id;

            return $locked;
        });

        SafeBroadcast::orderUpdated($branchId, $actor);

        return $updated;
    }
}
