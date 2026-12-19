<?php

declare(strict_types=1);

namespace App\Modules\Production\Actions;

use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Modules\Production\Support\ProductionEligibility;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Services\ProductionMaterialUsage;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class StartProduction
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
        private readonly ProductionMaterialUsage $materialUsage,
        private readonly ProductionEligibility $eligibility,
    ) {}

    public function execute(Order $order, User $operator): Order
    {
        $updated = DB::transaction(function () use ($order, $operator): Order {
            $locked = Order::query()
                ->with(['invoice', 'material', 'product.bomItems', 'product.compatibleAttributes', 'variant'])
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->eligibility->assertNotOutsourced($locked);

            if ($locked->status !== 0) {
                throw ValidationException::withMessages([
                    'status' => 'Hanya pesanan dalam antrean yang dapat memulai produksi.',
                ]);
            }

            $this->eligibility->assertInvoiceAllowsWrite($locked);

            if ($locked->requires_design && (int) $locked->design_status !== 2) {
                throw ValidationException::withMessages([
                    'design_status' => 'Desain belum disetujui customer.',
                ]);
            }

            $statusBefore = $locked->status;
            $operatorBefore = $locked->operator_id;

            $material = $locked->material;

            // A null material is valid only for a no-material product or a legacy order
            // with no product identity; a stored material is resolved with-trashed by
            // usageLines(), which owns the availability error and its key.
            if ($material === null
                && $locked->material_id === null
                && $locked->product !== null
                && $locked->product->requires_material === true) {
                throw ValidationException::withMessages([
                    'material' => 'Bahan untuk pesanan ini tidak ditemukan.',
                ]);
            }

            $unit = $material?->unit;
            $area = (float) $locked->area;

            // A pcs product with an m2 material (e.g. X-Banner) consumes pieces, not area.
            $areaProduct = $locked->product === null || $locked->product->selling_unit === 'm2';

            if ($unit === 'm2' && $area <= 0 && $areaProduct) {
                throw ValidationException::withMessages([
                    'area' => 'Luas pesanan harus lebih dari 0 untuk bahan bersatuan m².',
                ]);
            }

            $branchId = $operator->branch_id ?? $locked->invoice?->branch_id;
            $usageLines = $branchId !== null
                ? $this->materialUsage->usageLines($locked, $branchId)
                : [];

            $locked->status = 1;
            $locked->operator_id = $operator->id;
            $locked->save();

            $materialUsage = [];

            foreach ($usageLines as $line) {
                $usageLedger = $this->inventory->deductStockOnPrint(
                    $line['material_id'],
                    $line['quantity'],
                    $branchId,
                    $locked->id,
                    $operator,
                );

                $materialUsage[] = [
                    'material_id' => $line['material_id'],
                    'quantity' => round($line['quantity'], 2),
                    'stock_before' => (float) $usageLedger->initial_stock,
                    'stock_after' => (float) $usageLedger->remaining_stock,
                    'ledger_id' => $usageLedger->id,
                    'direction' => 'usage',
                ];
            }

            OrderStatusLog::create([
                'order_id' => $locked->id,
                'status' => 1,
                'user_id' => $operator->id,
                'user_name' => $operator->name,
                'notes' => 'Production started',
            ]);

            $this->audit->record(
                $operator,
                'ORDER_START',
                'Memulai produksi pesanan '.$locked->file_name,
                $locked,
                [
                    'status_before' => $statusBefore,
                    'status_after' => $locked->status,
                    'operator_before' => $operatorBefore,
                    'operator_after' => $locked->operator_id,
                    'material_usage' => $materialUsage,
                ],
            );

            return $locked;
        });

        SafeBroadcast::orderUpdated($updated->invoice->branch_id, $operator);

        return $updated->load(['invoice.customer', 'invoice.designer', 'operator', 'material']);
    }
}
