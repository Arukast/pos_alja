<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CopyMaterial
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(
        Material $source,
        string $sourceBranchId,
        string $targetBranchId,
        User $actor,
    ): MaterialBranchStock {
        $money = MaterialPricing::effective($source->id, $sourceBranchId);

        try {
            $stock = DB::transaction(function () use ($source, $money, $sourceBranchId, $targetBranchId, $actor): MaterialBranchStock {
                $existing = MaterialBranchStock::query()
                    ->where('material_id', $source->id)
                    ->where('branch_id', $targetBranchId)
                    ->first();

                if ($existing === null) {
                    $stock = MaterialBranchStock::query()->create([
                        'material_id' => $source->id,
                        'branch_id' => $targetBranchId,
                        'price' => $money['price'],
                        'cost' => $money['cost'],
                        'current_stock' => 0,
                        'min_stock' => 0,
                        'is_active' => true,
                    ]);
                } else {
                    $existing->update([
                        'price' => $money['price'],
                        'cost' => $money['cost'],
                        'is_active' => true,
                    ]);
                    $stock = $existing;
                }

                $this->audit->record(
                    $actor,
                    'CREATE',
                    "Menyalin bahan ke cabang: {$source->name}",
                    $source,
                    [
                        'source_branch_id' => $sourceBranchId,
                        'branch_id' => $targetBranchId,
                        'price' => Decimal::money($money['price']),
                        'cost' => Decimal::money($money['cost']),
                        'current_stock' => Decimal::money($stock->current_stock),
                        'created_stock_row' => $existing === null,
                    ],
                    $targetBranchId,
                );

                return $stock;
            });
        } catch (Throwable $exception) {
            Log::error('Material copy failed.', [
                'user_id' => $actor->id,
                'branch_id' => $targetBranchId,
                'exception' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        SafeBroadcast::orderUpdated($targetBranchId, $actor);

        return $stock;
    }
}
