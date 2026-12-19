<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class VoidPurchase
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    public function execute(Purchase $purchase, string $reason, User $actor): Purchase
    {
        /** @var Purchase $result */
        $result = DB::transaction(function () use ($purchase, $reason, $actor): Purchase {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($locked->voided_at !== null) {
                throw ValidationException::withMessages([
                    'purchase' => 'Pembelian sudah dibatalkan.',
                ]);
            }

            if (PurchaseReturn::query()->where('purchase_id', $locked->id)->exists()) {
                throw ValidationException::withMessages([
                    'purchase' => 'Pembelian yang sudah memiliki retur tidak dapat dibatalkan.',
                ]);
            }

            if (PurchasePayment::query()->where('purchase_id', $locked->id)->exists()) {
                throw ValidationException::withMessages([
                    'purchase' => 'Pembelian tempo yang sudah dibayar tidak dapat dibatalkan.',
                ]);
            }

            $items = PurchaseItem::query()
                ->where('purchase_id', $locked->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            $materialIds = $items
                ->map(static fn (PurchaseItem $item): string => (string) $item->material_id)
                ->all();

            $branchId = (string) $locked->branch_id;
            $this->inventory->lockStockRows($branchId, $materialIds);

            /** @var list<array{material_id: string, quantity: float, ledger_id: string, old_stock: float, new_stock: float}> $movements */
            $movements = [];

            foreach ($items as $item) {
                $quantity = (float) $item->quantity;
                $movement = $this->inventory->applyMovement(
                    (string) $item->material_id,
                    $branchId,
                    'purchase_void',
                    $quantity,
                    reason: $reason,
                    referenceType: 'purchase',
                    referenceId: $locked->id,
                    actor: $actor,
                );

                $movements[] = [
                    'material_id' => (string) $item->material_id,
                    'quantity' => $quantity,
                    'ledger_id' => $movement['ledger_id'],
                    'old_stock' => $movement['old_stock'],
                    'new_stock' => $movement['new_stock'],
                ];
            }

            $totalAmount = Decimal::money($locked->total_amount);
            $before = [
                'voided_at' => null,
                'voided_by' => null,
                'void_reason' => null,
                'total_amount' => $totalAmount,
            ];

            $voidedAt = now();
            $locked->voided_at = $voidedAt;
            $locked->voided_by = $actor->id;
            $locked->void_reason = $reason;
            $locked->save();

            $after = [
                'voided_at' => $voidedAt->toIso8601String(),
                'voided_by' => $actor->id,
                'void_reason' => $reason,
                'total_amount' => $totalAmount,
            ];

            $this->audit->record(
                $actor,
                'VOID_PURCHASE',
                'Membatalkan pembelian bahan',
                $locked,
                [
                    'purchase_id' => $locked->id,
                    'reason' => $reason,
                    'before' => $before,
                    'after' => $after,
                    'stock_movements' => $movements,
                ],
                $branchId,
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated((string) $result->branch_id, $actor);

        return Purchase::query()
            ->with(['branch', 'user', 'items.material', 'voidedByUser'])
            ->whereKey($result->id)
            ->firstOrFail();
    }
}
