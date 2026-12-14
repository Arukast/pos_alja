<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\BranchScope;
use Illuminate\Support\Facades\DB;

final class RestockMaterial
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

        DB::transaction(function () use ($material, $data, $branchId, $actor): void {
            $movement = $this->inventory->addStock(
                $material,
                (float) $data['quantity'],
                $data['notes'] ?? null,
                $branchId
            );

            $this->audit->record(
                $actor,
                'STOCK',
                "Menambah stok bahan: {$material->name}",
                $material,
                [
                    'quantity' => (float) $data['quantity'],
                    'stock_before' => $movement['old_stock'],
                    'stock_after' => $movement['new_stock'],
                    'delta' => round($movement['new_stock'] - $movement['old_stock'], 2),
                    'notes' => $data['notes'] ?? null,
                    'branch_id' => $branchId,
                    'ledger_id' => $movement['ledger_id'],
                ],
                $branchId,
            );
        });
    }
}
