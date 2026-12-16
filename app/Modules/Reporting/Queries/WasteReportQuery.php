<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\Material;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Support\WasteCost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;

final class WasteReportQuery
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     summary: array{
     *         total_waste_cost: float,
     *         total_records: int,
     *         total_quantity_by_unit: list<array{unit: string, quantity: float}>
     *     },
     *     by_material: list<array{
     *         material_id: string,
     *         material_name: string,
     *         unit: string,
     *         total_quantity: float,
     *         total_cost: float
     *     }>,
     *     items: LengthAwarePaginator
     * }
     */
    public function get(
        ?string $branchId,
        string $startDate,
        string $endDate,
        array $filters = [],
        int $perPage = 20,
        int $page = 1
    ): array {
        $rows = $this->rows($branchId, $startDate, $endDate, $filters);
        $perPage = max(1, $perPage);
        $page = max(1, $page);
        $items = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $paginator = new LengthAwarePaginator(
            $items,
            count($rows),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]
        );
        $paginator->withQueryString();

        return [
            'summary' => $this->summarize($rows),
            'by_material' => $this->byMaterial($rows),
            'items' => $paginator,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     summary: array{
     *         total_waste_cost: float,
     *         total_records: int,
     *         total_quantity_by_unit: list<array{unit: string, quantity: float}>
     *     },
     *     by_material: list<array{
     *         material_id: string,
     *         material_name: string,
     *         unit: string,
     *         total_quantity: float,
     *         total_cost: float
     *     }>,
     *     items: list<WastedMaterial>
     * }
     */
    public function export(
        ?string $branchId,
        string $startDate,
        string $endDate,
        array $filters = []
    ): array {
        $rows = $this->rows($branchId, $startDate, $endDate, $filters);

        return [
            'summary' => $this->summarize($rows),
            'by_material' => $this->byMaterial($rows),
            'items' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<WastedMaterial>
     */
    private function rows(?string $branchId, string $startDate, string $endDate, array $filters): array
    {
        $resolvedBranchId = is_string($branchId) && $branchId !== '' && $branchId !== 'all'
            ? $branchId
            : null;

        $query = WastedMaterial::query()
            ->with([
                'material',
                'material.branchStocks' => function (HasMany $relation) use ($resolvedBranchId): void {
                    if ($resolvedBranchId !== null) {
                        $relation->where('branch_id', $resolvedBranchId);
                    }
                },
                'branch',
                'operator',
                'designer',
                'order.invoice',
            ])
            ->whereDate('logged_at', '>=', $startDate)
            ->whereDate('logged_at', '<=', $endDate);

        if ($resolvedBranchId !== null) {
            $query->where('branch_id', $resolvedBranchId);
        }

        $materialId = $filters['material_id'] ?? null;

        if (is_string($materialId) && $materialId !== '') {
            $query->where('material_id', $materialId);
        }

        $designerId = $filters['designer_id'] ?? null;

        if (is_string($designerId) && $designerId !== '') {
            $query->where('designer_id', $designerId);
        }

        $search = is_string($filters['search'] ?? null) ? trim($filters['search']) : '';

        if ($search !== '') {
            $pattern = "%{$search}%";

            $query->where(function (Builder $wasteQuery) use ($pattern): void {
                $wasteQuery
                    ->whereHas('material', static function (Builder $materialQuery) use ($pattern): void {
                        $materialQuery->withTrashed()->whereLike('name', $pattern, false);
                    })
                    ->orWhereLike('notes', $pattern, false)
                    ->orWhereHas('order.invoice', static function (Builder $invoiceQuery) use ($pattern): void {
                        $invoiceQuery->whereLike('invoice_number', $pattern, false);
                    });
            });
        }

        [$sortColumn, $sortDirection] = $this->sortConfig($filters);

        return array_values(
            $query
                ->orderBy($sortColumn, $sortDirection)
                ->orderByDesc('id')
                ->get()
                ->all()
        );
    }

    /**
     * @param  list<WastedMaterial>  $rows
     * @return array{
     *     total_waste_cost: float,
     *     total_records: int,
     *     total_quantity_by_unit: list<array{unit: string, quantity: float}>
     * }
     */
    private function summarize(array $rows): array
    {
        $totalCents = 0;
        $unitQuantityCents = [];

        foreach ($rows as $waste) {
            $totalCents += $this->cents(WasteCost::for($waste));
            $unit = $this->unitFor($waste);
            $unitQuantityCents[$unit] = ($unitQuantityCents[$unit] ?? 0)
                + $this->cents($waste->quantity);
        }

        $quantityByUnit = [];

        foreach ($unitQuantityCents as $unit => $cents) {
            $quantityByUnit[] = [
                'unit' => (string) $unit,
                'quantity' => $this->fromCents((int) $cents),
            ];
        }

        usort(
            $quantityByUnit,
            static fn (array $left, array $right): int => strcmp((string) $left['unit'], (string) $right['unit'])
        );

        return [
            'total_waste_cost' => $this->fromCents($totalCents),
            'total_records' => count($rows),
            'total_quantity_by_unit' => $quantityByUnit,
        ];
    }

    /**
     * @param  list<WastedMaterial>  $rows
     * @return list<array{
     *     material_id: string,
     *     material_name: string,
     *     unit: string,
     *     total_quantity: float,
     *     total_cost: float
     * }>
     */
    private function byMaterial(array $rows): array
    {
        $groups = [];

        foreach ($rows as $waste) {
            $materialId = (string) $waste->material_id;
            $material = $waste->material;

            if (! isset($groups[$materialId])) {
                $groups[$materialId] = [
                    'material_id' => $materialId,
                    'material_name' => $material instanceof Material ? (string) $material->name : '',
                    'unit' => $material instanceof Material ? (string) $material->unit : '',
                    'quantity_cents' => 0,
                    'cost_cents' => 0,
                ];
            }

            $groups[$materialId]['quantity_cents'] += $this->cents($waste->quantity);
            $groups[$materialId]['cost_cents'] += $this->cents(WasteCost::for($waste));
        }

        $summary = [];

        foreach ($groups as $group) {
            $summary[] = [
                'material_id' => (string) $group['material_id'],
                'material_name' => (string) $group['material_name'],
                'unit' => (string) $group['unit'],
                'total_quantity' => $this->fromCents((int) $group['quantity_cents']),
                'total_cost' => $this->fromCents((int) $group['cost_cents']),
            ];
        }

        usort($summary, function (array $left, array $right): int {
            $costComparison = $this->cents($right['total_cost']) <=> $this->cents($left['total_cost']);

            if ($costComparison !== 0) {
                return $costComparison;
            }

            $quantityComparison = $this->cents($right['total_quantity'])
                <=> $this->cents($left['total_quantity']);

            if ($quantityComparison !== 0) {
                return $quantityComparison;
            }

            $nameComparison = strcmp((string) $left['material_name'], (string) $right['material_name']);

            if ($nameComparison !== 0) {
                return $nameComparison;
            }

            return strcmp((string) $left['material_id'], (string) $right['material_id']);
        });

        return array_slice($summary, 0, 10);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: string}
     */
    private function sortConfig(array $filters): array
    {
        $sort = $filters['sort'] ?? null;
        $direction = $filters['direction'] ?? null;

        return [
            is_string($sort) && in_array($sort, ['logged_at', 'quantity'], true)
                ? $sort
                : 'logged_at',
            is_string($direction) && in_array($direction, ['asc', 'desc'], true)
                ? $direction
                : 'desc',
        ];
    }

    private function unitFor(WastedMaterial $waste): string
    {
        $material = $waste->material;

        return $material instanceof Material ? (string) $material->unit : '';
    }

    private function cents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
