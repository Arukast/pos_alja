<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateOrderPriority
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Order $order, User $actor, int $priority): Order
    {
        $branchId = null;

        $updated = DB::transaction(function () use ($order, $actor, $priority, &$branchId): Order {
            $locked = Order::query()
                ->with('invoice')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->invoice === null || (int) $locked->invoice->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice pesanan ini sudah dibatalkan.',
                ]);
            }

            if (in_array((int) $locked->status, [2, 4], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Pesanan ini tidak dapat diubah prioritasnya pada status ini.',
                ]);
            }

            $before = (int) $locked->priority;
            $locked->priority = $priority;
            $locked->save();

            $branchId = $locked->invoice?->branch_id;

            $this->audit->record(
                $actor,
                'ORDER_PRIORITY',
                'Mengubah prioritas pesanan '.($locked->file_name ?? 'item pesanan'),
                $locked,
                [
                    'before' => ['priority' => $before],
                    'after' => ['priority' => $priority],
                ],
                $branchId,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated($branchId, $actor);

        return $updated;
    }
}
