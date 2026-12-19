<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ClaimDesign
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Order $order, User $actor): Order
    {
        $branchId = null;
        $broadcast = false;

        $claimed = DB::transaction(function () use ($order, $actor, &$branchId, &$broadcast): Order {
            $locked = Order::query()
                ->with(['invoice', 'designer'])
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->requires_design) {
                throw ValidationException::withMessages([
                    'design_status' => 'Pesanan ini tidak memerlukan desain.',
                ]);
            }

            if ($locked->invoice === null || (int) $locked->invoice->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice pesanan ini sudah dibatalkan.',
                ]);
            }

            if (in_array((int) $locked->status, [2, 4], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Pesanan ini tidak dapat diambil pada status ini.',
                ]);
            }

            $beforeStatus = (int) $locked->design_status;

            if ($beforeStatus === 2) {
                throw new HttpException(409, 'Desain sudah disetujui dan tidak dapat diambil.');
            }

            if ($locked->designer_id === $actor->id) {
                return $locked;
            }

            if ($locked->designer_id !== null) {
                throw new HttpException(
                    409,
                    'Desain sudah diambil oleh '.(optional($locked->designer)->name ?? 'desainer lain').'.'
                );
            }

            $locked->designer_id = $actor->id;
            $locked->design_status = 1;
            $locked->design_approved_at = null;
            $locked->save();
            $locked->load('designer');

            $branchId = $locked->invoice?->branch_id;
            $broadcast = true;

            $this->audit->record(
                $actor,
                'DESIGN_CLAIM',
                'Mengambil desain pesanan '.($locked->file_name ?? 'item pesanan'),
                $locked,
                [
                    'before' => ['designer_id' => null, 'design_status' => $beforeStatus],
                    'after' => ['designer_id' => $actor->id, 'design_status' => 1],
                ],
                $branchId,
            );

            return $locked;
        });

        if ($broadcast) {
            SafeBroadcast::orderUpdated($branchId, $actor);
        }

        return $claimed;
    }
}
