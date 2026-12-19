<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BranchScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SetMinimumStock
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Material $material, array $data, User $actor): void
    {
        if ($actor->role !== 'owner'
            && array_key_exists('branch_id', $data)
            && $data['branch_id'] !== null
            && $data['branch_id'] !== $actor->branch_id) {
            abort(403);
        }

        $branchId = BranchScope::writeBranchId($actor, $data['branch_id'] ?? null);

        DB::transaction(function () use ($material, $branchId, $data, $actor): void {
            $stock = MaterialBranchStock::query()
                ->where('material_id', $material->id)
                ->where('branch_id', $branchId)
                ->lockForUpdate()
                ->first();

            if ($stock === null) {
                throw ValidationException::withMessages([
                    'branch_id' => 'Data stok cabang belum ada untuk bahan ini. Aktifkan bahan pada cabang tersebut terlebih dahulu.',
                ]);
            }

            $beforeMin = $stock->min_stock;
            $afterMin = $data['min_stock'];

            $stock->update(['min_stock' => $afterMin]);

            $this->audit->record(
                $actor,
                AuditLogger::UPDATE,
                "Memperbarui stok minimum bahan: {$material->name}",
                $material,
                [
                    'branch_id' => $branchId,
                    'before' => ['min_stock' => $beforeMin],
                    'after' => ['min_stock' => $afterMin],
                ],
                $branchId,
            );
        });
    }
}
