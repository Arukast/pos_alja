<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Material;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

final class RestoreMaterial
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Material $material, User $actor): Material
    {
        $restored = DB::transaction(function () use ($material, $actor): Material {
            $wasTrashed = $material->trashed();

            $material->restore();

            if ($wasTrashed) {
                $this->audit->record(
                    $actor,
                    'RESTORE',
                    "Memulihkan bahan: {$material->name}",
                    $material,
                    ['after' => $this->snapshot($material)],
                );
            }

            return $material;
        });

        return $restored->fresh(['category', 'branchStocks.branch']) ?? $restored;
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
