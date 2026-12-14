<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Branch;
use App\Models\Material;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

final class CreateMaterial
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, User $actor): Material
    {
        $initialStock = (float) ($data['initial_stock'] ?? 0);
        $minStock = (float) ($data['min_stock'] ?? 0);

        $material = DB::transaction(function () use ($actor, $data, $initialStock, $minStock): Material {
            $material = $this->inventory->createGlobalMaterial($data);

            $branches = $actor->role === 'owner'
                ? Branch::query()->get()
                : Branch::query()->whereKey($actor->branch_id)->get();

            foreach ($branches as $branch) {
                $this->inventory->initializeBranchStock(
                    $material->id,
                    $branch->id,
                    $initialStock,
                    $minStock
                );
            }

            $this->audit->record(
                $actor,
                'CREATE',
                "Membuat bahan: {$material->name}",
                $material,
                ['after' => $this->snapshot($material)],
            );

            return $material;
        });

        return $material->fresh(['category', 'branchStocks.branch']) ?? $material;
    }

    /**
     * @return array{
     *     name: string,
     *     product_category_id: string,
     *     type: string|null,
     *     dimensions: string|null,
     *     unit: string,
     *     cost: string,
     *     price: string
     * }
     */
    private function snapshot(Material $material): array
    {
        return [
            'name' => $material->name,
            'product_category_id' => $material->product_category_id,
            'type' => $material->type,
            'dimensions' => $material->dimensions,
            'unit' => $material->unit,
            'cost' => Decimal::money($material->cost),
            'price' => Decimal::money($material->price),
        ];
    }
}
