<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReleaseDesign
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Order $order, User $actor): Order
    {
        $branchId = null;

        $released = DB::transaction(function () use ($order, $actor, &$branchId): Order {
            $locked = Order::query()
                ->with(['invoice', 'designer'])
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
                    'status' => 'Pesanan ini tidak dapat dilepas pada status ini.',
                ]);
            }

            $releasedId = $locked->designer_id;

            if ($releasedId === null) {
                throw ValidationException::withMessages([
                    'designer' => 'Pesanan ini belum diambil desainer.',
                ]);
            }

            $beforeStatus = (int) $locked->design_status;
            $releasedName = optional($locked->designer)->name ?? 'desainer lain';

            $locked->designer_id = null;
            $locked->design_status = 0;
            $locked->design_approved_at = null;
            $locked->save();
            $locked->load('designer');

            $branchId = $locked->invoice?->branch_id;

            $this->audit->record(
                $actor,
                'DESIGN_RELEASE',
                'Melepas desain pesanan '.($locked->file_name ?? 'item pesanan'),
                $locked,
                [
                    'before' => [
                        'designer_id' => $releasedId,
                        'designer_name' => $releasedName,
                        'design_status' => $beforeStatus,
                    ],
                    'after' => ['designer_id' => null, 'design_status' => 0],
                ],
                $branchId,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated($branchId, $actor);

        return $released;
    }
}
