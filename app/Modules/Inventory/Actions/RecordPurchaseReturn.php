<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordPurchaseReturn
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{purchase: Purchase, purchase_return: PurchaseReturn}
     */
    public function execute(Purchase $purchase, array $data, User $actor): array
    {
        /** @var array{purchase: Purchase, purchase_return: PurchaseReturn} $result */
        $result = DB::transaction(function () use ($purchase, $data, $actor): array {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($locked->voided_at !== null) {
                throw ValidationException::withMessages([
                    'purchase' => 'Pembelian yang sudah dibatalkan tidak dapat diretur.',
                ]);
            }

            $purchaseItems = PurchaseItem::query()
                ->where('purchase_id', $locked->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $requested = is_array($data['items'] ?? null) ? $data['items'] : [];
            $reason = is_string($data['reason'] ?? null) ? $data['reason'] : '';
            $notes = is_string($data['notes'] ?? null) ? $data['notes'] : null;

            /**
             * @var list<array{item: PurchaseItem, quantity: string}> $resolved
             */
            $resolved = [];

            foreach ($requested as $index => $line) {
                $itemId = is_array($line) && is_string($line['purchase_item_id'] ?? null)
                    ? $line['purchase_item_id']
                    : null;
                $item = $itemId !== null ? $purchaseItems->get($itemId) : null;

                if (! $item instanceof PurchaseItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}.purchase_item_id" => 'Item pembelian tidak ditemukan pada pembelian ini.',
                    ]);
                }

                $quantity = Decimal::money($line['quantity'] ?? 0);
                $remainingQuantity = Decimal::max('0.00', Decimal::subtract(
                    Decimal::money($item->quantity),
                    Decimal::money($item->returned_quantity),
                ));

                if (Decimal::compare($quantity, $remainingQuantity) > 0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => 'Jumlah retur melebihi sisa jumlah pembelian.',
                    ]);
                }

                $resolved[] = ['item' => $item, 'quantity' => $quantity];
            }

            $purchaseItemIds = array_values(array_unique(array_map(
                static fn (array $line): string => (string) $line['item']->id,
                $resolved,
            )));

            /** @var array<string, string> $priorSubtotals */
            $priorSubtotals = [];

            if ($purchaseItemIds !== []) {
                $existingReturnItems = PurchaseReturnItem::query()
                    ->whereIn('purchase_item_id', $purchaseItemIds)
                    ->get(['purchase_item_id', 'subtotal']);

                foreach ($existingReturnItems as $existingReturnItem) {
                    $key = (string) $existingReturnItem->purchase_item_id;
                    $priorSubtotals[$key] = Decimal::add(
                        $priorSubtotals[$key] ?? '0.00',
                        Decimal::money($existingReturnItem->subtotal),
                    );
                }
            }

            $branchId = (string) $locked->branch_id;
            $materialIds = array_values(array_unique(array_map(
                static fn (array $line): string => (string) $line['item']->material_id,
                $resolved,
            )));
            $this->inventory->lockStockRows($branchId, $materialIds);

            $returnedAtInput = $data['returned_at'] ?? null;
            $returnedAt = is_string($returnedAtInput) && $returnedAtInput !== ''
                ? Carbon::parse($returnedAtInput)->toDateString()
                : now()->toDateString();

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
                    $candidate = Decimal::multiply(
                        $quantity,
                        Decimal::money($item->unit_cost),
                    );
                    $subtotal = Decimal::money(
                        Decimal::compare($candidate, $remainingLineValue) > 0
                            ? $remainingLineValue
                            : $candidate
                    );
                }

                $this->inventory->applyMovement(
                    (string) $item->material_id,
                    $branchId,
                    'purchase_return',
                    $quantityFloat,
                    reason: $reason,
                    referenceType: 'purchase',
                    referenceId: $locked->id,
                    actor: $actor,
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
                'branch_id' => $locked->branch_id,
                'user_id' => $actor->id,
                'returned_at' => $returnedAt,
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

            $returnedAmountBefore = Decimal::money($locked->returned_amount);
            $returnedAmountAfter = Decimal::add($returnedAmountBefore, $returnTotal);
            $statusBefore = (string) $locked->payment_status;
            $statusAfter = $statusBefore;
            $overpaidCredit = null;

            if ($locked->payment_method === 'Tempo') {
                $netTotal = Decimal::max('0.00', Decimal::subtract(
                    Decimal::money($locked->total_amount),
                    $returnedAmountAfter,
                ));
                $paidAmount = Decimal::money($locked->paid_amount);

                if (Decimal::compare($paidAmount, $netTotal) >= 0) {
                    $statusAfter = 'paid';
                }

                if (Decimal::compare($paidAmount, $netTotal) > 0) {
                    $overpaidCredit = Decimal::subtract($paidAmount, $netTotal);
                }
            }

            $locked->returned_amount = $returnedAmountAfter;
            $locked->payment_status = $statusAfter;
            $locked->save();

            $payload = [
                'purchase_id' => $locked->id,
                'purchase_return_id' => $purchaseReturn->id,
                'returned_at' => $returnedAt,
                'reason' => $reason,
                'notes' => $notes,
                'items' => $rows,
                'total_amount' => $returnTotal,
                'returned_amount_before' => $returnedAmountBefore,
                'returned_amount_after' => $returnedAmountAfter,
                'payment_status_before' => $statusBefore,
                'payment_status_after' => $statusAfter,
            ];

            if ($overpaidCredit !== null) {
                $payload['overpaid_credit'] = $overpaidCredit;
            }

            $this->audit->record(
                $actor,
                'PURCHASE_RETURN',
                'Mencatat retur pembelian bahan',
                $purchaseReturn,
                $payload,
                $branchId,
            );

            return ['purchase' => $locked, 'purchase_return' => $purchaseReturn];
        });

        $freshPurchase = Purchase::query()
            ->with(['branch', 'user', 'items.material', 'voidedByUser'])
            ->whereKey($result['purchase']->id)
            ->firstOrFail();

        $freshReturn = PurchaseReturn::query()
            ->with(['user', 'items'])
            ->whereKey($result['purchase_return']->id)
            ->firstOrFail();

        SafeBroadcast::orderUpdated((string) $freshPurchase->branch_id, $actor);

        return [
            'purchase' => $freshPurchase,
            'purchase_return' => $freshReturn,
        ];
    }
}
