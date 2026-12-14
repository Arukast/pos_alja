<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Branch;
use App\Models\Material;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use App\Support\PurchaseUnit;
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
        $unit = is_string($data['unit'] ?? null) ? $data['unit'] : 'pcs';
        $purchaseUnit = is_string($data['purchase_unit'] ?? null) && $data['purchase_unit'] !== ''
            ? $data['purchase_unit']
            : null;
        $data['purchase_unit'] = $purchaseUnit;
        $data['conversion_factor'] = PurchaseUnit::normalizedConversionFactor(
            $purchaseUnit,
            $unit,
            $data['conversion_factor'] ?? null,
        );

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
     *     purchase_unit: string|null,
     *     conversion_factor: string,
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
            'purchase_unit' => is_string($material->purchase_unit) ? $material->purchase_unit : null,
            'conversion_factor' => number_format((float) $material->conversion_factor, 4, '.', ''),
            'cost' => Decimal::money($material->cost),
            'price' => Decimal::money($material->price),
        ];
    }
}
