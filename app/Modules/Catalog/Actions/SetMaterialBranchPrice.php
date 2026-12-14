<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BranchScope;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SetMaterialBranchPrice
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Material $material, array $data, User $actor): Material
    {
        $branchId = BranchScope::authorizeWriteBranchId($actor, $data['branch_id'] ?? null);
        $price = $data['price'] ?? null;
        $cost = $data['cost'] ?? null;

        try {
            DB::transaction(function () use ($material, $branchId, $price, $cost, $actor): void {
                $stock = MaterialBranchStock::query()
                    ->where('material_id', $material->id)
                    ->where('branch_id', $branchId)
                    ->lockForUpdate()
                    ->first();

                if ($stock === null && $price === null && $cost === null) {
                    throw ValidationException::withMessages([
                        'branch_id' => 'Stok cabang untuk bahan ini belum terdaftar.',
                    ]);
                }

                $before = $this->snapshot($stock);

                if ($stock === null) {
                    $stock = MaterialBranchStock::query()->create([
                        'material_id' => $material->id,
                        'branch_id' => $branchId,
                        'price' => $price,
                        'cost' => $cost,
                    ]);
                } else {
                    $stock->update([
                        'price' => $price,
                        'cost' => $cost,
                    ]);
                    $stock->refresh();
                }

                $this->audit->record(
                    $actor,
                    'UPDATE',
                    "Memperbarui harga bahan di cabang: {$material->name}",
                    $material,
                    [
                        'before' => $before,
                        'after' => $this->snapshot($stock),
                    ],
                    $branchId,
                );
            });
        } catch (ValidationException $exception) {
            throw $exception;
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

    /**
     * @return array{price: string|null, cost: string|null}
     */
    private function snapshot(?MaterialBranchStock $stock): array
    {
        return [
            'price' => $stock?->price !== null ? Decimal::money($stock->price) : null,
            'cost' => $stock?->cost !== null ? Decimal::money($stock->cost) : null,
        ];
    }
}
