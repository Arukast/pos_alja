<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Modules\Inventory\Support\DocumentNumber;
use App\Services\AuditLogger;
use App\Support\BranchScope;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreateStockOpname
{
    /** @var list<string> */
    private const RELATIONS = [
        'branch',
        'createdBy',
        'finalizedBy',
        'items.material',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, User $actor): StockOpname
    {
        $requestedBranch = is_string($data['branch_id'] ?? null) ? $data['branch_id'] : null;
        $branchId = BranchScope::authorizeWriteBranchId($actor, $requestedBranch);
        $notes = is_string($data['notes'] ?? null) ? $data['notes'] : null;
        $categoryId = is_string($data['category_id'] ?? null) ? $data['category_id'] : null;
        $materialIds = null;

        if (is_array($data['material_ids'] ?? null)) {
            $materialIds = array_values(array_filter(
                $data['material_ids'],
                static fn (mixed $id): bool => is_string($id) && $id !== ''
            ));
        }

        /** @var StockOpname $opname */
        $opname = DB::transaction(function () use (
            $actor,
            $branchId,
            $notes,
            $categoryId,
            $materialIds,
        ): StockOpname {
            Branch::query()->whereKey($branchId)->lockForUpdate()->firstOrFail();

            $hasDraft = StockOpname::query()
                ->where('branch_id', $branchId)
                ->where('status', 'draft')
                ->exists();

            if ($hasDraft) {
                abort(409, 'Masih ada sesi stok opname berstatus draf untuk cabang ini.');
            }

            $explicit = $materialIds !== null && $materialIds !== [];
            $stockRows = $this->snapshotStockRows($branchId, $explicit ? $materialIds : null, $categoryId);

            if ($stockRows->isEmpty()) {
                $key = $explicit ? 'material_ids' : 'branch_id';

                throw ValidationException::withMessages([
                    $key => 'Tidak ada bahan yang cocok untuk sesi stok opname.',
                ]);
            }

            $snapshotMaterialIds = $stockRows
                ->map(static fn (MaterialBranchStock $row): string => (string) $row->material_id)
                ->all();

            $materials = Material::query()
                ->whereIn('id', $snapshotMaterialIds)
                ->get()
                ->keyBy('id');

            $opname = StockOpname::create([
                'opname_number' => DocumentNumber::next('stock_opnames', 'opname_number', 'OPN'),
                'branch_id' => $branchId,
                'status' => 'draft',
                'created_by' => $actor->id,
                'notes' => $notes,
                'total_variance_value' => '0.00',
            ]);

            /** @var list<array{material_id: string, name: string, system_quantity: string}> $auditedMaterials */
            $auditedMaterials = [];

            foreach ($stockRows as $stockRow) {
                $materialId = (string) $stockRow->material_id;
                $material = $materials->get($materialId);

                if (! $material instanceof Material) {
                    throw ValidationException::withMessages([
                        $explicit ? 'material_ids' : 'branch_id' => 'Tidak ada bahan yang cocok untuk sesi stok opname.',
                    ]);
                }

                $systemQuantity = Decimal::money($stockRow->current_stock);
                $unitCost = Decimal::money(MaterialPricing::effectiveForMaterial($material, $branchId)['cost']);

                StockOpnameItem::create([
                    'stock_opname_id' => $opname->id,
                    'material_id' => $materialId,
                    'system_quantity' => $systemQuantity,
                    'physical_quantity' => null,
                    'variance_quantity' => '0.00',
                    'unit_cost' => $unitCost,
                    'variance_value' => '0.00',
                    'notes' => null,
                ]);

                $auditedMaterials[] = [
                    'material_id' => $materialId,
                    'name' => $material->name,
                    'system_quantity' => $systemQuantity,
                ];
            }

            $this->audit->record(
                $actor,
                'STOCK_OPNAME_CREATE',
                "Memulai sesi stok opname: {$opname->opname_number}",
                $opname,
                [
                    'opname_number' => $opname->opname_number,
                    'item_count' => count($auditedMaterials),
                    'materials' => $auditedMaterials,
                ],
                $branchId,
            );

            return $opname;
        });

        return StockOpname::query()
            ->with(self::RELATIONS)
            ->withCount('items')
            ->whereKey($opname->id)
            ->firstOrFail();
    }

    /**
     * @param  list<string>|null  $materialIds
     * @return Collection<int, MaterialBranchStock>
     */
    private function snapshotStockRows(string $branchId, ?array $materialIds, ?string $categoryId): Collection
    {
        $explicit = $materialIds !== null;

        $query = MaterialBranchStock::query()
            ->where('material_branch_stock.branch_id', $branchId)
            ->whereHas('material', function (Builder $materialQuery) use ($materialIds, $categoryId): void {
                if ($materialIds !== null) {
                    $materialQuery->whereIn('materials.id', $materialIds);
                } elseif ($categoryId !== null && $categoryId !== '') {
                    $materialQuery->where('product_category_id', $categoryId);
                }
            });

        if (! $explicit) {
            $query->where(function (Builder $condition): void {
                $condition->where(function (Builder $active): void {
                    $active->where('material_branch_stock.is_active', true)
                        ->whereHas('material', fn (Builder $material): Builder => $material->where('is_active', true));
                })->orWhere('material_branch_stock.current_stock', '!=', 0);
            });
        }

        return $query
            ->join('materials', 'materials.id', '=', 'material_branch_stock.material_id')
            ->orderBy('materials.name')
            ->orderBy('materials.id')
            ->select('material_branch_stock.*')
            ->get();
    }
}
