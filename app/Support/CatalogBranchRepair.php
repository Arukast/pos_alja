<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * One-off repair for legacy branchless and duplicated catalog attributes.
 * Every step is idempotent and uses portable query-builder statements only.
 */
final class CatalogBranchRepair
{
    private const CHUNK = 500;

    /** @var array<string, string> */
    private const KNOWN_UNITS = [
        'Laminating Glossy' => 'per_m2',
        'Laminating Doff' => 'per_m2',
        'Laminating UV' => 'per_m2',
        'Mata Ayam (Eyelets)' => 'per_pcs',
        'X-Banner Stand' => 'per_pcs',
        'Roll Up Stand' => 'per_pcs',
        'Tripod Stand' => 'per_pcs',
        'Lipat' => 'per_pcs',
        'Selongsong' => 'per_pcs',
        'Half Cut (Stiker)' => 'per_sheet',
        'Die Cut (Stiker)' => 'per_sheet',
        'Potong A3' => 'per_sheet',
        'Potong A4' => 'per_sheet',
        'Potong Custom' => 'per_sheet',
    ];

    /** @var list<string> */
    private array $activeBranches = [];

    /** @var array<string, list<string>> */
    private array $orderBranchesByAttribute = [];

    private bool $orderBranchIndexBuilt = false;

    /** @var array<string, stdClass|null> */
    private array $attributeNameCache = [];

    /** @var array<string, string|null> */
    private array $invoiceBranches = [];

    /** @var array<string, string|null> */
    private array $productBranches = [];

    /** @var array<string, string|null> */
    private array $resolveCache = [];

    /**
     * @return array{
     *     global_attributes_copied: int,
     *     cross_branch_pivots_rewired: int,
     *     duplicates_merged: int,
     *     orders_remapped: int,
     *     product_duplicates_found: int,
     *     attribute_defaults_backfilled: int,
     *     pivot_overrides_set: int
     * }
     */
    public function run(): array
    {
        $this->orderBranchIndexBuilt = false;
        $this->orderBranchesByAttribute = [];
        $this->invoiceBranches = [];
        $this->productBranches = [];
        $this->attributeNameCache = [];
        $this->resolveCache = [];

        $counts = [
            'global_attributes_copied' => 0,
            'cross_branch_pivots_rewired' => 0,
            'duplicates_merged' => 0,
            'orders_remapped' => 0,
            'product_duplicates_found' => 0,
            'attribute_defaults_backfilled' => 0,
            'pivot_overrides_set' => 0,
        ];

        $this->activeBranches = DB::table('branches')->where('is_active', true)
            ->orderBy('id')->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)->all();

        if ($this->activeBranches === []) {
            // Fresh installations have no catalog data to repair; legacy globals cannot be assigned.
            if (DB::table('attributes')->exists()) {
                throw new RuntimeException('Catalog branch repair requires at least one active branch.');
            }

            $this->logSummary('Catalog branch repair skipped: no active branches.', $counts);

            return $counts;
        }

        $counts['product_duplicates_found'] = count($this->duplicateProductGroups());
        $this->logSummary('Catalog branch repair started.', $counts);

        DB::transaction(function () use (&$counts): void {
            $this->copyGlobals($counts);
            $this->rewireCrossBranchPivots($counts);
            $this->dedupeAttributes($counts);
            $this->remapOrders($counts, [], [], true);
            $this->backfillUnits($counts);
            $this->applyPivotOverrides($counts);
        });

        $this->logSummary('Catalog branch repair finished.', $counts);

