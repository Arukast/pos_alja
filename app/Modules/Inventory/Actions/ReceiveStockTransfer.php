<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use App\Support\WeightedAverageCost;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReceiveStockTransfer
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

    public function execute(StockTransfer $transfer, User $actor): StockTransfer
    {
        /** @var StockTransfer $result */
        $result = DB::transaction(function () use ($transfer, $actor): StockTransfer {
            $locked = StockTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'in_transit') {
                throw ValidationException::withMessages([
                    'status' => 'Mutasi stok tidak dapat diterima karena statusnya bukan dalam pengiriman.',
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

            $materials = Material::withTrashed()
                ->whereIn('id', $materialIds)
                ->get()
                ->keyBy('id');

            $destinationBranchId = (string) $locked->destination_branch_id;
            $lockedStocks = $this->inventory->lockStockRows($destinationBranchId, $materialIds);

            /** @var list<array<string, mixed>> $auditedItems */
            $auditedItems = [];

            foreach ($items as $item) {
                $materialId = (string) $item->material_id;
                $quantity = (float) $item->quantity;
                $unitCost = (float) $item->unit_cost;
                $material = $materials->get($materialId);
                $stock = $lockedStocks->get($materialId);

                $oldStock = $stock instanceof MaterialBranchStock ? (float) $stock->current_stock : 0.0;
                $oldCost = $stock instanceof MaterialBranchStock && $stock->cost !== null
                    ? (float) $stock->cost
                    : (float) ($material instanceof Material ? $material->cost : 0);

                $blended = WeightedAverageCost::blend($oldStock, $oldCost, $quantity, $unitCost);

                $this->inventory->applyMovement(
                    $materialId,
                    $destinationBranchId,
                    'transfer_in',
                    $quantity,
                    referenceType: 'stock_transfer',
                    referenceId: (string) $locked->id,
                    actor: $actor,
                );

                if ($stock instanceof MaterialBranchStock && $blended !== null) {
                    $stock->cost = $blended;
                    $stock->save();
                }

                $auditedItems[] = [
                    'material_id' => $materialId,
                    'quantity' => Decimal::money($quantity),
                    'unit_cost' => Decimal::money($item->unit_cost),
                    'old_stock' => Decimal::money($oldStock),
                    'old_cost' => Decimal::money($oldCost),
                    'blended_cost' => $blended,
                ];
            }

            $receivedAt = now();
            $locked->status = 'received';
            $locked->received_by = $actor->id;
            $locked->received_at = $receivedAt;
            $locked->save();

            $this->audit->record(
                $actor,
                'STOCK_TRANSFER_RECEIVE',
                "Menerima mutasi stok: {$locked->transfer_number}",
                $locked,
                [
                    'transfer_number' => $locked->transfer_number,
                    'source_branch_id' => $locked->source_branch_id,
                    'destination_branch_id' => $destinationBranchId,
                    'received_at' => $receivedAt->toIso8601String(),
                    'items' => $auditedItems,
                ],
                $destinationBranchId,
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
