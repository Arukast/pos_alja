<?php

declare(strict_types=1);

namespace App\Modules\Production\Actions;

use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Modules\Production\Support\ProductionEligibility;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FailProduction
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
        private readonly ProductionEligibility $eligibility,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Order $order, User $operator, array $data): Order
    {
        $note = (string) $data['note'];
        $wasteMode = (string) ($data['waste_mode'] ?? 'none');
        $designerId = $data['designer_id'] ?? null;

        $updated = DB::transaction(function () use ($order, $operator, $note, $wasteMode, $designerId, $data): Order {
            $locked = Order::query()
                ->with('invoice')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->eligibility->assertNotOutsourced($locked);

            if ($locked->status !== 1) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya pesanan yang sedang diproses yang dapat ditandai gagal.',
                ]);
            }

            $this->eligibility->assertInvoiceAllowsWrite($locked);

            $statusBefore = $locked->status;
            $operatorBefore = $locked->operator_id;

            // PostgreSQL rejects FOR UPDATE on a grouped aggregate, so lock the
            // matching rows first (SQLite treats this as a no-op).
            DB::table('stock_ledgers')
                ->where('reference_type', 'order')
                ->where('reference_id', $locked->id)
                ->whereIn('type', ['usage', 'usage_reversal'])
                ->select('id')
                ->lockForUpdate()
                ->get();

            $netUsages = DB::table('stock_ledgers')
                ->where('reference_type', 'order')
                ->where('reference_id', $locked->id)
                ->whereIn('type', ['usage', 'usage_reversal'])
                ->selectRaw(
                    'branch_id, material_id, '
                    ."SUM(CASE WHEN type = 'usage' THEN used_stock ELSE 0 END) - "
                    ."SUM(CASE WHEN type = 'usage_reversal' THEN added_stock ELSE 0 END) AS net_usage"
                )
                ->groupBy('branch_id', 'material_id')
                ->orderBy('material_id')
                ->orderBy('branch_id')
                ->get();

            $materialUsage = [];
            $netByMaterial = [];
            $wasteBranchId = null;

            foreach ($netUsages as $usage) {
                $net = round((float) $usage->net_usage, 2);

                if ($net <= 0) {
                    continue;
                }

                $materialId = (string) $usage->material_id;
                $netByMaterial[$materialId] = round(($netByMaterial[$materialId] ?? 0) + $net, 2);
                $wasteBranchId ??= (string) $usage->branch_id;

                $movement = $this->inventory->applyMovement(
                    $materialId,
                    (string) $usage->branch_id,
                    'usage_reversal',
                    $net,
                    referenceType: 'order',
                    referenceId: $locked->id,
                    notes: $note,
                    actor: $operator,
                );

                $materialUsage[] = [
                    'material_id' => $materialId,
                    'quantity' => $net,
                    'stock_before' => $movement['old_stock'],
                    'stock_after' => $movement['new_stock'],
                    'ledger_id' => $movement['ledger_id'],
                    'direction' => 'reversal',
                ];
            }

            if ($designerId !== null) {
                $designerInBranch = User::query()
                    ->whereKey($designerId)
                    ->where('role', 'designer')
                    ->where('is_active', true)
                    ->where('branch_id', $operator->branch_id)
                    ->exists();

                if (! $designerInBranch) {
                    throw ValidationException::withMessages([
                        'designer_id' => 'Desainer ini tidak aktif atau bukan milik cabang Anda.',
                    ]);
                }
            }

            $wasteRecords = [];

            foreach ($this->wasteQuantities($wasteMode, $data, $netByMaterial) as $item) {
                $result = $this->inventory->logWaste([
                    'branch_id' => $wasteBranchId,
                    'material_id' => $item['material_id'],
                    'quantity' => $item['quantity'],
                    'operator_id' => $operator->id,
                    'designer_id' => $designerId,
                    'order_id' => $locked->id,
                    'notes' => $note,
                    'actor' => $operator,
                ]);

                $wasteRecords[] = [
                    'waste_id' => $result['waste']->id,
                    'material_id' => $item['material_id'],
                    'quantity' => $item['quantity'],
                    'ledger_id' => $result['ledger_id'],
                ];
            }

            $locked->status = 3;
            $locked->save();

            OrderStatusLog::create([
                'order_id' => $locked->id,
                'status' => 3,
                'user_id' => $operator->id,
                'user_name' => $operator->name,
                'notes' => $note,
            ]);

            $this->audit->record(
                $operator,
                'ORDER_FAIL',
                'Menandai produksi pesanan '.$locked->file_name.' gagal',
                $locked,
                [
                    'status_before' => $statusBefore,
                    'status_after' => $locked->status,
                    'operator_before' => $operatorBefore,
                    'operator_after' => $locked->operator_id,
                    'note' => $note,
                    'waste_mode' => $wasteMode,
                    'material_usage' => $materialUsage,
                    'waste_records' => $wasteRecords,
                ],
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated($updated->invoice?->branch_id, $operator);

        return $updated->load(['invoice.customer', 'invoice.designer', 'operator', 'material']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, float>  $netByMaterial
     * @return list<array{material_id: string, quantity: float}>
     */
    private function wasteQuantities(string $wasteMode, array $data, array $netByMaterial): array
    {
        if ($wasteMode === 'full') {
            $items = [];

            foreach ($netByMaterial as $materialId => $net) {
                $items[] = ['material_id' => $materialId, 'quantity' => $net];
            }

            return $items;
        }

        if ($wasteMode !== 'partial') {
            return [];
        }

        $items = [];

        foreach (array_values($data['waste_items'] ?? []) as $index => $row) {
            $materialId = (string) $row['material_id'];

            if (! isset($netByMaterial[$materialId])) {
                throw ValidationException::withMessages([
                    'waste_items.'.$index.'.material_id' => 'Bahan ini tidak digunakan pada pesanan ini.',
                ]);
            }

            $quantity = round((float) $row['quantity'], 2);

            if ($quantity > $netByMaterial[$materialId] + 0.001) {
                throw ValidationException::withMessages([
                    'waste_items.'.$index.'.quantity' => 'Jumlah limbah melebihi pemakaian bahan pesanan ini.',
                ]);
            }

            $items[] = ['material_id' => $materialId, 'quantity' => $quantity];
        }

        return $items;
    }
}
