<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CancelStockTransfer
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

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(StockTransfer $transfer, string $reason, User $actor): StockTransfer
    {
        /** @var StockTransfer $result */
        $result = DB::transaction(function () use ($transfer, $reason, $actor): StockTransfer {
            $locked = StockTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'in_transit') {
                throw ValidationException::withMessages([
                    'status' => 'Mutasi stok hanya dapat dibatalkan selama berstatus dalam pengiriman.',
                ]);
            }

            $items = StockTransferItem::query()
                ->where('stock_transfer_id', $locked->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            $materialIds = $items
                ->map(static fn (StockTransferItem $item): string => (string) $item->material_id)
                ->all();

            $sourceBranchId = (string) $locked->source_branch_id;
            $this->inventory->lockStockRows($sourceBranchId, $materialIds);

            /** @var list<array{material_id: string, quantity: string}> $auditedItems */
            $auditedItems = [];

            foreach ($items as $item) {
                $materialId = (string) $item->material_id;
                $quantity = (float) $item->quantity;

                $this->inventory->applyMovement(
                    $materialId,
                    $sourceBranchId,
                    'transfer_reversal',
                    $quantity,
                    reason: $reason,
                    referenceType: 'stock_transfer',
                    referenceId: (string) $locked->id,
                    actor: $actor,
                );

                $auditedItems[] = [
                    'material_id' => $materialId,
                    'quantity' => Decimal::money($quantity),
                ];
            }

            $cancelledAt = now();
            $locked->status = 'cancelled';
            $locked->cancelled_by = $actor->id;
            $locked->cancelled_at = $cancelledAt;
            $locked->cancel_reason = $reason;
            $locked->save();

            $this->audit->record(
                $actor,
                'STOCK_TRANSFER_CANCEL',
                "Membatalkan mutasi stok: {$locked->transfer_number}",
                $locked,
                [
                    'transfer_number' => $locked->transfer_number,
                    'source_branch_id' => $sourceBranchId,
                    'destination_branch_id' => $locked->destination_branch_id,
                    'reason' => $reason,
                    'cancelled_at' => $cancelledAt->toIso8601String(),
                    'items' => $auditedItems,
                ],
                $sourceBranchId,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated((string) $result->source_branch_id, $actor);
        SafeBroadcast::orderUpdated((string) $result->destination_branch_id, $actor);

        return StockTransfer::query()
            ->with(self::RELATIONS)
            ->whereKey($result->id)
            ->firstOrFail();
    }
}
