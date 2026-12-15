<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\BranchScope;
use App\Support\Decimal;
use App\Support\PurchaseUnit;
use App\Support\WeightedAverageCost;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordPurchase
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{purchase: Purchase, created: bool}
     */
    public function execute(array $data, User $actor): array
    {
        $branchId = BranchScope::authorizeWriteBranchId($actor, $data['branch_id'] ?? null);
        $key = (string) $data['idempotency_key'];

        $existing = $this->findExisting($branchId, $key);

        if ($existing !== null) {
            return ['purchase' => $existing, 'created' => false];
        }

        try {
            $purchase = DB::transaction(
                fn (): Purchase => $this->record($data, $actor, $branchId, $key)
            );
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findExisting($branchId, $key);

            if ($existing === null) {
                throw $exception;
            }

            return ['purchase' => $existing, 'created' => false];
        }

        return ['purchase' => $purchase, 'created' => true];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function record(array $data, User $actor, string $branchId, string $key): Purchase
    {
        $supplier = $this->resolveSupplier($data);
        $supplierName = $supplier !== null ? $supplier->name : ($data['supplier'] ?? null);

        /** @var array<string, true> $materialIdSet */
        $materialIdSet = [];

        foreach ($data['items'] as $item) {
            $materialIdSet[(string) $item['material_id']] = true;
        }

        /** @var list<string> $uniqueMaterialIds */
        $uniqueMaterialIds = array_map('strval', array_keys($materialIdSet));
        $materialsById = Material::query()
            ->whereIn('id', $uniqueMaterialIds)
            ->get()
            ->keyBy('id');

        /**
         * @var list<array{
         *   material_id: string,
         *   quantity: float,
         *   unit_cost: string,
         *   subtotal: string,
         *   purchase_unit: string,
         *   purchase_quantity: string,
         *   purchase_unit_cost: string,
         *   conversion_factor: string
         * }> $lines
         */
        $lines = [];
        $totalAmount = '0.00';

        foreach ($data['items'] as $index => $item) {
            $materialId = (string) $item['material_id'];
            $material = $materialsById->get($materialId);

            if (! $material instanceof Material) {
                throw ValidationException::withMessages([
                    "items.{$index}.material_id" => 'Bahan tidak ditemukan.',
                ]);
            }

            if (self::usesPurchaseUnitMode($item)) {
                $purchaseUnit = (string) $item['purchase_unit'];
                $purchaseQuantity = Decimal::money((string) $item['purchase_quantity']);
                $purchaseUnitCost = Decimal::money((string) $item['purchase_unit_cost']);
                $factor = PurchaseUnit::resolveLineFactor(
                    $purchaseUnit,
                    $material,
                    $item['conversion_factor'] ?? null,
                );
                $baseQuantity = round((float) $purchaseQuantity * (float) $factor, 2);

                if ($baseQuantity <= 0 || $baseQuantity > 999999.99) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => 'Jumlah hasil konversi harus antara 0.01 dan 999999.99.',
                    ]);
                }

                $subtotal = Decimal::multiply($purchaseQuantity, $purchaseUnitCost);
                $baseUnitCost = Decimal::money((float) $subtotal / $baseQuantity);

                $lines[] = [
                    'material_id' => $materialId,
                    'quantity' => $baseQuantity,
                    'unit_cost' => $baseUnitCost,
                    'subtotal' => $subtotal,
                    'purchase_unit' => $purchaseUnit,
                    'purchase_quantity' => $purchaseQuantity,
                    'purchase_unit_cost' => $purchaseUnitCost,
                    'conversion_factor' => $factor,
                ];
            } else {
                $quantity = (string) $item['quantity'];
                $unitCost = (string) $item['unit_cost'];
                $subtotal = Decimal::multiply($quantity, $unitCost);

                $lines[] = [
                    'material_id' => $materialId,
                    'quantity' => (float) $quantity,
                    'unit_cost' => $unitCost,
                    'subtotal' => $subtotal,
                    'purchase_unit' => (string) $material->unit,
                    'purchase_quantity' => $quantity,
                    'purchase_unit_cost' => $unitCost,
                    'conversion_factor' => '1.0000',
                ];
            }

            $totalAmount = Decimal::add($totalAmount, $subtotal);
        }

        $purchasedAt = is_string($data['purchased_at'] ?? null) && $data['purchased_at'] !== ''
            ? $data['purchased_at']
            : now()->toDateString();
        $paymentMethod = is_string($data['payment_method'] ?? null) && $data['payment_method'] !== ''
            ? $data['payment_method']
            : 'Cash';
        $dueDate = is_string($data['due_date'] ?? null) && $data['due_date'] !== ''
            ? $data['due_date']
            : null;

        if ($dueDate === null && $paymentMethod === 'Tempo' && $supplier !== null && $supplier->payment_terms_days > 0) {
            $dueDate = Carbon::parse($purchasedAt)
                ->addDays((int) $supplier->payment_terms_days)
                ->toDateString();
        }

        if ($paymentMethod === 'Tempo') {
            $paymentStatus = 'unpaid';
            $paidAmount = '0.00';
        } else {
            $paymentStatus = 'paid';
            $paidAmount = $totalAmount;
        }

        $purchase = Purchase::create([
            'branch_id' => $branchId,
            'user_id' => $actor->id,
            'purchased_at' => $purchasedAt,
            'supplier' => $supplierName,
            'supplier_id' => $supplier?->id,
            'invoice_number' => is_string($data['invoice_number'] ?? null) ? $data['invoice_number'] : null,
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus,
            'paid_amount' => $paidAmount,
            'returned_amount' => '0.00',
            'due_date' => $dueDate,
            'total_amount' => $totalAmount,
            'notes' => is_string($data['notes'] ?? null) ? $data['notes'] : null,
            'idempotency_key' => $key,
        ]);

        // Deterministic lock order: concurrent purchases lock stock rows by ascending material id.
        $lockedStocks = $this->inventory->lockStockRows($branchId, $uniqueMaterialIds);

        /** @var array<string, string|null> $previousBranchCosts */
        $previousBranchCosts = [];
        /** @var array<string, float> $runningStocks */
        $runningStocks = [];
        /** @var array<string, float> $runningCosts */
        $runningCosts = [];

        foreach ($uniqueMaterialIds as $materialId) {
            $material = $materialsById->get($materialId);
            $stock = $lockedStocks->get($materialId);
            $override = $stock->cost;

            $previousBranchCosts[$materialId] = $override !== null ? Decimal::money($override) : null;
            $runningStocks[$materialId] = (float) $stock->current_stock;
            $runningCosts[$materialId] = $override !== null
                ? (float) $override
                : (float) $material->cost;
        }

        foreach ($lines as $line) {
            PurchaseItem::create([
                'purchase_id' => $purchase->id,
                'material_id' => $line['material_id'],
                'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost'],
                'subtotal' => $line['subtotal'],
                'purchase_unit' => $line['purchase_unit'],
                'purchase_quantity' => $line['purchase_quantity'],
                'purchase_unit_cost' => $line['purchase_unit_cost'],
                'conversion_factor' => $line['conversion_factor'],
                'previous_branch_cost' => $previousBranchCosts[$line['material_id']] ?? null,
                'returned_quantity' => '0.00',
            ]);
        }

        /** @var array<string, string> $finalCosts */
        $finalCosts = [];

        foreach ($lines as $line) {
            $materialId = $line['material_id'];
            $baseQuantity = (float) $line['quantity'];

            $blended = WeightedAverageCost::blend(
                $runningStocks[$materialId],
                $runningCosts[$materialId],
                $baseQuantity,
                (float) $line['unit_cost'],
            );

            $movement = $this->inventory->applyMovement(
                $materialId,
                $branchId,
                'purchase',
                $baseQuantity,
                referenceType: 'purchase',
                referenceId: $purchase->id,
                actor: $actor,
            );

            if ($blended !== null) {
                $stock = $lockedStocks->get($materialId);

                if ($stock instanceof MaterialBranchStock) {
                    $stock->cost = $blended;
                    $stock->save();
                }

                $runningCosts[$materialId] = (float) $blended;
                $finalCosts[$materialId] = $blended;
            }

            $runningStocks[$materialId] = (float) $movement['new_stock'];
        }

        /** @var array<int, array{material_id: string, before: string|null, after: string}> $costChanges */
        $costChanges = [];
        /** @var array<string, true> $recordedCosts */
        $recordedCosts = [];

        foreach ($lines as $line) {
            $materialId = $line['material_id'];

            if (! isset($finalCosts[$materialId]) || isset($recordedCosts[$materialId])) {
                continue;
            }

            $recordedCosts[$materialId] = true;
            $costChanges[] = [
                'material_id' => $materialId,
                'before' => $previousBranchCosts[$materialId] ?? null,
                'after' => Decimal::money($finalCosts[$materialId]),
            ];
        }

        $this->audit->record(
            $actor,
            'CREATE',
            'Mencatat pembelian bahan',
            $purchase,
            [
                'supplier_id' => $supplier?->id,
                'supplier' => $supplierName,
                'invoice_number' => $purchase->invoice_number,
                'payment_method' => $paymentMethod,
                'due_date' => $dueDate,
                'total_amount' => $totalAmount,
                'item_count' => count($lines),
                'items' => $lines,
                'cost_changes' => $costChanges,
            ],
            $branchId,
        );

        return $purchase->load(['branch', 'user', 'items.material']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveSupplier(array $data): ?Supplier
    {
        $supplierId = $data['supplier_id'] ?? null;

        if (! is_string($supplierId) || $supplierId === '') {
            return null;
        }

        $supplier = Supplier::query()
            ->where('is_active', true)
            ->whereKey($supplierId)
            ->first();

        if ($supplier === null) {
            throw ValidationException::withMessages([
                'supplier_id' => 'Pemasok tidak valid.',
            ]);
        }

        return $supplier;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function usesPurchaseUnitMode(array $item): bool
    {
        foreach (['purchase_unit', 'purchase_quantity', 'purchase_unit_cost'] as $field) {
            if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                return true;
            }
        }

        return false;
    }

    private function findExisting(string $branchId, string $key): ?Purchase
    {
        return Purchase::query()
            ->with(['branch', 'user', 'items.material'])
            ->where('branch_id', $branchId)
            ->where('idempotency_key', $key)
            ->first();
    }
}
