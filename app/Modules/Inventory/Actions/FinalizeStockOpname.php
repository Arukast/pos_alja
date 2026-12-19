<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\MaterialBranchStock;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FinalizeStockOpname
{
    /** @var list<string> */
    private const RELATIONS = [
        'branch',
        'createdBy',
        'finalizedBy',
        'items.material',
    ];

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(StockOpname $opname, User $actor): StockOpname
    {
        /** @var StockOpname $result */
        $result = DB::transaction(function () use ($opname, $actor): StockOpname {
            $locked = StockOpname::query()->whereKey($opname->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Stok opname tidak dapat difinalisasi karena sudah difinalisasi atau dibatalkan.',
                ]);
            }

            $items = StockOpnameItem::query()
                ->where('stock_opname_id', $locked->id)
                ->orderBy('material_id')
                ->lockForUpdate()
                ->get();

            if ($items->contains(static fn (StockOpnameItem $item): bool => $item->physical_quantity === null)) {
                throw ValidationException::withMessages([
                    'items' => 'Semua bahan pada sesi opname harus diisi jumlah fisiknya sebelum finalisasi.',
                ]);
            }

            $branchId = (string) $locked->branch_id;
            $materialIds = $items
                ->map(static fn (StockOpnameItem $item): string => (string) $item->material_id)
                ->all();

            $lockedStocks = $this->inventory->lockStockRows($branchId, $materialIds);
            $totalVarianceValue = '0.00';

            /** @var list<array<string, string>> $auditedItems */
            $auditedItems = [];

            foreach ($items as $item) {
                $materialId = (string) $item->material_id;
                $stock = $lockedStocks->get($materialId);
                $systemQuantity = Decimal::money(
                    $stock instanceof MaterialBranchStock ? $stock->current_stock : 0
                );
                $unitCost = Decimal::money(MaterialPricing::effective($materialId, $branchId)['cost']);
                $physicalQuantity = Decimal::money($item->physical_quantity);
                $varianceQuantity = round((float) $physicalQuantity - (float) $systemQuantity, 2);
                $varianceQuantityString = Decimal::money($varianceQuantity);
                $varianceValue = Decimal::multiply($varianceQuantityString, $unitCost);

                $item->system_quantity = $systemQuantity;
                $item->unit_cost = $unitCost;
                $item->variance_quantity = $varianceQuantityString;
                $item->variance_value = $varianceValue;
                $item->save();

                if (abs($varianceQuantity) > 0.0001) {
                    $this->inventory->applyMovement(
                        $materialId,
                        $branchId,
                        'opname',
                        (float) $physicalQuantity,
                        reason: "Stok Opname {$locked->opname_number}",
                        referenceType: 'stock_opname',
                        referenceId: (string) $locked->id,
                        actor: $actor,
                        absolute: true,
                    );
                }

                $totalVarianceValue = Decimal::add($totalVarianceValue, $varianceValue);

                $auditedItems[] = [
                    'material_id' => $materialId,
                    'system_quantity' => $systemQuantity,
                    'physical_quantity' => $physicalQuantity,
                    'variance_quantity' => $varianceQuantityString,
                    'unit_cost' => $unitCost,
                    'variance_value' => $varianceValue,
                ];
            }

            $locked->status = 'finalized';
            $locked->finalized_by = $actor->id;
            $locked->finalized_at = now();
            $locked->total_variance_value = $totalVarianceValue;
            $locked->save();

            $this->audit->record(
                $actor,
                'STOCK_OPNAME_FINALIZE',
                "Memfinalisasi sesi stok opname: {$locked->opname_number}",
                $locked,
                [
                    'opname_number' => $locked->opname_number,
                    'total_variance_value' => $totalVarianceValue,
                    'items' => $auditedItems,
                ],
                $branchId,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated((string) $result->branch_id, $actor);

        return StockOpname::query()
            ->with(self::RELATIONS)
            ->withCount('items')
            ->whereKey($result->id)
            ->firstOrFail();
    }
}
