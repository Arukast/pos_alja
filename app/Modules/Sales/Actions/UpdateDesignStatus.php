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

final class UpdateDesignStatus
{
    private const BACKWARD_NOTE_MESSAGE = 'Catatan wajib diisi untuk mengubah status desain ke belakang.';

    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Order $order, User $actor, int $status, ?string $note): Order
    {
        $branchId = null;

        $updated = DB::transaction(function () use ($order, $actor, $status, $note, &$branchId): Order {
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

            if (in_array((int) $locked->status, [2, 3, 4], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Pesanan ini tidak dapat diubah status desainnya pada status ini.',
                ]);
            }

            $current = (int) $locked->design_status;
            $backward = $status < $current;
            $beforeDesignerId = $locked->designer_id;
            $privileged = in_array($actor->role, ['owner', 'manager'], true);

            if (! $privileged) {
                if ($beforeDesignerId !== null && $beforeDesignerId !== $actor->id) {
                    throw new HttpException(
                        409,
                        'Desain sudah diambil oleh '.(optional($locked->designer)->name ?? 'desainer lain').'.'
                    );
                }

                if ($beforeDesignerId === null && ! ($current === 0 && $status === 1)) {
                    throw new HttpException(409, 'Desain belum diambil. Ambil desain terlebih dahulu.');
                }

                $forwardOneStep = $status === $current + 1;
                $unapprove = $current === 2 && $status === 1;

                if (! $forwardOneStep && ! $unapprove) {
                    throw ValidationException::withMessages([
                        'design_status' => 'Desainer hanya dapat memajukan status desain satu langkah.',
                    ]);
                }
            }

            if ($backward && mb_strlen(trim((string) $note)) < 3) {
                throw ValidationException::withMessages([
                    'note' => self::BACKWARD_NOTE_MESSAGE,
                ]);
            }

            if ($status === 2 && $current !== 2) {
                $locked->design_approved_at = now();
            } elseif ($current === 2 && $status !== 2) {
                $locked->design_approved_at = null;
            }

            $implicitClaim = ! $privileged && $beforeDesignerId === null && $current === 0 && $status === 1;

            if ($implicitClaim) {
                $locked->designer_id = $actor->id;
            }

            $locked->design_status = $status;
            $locked->save();

            if ($implicitClaim) {
                $locked->load('designer');
            }

            $branchId = $locked->invoice?->branch_id;

            $this->audit->record(
                $actor,
                'DESIGN_STATUS',
                'Mengubah status desain pesanan '.($locked->file_name ?? 'item pesanan'),
                $locked,
                [
                    'before' => ['design_status' => $current, 'designer_id' => $beforeDesignerId],
                    'after' => ['design_status' => $status, 'designer_id' => $locked->designer_id],
                    'note' => $note,
                ],
                $branchId,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated($branchId, $actor);

        return $updated;
    }
}
