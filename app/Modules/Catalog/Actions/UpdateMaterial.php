<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

final class UpdateMaterial
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Material $material, array $data, User $actor): Material
    {
        $updated = DB::transaction(function () use ($material, $data, $actor): Material {
            $before = $this->snapshot($material);

            $material->update($data);

            $this->audit->record(
                $actor,
                'UPDATE',
                "Memperbarui bahan: {$material->name}",
                $material,
                [
                    'before' => $before,
                    'after' => $this->snapshot($material),
                ],
            );

            return $material;
        });

        return $updated->fresh(['category', 'branchStocks.branch']) ?? $updated;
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
