<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Material;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Modules\Inventory\Support\DocumentNumber;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreateStockTransfer
{
    /** @var list<string> */
    private const RELATIONS = [
        'sourceBranch',
        'destinationBranch',
        'createdBy',
        'receivedBy',
        'cancelledBy',
        'items.material',
    ];

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, User $actor): StockTransfer
    {
        $sourceBranchId = is_string($data['source_branch_id'] ?? null) ? $data['source_branch_id'] : '';

        if ($actor->role !== 'owner') {
            if ($actor->branch_id === null || $sourceBranchId !== $actor->branch_id) {
                abort(403);
            }
        } elseif ($sourceBranchId === '') {
            abort(422, 'Cabang asal wajib diisi.');
        }

        $destinationBranchId = is_string($data['destination_branch_id'] ?? null)
            ? $data['destination_branch_id']
            : '';

        if ($destinationBranchId === '') {
            abort(422, 'Cabang tujuan wajib diisi.');
        }

        $notes = is_string($data['notes'] ?? null) ? $data['notes'] : null;
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        /** @var StockTransfer $transfer */
        $transfer = DB::transaction(function () use (
            $actor,
            $sourceBranchId,
            $destinationBranchId,
            $notes,
            $items,
        ): StockTransfer {
            /** @var array<string, string> $materialIdMap */
            $materialIdMap = [];

            foreach ($items as $item) {
                if (is_array($item) && is_string($item['material_id'] ?? null)) {
                    $materialIdMap[$item['material_id']] = $item['material_id'];
                }
            }

            $materialIds = array_values($materialIdMap);
            $materials = Material::query()
                ->whereIn('id', $materialIds)
                ->get()
                ->keyBy('id');

            $transfer = StockTransfer::create([
                'transfer_number' => DocumentNumber::next('stock_transfers', 'transfer_number', 'TRF'),
                'source_branch_id' => $sourceBranchId,
                'destination_branch_id' => $destinationBranchId,
                'status' => 'in_transit',
                'created_by' => $actor->id,
                'sent_at' => now(),
                'notes' => $notes,
            ]);

            $this->inventory->lockStockRows($sourceBranchId, $materialIds);

            /** @var list<array{material_id: string, quantity: string, unit_cost: string}> $auditedItems */
            $auditedItems = [];

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    throw ValidationException::withMessages([
                        "items.{$index}.material_id" => 'Bahan tidak ditemukan.',
                    ]);
                }

                $materialId = is_string($item['material_id'] ?? null) ? $item['material_id'] : '';
                $material = $materials->get($materialId);

                if (! $material instanceof Material) {
                    throw ValidationException::withMessages([
                        "items.{$index}.material_id" => 'Bahan tidak ditemukan.',
                    ]);
                }

                $quantity = round((float) ($item['quantity'] ?? 0), 2);
                $quantityString = Decimal::money($quantity);
                $unitCost = Decimal::money(
                    MaterialPricing::effective($materialId, $sourceBranchId)['cost']
                );

                $this->inventory->applyMovement(
                    $materialId,
                    $sourceBranchId,
                    'transfer_out',
                    $quantity,
                    referenceType: 'stock_transfer',
                    referenceId: (string) $transfer->id,
                    actor: $actor,
                );

                StockTransferItem::create([
                    'stock_transfer_id' => $transfer->id,
                    'material_id' => $materialId,
                    'quantity' => $quantityString,
                    'unit_cost' => $unitCost,
                ]);

                $auditedItems[] = [
                    'material_id' => $materialId,
                    'quantity' => $quantityString,
                    'unit_cost' => $unitCost,
                ];
            }

            $this->audit->record(
                $actor,
                'STOCK_TRANSFER_CREATE',
                "Membuat mutasi stok: {$transfer->transfer_number}",
                $transfer,
                [
                    'transfer_number' => $transfer->transfer_number,
                    'source_branch_id' => $sourceBranchId,
                    'destination_branch_id' => $destinationBranchId,
                    'notes' => $notes,
                    'items' => $auditedItems,
                ],
                $sourceBranchId,
            );

            return $transfer;
        });

        SafeBroadcast::orderUpdated((string) $transfer->source_branch_id, $actor);
        SafeBroadcast::orderUpdated((string) $transfer->destination_branch_id, $actor);

        return StockTransfer::query()
            ->with(self::RELATIONS)
            ->whereKey($transfer->id)
            ->firstOrFail();
    }
}
