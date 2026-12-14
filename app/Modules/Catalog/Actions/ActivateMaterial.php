<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\BranchScope;
use Illuminate\Support\Facades\DB;

final class ActivateMaterial
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Material $material, array $data, User $actor): void
    {
        $branchId = BranchScope::authorizeWriteBranchId($actor, $data['branch_id'] ?? null);
        $initialStock = (float) ($data['initial_stock'] ?? 0);
        $minStock = (float) ($data['min_stock'] ?? 0);

        DB::transaction(function () use ($material, $branchId, $initialStock, $minStock, $actor): void {
            $stock = $material->branchStocks()->where('branch_id', $branchId)->first();

            if ($stock === null) {
                $result = $this->inventory->initializeBranchStock(
                    $material->id,
                    $branchId,
                    $initialStock,
                    $minStock
                );

                $stock = $result['stock'];
                $createdStockRow = $result['created'];
                $stockBefore = $createdStockRow ? 0.0 : (float) $stock->current_stock;
            } else {
                $createdStockRow = false;
                $stockBefore = (float) $stock->current_stock;
            }

            if (! $stock->is_active) {
                $stock->update(['is_active' => true]);
            }

            $this->audit->record(
                $actor,
                'ACTIVATE',
                "Mengaktifkan bahan di cabang: {$material->name}",
                $material,
                [
                    'branch_id' => $branchId,
                    'created_stock_row' => $createdStockRow,
                    'initial_stock' => $createdStockRow ? $initialStock : 0.0,
                    'min_stock' => (float) $stock->min_stock,
                    'stock_before' => $stockBefore,
                    'stock_after' => (float) $stock->current_stock,
                ],
                $branchId,
            );
        });
    }
}
