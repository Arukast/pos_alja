<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\PurchaseUnit;
use Illuminate\Support\Facades\DB;

final class UpdateMaterial
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Material $material, array $data, User $actor): Material
    {
        $data = $this->normalizeConversion($material, $data);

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
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeConversion(Material $material, array $data): array
    {
        $hasPurchaseUnit = array_key_exists('purchase_unit', $data);
        $hasConversionFactor = array_key_exists('conversion_factor', $data);

        if (! $hasPurchaseUnit && ! $hasConversionFactor) {
            return $data;
        }

        $purchaseUnit = $hasPurchaseUnit
            ? (is_string($data['purchase_unit']) && $data['purchase_unit'] !== '' ? $data['purchase_unit'] : null)
            : (is_string($material->purchase_unit) ? $material->purchase_unit : null);
        $unit = is_string($data['unit'] ?? null) ? $data['unit'] : (string) $material->unit;

        $data['purchase_unit'] = $purchaseUnit;
        $data['conversion_factor'] = PurchaseUnit::normalizedConversionFactor(
            $purchaseUnit,
            $unit,
            $hasConversionFactor ? $data['conversion_factor'] : null,
        );

        return $data;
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
