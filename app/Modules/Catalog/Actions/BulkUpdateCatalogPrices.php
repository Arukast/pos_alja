<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Attribute;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class BulkUpdateCatalogPrices
{
    private const PRODUCT_CEILING = 9999999999.99;

    private const ATTRIBUTE_CEILING = 999999999.99;

    private const MATERIAL_CEILING = 999999999.99;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{items: list<array{id: string, name: string, price_before: string, price_after: string, cost_before: string, cost_after: string, cost_exceeds_price: bool}>, affected_count: int}
     */
    public function execute(array $data, User $actor): array
    {
        $targetType = (string) $data['target_type'];
        $branchId = $this->resolveBranchId($actor, $targetType, $data['branch_id'] ?? null);
        $ids = $this->normalizeIds($data['ids'] ?? null);
        $field = (string) $data['field'];
        $mode = (string) $data['mode'];
        $value = (float) $data['value'];
        $roundTo = $this->resolveRoundTo($data['round_to'] ?? null);
        $dryRun = (bool) ($data['dry_run'] ?? false);

        if ($dryRun) {
            $items = $this->process(
                $actor,
                $targetType,
                $branchId,
                $ids,
                $field,
                $mode,
                $value,
                $roundTo,
                false,
            );

            return [
                'items' => $items,
                'affected_count' => count($items),
            ];
        }

        try {
            $items = DB::transaction(
                fn (): array => $this->process(
                    $actor,
                    $targetType,
                    $branchId,
                    $ids,
                    $field,
                    $mode,
                    $value,
                    $roundTo,
                    true,
                )
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Bulk catalog price update failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'target_type' => $targetType,
                'target_branch_id' => $branchId,
                'exception' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        SafeBroadcast::orderUpdated($branchId, $actor);

        return [
            'items' => $items,
            'affected_count' => count($items),
        ];
    }

    private function resolveBranchId(User $actor, string $targetType, mixed $requested): ?string
    {
        if ($actor->role === 'manager') {
            if ($actor->branch_id === null) {
                abort(403);
            }

            return strtolower((string) $actor->branch_id);
        }

        if ($actor->role !== 'owner') {
            abort(403);
        }

        $branchId = is_string($requested) && trim($requested) !== ''
            ? strtolower(trim($requested))
            : null;

        if ($branchId === null && $targetType !== 'materials') {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang wajib diisi.',
            ]);
        }

        return $branchId;
    }

    /**
     * @return list<string>
     */
    private function normalizeIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            throw ValidationException::withMessages([
                'ids' => 'Daftar item wajib diisi.',
            ]);
        }

        $normalized = [];

        foreach ($ids as $id) {
            if (is_string($id) && trim($id) !== '') {
                $normalized[] = strtolower(trim($id));
            }
        }

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'ids' => 'Daftar item wajib diisi.',
            ]);
        }

        return array_values(array_unique($normalized));
    }

    private function resolveRoundTo(mixed $roundTo): ?int
    {
        if ($roundTo === null || $roundTo === '') {
            return null;
        }

        $step = (int) $roundTo;

        return in_array($step, [1, 100, 500, 1000], true) ? $step : null;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, name: string, price_before: string, price_after: string, cost_before: string, cost_after: string, cost_exceeds_price: bool}>
     */
    private function process(
        User $actor,
        string $targetType,
        ?string $branchId,
        array $ids,
        string $field,
        string $mode,
        float $value,
        ?int $roundTo,
        bool $persist,
    ): array {
        $items = match ($targetType) {
            'products' => $this->updateProducts(
                $ids,
                $branchId,
                $field,
                $mode,
                $value,
                $roundTo,
                $persist,
            ),
            'attributes' => $this->updateAttributes(
                $ids,
                $branchId,
                $field,
                $mode,
                $value,
                $roundTo,
                $persist,
            ),
            'materials' => $branchId === null
                ? $this->updateGlobalMaterials(
                    $ids,
                    $field,
                    $mode,
                    $value,
                    $roundTo,
                    $persist,
                )
                : $this->updateBranchMaterials(
                    $ids,
                    $branchId,
                    $field,
                    $mode,
                    $value,
                    $roundTo,
                    $persist,
                ),
            default => throw ValidationException::withMessages([
                'target_type' => 'Jenis target tidak valid.',
            ]),
        };

        if ($persist) {
            $this->recordAudit(
                $actor,
                $targetType,
                $branchId,
                $field,
                $mode,
                $value,
                $roundTo,
                $items,
            );
        }

        return $items;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, name: string, price_before: string, price_after: string, cost_before: string, cost_after: string, cost_exceeds_price: bool}>
     */
    private function updateProducts(
        array $ids,
        ?string $branchId,
        string $field,
        string $mode,
        float $value,
        ?int $roundTo,
        bool $persist,
    ): array {
        if ($branchId === null) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang wajib diisi.',
            ]);
        }

        $query = Product::query()->withTrashed()->whereIn('id', $ids);

        if ($persist) {
            $query->lockForUpdate();
        }

        /** @var array<string, Product> $rows */
        $rows = $query->get()
            ->keyBy(static fn (Product $product): string => strtolower((string) $product->id))
            ->all();

        $ordered = [];
        $missing = false;

        foreach ($ids as $id) {
            $product = $rows[$id] ?? null;

            if (! $product instanceof Product || $product->trashed()) {
                $missing = true;

                continue;
            }

            $ordered[] = $product;
        }

        if ($missing) {
            throw ValidationException::withMessages([
                'ids' => 'Beberapa produk tidak ditemukan.',
            ]);
        }

        foreach ($ordered as $product) {
            if ((string) $product->branch_id !== $branchId) {
                abort(403);
            }
        }

        $items = [];

        foreach ($ordered as $product) {
            $priceBefore = (float) $product->price;
            $costBefore = (float) $product->cost;
            $changes = $this->calculateChanges(
                $priceBefore,
                $costBefore,
                $field,
                $mode,
                $value,
                $roundTo,
                self::PRODUCT_CEILING,
            );

            if ($persist) {
                $product->update($this->updateColumns($field, $changes));
            }

            $items[] = $this->buildItem(
                (string) $product->id,
                (string) $product->name,
                $priceBefore,
                $costBefore,
                $changes,
            );
        }

        return $items;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, name: string, price_before: string, price_after: string, cost_before: string, cost_after: string, cost_exceeds_price: bool}>
     */
    private function updateAttributes(
        array $ids,
        ?string $branchId,
        string $field,
        string $mode,
        float $value,
        ?int $roundTo,
        bool $persist,
    ): array {
        if ($branchId === null) {
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang wajib diisi.',
            ]);
        }

        $query = Attribute::query()->withTrashed()->whereIn('id', $ids);

        if ($persist) {
            $query->lockForUpdate();
        }

        /** @var array<string, Attribute> $rows */
        $rows = $query->get()
            ->keyBy(static fn (Attribute $attribute): string => strtolower((string) $attribute->id))
            ->all();

        $ordered = [];
        $missing = false;

        foreach ($ids as $id) {
            $attribute = $rows[$id] ?? null;

            if (! $attribute instanceof Attribute || $attribute->trashed()) {
                $missing = true;

                continue;
            }

            $ordered[] = $attribute;
        }

        if ($missing) {
            throw ValidationException::withMessages([
                'ids' => 'Beberapa atribut tidak ditemukan.',
            ]);
        }

        foreach ($ordered as $attribute) {
            if ((string) $attribute->branch_id !== $branchId) {
                abort(403);
            }
        }

        $items = [];

        foreach ($ordered as $attribute) {
            $priceBefore = (float) $attribute->price;
            $costBefore = (float) $attribute->cost;
            $changes = $this->calculateChanges(
                $priceBefore,
                $costBefore,
                $field,
                $mode,
                $value,
                $roundTo,
                self::ATTRIBUTE_CEILING,
            );

            if ($persist) {
                $attribute->update($this->updateColumns($field, $changes));
            }

            $items[] = $this->buildItem(
                (string) $attribute->id,
                (string) $attribute->name,
                $priceBefore,
                $costBefore,
                $changes,
            );
        }

        return $items;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, name: string, price_before: string, price_after: string, cost_before: string, cost_after: string, cost_exceeds_price: bool}>
     */
    private function updateGlobalMaterials(
        array $ids,
        string $field,
        string $mode,
        float $value,
        ?int $roundTo,
        bool $persist,
    ): array {
        $query = Material::query()->withTrashed()->whereIn('id', $ids);

        if ($persist) {
            $query->lockForUpdate();
        }

        /** @var array<string, Material> $rows */
        $rows = $query->get()
            ->keyBy(static fn (Material $material): string => strtolower((string) $material->id))
            ->all();

        $ordered = $this->orderedMaterials($ids, $rows);

        $items = [];

        foreach ($ordered as $material) {
            $priceBefore = (float) $material->price;
            $costBefore = (float) $material->cost;
            $changes = $this->calculateChanges(
                $priceBefore,
                $costBefore,
                $field,
                $mode,
                $value,
                $roundTo,
                self::MATERIAL_CEILING,
            );

            if ($persist) {
                $material->update($this->updateColumns($field, $changes));
            }

            $items[] = $this->buildItem(
                (string) $material->id,
                (string) $material->name,
                $priceBefore,
                $costBefore,
                $changes,
            );
        }

        return $items;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, name: string, price_before: string, price_after: string, cost_before: string, cost_after: string, cost_exceeds_price: bool}>
     */
    private function updateBranchMaterials(
        array $ids,
        string $branchId,
        string $field,
        string $mode,
        float $value,
        ?int $roundTo,
        bool $persist,
    ): array {
        /** @var array<string, Material> $rows */
        $rows = Material::query()
            ->withTrashed()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(static fn (Material $material): string => strtolower((string) $material->id))
            ->all();

        $ordered = $this->orderedMaterials($ids, $rows);

        $stockQuery = MaterialBranchStock::query()
            ->where('branch_id', $branchId)
            ->whereIn('material_id', $ids);

        if ($persist) {
            $stockQuery->lockForUpdate();
        }

        /** @var array<string, MaterialBranchStock> $stocks */
        $stocks = $stockQuery->get()
            ->keyBy(static fn (MaterialBranchStock $stock): string => strtolower((string) $stock->material_id))
            ->all();

        $pairs = [];

        foreach ($ordered as $material) {
            $stock = $stocks[strtolower((string) $material->id)] ?? null;

            if (! $stock instanceof MaterialBranchStock) {
                throw ValidationException::withMessages([
                    'ids' => 'Beberapa bahan belum terdaftar di cabang ini.',
                ]);
            }

            $pairs[] = [$material, $stock];
        }

        $items = [];

        foreach ($pairs as [$material, $stock]) {
            $material->setRelation('branchStocks', collect([$stock]));
            $effective = MaterialPricing::effectiveForMaterial($material, $branchId);
            $priceBefore = $effective['price'];
            $costBefore = $effective['cost'];
            $changes = $this->calculateChanges(
                $priceBefore,
                $costBefore,
                $field,
                $mode,
                $value,
                $roundTo,
                self::MATERIAL_CEILING,
            );

            if ($persist) {
                $stock->update($this->updateColumns($field, $changes));
            }

            $items[] = $this->buildItem(
                (string) $material->id,
                (string) $material->name,
                $priceBefore,
                $costBefore,
                $changes,
            );
        }

        return $items;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, Material>  $rows
     * @return list<Material>
     */
    private function orderedMaterials(array $ids, array $rows): array
    {
        $ordered = [];
        $missing = false;

        foreach ($ids as $id) {
            $material = $rows[$id] ?? null;

            if (! $material instanceof Material || $material->trashed()) {
                $missing = true;

                continue;
            }

            $ordered[] = $material;
        }

        if ($missing) {
            throw ValidationException::withMessages([
                'ids' => 'Beberapa bahan tidak ditemukan.',
            ]);
        }

        return $ordered;
    }

    /**
     * @return array{price_after: string, cost_after: string, cost_exceeds_price: bool}
     */
    private function calculateChanges(
        float $priceBefore,
        float $costBefore,
        string $field,
        string $mode,
        float $value,
        ?int $roundTo,
        float $ceiling,
    ): array {
        $priceAfter = $this->calculateValue(
            $priceBefore,
            $field === 'price' || $field === 'both',
            $mode,
            $value,
            $roundTo,
            $ceiling,
        );
        $costAfter = $this->calculateValue(
            $costBefore,
            $field === 'cost' || $field === 'both',
            $mode,
            $value,
            $roundTo,
            $ceiling,
        );
        $priceFormatted = Decimal::money($priceAfter);
        $costFormatted = Decimal::money($costAfter);

        return [
            'price_after' => $priceFormatted,
            'cost_after' => $costFormatted,
            'cost_exceeds_price' => (float) $costFormatted > (float) $priceFormatted,
        ];
    }

    private function calculateValue(
        float $before,
        bool $affected,
        string $mode,
        float $value,
        ?int $roundTo,
        float $ceiling,
    ): float {
        if (! $affected) {
            return $before;
        }

        $raw = $mode === 'percent'
            ? $before * (1.0 + ($value / 100.0))
            : $before + $value;
        $clamped = max(0.0, min($ceiling, $raw));
        $rounded = (float) Decimal::money($clamped);

        if ($roundTo !== null) {
            $rounded = round($rounded / $roundTo) * $roundTo;
        }

        $final = max(0.0, min($ceiling, $rounded));

        return (float) Decimal::money($final);
    }

    /**
     * @param  array{price_after: string, cost_after: string, cost_exceeds_price: bool}  $changes
     * @return array<string, string>
     */
    private function updateColumns(string $field, array $changes): array
    {
        $updates = [];

        if ($field === 'price' || $field === 'both') {
            $updates['price'] = $changes['price_after'];
        }

        if ($field === 'cost' || $field === 'both') {
            $updates['cost'] = $changes['cost_after'];
        }

        return $updates;
    }

    /**
     * @param  array{price_after: string, cost_after: string, cost_exceeds_price: bool}  $changes
     * @return array{id: string, name: string, price_before: string, price_after: string, cost_before: string, cost_after: string, cost_exceeds_price: bool}
     */
    private function buildItem(
        string $id,
        string $name,
        float $priceBefore,
        float $costBefore,
        array $changes,
    ): array {
        return [
            'id' => $id,
            'name' => $name,
            'price_before' => Decimal::money($priceBefore),
            'price_after' => $changes['price_after'],
            'cost_before' => Decimal::money($costBefore),
            'cost_after' => $changes['cost_after'],
            'cost_exceeds_price' => $changes['cost_exceeds_price'],
        ];
    }

    /**
     * @param  list<array{id: string, name: string, price_before: string, price_after: string, cost_before: string, cost_after: string, cost_exceeds_price: bool}>  $items
     */
    private function recordAudit(
        User $actor,
        string $targetType,
        ?string $branchId,
        string $field,
        string $mode,
        float $value,
        ?int $roundTo,
        array $items,
    ): void {
        $label = match ($targetType) {
            'products' => 'produk',
            'attributes' => 'atribut',
            default => 'bahan',
        };

        $this->audit->record(
            $actor,
            AuditLogger::BULK_PRICE_UPDATE,
            "Memperbarui harga massal: {$label}",
            null,
            [
                'target_type' => $targetType,
                'branch_id' => $branchId,
                'field' => $field,
                'mode' => $mode,
                'value' => $value,
                'round_to' => $roundTo,
                'affected_count' => count($items),
                'changes' => $items,
            ],
            $branchId,
        );
    }
}
