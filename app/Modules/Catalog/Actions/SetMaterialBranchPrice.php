<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BranchScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SetMaterialBranchPrice
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Material $material, array $data, User $actor): Material
    {
        if ($actor->role !== 'owner' && (string) $data['branch_id'] !== $actor->branch_id) {
            abort(403);
        }

        $branchId = BranchScope::writeBranchId($actor, $data['branch_id']);

        try {
            DB::transaction(function () use ($material, $branchId, $data, $actor): void {
                MaterialBranchStock::query()->updateOrCreate(
                    ['material_id' => $material->id, 'branch_id' => $branchId],
                    ['price' => $data['price'], 'cost' => $data['cost']],
                );

                $this->audit->record(
                    $actor,
                    'UPDATE',
                    "Memperbarui harga bahan di cabang: {$material->name}",
                    $material,
                    ['branch_id' => $branchId, 'price' => $data['price'], 'cost' => $data['cost']],
                    $branchId,
                );
            });
        } catch (Throwable $exception) {
            Log::error('Material branch price update failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'exception' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        return $material;
    }
}
