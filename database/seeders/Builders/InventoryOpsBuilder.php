<?php

declare(strict_types=1);

namespace Database\Seeders\Builders;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\PurchaseUnit;
use App\Support\WeightedAverageCost;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Seeds backdated inventory operations (purchases, purchase payments,
 * returns and voids, stock transfers, stock opnames, and waste) with the
 * exact ledger types, references, and audit vocabulary of the real
 * Inventory actions, but written through the shared LedgerRecorder and
 * AuditRecorder so replays by natural key are strict no-ops.
 *
 * One LedgerRecorder instance must serve a whole seeding run (the same
 * instance passed to CatalogBuilder) so its running balances stay chained.
 * All writes for one spec run inside one DB transaction; nested calls are
 * safe when the caller already holds a transaction.
 */
final class InventoryOpsBuilder
{
    public function __construct(
        private readonly LedgerRecorder $ledger,
        private readonly ?AuditRecorder $auditRecorder = null,
        private readonly ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * Seed one purchase following RecordPurchase semantics.
     *
     * Spec: {branch, actor, supplier (Supplier), purchased_at,
     * payment_method: Cash|Transfer|QRIS|Tempo,
     * items: [{material, purchase_quantity, unit_cost_per_purchase_unit}],
     * idempotency_key, due_date?, paid_amount? (Tempo only), payment_at?,
     * payment_method_for_payment?, notes?, invoice_number?,
     * void?: {reason, voided_at, voided_by}}.
     *
     * Stock added per item is purchase_quantity x conversion_factor and the
     * weighted-average incoming unit cost is the per-purchase-unit cost
     * divided by that factor. Direct methods are paid in full and never
     * create PurchasePayment rows (CashflowQuery double-count rule); Tempo
     * creates at most one payment, for `paid_amount` when given.
     *
     * @param  array<string, mixed>  $spec
     */
    public function seedPurchase(array $spec): Purchase
    {
        $branch = $this->resolveBranch($spec['branch'] ?? $spec['branch_id'] ?? null);
        $actor = $this->resolveRequiredUser($spec['actor'] ?? $spec['user'] ?? $spec['user_id'] ?? null, 'actor');
        $key = (string) ($spec['idempotency_key'] ?? '');

        if ($key === '') {
            throw new InvalidArgumentException('seedPurchase requires an idempotency_key.');
        }

        $existing = Purchase::query()
            ->where('branch_id', $branch->id)
            ->where('idempotency_key', $key)
            ->first();

        if ($existing !== null) {
            return $existing->load(['branch', 'user', 'items.material']);
        }

        /** @var Purchase $purchase */
        $purchase = DB::transaction(function () use ($spec, $branch, $actor, $key): Purchase {
            $supplier = $this->resolveSupplier($spec['supplier'] ?? $spec['supplier_id'] ?? null);
            $supplierName = $supplier !== null ? $supplier->name : (is_string($spec['supplier_name'] ?? null) ? $spec['supplier_name'] : null);
            $purchasedAt = $this->specCarbon($spec['purchased_at'] ?? $spec['at'] ?? null);
            $paymentMethod = is_string($spec['payment_method'] ?? null) && $spec['payment_method'] !== ''
                ? $spec['payment_method']
                : 'Cash';
            $items = is_array($spec['items'] ?? null) ? $spec['items'] : [];

            /**
             * @var list<array{
             *   material: Material,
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

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    throw new InvalidArgumentException("Purchase item {$index} must be an array.");
                }

                $material = $this->resolveMaterial($item['material'] ?? $item['material_id'] ?? null);
                $line = $this->purchaseLine($material, $item, $index);
                $lines[] = $line;
                $totalAmount = Decimal::add($totalAmount, $line['subtotal']);
            }

            $dueDate = isset($spec['due_date']) && $spec['due_date'] !== null && $spec['due_date'] !== ''
                ? $this->specCarbon($spec['due_date'])->toDateString()
                : null;

            if ($dueDate === null && $paymentMethod === 'Tempo' && $supplier !== null && $supplier->payment_terms_days > 0) {
                $dueDate = $purchasedAt->copy()->addDays((int) $supplier->payment_terms_days)->toDateString();
            }

            if ($paymentMethod === 'Tempo') {
                $paymentStatus = 'unpaid';
                $paidAmount = '0.00';
            } else {
                $paymentStatus = 'paid';
                $paidAmount = $totalAmount;
            }

            $purchase = Purchase::create([
                'branch_id' => $branch->id,
                'user_id' => $actor->id,
                'purchased_at' => $purchasedAt->toDateTimeString(),
                'supplier' => $supplierName,
                'supplier_id' => $supplier?->id,
                'invoice_number' => is_string($spec['invoice_number'] ?? null) ? $spec['invoice_number'] : null,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'paid_amount' => $paidAmount,
                'returned_amount' => '0.00',
                'due_date' => $dueDate,
                'total_amount' => $totalAmount,
                'notes' => is_string($spec['notes'] ?? null) ? $spec['notes'] : null,
                'idempotency_key' => $key,
            ]);

            /** @var array<string, string|null> $previousBranchCosts */
            $previousBranchCosts = [];

            foreach ($lines as $line) {
                $materialId = (string) $line['material']->id;

                if (! array_key_exists($materialId, $previousBranchCosts)) {
                    $stock = $this->ensureStockRow($branch->id, $materialId);
                    $previousBranchCosts[$materialId] = $stock->cost !== null ? Decimal::money($stock->cost) : null;
                }
            }

            foreach ($lines as $line) {
                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'material_id' => $line['material']->id,
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'subtotal' => $line['subtotal'],
                    'purchase_unit' => $line['purchase_unit'],
                    'purchase_quantity' => $line['purchase_quantity'],
                    'purchase_unit_cost' => $line['purchase_unit_cost'],
                    'conversion_factor' => $line['conversion_factor'],
                    'previous_branch_cost' => $previousBranchCosts[(string) $line['material']->id] ?? null,
                    'returned_quantity' => '0.00',
                ]);
            }

            foreach ($lines as $line) {
                $materialId = (string) $line['material']->id;
                $stock = $this->branchStock($branch->id, $materialId);
                $oldStock = (float) Decimal::money($stock->current_stock);
                $oldCost = $stock->cost !== null ? (float) $stock->cost : (float) $line['material']->cost;

                $blended = WeightedAverageCost::blend(
                    $oldStock,
                    $oldCost,
                    $line['quantity'],
                    (float) $line['unit_cost'],
                );

                $this->ledger->record(
                    $branch->id,
                    $materialId,
                    'purchase',
                    '',
                    'purchase',
                    (string) $purchase->id,
                    $purchasedAt,
                    $line['quantity'],
                    0.0,
                    0.0,
                );

                if ($blended !== null) {
                    $freshStock = $this->branchStock($branch->id, $materialId);
                    $freshStock->cost = $blended;
                    $freshStock->save();
                }
            }

            $this->recordAudit(
                $actor,
                'CREATE',
                'Mencatat pembelian bahan',
                $purchase,
                $purchasedAt,
                $branch->id,
            );

            if ($paymentMethod === 'Tempo') {
                $this->recordTempoPayment($spec, $purchase, $actor, $purchasedAt, $totalAmount);
            }

            if (is_array($spec['void'] ?? null)) {
                $this->applyVoid($spec['void'], $purchase, $actor, $purchasedAt);
            }

            return $purchase;
        });

