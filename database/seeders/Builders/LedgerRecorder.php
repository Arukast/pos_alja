<?php

declare(strict_types=1);

namespace Database\Seeders\Builders;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\StockLedger;
use App\Support\Decimal;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Sole writer for seeded stock ledger rows and branch stock levels.
 *
 * One instance per seeder run: the running balance per branch/material is
 * instance state, seeded from the database on first use, and every row it
 * creates chains initial_stock -> remaining_stock against that balance.
 */
final class LedgerRecorder
{
    /**
     * @var array<string, float>
     */
    private array $balances = [];

    public function record(
        string $branchId,
        string $materialId,
        string $type,
        string $reason,
        string $referenceType,
        string $referenceId,
        Carbon|string $loggedAt,
        float $added,
        float $used,
        float $wasted,
        string $notes = 'Stok historis percetakan'
    ): StockLedger {
        $loggedAtDate = $loggedAt instanceof Carbon
            ? $loggedAt->toDateString()
            : Carbon::parse($loggedAt)->toDateString();
        $added = (float) Decimal::money($added);
        $used = (float) Decimal::money($used);
        $wasted = (float) Decimal::money($wasted);
        $delta = $added - $used - $wasted;

        $key = $branchId.'|'.$materialId;
        $balance = $this->balanceFor($key, $branchId, $materialId);

        $naturalKey = [
            'branch_id' => $branchId,
            'material_id' => $materialId,
            'type' => $type,
            'reason' => $reason,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'logged_at' => $loggedAtDate,
        ];

        $existing = StockLedger::query()->where($naturalKey)->first();
        if ($existing !== null) {
            return $existing;
        }

        $remaining = (float) Decimal::money($balance + $delta);
        if ($remaining < 0.0) {
            throw new RuntimeException(
                "Stock ledger movement would drive the running balance negative for branch {$branchId} ({$this->branchLabel($branchId)}) / material {$materialId} ({$this->materialLabel($materialId)}): balance ".Decimal::money($balance).', added '.Decimal::money($added).', used '.Decimal::money($used).', wasted '.Decimal::money($wasted).'.'
            );
        }

        $stock = MaterialBranchStock::firstOrCreate(
            ['material_id' => $materialId, 'branch_id' => $branchId],
            ['current_stock' => '0.00', 'min_stock' => '0.00']
        );

        $ledger = StockLedger::firstOrCreate($naturalKey, [
            'initial_stock' => Decimal::money($balance),
            'added_stock' => Decimal::money($added),
            'used_stock' => Decimal::money($used),
            'wasted_stock' => Decimal::money($wasted),
            'remaining_stock' => Decimal::money($remaining),
            'notes' => $notes,
        ]);

        if ($ledger->wasRecentlyCreated) {
            $stock->increment('current_stock', $delta);
            $this->balances[$key] = $remaining;
        } else {
            unset($this->balances[$key]);
            $this->balanceFor($key, $branchId, $materialId);
        }

        return $ledger;
    }

    public function recordInitial(string $branchId, string $materialId, float $quantity, Carbon|string $at): StockLedger
    {
        return $this->record($branchId, $materialId, 'initial', 'initial_stock', 'initial', $branchId, $at, $quantity, 0.0, 0.0);
    }

    private function balanceFor(string $key, string $branchId, string $materialId): float
    {
        if (isset($this->balances[$key])) {
            return $this->balances[$key];
        }

        $last = StockLedger::query()
            ->where('branch_id', $branchId)
            ->where('material_id', $materialId)
            ->orderByDesc('logged_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($last !== null) {
            $balance = (float) Decimal::money($last->remaining_stock);
        } else {
            $stock = MaterialBranchStock::query()
                ->where('branch_id', $branchId)
                ->where('material_id', $materialId)
                ->first();
            $balance = (float) Decimal::money($stock?->current_stock ?? 0.0);
        }

        $this->balances[$key] = $balance;

        return $balance;
    }

    private function branchLabel(string $branchId): string
    {
        $branch = Branch::withTrashed()->find($branchId);

        return $branch === null ? $branchId : trim(($branch->name ?? '').' '.($branch->code ?? ''));
    }

    private function materialLabel(string $materialId): string
    {
        $material = Material::withTrashed()->find($materialId);

        return $material === null ? $materialId : (string) $material->name;
    }
}
