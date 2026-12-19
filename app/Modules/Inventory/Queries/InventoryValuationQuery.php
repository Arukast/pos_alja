<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Queries;

use App\Models\Branch;
use App\Models\MaterialBranchStock;
use App\Models\User;
use App\Support\BranchScope;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;

final class InventoryValuationQuery
{
    /** @var list<string> */
    private const SORTABLE = ['name', 'current_stock', 'effective_cost', 'total_value'];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function get(User $actor, array $filters): array
    {
        $rows = $this->filteredRows($actor, $filters);

        $totalValue = '0.00';
        $lowStockCount = 0;
        $negativeStockCount = 0;

        /** @var array<string, array{category_id: string|null, category_name: string, stock_row_count: int, total_value: string}> $categoryTotals */
        $categoryTotals = [];

        /** @var array<string, array{branch_id: string, branch_name: string, stock_row_count: int, total_value: string}> $branchTotals */
        $branchTotals = [];

        foreach ($rows as $row) {
            $totalValue = Decimal::add($totalValue, $row['total_value']);

            if (Decimal::compare($row['current_stock'], $row['min_stock']) <= 0) {
                $lowStockCount++;
            }

            if (Decimal::compare($row['current_stock'], '0.00') < 0) {
                $negativeStockCount++;
            }

            $categoryKey = $row['category_id'] ?? '__none__';

            if (! array_key_exists($categoryKey, $categoryTotals)) {
                $categoryTotals[$categoryKey] = [
                    'category_id' => $row['category_id'],
                    'category_name' => $row['category_name'],
                    'stock_row_count' => 0,
                    'total_value' => '0.00',
                ];
            }

            $categoryTotals[$categoryKey]['stock_row_count']++;
            $categoryTotals[$categoryKey]['total_value'] = Decimal::add(
                $categoryTotals[$categoryKey]['total_value'],
                $row['total_value']
            );

            if ($actor->role === 'owner') {
                $branchKey = $row['branch_id'];

                if (! array_key_exists($branchKey, $branchTotals)) {
                    $branchTotals[$branchKey] = [
                        'branch_id' => $row['branch_id'],
                        'branch_name' => $row['branch_name'],
                        'stock_row_count' => 0,
                        'total_value' => '0.00',
                    ];
                }

                $branchTotals[$branchKey]['stock_row_count']++;
                $branchTotals[$branchKey]['total_value'] = Decimal::add(
                    $branchTotals[$branchKey]['total_value'],
                    $row['total_value']
                );
            }
        }

        $categories = array_values($categoryTotals);
        usort($categories, static function (array $left, array $right): int {
            return strcmp($left['category_name'], $right['category_name'])
                ?: strcmp((string) ($left['category_id'] ?? ''), (string) ($right['category_id'] ?? ''));
        });

        $branches = array_values($branchTotals);
        usort($branches, static function (array $left, array $right): int {
            return strcmp($left['branch_name'], $right['branch_name'])
                ?: strcmp($left['branch_id'], $right['branch_id']);
        });

        $perPage = max(1, (int) ($filters['per_page'] ?? 20));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = count($rows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage);
        $items = array_map(fn (array $row): array => $this->present($row), $pageRows);

        $result = [
            'summary' => [
                'total_value' => $totalValue,
                'total_stock_rows' => $total,
                'low_stock_count' => $lowStockCount,
                'negative_stock_count' => $negativeStockCount,
            ],
            'by_category' => $categories,
        ];

        if ($actor->role === 'owner') {
            $result['by_branch'] = $branches;
        }

        $result['items'] = $this->paginationPayload($items, $page, $lastPage, $perPage, $total);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{
     *     material_id: string,
     *     material_name: string,
     *     unit: string,
     *     category_name: string,
     *     branch_id: string,
     *     branch_name: string,
     *     current_stock: string,
     *     min_stock: string,
     *     is_active: bool,
     *     effective_cost: string,
     *     total_value: string
     * }>
     */
    public function rows(User $actor, array $filters, ?int $limit = null): array
    {
        $rows = $this->filteredRows($actor, $filters);

        if ($limit !== null) {
            $rows = array_slice($rows, 0, max(0, $limit));
        }

        return array_map(fn (array $row): array => $this->present($row), $rows);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{
     *     material_id: string,
     *     material_name: string,
     *     unit: string,
     *     category_id: string|null,
     *     category_name: string,
     *     branch_id: string,
     *     branch_name: string,
     *     current_stock: string,
     *     min_stock: string,
     *     is_active: bool,
     *     effective_cost: string,
     *     total_value: string
     * }>
     */
    private function filteredRows(User $actor, array $filters): array
    {
        $sort = Sorting::resolve($filters, $actor->role, self::SORTABLE);

        $query = MaterialBranchStock::query()->with([
            'material.category',
            'material.branchStocks',
            'branch',
        ]);

        $query->whereHas('material');
        $query->whereHas('branch', fn (Builder $branchQuery) => $branchQuery->whereNull('branches.deleted_at'));

        if ($actor->role === 'owner') {
            $requestedBranch = $filters['branch_id'] ?? null;

            if (is_string($requestedBranch) && $requestedBranch !== '' && $requestedBranch !== 'all') {
                $query->where('branch_id', $requestedBranch);
            }
        } else {
            BranchScope::apply($query, $actor);
        }

        $categoryId = $filters['category_id'] ?? null;

        if (is_string($categoryId) && $categoryId !== '') {
            $query->whereHas(
                'material',
                fn (Builder $materialQuery) => $materialQuery->where('product_category_id', $categoryId)
            );
        }

        $search = $filters['search'] ?? null;

        if (is_string($search) && $search !== '') {
            $pattern = '%'.$search.'%';

            $query->whereHas(
                'material',
                fn (Builder $materialQuery) => $materialQuery->whereLike('name', $pattern, false)
            );
        }

        if (filter_var($filters['low_stock'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereColumn('current_stock', '<=', 'min_stock');
        }

        $rows = [];

        foreach ($query->get() as $stock) {
            $material = $stock->material;
            $branch = $stock->branch;

            if (! $branch instanceof Branch) {
                continue;
            }

            $currentStock = Decimal::money($stock->current_stock);
            $minStock = Decimal::money($stock->min_stock);
            $effectiveCost = Decimal::money(MaterialPricing::effectiveForMaterial($material, $stock->branch_id)['cost']);
            $totalValue = Decimal::multiply(Decimal::max($currentStock, '0.00'), $effectiveCost);
            $unit = $material->unit !== '' ? $material->unit : '-';
            $categoryIdValue = $material->product_category_id;
            $categoryName = is_string($material->category?->name) ? $material->category->name : '-';

            $rows[] = [
                'material_id' => $material->id,
                'material_name' => $material->name,
                'unit' => $unit,
                'category_id' => $categoryIdValue,
                'category_name' => $categoryName,
                'branch_id' => $stock->branch_id,
                'branch_name' => $branch->name,
                'current_stock' => $currentStock,
                'min_stock' => $minStock,
                'is_active' => (bool) $material->is_active && (bool) $stock->is_active,
                'effective_cost' => $effectiveCost,
                'total_value' => $totalValue,
            ];
        }

        usort($rows, function (array $left, array $right) use ($sort): int {
            if ($sort === null) {
                return strcmp($left['material_name'], $right['material_name'])
                    ?: strcmp($left['branch_name'], $right['branch_name'])
                    ?: strcmp($left['material_id'], $right['material_id'])
                    ?: strcmp($left['branch_id'], $right['branch_id']);
            }

            $primary = match ($sort['column']) {
                'name' => strcmp($left['material_name'], $right['material_name']),
                'current_stock' => Decimal::compare($left['current_stock'], $right['current_stock']),
                'effective_cost' => Decimal::compare($left['effective_cost'], $right['effective_cost']),
                'total_value' => Decimal::compare($left['total_value'], $right['total_value']),
                default => 0,
            };

            if ($sort['direction'] === 'desc') {
                $primary = -$primary;
            }

            if ($primary !== 0) {
                return $primary;
            }

            return strcmp($left['material_id'], $right['material_id'])
                ?: strcmp($left['branch_id'], $right['branch_id']);
        });

        return $rows;
    }

    /**
     * @param  array{
     *     material_id: string,
     *     material_name: string,
     *     unit: string,
     *     category_id: string|null,
     *     category_name: string,
     *     branch_id: string,
     *     branch_name: string,
     *     current_stock: string,
     *     min_stock: string,
     *     is_active: bool,
     *     effective_cost: string,
     *     total_value: string
     * }  $row
     * @return array{
     *     material_id: string,
     *     material_name: string,
     *     unit: string,
     *     category_name: string,
     *     branch_id: string,
     *     branch_name: string,
     *     current_stock: string,
     *     min_stock: string,
     *     is_active: bool,
     *     effective_cost: string,
     *     total_value: string
     * }
     */
    private function present(array $row): array
    {
        return [
            'material_id' => $row['material_id'],
            'material_name' => $row['material_name'],
            'unit' => $row['unit'],
            'category_name' => $row['category_name'],
            'branch_id' => $row['branch_id'],
            'branch_name' => $row['branch_name'],
            'current_stock' => $row['current_stock'],
            'min_stock' => $row['min_stock'],
            'is_active' => $row['is_active'],
            'effective_cost' => $row['effective_cost'],
            'total_value' => $row['total_value'],
        ];
    }

    /**
     * @param  list<array<mixed>>  $data
     * @return array{
     *     data: list<array<mixed>>,
     *     links: array{first: string, last: string, prev: string|null, next: string|null},
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int}
     * }
     */
    private function paginationPayload(array $data, int $page, int $lastPage, int $perPage, int $total): array
    {
        $request = request();
        $baseUrl = $request->url();
        $query = $request->query();
        $url = static function (int $pageNumber) use ($baseUrl, $query): string {
            $params = $query;
            $params['page'] = $pageNumber;

            return $baseUrl.'?'.http_build_query($params);
        };

        return [
            'data' => $data,
            'links' => [
                'first' => $url(1),
                'last' => $url($lastPage),
                'prev' => $page > 1 ? $url($page - 1) : null,
                'next' => $page < $lastPage ? $url($page + 1) : null,
            ],
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }
}