        return $purchase->load(['branch', 'user', 'items.material']);
    }

    /**
     * Seed one purchase return following RecordPurchaseReturn semantics.
     *
     * Items accept {material, quantity} or {purchase_item_id, quantity}
     * (base-unit quantities), plus {material_id, quantity}. Replaying the
     * same items for the same purchase, actor, date, and reason is a no-op.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function seedPurchaseReturn(Purchase $purchase, array $items, User $actor, Carbon $at, string $reason = '', ?string $notes = null): PurchaseReturn
    {
        /** @var PurchaseReturn $return */
        $return = DB::transaction(function () use ($purchase, $items, $actor, $at, $reason, $notes): PurchaseReturn {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($locked->voided_at !== null) {
                throw ValidationException::withMessages([
                    'purchase' => 'Pembelian yang sudah dibatalkan tidak dapat diretur.',
                ]);
            }

            $branchId = (string) $locked->branch_id;

            /**
             * @var list<array{item: PurchaseItem, quantity: string}> $resolved
             */
            $resolved = [];

            foreach ($items as $index => $line) {
                if (! is_array($line)) {
                    throw new InvalidArgumentException("Purchase return item {$index} must be an array.");
                }

                $purchaseItem = $this->resolvePurchaseItem($locked, $line, $index);
                $quantity = $this->returnQuantity($purchaseItem, $line);
                $resolved[] = ['item' => $purchaseItem, 'quantity' => $quantity];
            }

            $existing = $this->findExistingReturn($locked, $resolved, $actor, $at, $reason);

            if ($existing !== null) {
                return $existing;
            }

            foreach ($resolved as $index => $line) {
                $remainingQuantity = Decimal::max('0.00', Decimal::subtract(
                    Decimal::money($line['item']->quantity),
                    Decimal::money($line['item']->returned_quantity),
                ));

                if (Decimal::compare($line['quantity'], $remainingQuantity) > 0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => 'Jumlah retur melebihi sisa jumlah pembelian.',
                    ]);
                }
            }

            /** @var array<string, string> $priorSubtotals */
            $priorSubtotals = [];
            $purchaseItemIds = array_values(array_unique(array_map(
                static fn (array $line): string => (string) $line['item']->id,
                $resolved,
            )));

            if ($purchaseItemIds !== []) {
                $existingReturnItems = PurchaseReturnItem::query()
                    ->whereIn('purchase_item_id', $purchaseItemIds)
                    ->get(['purchase_item_id', 'subtotal']);

                foreach ($existingReturnItems as $existingReturnItem) {
                    $itemKey = (string) $existingReturnItem->purchase_item_id;
                    $priorSubtotals[$itemKey] = Decimal::add(
                        $priorSubtotals[$itemKey] ?? '0.00',
                        Decimal::money($existingReturnItem->subtotal),
                    );
                }
            }

            $returnTotal = '0.00';

            /** @var list<array{purchase_item_id: string, material_id: string, quantity: string, unit_cost: string, subtotal: string}> $rows */
            $rows = [];

            foreach ($resolved as $line) {
                $item = $line['item'];
                $quantity = $line['quantity'];
                $quantityFloat = (float) $quantity;
                $priorSubtotal = $priorSubtotals[(string) $item->id] ?? '0.00';
                $remainingLineValue = Decimal::max('0.00', Decimal::subtract(
                    Decimal::money($item->subtotal),
                    $priorSubtotal,
                ));
                $returnedAfter = round((float) $item->returned_quantity + $quantityFloat, 2);

                if (abs($returnedAfter - (float) $item->quantity) < 0.0001) {
                    $subtotal = Decimal::money($remainingLineValue);
                } else {
                    $candidate = Decimal::multiply($quantity, Decimal::money($item->unit_cost));
                    $subtotal = Decimal::money(
                        Decimal::compare($candidate, $remainingLineValue) > 0
                            ? $remainingLineValue
                            : $candidate
                    );
                }

                $this->ledger->record(
                    $branchId,
                    (string) $item->material_id,
                    'purchase_return',
                    $reason,
                    'purchase',
                    (string) $locked->id,
                    $at,
                    0.0,
                    $quantityFloat,
                    0.0,
                );

                $item->returned_quantity = Decimal::add(
                    Decimal::money($item->returned_quantity),
                    $quantity,
                );
                $item->save();

                $returnTotal = Decimal::add($returnTotal, $subtotal);
                $rows[] = [
                    'purchase_item_id' => (string) $item->id,
                    'material_id' => (string) $item->material_id,
                    'quantity' => $quantity,
                    'unit_cost' => Decimal::money($item->unit_cost),
                    'subtotal' => $subtotal,
                ];
            }

            $purchaseReturn = PurchaseReturn::create([
                'purchase_id' => $locked->id,
                'branch_id' => $branchId,
                'user_id' => $actor->id,
                'returned_at' => $at->toDateString(),
                'total_amount' => $returnTotal,
                'reason' => $reason,
                'notes' => $notes,
            ]);

            foreach ($rows as $row) {
                PurchaseReturnItem::create([
                    'purchase_return_id' => $purchaseReturn->id,
                    'purchase_item_id' => $row['purchase_item_id'],
                    'material_id' => $row['material_id'],
                    'quantity' => $row['quantity'],
                    'unit_cost' => $row['unit_cost'],
                    'subtotal' => $row['subtotal'],
                ]);
            }

            $returnedAmountAfter = Decimal::add(Decimal::money($locked->returned_amount), $returnTotal);

            if ($locked->payment_method === 'Tempo') {
                $netTotal = Decimal::max('0.00', Decimal::subtract(
                    Decimal::money($locked->total_amount),
                    $returnedAmountAfter,
                ));

                if (Decimal::compare(Decimal::money($locked->paid_amount), $netTotal) >= 0) {
                    $locked->payment_status = 'paid';
                }
            }

            $locked->returned_amount = $returnedAmountAfter;
            $locked->save();

            $this->recordAudit(
                $actor,
                'PURCHASE_RETURN',
                'Mencatat retur pembelian bahan',
                $purchaseReturn,
                $at,
                $branchId,
            );

            return $purchaseReturn->load(['user', 'items']);
        });

        return $return;
    }

    /**
     * Seed one stock transfer following CreateStockTransfer,
     * ReceiveStockTransfer, and CancelStockTransfer semantics.
     *
     * Spec: {source_branch, destination_branch, actor, sent_at, status:
     * in_transit|received|cancelled, transfer_number?, received_at?,
     * received_by?, cancelled_at?, cancelled_by?, cancel_reason|reason?,
     * notes?, items: [{material, quantity}]}. Quantities are base units.
     * Item unit costs freeze from the source branch effective cost; a
     * received transfer blends the destination branch cost.
     *
     * @param  array<string, mixed>  $spec
     */
    public function seedStockTransfer(array $spec): StockTransfer
    {
        $sourceBranch = $this->resolveBranch($spec['source_branch'] ?? $spec['source_branch_id'] ?? $spec['source'] ?? null);
        $destinationBranch = $this->resolveBranch($spec['destination_branch'] ?? $spec['destination_branch_id'] ?? $spec['destination'] ?? null);
        $actor = $this->resolveRequiredUser($spec['actor'] ?? $spec['created_by'] ?? $spec['user'] ?? null, 'actor');
        $sentAt = $this->specCarbon($spec['sent_at'] ?? $spec['at'] ?? null);
        $status = is_string($spec['status'] ?? null) && $spec['status'] !== '' ? $spec['status'] : 'in_transit';

        if (! in_array($status, ['in_transit', 'received', 'cancelled'], true)) {
            throw new InvalidArgumentException("Unknown stock transfer status [{$status}].");
        }

        $transferNumber = is_string($spec['transfer_number'] ?? null) && $spec['transfer_number'] !== ''
            ? $spec['transfer_number']
            : null;

        $existing = $this->findExistingTransfer($transferNumber, $sourceBranch->id, $destinationBranch->id, $actor->id, $sentAt);

        if ($existing !== null) {
            return $existing->load(['sourceBranch', 'destinationBranch', 'createdBy', 'receivedBy', 'cancelledBy', 'items.material']);
        }

        /** @var StockTransfer $transfer */
        $transfer = DB::transaction(function () use ($spec, $sourceBranch, $destinationBranch, $actor, $sentAt, $status, $transferNumber): StockTransfer {
            $items = is_array($spec['items'] ?? null) ? $spec['items'] : [];
            $transferNumber ??= $this->nextDocumentNumber('stock_transfers', 'transfer_number', 'TRF', $sentAt);

            $transfer = StockTransfer::create([
                'transfer_number' => $transferNumber,
                'source_branch_id' => $sourceBranch->id,
                'destination_branch_id' => $destinationBranch->id,
                'status' => 'in_transit',
                'created_by' => $actor->id,
                'sent_at' => $sentAt->toDateTimeString(),
                'notes' => is_string($spec['notes'] ?? null) ? $spec['notes'] : null,
            ]);

            $transfer->forceFill([
                'created_at' => $sentAt->toDateTimeString(),
                'updated_at' => $sentAt->toDateTimeString(),
            ])->saveQuietly();

            /** @var list<array{material: Material, quantity: float, unit_cost: string}> $lines */
            $lines = [];

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    throw new InvalidArgumentException("Stock transfer item {$index} must be an array.");
                }

                $material = $this->resolveMaterial($item['material'] ?? $item['material_id'] ?? null);
                $quantity = $this->moneyFloat($item['quantity'] ?? 0);
                $unitCost = Decimal::money(
                    MaterialPricing::effective((string) $material->id, $sourceBranch->id)['cost']
                );

                $this->ledger->record(
                    $sourceBranch->id,
                    (string) $material->id,
                    'transfer_out',
                    '',
                    'stock_transfer',
                    (string) $transfer->id,
                    $sentAt,
                    0.0,
                    $quantity,
                    0.0,
                );

                StockTransferItem::create([
                    'stock_transfer_id' => $transfer->id,
                    'material_id' => $material->id,
                    'quantity' => Decimal::money($quantity),
                    'unit_cost' => $unitCost,
                ]);

                $lines[] = ['material' => $material, 'quantity' => $quantity, 'unit_cost' => $unitCost];
            }

            $this->recordAudit(
                $actor,
                'STOCK_TRANSFER_CREATE',
                "Membuat mutasi stok: {$transfer->transfer_number}",
                $transfer,
                $sentAt,
                $sourceBranch->id,
            );

            if ($status === 'received') {
                $receivedAt = $this->specCarbon($spec['received_at'] ?? null, $sentAt);
                $receivedBy = $this->resolveUser($spec['received_by'] ?? null) ?? $actor;

                foreach ($lines as $line) {
                    $materialId = (string) $line['material']->id;
                    $stock = $this->ensureStockRow($destinationBranch->id, $materialId);
                    $oldStock = (float) Decimal::money($stock->current_stock);
                    $oldCost = $stock->cost !== null ? (float) $stock->cost : (float) $line['material']->cost;

                    $blended = WeightedAverageCost::blend(
                        $oldStock,
                        $oldCost,
                        $line['quantity'],
                        (float) $line['unit_cost'],
                    );

                    $this->ledger->record(
                        $destinationBranch->id,
                        $materialId,
                        'transfer_in',
                        '',
                        'stock_transfer',
                        (string) $transfer->id,
                        $receivedAt,
                        $line['quantity'],
                        0.0,
                        0.0,
                    );

                    if ($blended !== null) {
                        $freshStock = $this->branchStock($destinationBranch->id, $materialId);
                        $freshStock->cost = $blended;
                        $freshStock->save();
                    }
                }

                $transfer->status = 'received';
                $transfer->received_by = $receivedBy->id;
                $transfer->received_at = $receivedAt->toDateTimeString();
                $transfer->save();

                $this->recordAudit(
                    $receivedBy,
                    'STOCK_TRANSFER_RECEIVE',
                    "Menerima mutasi stok: {$transfer->transfer_number}",
                    $transfer,
                    $receivedAt,
                    $destinationBranch->id,
                );
            } elseif ($status === 'cancelled') {
                $cancelledAt = $this->specCarbon($spec['cancelled_at'] ?? null, $sentAt);
                $cancelledBy = $this->resolveUser($spec['cancelled_by'] ?? null) ?? $actor;
                $reason = is_string($spec['cancel_reason'] ?? null)
                    ? $spec['cancel_reason']
                    : (is_string($spec['reason'] ?? null) ? $spec['reason'] : '');

                foreach ($lines as $line) {
                    $this->ledger->record(
                        $sourceBranch->id,
                        (string) $line['material']->id,
                        'transfer_reversal',
                        $reason,
                        'stock_transfer',
                        (string) $transfer->id,
                        $cancelledAt,
                        $line['quantity'],
                        0.0,
                        0.0,
                    );
                }

                $transfer->status = 'cancelled';
                $transfer->cancelled_by = $cancelledBy->id;
                $transfer->cancelled_at = $cancelledAt->toDateTimeString();
                $transfer->cancel_reason = $reason;
                $transfer->save();

                $this->recordAudit(
                    $cancelledBy,
                    'STOCK_TRANSFER_CANCEL',
                    "Membatalkan mutasi stok: {$transfer->transfer_number}",
                    $transfer,
                    $cancelledAt,
                    $sourceBranch->id,
                );
            }

            return $transfer;
        });

        return $transfer->load(['sourceBranch', 'destinationBranch', 'createdBy', 'receivedBy', 'cancelledBy', 'items.material']);
    }

    /**
     * Seed one stock opname following CreateStockOpname,
     * UpdateStockOpname, FinalizeStockOpname, and CancelStockOpname
     * semantics.
     *
     * Spec: {branch, actor, status: draft|finalized|cancelled,
     * created_at, finalized_at?, finalized_by?, cancelled_at?,
     * opname_number?, notes?, items: [{material, physical_quantity?,
     * system_quantity?, notes?}]}. Draft and cancelled opnames write no
     * ledger rows; a finalized opname sets system_quantity to the stock at
     * finalization and writes `opname` adjustments split into added/used
     * buckets so the final stock equals the counted quantity.
     *
     * @param  array<string, mixed>  $spec
     */
    public function seedStockOpname(array $spec): StockOpname
    {
        $branch = $this->resolveBranch($spec['branch'] ?? $spec['branch_id'] ?? null);
        $actor = $this->resolveRequiredUser($spec['actor'] ?? $spec['created_by'] ?? $spec['user'] ?? null, 'actor');
        $createdAt = $this->specCarbon($spec['created_at'] ?? $spec['at'] ?? null);
        $status = is_string($spec['status'] ?? null) && $spec['status'] !== '' ? $spec['status'] : 'draft';

        if (! in_array($status, ['draft', 'finalized', 'cancelled'], true)) {
            throw new InvalidArgumentException("Unknown stock opname status [{$status}].");
        }

        $opnameNumber = is_string($spec['opname_number'] ?? null) && $spec['opname_number'] !== ''
            ? $spec['opname_number']
            : null;

        $existing = $this->findExistingOpname($opnameNumber, $branch->id, $actor->id, $createdAt);

        if ($existing !== null) {
            return $existing->load(['branch', 'createdBy', 'finalizedBy', 'items.material']);
        }

        /** @var StockOpname $opname */
        $opname = DB::transaction(function () use ($spec, $branch, $actor, $createdAt, $status, $opnameNumber): StockOpname {
            $items = is_array($spec['items'] ?? null) ? $spec['items'] : [];
            $opnameNumber ??= $this->nextDocumentNumber('stock_opnames', 'opname_number', 'OPN', $createdAt);

            $opname = StockOpname::create([
                'opname_number' => $opnameNumber,
                'branch_id' => $branch->id,
                'status' => 'draft',
                'created_by' => $actor->id,
                'notes' => is_string($spec['notes'] ?? null) ? $spec['notes'] : null,
                'total_variance_value' => '0.00',
            ]);

            $opname->forceFill([
                'created_at' => $createdAt->toDateTimeString(),
                'updated_at' => $createdAt->toDateTimeString(),
            ])->saveQuietly();

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    throw new InvalidArgumentException("Stock opname item {$index} must be an array.");
                }

                $material = $this->resolveMaterial($item['material'] ?? $item['material_id'] ?? null);
                $stock = $this->ensureStockRow($branch->id, (string) $material->id);
                $systemQuantity = isset($item['system_quantity']) && $item['system_quantity'] !== null && $item['system_quantity'] !== ''
                    ? Decimal::money($item['system_quantity'])
                    : Decimal::money($stock->current_stock);
                $physicalRaw = $item['physical_quantity'] ?? $item['quantity'] ?? null;
                $physicalQuantity = $physicalRaw !== null && $physicalRaw !== ''
                    ? Decimal::money($physicalRaw)
                    : null;
                $unitCost = Decimal::money(
                    MaterialPricing::effective((string) $material->id, $branch->id)['cost']
                );

                if ($physicalQuantity !== null) {
                    $varianceQuantity = Decimal::money(round((float) $physicalQuantity - (float) $systemQuantity, 2));
                    $varianceValue = Decimal::multiply($varianceQuantity, $unitCost);
                } else {
                    $varianceQuantity = '0.00';
                    $varianceValue = '0.00';
                }

                StockOpnameItem::create([
                    'stock_opname_id' => $opname->id,
                    'material_id' => $material->id,
                    'system_quantity' => $systemQuantity,
                    'physical_quantity' => $physicalQuantity,
                    'variance_quantity' => $varianceQuantity,
                    'unit_cost' => $unitCost,
                    'variance_value' => $varianceValue,
                    'notes' => is_string($item['notes'] ?? null) ? $item['notes'] : null,
                ]);
            }

            $this->recordAudit(
                $actor,
                'STOCK_OPNAME_CREATE',
                "Memulai sesi stok opname: {$opname->opname_number}",
                $opname,
                $createdAt,
                $branch->id,
            );

            if ($status === 'cancelled') {
                $cancelledAt = $this->specCarbon($spec['cancelled_at'] ?? null, $createdAt);
                $opname->status = 'cancelled';
                $opname->save();

                $this->recordAudit(
                    $actor,
                    'STOCK_OPNAME_CANCEL',
                    "Membatalkan sesi stok opname: {$opname->opname_number}",
                    $opname,
                    $cancelledAt,
                    $branch->id,
                );

                return $opname;
            }

            if ($status === 'finalized') {
                $finalizedAt = $this->specCarbon($spec['finalized_at'] ?? null, $createdAt);
                $finalizedBy = $this->resolveUser($spec['finalized_by'] ?? null) ?? $actor;
                $totalVarianceValue = '0.00';

                $opnameItems = StockOpnameItem::query()
                    ->where('stock_opname_id', $opname->id)
                    ->orderBy('material_id')
                    ->get();

                foreach ($opnameItems as $item) {
                    if ($item->physical_quantity === null) {
                        throw new InvalidArgumentException('Semua bahan pada sesi opname harus diisi jumlah fisiknya sebelum finalisasi.');
                    }

                    $materialId = (string) $item->material_id;
                    $stock = $this->branchStock($branch->id, $materialId);
                    $systemQuantity = Decimal::money($stock->current_stock);
                    $unitCost = Decimal::money(MaterialPricing::effective($materialId, $branch->id)['cost']);
                    $physicalQuantity = Decimal::money($item->physical_quantity);
                    $varianceQuantity = round((float) $physicalQuantity - (float) $systemQuantity, 2);
                    $varianceQuantityString = Decimal::money($varianceQuantity);
                    $varianceValue = Decimal::multiply($varianceQuantityString, $unitCost);

                    $item->system_quantity = $systemQuantity;
                    $item->unit_cost = $unitCost;
                    $item->variance_quantity = $varianceQuantityString;
                    $item->variance_value = $varianceValue;
                    $item->save();

                    if (abs($varianceQuantity) > 0.0001) {
                        $this->ledger->record(
                            $branch->id,
                            $materialId,
                            'opname',
                            "Stok Opname {$opname->opname_number}",
                            'stock_opname',
                            (string) $opname->id,
                            $finalizedAt,
                            $varianceQuantity > 0 ? $varianceQuantity : 0.0,
                            $varianceQuantity < 0 ? abs($varianceQuantity) : 0.0,
                            0.0,
                        );
                    }

                    $totalVarianceValue = Decimal::add($totalVarianceValue, $varianceValue);
                }

                $opname->status = 'finalized';
                $opname->finalized_by = $finalizedBy->id;
                $opname->finalized_at = $finalizedAt->toDateTimeString();
                $opname->total_variance_value = $totalVarianceValue;
                $opname->save();

                $this->recordAudit(
                    $finalizedBy,
                    'STOCK_OPNAME_FINALIZE',
                    "Memfinalisasi sesi stok opname: {$opname->opname_number}",
                    $opname,
                    $finalizedAt,
                    $branch->id,
                );
            }

            return $opname;
        });

        return $opname->load(['branch', 'createdBy', 'finalizedBy', 'items.material']);
    }

    /**
     * Record one waste following InventoryService::logWaste and the
     * LogWaste action semantics, with `unit_cost` frozen from the branch
     * effective cost (trashed materials included) at record time.
     *
     * Spec: {branch, material, quantity, logged_at, actor?|operator?,
     * designer?, order?, dimensions?, notes?}. Replaying the same natural
     * key (branch, material, order, logged_at, quantity, notes) returns
     * the existing row without a second ledger movement. The ledger row
     * references the waste row itself so distinct wastes never collapse
     * into one LedgerRecorder natural key.
     *
     * @param  array<string, mixed>  $spec
     */
    public function recordWaste(array $spec): WastedMaterial
    {
        $branch = $this->resolveBranch($spec['branch'] ?? $spec['branch_id'] ?? null);
        $material = $this->resolveMaterial($spec['material'] ?? $spec['material_id'] ?? null);
        $quantity = Decimal::money($spec['quantity'] ?? 0);

        if ((float) $quantity <= 0.0) {
            throw new InvalidArgumentException('recordWaste requires a positive quantity.');
        }

        $loggedAt = $this->specCarbon($spec['logged_at'] ?? $spec['at'] ?? null);
        $operator = $this->resolveUser($spec['operator'] ?? $spec['operator_id'] ?? $spec['actor'] ?? $spec['user'] ?? null);
        $designer = $this->resolveUser($spec['designer'] ?? $spec['designer_id'] ?? null);
        $order = $this->resolveOrder($spec['order'] ?? $spec['order_id'] ?? null);
        $notes = is_string($spec['notes'] ?? null)
            ? $spec['notes']
            : (is_string($spec['reason'] ?? null) ? $spec['reason'] : 'Print failure');
        $dimensions = is_string($spec['dimensions'] ?? null) ? $spec['dimensions'] : $material->dimensions;

        $existing = WastedMaterial::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $material->id)
            ->where('logged_at', $loggedAt->toDateTimeString())
            ->where('quantity', $quantity)
            ->where('notes', $notes)
            ->when($order === null, static fn ($query) => $query->whereNull('order_id'), static fn ($query) => $query->where('order_id', $order->id))
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        /** @var WastedMaterial $waste */
        $waste = DB::transaction(function () use ($branch, $material, $quantity, $loggedAt, $operator, $designer, $order, $notes, $dimensions): WastedMaterial {
            $unitCost = Decimal::money(
                MaterialPricing::effective((string) $material->id, $branch->id, true)['cost']
            );

            $waste = WastedMaterial::create([
                'branch_id' => $branch->id,
                'logged_at' => $loggedAt->toDateTimeString(),
                'material_id' => $material->id,
                'order_id' => $order?->id,
                'designer_id' => $designer?->id,
                'operator_id' => $operator?->id,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'dimensions' => $dimensions,
                'notes' => $notes,
            ]);

            $quantityLabel = rtrim(rtrim(number_format((float) $quantity, 2, '.', ''), '0'), '.');

            $this->ledger->record(
                $branch->id,
                (string) $material->id,
                'waste',
                '',
                'waste',
                (string) $waste->id,
                $loggedAt,
                0.0,
                0.0,
                (float) $quantity,
                "Failed Print logged: -{$quantityLabel} ({$notes})",
            );

            $this->recordAudit(
                $operator ?? $designer,
                AuditLogger::STOCK_USAGE,
                "Mencatat sisa bahan: {$material->name}",
                $material,
                $loggedAt,
                $branch->id,
            );

            return $waste;
        });

        return $waste;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{
     *   material: Material,
     *   quantity: float,
     *   unit_cost: string,
     *   subtotal: string,
     *   purchase_unit: string,
     *   purchase_quantity: string,
     *   purchase_unit_cost: string,
     *   conversion_factor: string
     * }
     */
    private function purchaseLine(Material $material, array $item, int $index): array
    {
        $usesPurchaseUnit = false;

        foreach (['purchase_unit', 'purchase_quantity', 'unit_cost_per_purchase_unit', 'purchase_unit_cost'] as $field) {
            if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                $usesPurchaseUnit = true;
                break;
            }
        }

        if ($usesPurchaseUnit) {
            $purchaseUnit = is_string($item['purchase_unit'] ?? null) && $item['purchase_unit'] !== ''
                ? $item['purchase_unit']
                : (is_string($material->purchase_unit) && $material->purchase_unit !== '' ? $material->purchase_unit : (string) $material->unit);
            $purchaseQuantity = Decimal::money($item['purchase_quantity'] ?? $item['quantity'] ?? 0);
            $purchaseUnitCost = Decimal::money(
                $item['unit_cost_per_purchase_unit'] ?? $item['purchase_unit_cost'] ?? $item['unit_cost'] ?? 0
            );
            $factor = PurchaseUnit::resolveLineFactor($purchaseUnit, $material, $item['conversion_factor'] ?? null);
            $baseQuantity = round((float) $purchaseQuantity * (float) $factor, 2);

            if ($baseQuantity <= 0.0 || $baseQuantity > 999999.99) {
                throw new InvalidArgumentException("Purchase item {$index} converted quantity must be between 0.01 and 999999.99.");
            }

            $subtotal = Decimal::multiply($purchaseQuantity, $purchaseUnitCost);
            $baseUnitCost = Decimal::money((float) $subtotal / $baseQuantity);

            return [
                'material' => $material,
                'quantity' => $baseQuantity,
                'unit_cost' => $baseUnitCost,
                'subtotal' => $subtotal,
                'purchase_unit' => $purchaseUnit,
                'purchase_quantity' => $purchaseQuantity,
                'purchase_unit_cost' => $purchaseUnitCost,
                'conversion_factor' => $factor,
            ];
        }

        $quantity = Decimal::money($item['quantity'] ?? 0);
        $unitCost = Decimal::money($item['unit_cost'] ?? 0);
        $subtotal = Decimal::multiply($quantity, $unitCost);

        return [
            'material' => $material,
            'quantity' => (float) $quantity,
            'unit_cost' => $unitCost,
            'subtotal' => $subtotal,
            'purchase_unit' => (string) $material->unit,
            'purchase_quantity' => $quantity,
            'purchase_unit_cost' => $unitCost,
            'conversion_factor' => '1.0000',
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function recordTempoPayment(array $spec, Purchase $purchase, User $actor, Carbon $purchasedAt, string $totalAmount): void
    {
        $paidAmount = '0.00';

        if (array_key_exists('paid_amount', $spec) && $spec['paid_amount'] !== null && $spec['paid_amount'] !== '') {
            $paidAmount = Decimal::money($spec['paid_amount']);
        } elseif (($spec['payment_status'] ?? null) === 'paid') {
            $paidAmount = $totalAmount;
        }

        if (Decimal::compare($paidAmount, $totalAmount) > 0) {
            throw ValidationException::withMessages([
                'amount' => 'Jumlah pembayaran melebihi sisa hutang pembelian.',
            ]);
        }

        if (Decimal::compare($paidAmount, '0.00') <= 0) {
            return;
        }

        $paymentAt = $this->specCarbon($spec['payment_at'] ?? null, $purchasedAt);
        $paymentMethod = is_string($spec['payment_method_for_payment'] ?? null) && $spec['payment_method_for_payment'] !== ''
            ? $spec['payment_method_for_payment']
            : 'Cash';

        $payment = PurchasePayment::create([
            'purchase_id' => $purchase->id,
            'branch_id' => $purchase->branch_id,
            'user_id' => $actor->id,
            'amount' => $paidAmount,
            'payment_method' => $paymentMethod,
            'paid_at' => $paymentAt->toDateString(),
            'reference_number' => is_string($spec['reference_number'] ?? null) ? $spec['reference_number'] : null,
            'notes' => is_string($spec['payment_notes'] ?? null) ? $spec['payment_notes'] : null,
        ]);

        $purchase->paid_amount = $paidAmount;
        $purchase->payment_status = Decimal::compare($paidAmount, $totalAmount) >= 0 ? 'paid' : 'partial';
        $purchase->save();

        $this->recordAudit(
            $actor,
            'PURCHASE_PAYMENT',
            'Mencatat pembayaran pembelian',
            $payment,
            $paymentAt,
            (string) $purchase->branch_id,
        );
    }

    /**
     * @param  array<string, mixed>  $void
     */
    private function applyVoid(array $void, Purchase $purchase, User $actor, Carbon $purchasedAt): void
    {
        if (PurchaseReturn::query()->where('purchase_id', $purchase->id)->exists()) {
            throw ValidationException::withMessages([
                'purchase' => 'Pembelian yang sudah memiliki retur tidak dapat dibatalkan.',
            ]);
        }

        if (PurchasePayment::query()->where('purchase_id', $purchase->id)->exists()) {
            throw ValidationException::withMessages([
                'purchase' => 'Pembelian tempo yang sudah dibayar tidak dapat dibatalkan.',
            ]);
        }

        $voidedAt = $this->specCarbon($void['voided_at'] ?? null, $purchasedAt);
        $voidedBy = $this->resolveUser($void['voided_by'] ?? null) ?? $actor;
        $reason = is_string($void['reason'] ?? null) ? $void['reason'] : '';
        $branchId = (string) $purchase->branch_id;

        $items = PurchaseItem::query()
            ->where('purchase_id', $purchase->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            $this->ledger->record(
                $branchId,
                (string) $item->material_id,
                'purchase_void',
                $reason,
                'purchase',
                (string) $purchase->id,
                $voidedAt,
                0.0,
                (float) $item->quantity,
                0.0,
            );
        }

        $purchase->voided_at = $voidedAt->toDateTimeString();
        $purchase->voided_by = $voidedBy->id;
        $purchase->void_reason = $reason;
        $purchase->save();

        $this->recordAudit(
            $voidedBy,
            'VOID_PURCHASE',
            'Membatalkan pembelian bahan',
            $purchase,
            $voidedAt,
            $branchId,
        );
    }

    /**
     * @param  list<array{item: PurchaseItem, quantity: string}>  $resolved
     */
    private function findExistingReturn(Purchase $locked, array $resolved, User $actor, Carbon $at, string $reason): ?PurchaseReturn
    {
        $requested = [];

        foreach ($resolved as $line) {
            $key = (string) $line['item']->id;
            $requested[$key] = Decimal::money(($requested[$key] ?? 0) + (float) $line['quantity']);
        }

        $candidates = PurchaseReturn::query()
            ->with('items')
            ->where('purchase_id', $locked->id)
            ->where('user_id', $actor->id)
            ->whereDate('returned_at', $at->toDateString())
            ->where('reason', $reason)
            ->get();

        foreach ($candidates as $candidate) {
            $existing = [];

            foreach ($candidate->items as $item) {
                $existing[(string) $item->purchase_item_id] = Decimal::money($item->quantity);
            }

            if ($existing === $requested) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolvePurchaseItem(Purchase $purchase, array $line, int $index): PurchaseItem
    {
        $purchaseItemId = $line['purchase_item_id'] ?? null;

        if (is_string($purchaseItemId) && $purchaseItemId !== '') {
            $item = PurchaseItem::query()
                ->where('purchase_id', $purchase->id)
                ->whereKey($purchaseItemId)
                ->first();

            if ($item instanceof PurchaseItem) {
                return $item;
            }
        } else {
            $material = $this->resolveMaterial($line['material'] ?? $line['material_id'] ?? null);
            $item = PurchaseItem::query()
                ->where('purchase_id', $purchase->id)
                ->where('material_id', $material->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if ($item instanceof PurchaseItem) {
                return $item;
            }
        }

        throw ValidationException::withMessages([
            "items.{$index}.purchase_item_id" => 'Item pembelian tidak ditemukan pada pembelian ini.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function returnQuantity(PurchaseItem $item, array $line): string
    {
        if (isset($line['quantity']) && $line['quantity'] !== null && $line['quantity'] !== '') {
            return Decimal::money($line['quantity']);
        }

        if (isset($line['purchase_quantity']) && $line['purchase_quantity'] !== null && $line['purchase_quantity'] !== '') {
            return Decimal::money(round((float) $line['purchase_quantity'] * (float) $item->conversion_factor, 2));
        }

        return Decimal::money($line['qty'] ?? 0);
    }

    private function findExistingTransfer(?string $transferNumber, string $sourceBranchId, string $destinationBranchId, string $actorId, Carbon $sentAt): ?StockTransfer
    {
        if ($transferNumber !== null) {
            return StockTransfer::query()->where('transfer_number', $transferNumber)->first();
        }

        return StockTransfer::query()
            ->where('source_branch_id', $sourceBranchId)
            ->where('destination_branch_id', $destinationBranchId)
            ->where('created_by', $actorId)
            ->where('sent_at', $sentAt->toDateTimeString())
            ->first();
    }

    private function findExistingOpname(?string $opnameNumber, string $branchId, string $actorId, Carbon $createdAt): ?StockOpname
    {
        if ($opnameNumber !== null) {
            return StockOpname::query()->where('opname_number', $opnameNumber)->first();
        }

        return StockOpname::query()
            ->where('branch_id', $branchId)
            ->where('created_by', $actorId)
            ->where('created_at', $createdAt->toDateTimeString())
            ->first();
    }

    private function nextDocumentNumber(string $table, string $column, string $prefix, Carbon $at): string
    {
        $base = sprintf('%s-%s-', $prefix, $at->format('Ymd'));

        $latest = DB::table($table)
            ->whereLike($column, $base.'%', false)
            ->orderByDesc($column)
            ->value($column);

        $sequence = 1;

        if (is_string($latest) && preg_match('/^'.preg_quote($base, '/').'(\d+)$/', $latest, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        $candidate = $base.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);

        while (DB::table($table)->where($column, $candidate)->exists()) {
            $sequence++;
            $candidate = $base.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function recordAudit(?User $actor, string $action, string $description, Model $subject, Carbon $timestamp, ?string $branchId): void
    {
        ($this->auditRecorder ?? new AuditRecorder)->recordIfMissing(
            $this->auditLogger ?? new AuditLogger,
            $actor,
            $action,
            $description,
            $subject,
            $timestamp,
            $branchId,
        );
    }

    private function ensureStockRow(string $branchId, string $materialId): MaterialBranchStock
    {
        return MaterialBranchStock::firstOrCreate(
            ['material_id' => $materialId, 'branch_id' => $branchId],
            ['current_stock' => '0.00', 'min_stock' => '0.00', 'is_active' => true],
        );
    }

    private function branchStock(string $branchId, string $materialId): MaterialBranchStock
    {
        $stock = $this->ensureStockRow($branchId, $materialId);

        return MaterialBranchStock::query()
            ->where('material_id', $materialId)
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function resolveBranch(mixed $value): Branch
    {
        if ($value instanceof Branch) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $branch = $this->isUuidString($value)
                ? Branch::withTrashed()->find($value)
                : Branch::withTrashed()->where('code', $value)->first();

            if ($branch instanceof Branch) {
                return $branch;
            }
        }

        throw new InvalidArgumentException('A valid branch is required.');
    }

    private function resolveMaterial(mixed $value): Material
    {
        if ($value instanceof Material) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $material = $this->isUuidString($value)
                ? Material::withTrashed()->find($value)
                : Material::withTrashed()->where('name', $value)->first();

            if ($material instanceof Material) {
                return $material;
            }
        }

        throw new InvalidArgumentException('A valid material is required.');
    }

    private function resolveSupplier(mixed $value): ?Supplier
    {
        if ($value instanceof Supplier) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return $this->isUuidString($value)
                ? Supplier::withTrashed()->find($value)
                : Supplier::withTrashed()->where('name', $value)->first();
        }

        return null;
    }

    private function resolveUser(mixed $value): ?User
    {
        if ($value instanceof User) {
            return $value;
        }

        if (is_string($value) && $value !== '' && $this->isUuidString($value)) {
            return User::query()->find($value);
        }

        return null;
    }

    private function resolveRequiredUser(mixed $value, string $field): User
    {
        $user = $this->resolveUser($value);

        if ($user === null) {
            throw new InvalidArgumentException("A valid {$field} is required.");
        }

        return $user;
    }

    private function resolveOrder(mixed $value): ?Order
    {
        if ($value instanceof Order) {
            return $value;
        }

        if (is_string($value) && $value !== '' && $this->isUuidString($value)) {
            return Order::query()->find($value);
        }

        return null;
    }

    private function isUuidString(string $value): bool
    {
        return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) === 1;
    }

    private function specCarbon(mixed $value, ?Carbon $fallback = null): Carbon
    {
        if ($value instanceof Carbon) {
            return $value->copy();
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value);
        }

        if ($fallback !== null) {
            return $fallback->copy();
        }

        throw new InvalidArgumentException('A valid timestamp is required.');
    }

    private function moneyFloat(mixed $value): float
    {
        return (float) Decimal::money($value);
    }
}