        return $counts;
    }

    public function assertNoProductDuplicates(): void
    {
        $pairs = array_map(
            static fn (array $group): string => sprintf('(%s, %s)', $group['branch_id'], $group['name']),
            $this->duplicateProductGroups()
        );

        if ($pairs === []) {
            return;
        }

        throw new RuntimeException(
            'Resolve active duplicate product names before adding catalog unique indexes: '.implode(', ', $pairs)
        );
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function copyGlobals(array &$counts): void
    {
        $ids = DB::table('attributes')->whereNull('branch_id')->orderBy('id')->pluck('id')->all();
        $orderMaps = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $globals = DB::table('attributes')->whereIn('id', $chunk)->get();

            foreach ($globals as $global) {
                $branches = $this->linkedBranches((string) $global->id);
                if ($branches === []) {
                    $branches = [$this->activeBranches[0]];
                }

                $active = $global->deleted_at === null;

                foreach ($branches as $branchId) {
                    $target = $this->findAttributeByName($branchId, (string) $global->name, $active);
                    if ($target === null) {
                        $target = $this->copyAttribute($global, $branchId, $active);
                    } else {
                        $this->fillTargetFromGlobal($target, $global);
                    }

                    $this->rewirePivots((string) $global->id, (string) $target->id, $branchId);
                    $orderMaps[$branchId][(string) $global->id] = (string) $target->id;
                    $counts['global_attributes_copied']++;
                }

                DB::table('attributes')->where('id', $global->id)->delete();
            }
        }

        if ($orderMaps !== []) {
            $this->remapOrders($counts, [], $orderMaps);
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function rewireCrossBranchPivots(array &$counts): void
    {
        $rows = DB::table('attribute_product')
            ->join('products', 'products.id', '=', 'attribute_product.product_id')
            ->join('attributes', 'attributes.id', '=', 'attribute_product.attribute_id')
            ->whereColumn('products.branch_id', '!=', 'attributes.branch_id')
            ->select(
                'attribute_product.product_id',
                'attribute_product.attribute_id',
                'attribute_product.created_at as pivot_created_at',
                'attribute_product.updated_at as pivot_updated_at',
                'products.branch_id as product_branch_id'
            )
            ->orderBy('attribute_product.attribute_id')
            ->get()
            ->all();

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            foreach ($chunk as $row) {
                $source = DB::table('attributes')->where('id', $row->attribute_id)->first();
                if ($source === null) {
                    continue;
                }

                $active = $source->deleted_at === null;
                $target = $this->findAttributeByName((string) $row->product_branch_id, (string) $source->name, $active);
                if ($target === null) {
                    $target = $this->copyAttribute($source, (string) $row->product_branch_id, $active);
                }

                $counts['cross_branch_pivots_rewired'] += $this->rewirePivots(
                    (string) $row->attribute_id,
                    (string) $target->id,
                    (string) $row->product_branch_id
                );
            }
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function dedupeAttributes(array &$counts): void
    {
        $groups = [];
        DB::table('attributes')->orderBy('id')->chunk(self::CHUNK, static function ($attributes) use (&$groups): void {
            foreach ($attributes as $attribute) {
                $branchId = (string) $attribute->branch_id;
                $groups[$branchId][(string) $attribute->name][] = $attribute;
            }
        });

        foreach ($groups as $branchId => $names) {
            foreach ($names as $name => $rows) {
                if (count($rows) < 2) {
                    continue;
                }

                $canonical = $this->canonicalRow($rows);
                $duplicates = array_values(array_filter(
                    $rows,
                    static fn (stdClass $row): bool => $row->id !== $canonical->id
                ));

                $this->logDisagreements($branchId, $canonical, $duplicates);

                $link = null;
                foreach ($duplicates as $duplicate) {
                    if ($link === null && $duplicate->material_id !== null) {
                        $link = $duplicate->material_id;
                    }
                }
                if ($canonical->material_id === null && $link !== null) {
                    DB::table('attributes')->where('id', $canonical->id)->update(['material_id' => $link]);
                }

                $map = [];
                foreach ($duplicates as $duplicate) {
                    $map[(string) $duplicate->id] = (string) $canonical->id;
                    $this->rewirePivots((string) $duplicate->id, (string) $canonical->id, null);
                    DB::table('attributes')->where('id', $duplicate->id)->delete();
                    $counts['duplicates_merged']++;
                }

                if ($map !== []) {
                    $this->remapOrders($counts, $map);
                }
            }
        }

        $this->attributeNameCache = [];
    }

    /**
     * @param  list<stdClass>  $rows
     */
    private function canonicalRow(array $rows): stdClass
    {
        $active = array_values(array_filter($rows, static fn (stdClass $row): bool => $row->deleted_at === null));
        $candidates = $active === [] ? $rows : $active;

        usort($candidates, static function (stdClass $left, stdClass $right): int {
            $byDate = strcmp((string) $left->created_at, (string) $right->created_at);

            return $byDate !== 0 ? $byDate : strcmp((string) $left->id, (string) $right->id);
        });

        return $candidates[0];
    }

    /**
     * @param  list<stdClass>  $duplicates
     */
    private function logDisagreements(string $branchId, stdClass $canonical, array $duplicates): void
    {
        foreach (['price', 'cost', 'type', 'is_active', 'material_id', 'pricing_unit'] as $field) {
            foreach ($duplicates as $duplicate) {
                $canonicalValue = (string) $canonical->{$field};
                $duplicateValue = (string) $duplicate->{$field};
                if ($canonicalValue !== $duplicateValue) {
                    Log::error('Duplicate attributes disagree on protected fields.', [
                        'attribute_ids' => [(string) $canonical->id, (string) $duplicate->id],
                        'branch_id' => $branchId,
                        'canonical_value' => $canonicalValue,
                        'duplicate_value' => $duplicateValue,
                        'field' => $field,
                        'user_id' => auth()->id(),
                    ]);
                }
            }
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function backfillUnits(array &$counts): void
    {
        $ids = DB::table('attributes')->orderBy('id')->pluck('id')->all();

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach (DB::table('attributes')->whereIn('id', $chunk)->get() as $attribute) {
                $name = (string) $attribute->name;
                $known = self::KNOWN_UNITS[$name] ?? null;

                if ($known === null) {
                    $units = DB::table('attribute_product')
                        ->join('products', 'products.id', '=', 'attribute_product.product_id')
                        ->where('attribute_product.attribute_id', $attribute->id)
                        ->distinct()->pluck('products.selling_unit')
                        ->map(static fn (mixed $unit): string => (string) $unit)->all();
                    $known = $units === ['m2'] ? 'per_m2' : 'per_pcs';

                    Log::error('Attribute pricing unit inferred from linked products.', [
                        'attribute_id' => (string) $attribute->id,
                        'branch_id' => $attribute->branch_id,
                        'user_id' => auth()->id(),
                        'pricing_unit' => $known,
                    ]);
                }

                if ($attribute->pricing_unit !== $known) {
                    DB::table('attributes')->where('id', $attribute->id)->update(['pricing_unit' => $known]);
                    $counts['attribute_defaults_backfilled']++;
                }
            }
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function applyPivotOverrides(array &$counts): void
    {
        $rows = DB::table('attribute_product')
            ->join('products', 'products.id', '=', 'attribute_product.product_id')
            ->join('attributes', 'attributes.id', '=', 'attribute_product.attribute_id')
            ->leftJoin('materials', 'materials.id', '=', 'attributes.material_id')
            ->where('products.selling_unit', '!=', 'm2')
            ->select(
                'attribute_product.product_id',
                'attribute_product.attribute_id',
                'attribute_product.pricing_unit',
                'attribute_product.material_usage_per_unit',
                'products.selling_unit',
                'products.branch_id as product_branch_id',
                'attributes.name',
                'materials.name as material_name'
            )
            ->orderBy('attribute_product.product_id')
            ->get()
            ->all();

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            foreach ($chunk as $row) {
                $name = (string) $row->name;
                $unit = null;
                $usage = null;
                $clearUsage = false;

                if (in_array($name, ['Laminating Glossy', 'Laminating Doff', 'Laminating UV'], true)) {
                    $isSheet = $row->selling_unit === 'lembar';
                    $unit = $isSheet ? 'per_sheet' : 'per_pcs';

                    if ($name === 'Laminating Glossy' && $row->material_name === 'Laminating Cair') {
                        $usage = $isSheet ? '0.0012' : '0.0005';
                    } elseif ($name === 'Laminating Glossy') {
                        Log::error('Laminating Glossy has no known usage material.', [
                            'attribute_id' => (string) $row->attribute_id,
                            'branch_id' => $row->product_branch_id,
                            'user_id' => auth()->id(),
                        ]);
                        $clearUsage = true;
                    }
                } elseif (in_array($name, ['Potong Custom', 'Potong A4'], true) && $row->selling_unit === 'pcs') {
                    $unit = 'per_pcs';
                }

                if ($unit === null) {
                    continue;
                }

                $current = $row->material_usage_per_unit === null
                    ? null
                    : number_format((float) $row->material_usage_per_unit, 4, '.', '');
                $changed = $row->pricing_unit !== $unit
                    || ($usage !== null && $current !== $usage)
                    || ($clearUsage && $current !== null);

                if (! $changed) {
                    continue;
                }

                $values = ['pricing_unit' => $unit];
                if ($usage !== null) {
                    $values['material_usage_per_unit'] = $usage;
                } elseif ($clearUsage) {
                    $values['material_usage_per_unit'] = null;
                }

                DB::table('attribute_product')
                    ->where('product_id', $row->product_id)
                    ->where('attribute_id', $row->attribute_id)
                    ->update($values);
                $counts['pivot_overrides_set']++;
            }
        }
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, string>  $idMap
     * @param  array<string, array<string, string>>  $byBranch
     */
    private function remapOrders(array &$counts, array $idMap = [], array $byBranch = [], bool $resolveBranch = false): void
    {
        $this->buildOrderBranchIndex();

        $ids = DB::table('orders')->whereNotNull('selected_attributes')
            ->orderBy('id')->pluck('id')->all();

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $orders = DB::table('orders')->whereIn('id', $chunk)
                ->get(['id', 'invoice_id', 'product_id', 'selected_attributes', 'attribute_quantities']);

            foreach ($orders as $order) {
                $selected = $this->decode($order->selected_attributes);
                $quantities = $this->decode($order->attribute_quantities);
                if (! is_array($selected) || $selected === []) {
                    continue;
                }
                if (! is_array($quantities)) {
                    $quantities = [];
                }

                $lowerQuantities = [];
                foreach ($quantities as $key => $count) {
                    $key = strtolower((string) $key);
                    $count = is_numeric($count) ? (int) $count : 1;
                    $lowerQuantities[$key] = max($lowerQuantities[$key] ?? 0, $count);
                }

                $branchId = null;
                if ($byBranch !== [] || $resolveBranch) {
                    $branchId = $this->invoiceBranches[(string) $order->invoice_id] ?? null;
                    if ($branchId === null && $order->product_id !== null) {
                        $branchId = $this->productBranches[(string) $order->product_id] ?? null;
                    }
                    if ($branchId === null) {
                        Log::error('Order attributes were not remapped: no branch.', [
                            'order_id' => (string) $order->id,
                            'user_id' => auth()->id(),
                        ]);

                        continue;
                    }
                }

                $branchMap = $branchId === null ? [] : ($byBranch[(string) $branchId] ?? []);
                $lowerIdMap = [];
                foreach ($idMap as $key => $value) {
                    $lowerIdMap[strtolower((string) $key)] = strtolower((string) $value);
                }
                $lowerBranchMap = [];
                foreach ($branchMap as $key => $value) {
                    $lowerBranchMap[strtolower((string) $key)] = strtolower((string) $value);
                }

                $newSelected = [];
                $newQuantities = [];
                $originalQuantities = [];

                foreach ($selected as $attributeId) {
                    if (! is_string($attributeId)) {
                        continue;
                    }

                    $id = strtolower($attributeId);
                    $target = $lowerIdMap[$id] ?? $lowerBranchMap[$id] ?? $id;
                    if ($resolveBranch && ! isset($lowerIdMap[$id]) && ! isset($lowerBranchMap[$id])) {
                        $resolved = $this->resolveForBranch($id, (string) $branchId);
                        if ($resolved === null) {
                            continue;
                        }
                        $target = strtolower($resolved);
                    }

                    $count = $lowerQuantities[$id] ?? $lowerQuantities[$target] ?? 1;
                    if (! in_array($target, $newSelected, true)) {
                        $newSelected[] = $target;
                    }
                    $newQuantities[$target] = max($newQuantities[$target] ?? 0, $count);
                    $originalQuantities[$id] = max($originalQuantities[$id] ?? 0, $count);
                }

                if ($newSelected === $selected && $newQuantities === $originalQuantities) {
                    continue;
                }

                DB::table('orders')->where('id', $order->id)->update([
                    'selected_attributes' => json_encode($newSelected, JSON_THROW_ON_ERROR),
                    'attribute_quantities' => json_encode($newQuantities, JSON_THROW_ON_ERROR),
                ]);
                $counts['orders_remapped']++;
            }
        }
    }

    private function resolveForBranch(string $attributeId, string $branchId): ?string
    {
        $key = $branchId."\0".$attributeId;
        if (array_key_exists($key, $this->resolveCache)) {
            return $this->resolveCache[$key];
        }

        $attribute = DB::table('attributes')->where('id', $attributeId)->first();
        if ($attribute === null) {
            Log::error('Order references an unknown attribute.', [
                'attribute_id' => $attributeId,
                'branch_id' => $branchId,
                'user_id' => auth()->id(),
            ]);

            return $this->resolveCache[$key] = null;
        }

        if ($attribute->branch_id === $branchId) {
            return $this->resolveCache[$key] = $attributeId;
        }

        $active = $attribute->deleted_at === null;
        $target = $this->findAttributeByName($branchId, (string) $attribute->name, $active);

        return $this->resolveCache[$key] = strtolower((string) ($target ?? $this->copyAttribute($attribute, $branchId, $active))->id);
    }

    /**
     * @return list<string>
     */
    private function linkedBranches(string $attributeId): array
    {
        $this->buildOrderBranchIndex();

        $branches = DB::table('attribute_product')
            ->join('products', 'products.id', '=', 'attribute_product.product_id')
            ->where('attribute_product.attribute_id', $attributeId)
            ->distinct()->pluck('products.branch_id')->all();

        foreach ($this->orderBranchesByAttribute[strtolower($attributeId)] ?? [] as $branchId) {
            $branches[] = $branchId;
        }

        $unique = array_unique(array_map(static fn (mixed $branchId): string => (string) $branchId, $branches));

        return array_values($unique);
    }

    /** One pass over orders and invoices replaces a full order scan per global attribute. */
    private function buildOrderBranchIndex(): void
    {
        if ($this->orderBranchIndexBuilt) {
            return;
        }
        $this->orderBranchIndexBuilt = true;

        $selectedByOrder = [];
        $invoiceIds = [];
        $productIds = [];
        DB::table('orders')->whereNotNull('selected_attributes')->orderBy('id')
            ->chunk(self::CHUNK, function ($orders) use (&$selectedByOrder, &$invoiceIds, &$productIds): void {
                foreach ($orders as $order) {
                    $selected = $this->decode($order->selected_attributes);
                    if (! is_array($selected)) {
                        continue;
                    }

                    $ids = [];
                    foreach ($selected as $attributeId) {
                        if (is_string($attributeId)) {
                            $ids[strtolower($attributeId)] = true;
                        }
                    }
                    if ($ids === []) {
                        continue;
                    }

                    $selectedByOrder[] = ['invoice_id' => $order->invoice_id, 'ids' => array_keys($ids)];
                    $invoiceIds[(string) $order->invoice_id] = true;
                    if ($order->product_id !== null) {
                        $productIds[(string) $order->product_id] = true;
                    }
                }
            });

        foreach (array_chunk(array_keys($invoiceIds), self::CHUNK) as $chunk) {
            foreach (DB::table('invoices')->whereIn('id', $chunk)->get(['id', 'branch_id']) as $invoice) {
                $this->invoiceBranches[(string) $invoice->id] = $invoice->branch_id;
            }
        }
        foreach (array_chunk(array_keys($productIds), self::CHUNK) as $chunk) {
            foreach (DB::table('products')->whereIn('id', $chunk)->get(['id', 'branch_id']) as $product) {
                $this->productBranches[(string) $product->id] = $product->branch_id;
            }
        }

        foreach ($selectedByOrder as $entry) {
            $branchId = $this->invoiceBranches[(string) $entry['invoice_id']] ?? null;
            if ($branchId === null) {
                continue;
            }
            foreach ($entry['ids'] as $attributeId) {
                $this->orderBranchesByAttribute[$attributeId][] = (string) $branchId;
            }
        }

        foreach ($this->orderBranchesByAttribute as &$branches) {
            $branches = array_values(array_unique($branches));
        }
        unset($branches);
    }

    private function findAttributeByName(string $branchId, string $name, bool $activeOnly = true): ?stdClass
    {
        $key = $branchId."\0".$name."\0".($activeOnly ? '1' : '0');
        if (array_key_exists($key, $this->attributeNameCache)) {
            return $this->attributeNameCache[$key];
        }

        $query = DB::table('attributes')->where('branch_id', $branchId)->where('name', $name);
        if ($activeOnly) {
            $query->whereNull('deleted_at');
        } else {
            $query->whereNotNull('deleted_at');
        }

        return $this->attributeNameCache[$key] = $query->orderBy('created_at')->orderBy('id')->first();
    }

    private function refreshAttributeCache(string $attributeId): void
    {
        $row = DB::table('attributes')->where('id', $attributeId)->first();
        if ($row === null || $row->branch_id === null) {
            return;
        }

        $key = $row->branch_id."\0".$row->name."\0".($row->deleted_at === null ? '1' : '0');
        $this->attributeNameCache[$key] = $row;
    }

    private function copyAttribute(stdClass $source, string $branchId, bool $active = true): stdClass
    {
        $id = (string) Str::uuid();
        $now = now()->toDateTimeString();

        DB::table('attributes')->insert([
            'id' => $id,
            'branch_id' => $branchId,
            'name' => $source->name,
            'type' => $source->type,
            'price' => $source->price,
            'cost' => $source->cost,
            'material_id' => $source->material_id,
            'is_active' => $source->is_active,
            'pricing_unit' => $source->pricing_unit,
            'material_usage_per_unit' => $source->material_usage_per_unit,
            'deleted_at' => $active ? null : $source->deleted_at,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $copy = DB::table('attributes')->where('id', $id)->first();
        if ($copy === null) {
            throw new RuntimeException('Failed to create branch-local attribute copy.');
        }

        $this->attributeNameCache[$branchId."\0".$source->name."\0".($active ? '1' : '0')] = $copy;

        return $copy;
    }

    private function fillTargetFromGlobal(stdClass $target, stdClass $global): void
    {
        $updates = [];
        $effectiveMaterial = $target->material_id;
        if ($effectiveMaterial === null && $global->material_id !== null) {
            $effectiveMaterial = $global->material_id;
            $updates['material_id'] = $effectiveMaterial;
        }

        if ($target->material_usage_per_unit === null && $global->material_usage_per_unit !== null) {
            $materialName = $effectiveMaterial === null
                ? null
                : DB::table('materials')->where('id', $effectiveMaterial)->value('name');

            if ($materialName === 'Laminating Cair') {
                $updates['material_usage_per_unit'] = $global->material_usage_per_unit;
            } else {
                Log::error('Attribute copy skipped incompatible material usage.', [
                    'attribute_id' => (string) $target->id,
                    'branch_id' => $target->branch_id,
                    'global_usage' => $global->material_usage_per_unit,
                    'target_material' => $materialName,
                    'target_material_id' => $effectiveMaterial,
                    'user_id' => auth()->id(),
                ]);
            }
        }

        if ($updates !== []) {
            DB::table('attributes')->where('id', $target->id)->update($updates);
            $this->refreshAttributeCache((string) $target->id);
        }

        foreach (['price', 'cost', 'type', 'is_active'] as $field) {
            if ((string) $global->{$field} === (string) $target->{$field}) {
                continue;
            }

            Log::error('Attribute copy reuses an existing branch name; fields differ.', [
                'attribute_id' => (string) $target->id,
                'branch_id' => $target->branch_id,
                'canonical_value' => (string) $target->{$field},
                'field' => $field,
                'source_value' => (string) $global->{$field},
                'user_id' => auth()->id(),
            ]);
        }
    }

    private function rewirePivots(string $oldId, string $newId, ?string $branchId): int
    {
        if ($oldId === $newId) {
            return 0;
        }

        $query = DB::table('attribute_product')->where('attribute_id', $oldId);
        if ($branchId !== null) {
            $query->whereIn('product_id', static function ($products) use ($branchId): void {
                $products->select('id')->from('products')->where('branch_id', $branchId);
            });
        }

        $ids = $query->orderBy('product_id')->pluck('product_id')->all();
        $rewired = 0;

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = DB::table('attribute_product')->where('attribute_id', $oldId)
                ->whereIn('product_id', $chunk)->get()->all();

            $inserts = [];
            foreach ($rows as $row) {
                $inserts[] = [
                    'product_id' => $row->product_id,
                    'attribute_id' => $newId,
                    'pricing_unit' => $row->pricing_unit,
                    'material_usage_per_unit' => $row->material_usage_per_unit,
                    'created_at' => $row->created_at ?? now(),
                    'updated_at' => $row->updated_at ?? now(),
                ];
            }
            if ($inserts !== []) {
                DB::table('attribute_product')->insertOrIgnore($inserts);
            }

            $rewired += DB::table('attribute_product')
                ->where('attribute_id', $oldId)->whereIn('product_id', $chunk)->delete();
        }

        return $rewired;
    }

    /** @return list<array{branch_id: string, name: string}> */
    private function duplicateProductGroups(): array
    {
        $seen = [];
        DB::table('products')->whereNull('deleted_at')->orderBy('id')
            ->chunk(self::CHUNK, static function ($products) use (&$seen): void {
                foreach ($products as $product) {
                    $branchId = (string) $product->branch_id;
                    $name = (string) $product->name;
                    $seen[$branchId][$name] = ($seen[$branchId][$name] ?? 0) + 1;
                }
            });

        $groups = [];
        foreach ($seen as $branchId => $names) {
            foreach ($names as $name => $count) {
                if ($count > 1) {
                    $groups[] = ['branch_id' => $branchId, 'name' => $name];
                }
            }
        }

        return $groups;
    }

    private function decode(mixed $raw): mixed
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function logSummary(string $message, array $counts): void
    {
        Log::info($message, array_merge($counts, ['user_id' => auth()->id()]));
    }
}
