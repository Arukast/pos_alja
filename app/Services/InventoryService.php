<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\StockLedger;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\PurchaseUnit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class InventoryService
{
    private const MAX_STOCK = 99999999.99;

    /** @var list<string> */
    public const MOVEMENT_TYPES = [
        'initial',
        'purchase',
        'usage',
        'usage_reversal',
        'waste',
        'adjustment',
        'restock',
        'purchase_void',
        'purchase_return',
        'transfer_out',
        'transfer_in',
        'transfer_reversal',
        'opname',
    ];

    /**
     * Create a global material catalog entry.
     */
    public function createGlobalMaterial(array $data): Material
    {
        $userId = auth()->id();
        $branchId = auth()->user()->branch_id ?? Branch::value('id');

        try {
            return DB::transaction(function () use ($data) {
                $materialId = (string) Str::uuid();
                $unit = is_string($data['unit'] ?? null) ? $data['unit'] : 'pcs';
                $purchaseUnit = is_string($data['purchase_unit'] ?? null) && $data['purchase_unit'] !== ''
                    ? $data['purchase_unit']
                    : null;

                return Material::create([
                    'id' => $materialId,
                    'name' => $data['name'],
                    'product_category_id' => $data['product_category_id'],
                    'type' => $data['type'] ?? null,
                    'dimensions' => $data['dimensions'] ?? null,
                    'unit' => $unit,
                    'purchase_unit' => $purchaseUnit,
                    'conversion_factor' => PurchaseUnit::normalizedConversionFactor(
                        $purchaseUnit,
                        $unit,
                        $data['conversion_factor'] ?? null,
                    ),
                    'cost' => (float) ($data['cost'] ?? 0.0),
                    'price' => (float) ($data['price'] ?? 0.0),
                ]);
            });
        } catch (\Throwable $e) {
            Log::error('Global material creation failed.', [
                'user_id' => $userId,
                'branch_id' => $branchId,
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Initialize branch stock junction footprint.
     *
     * @return array{stock: MaterialBranchStock, created: bool}
     */
    public function initializeBranchStock(string $materialId, string $branchId, float $initialStock, float $minStock): array
    {
        $userId = auth()->id();

        try {
            return DB::transaction(function () use ($materialId, $branchId, $initialStock, $minStock): array {
                $stock = MaterialBranchStock::firstOrCreate(
                    ['material_id' => $materialId, 'branch_id' => $branchId],
                    ['current_stock' => 0, 'min_stock' => $minStock]
                );

                $created = $stock->wasRecentlyCreated;

                if ($created && $initialStock > 0) {
                    $this->applyMovement(
                        $materialId,
                        $branchId,
                        'initial',
                        $initialStock,
                        notes: 'Initial stock registered on material creation.',
                    );

                    $stock->refresh();
                }

                return ['stock' => $stock, 'created' => $created];
            });
        } catch (\Throwable $e) {
            Log::error('Branch stock initialization failed.', [
                'user_id' => $userId,
                'branch_id' => $branchId,
                'material_id' => $materialId,
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Ensure stock rows exist for every material and return them locked in ascending material_id order.
     *
     * Callers must hold a transaction; this method never opens its own.
     *
     * @param  array<int, string>  $materialIds
     * @return Collection<string, MaterialBranchStock>
     */
    public function lockStockRows(string $branchId, array $materialIds): Collection
    {
        $ids = array_values(array_unique(array_map(
            static fn (mixed $materialId): string => (string) $materialId,
            $materialIds
        )));
        sort($ids, SORT_STRING);

        foreach ($ids as $materialId) {
            $this->ensureStockRow($materialId, $branchId);
        }

        return MaterialBranchStock::query()
            ->where('branch_id', $branchId)
            ->whereIn('material_id', $ids)
            ->orderBy('material_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('material_id');
    }

    /**
     * Apply one stock movement and write its ledger row.
     *
     * Callers must hold a transaction; this method never opens its own.
     *
     * @return array{old_stock: float, new_stock: float, ledger_id: string}
     */
    public function applyMovement(
        string $materialId,
        string $branchId,
        string $type,
        float $quantity,
        ?string $reason = null,
        ?string $referenceType = null,
        ?string $referenceId = null,
        ?string $notes = null,
        ?User $actor = null,
        bool $absolute = false,
    ): array {
        if (! in_array($type, self::MOVEMENT_TYPES, true)) {
            throw new InvalidArgumentException("Unknown stock movement type [{$type}].");
        }

        $magnitude = round(abs((float) $quantity), 2);

        $this->ensureStockRow($materialId, $branchId);

        $stock = MaterialBranchStock::where('material_id', $materialId)
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->firstOrFail();

        $oldStock = (float) $stock->current_stock;
        $addedStock = 0.0;
        $usedStock = 0.0;
        $wastedStock = 0.0;

        if ($type === 'usage' || $type === 'waste') {
            $newStock = round($oldStock - $magnitude, 2);

            if ($newStock < -self::MAX_STOCK) {
                throw ValidationException::withMessages([
                    'quantity' => 'Stok tidak boleh kurang dari -99999999.99.',
                ]);
            }

            if ($type === 'usage') {
                $usedStock = $magnitude;
            } else {
                $wastedStock = $magnitude;
            }
        } elseif ($type === 'adjustment' || $type === 'opname') {
            $newStock = round($absolute ? $quantity : $oldStock + $quantity, 2);

            if ($newStock < 0 || $newStock > self::MAX_STOCK) {
                throw ValidationException::withMessages([
                    $absolute ? 'new_quantity' : 'delta' => 'Stok hasil penyesuaian harus antara 0 dan 99999999.99.',
                ]);
            }

            $delta = round($newStock - $oldStock, 2);

            if ($delta >= 0) {
                $addedStock = $delta;
            } else {
                $usedStock = abs($delta);
            }
        } elseif (in_array($type, ['purchase_void', 'purchase_return', 'transfer_out'], true)) {
            if ($oldStock < $magnitude) {
                $message = match ($type) {
                    'purchase_void' => 'Stok cabang tidak mencukupi untuk membatalkan pembelian ini.',
                    'purchase_return' => 'Stok cabang tidak mencukupi untuk retur bahan ini.',
                    default => 'Stok cabang asal tidak mencukupi untuk mutasi ini.',
                };

                throw ValidationException::withMessages([
                    'quantity' => $message,
                ]);
            }

            $newStock = round($oldStock - $magnitude, 2);
            $usedStock = $magnitude;
        } else {
            $addedStock = $magnitude;
            $newStock = round($oldStock + $addedStock, 2);

            if ($newStock > self::MAX_STOCK) {
                throw ValidationException::withMessages([
                    'quantity' => 'Stok melebihi batas maksimum 99999999.99.',
                ]);
            }
        }

        $stock->current_stock = $newStock;
        $stock->save();

        $ledger = StockLedger::create([
            'branch_id' => $branchId,
            'material_id' => $materialId,
            'type' => $type,
            'reason' => $reason,
            'user_id' => $actor->id ?? auth()->id(),
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'logged_at' => now()->toDateTimeString(),
            'initial_stock' => $oldStock,
            'added_stock' => $addedStock,
            'used_stock' => $usedStock,
            'wasted_stock' => $wastedStock,
            'remaining_stock' => $newStock,
            'notes' => $notes,
        ]);

        return ['old_stock' => $oldStock, 'new_stock' => $newStock, 'ledger_id' => (string) $ledger->id];
    }

    /**
     * Soft-deletes a material from the system catalog and cascades cleanups.
     */
    public function deleteGlobalMaterial(string $materialId): void
    {
        $userId = auth()->id();
        $branchId = auth()->user()->branch_id ?? Branch::value('id');

        try {
            DB::transaction(function () use ($materialId) {
                $material = Material::findOrFail($materialId);
                $material->delete();
            });
        } catch (\Throwable $e) {
            Log::error('Global material deletion failed.', [
                'user_id' => $userId,
                'branch_id' => $branchId,
                'material_id' => $materialId,
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Add new stock to material and log in stock ledger.
     *
     * @return array{old_stock: float, new_stock: float, ledger_id: string}
     */
    public function addStock(Material $material, float $quantity, ?string $notes = null, ?string $branchId = null): array
    {
        $userId = auth()->id();
        $branchId = $branchId ?: (auth()->user()->branch_id ?? Branch::value('id'));

        try {
            return DB::transaction(function () use ($material, $quantity, $notes, $branchId): array {
                return $this->applyMovement(
                    $material->id,
                    $branchId,
                    'restock',
                    $quantity,
                    notes: $notes ?: "Manual stock addition: +{$quantity}",
                );
            });
        } catch (\Throwable $e) {
            Log::error('Adding stock failed.', [
                'user_id' => $userId,
                'branch_id' => $branchId,
                'material_id' => $material->id,
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Log print waste/failure, decrement current stock cache, and write to stock ledger.
     *
     * @return array{waste: WastedMaterial, old_stock: float, new_stock: float, ledger_id: string}
     */
    public function logWaste(array $params): array
    {
        $userId = auth()->id();
        $branchId = $params['branch_id'] ?? (auth()->user()->branch_id ?? Branch::value('id'));

        try {
            return DB::transaction(function () use ($params, $branchId): array {
                $materialId = $params['material_id'];
                $quantity = (float) $params['quantity'];
                $dimensions = $params['dimensions'] ?? null;
                $designerId = $params['designer_id'] ?? null;
                $operatorId = $params['operator_id'] ?? null;
                $orderId = $params['order_id'] ?? null;
                $notes = $params['notes'] ?? 'Print failure';
                $actor = ($params['actor'] ?? null) instanceof User ? $params['actor'] : null;

                $unitCost = MaterialPricing::effective(
                    (string) $materialId,
                    $branchId,
                    includeTrashed: true
                )['cost'];

                $waste = WastedMaterial::create([
                    'id' => (string) Str::uuid(),
                    'branch_id' => $branchId,
                    'logged_at' => now()->toDateTimeString(),
                    'material_id' => $materialId,
                    'order_id' => $orderId,
                    'designer_id' => $designerId,
                    'operator_id' => $operatorId,
                    'quantity' => $quantity,
                    'unit_cost' => Decimal::money($unitCost),
                    'dimensions' => $dimensions,
                    'notes' => $notes,
                ]);

                $movement = $this->applyMovement(
                    $materialId,
                    $branchId,
                    'waste',
                    $quantity,
                    referenceType: $orderId !== null ? 'order' : null,
                    referenceId: $orderId,
                    notes: "Failed Print logged: -{$quantity} ({$notes})",
                    actor: $actor,
                );

                return [
                    'waste' => $waste,
                    'old_stock' => $movement['old_stock'],
                    'new_stock' => $movement['new_stock'],
                    'ledger_id' => $movement['ledger_id'],
                ];
            });
        } catch (\Throwable $e) {
            Log::error('Logging waste failed.', [
                'user_id' => $userId,
                'branch_id' => $branchId,
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Deduct stock for printed layout items and return the created ledger row.
     */
    public function deductStockOnPrint(
        string $materialId,
        float $quantity,
        ?string $branchId = null,
        ?string $orderId = null,
        ?User $operator = null,
    ): StockLedger {
        $userId = auth()->id();
        $branchId = $branchId ?: (auth()->user()->branch_id ?? Branch::value('id'));

        try {
            return DB::transaction(function () use ($materialId, $quantity, $branchId, $orderId, $operator): StockLedger {
                Material::findOrFail($materialId);

                $movement = $this->applyMovement(
                    $materialId,
                    $branchId,
                    'usage',
                    $quantity,
                    referenceType: $orderId !== null ? 'order' : null,
                    referenceId: $orderId,
                    notes: "Printed order item stock deduction: -{$quantity}",
                    actor: $operator,
                );

                return StockLedger::query()->findOrFail($movement['ledger_id']);
            });
        } catch (\Throwable $e) {
            Log::error('Deducting stock on print failed.', [
                'user_id' => $userId,
                'branch_id' => $branchId,
                'material_id' => $materialId,
                'exception' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Create the branch stock row when it is missing; callers then lock it.
     */
    private function ensureStockRow(string $materialId, string $branchId): void
    {
        $now = now();

        DB::table('material_branch_stock')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'material_id' => $materialId,
            'branch_id' => $branchId,
            'current_stock' => 0,
            'min_stock' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
