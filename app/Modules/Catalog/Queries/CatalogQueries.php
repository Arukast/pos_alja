<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Queries;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\BranchScope;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

final class CatalogQueries
{
    /**
     * @param  array{search?: string|null, is_active?: bool|null, sort?: mixed, direction?: mixed, page?: int|null, per_page?: int|null}  $filters
     */
    public function categories(User $actor, array $filters = []): LengthAwarePaginator
    {
        $sort = Sorting::resolve($filters, '', ['name', 'description', 'is_active'], []);

        $query = ProductCategory::query();

        if ($actor->role === 'owner') {
            $query->withCount('products');
        } else {
            $query->withCount([
                'products' => static fn (Builder $productQuery) => $productQuery->where('branch_id', $actor->branch_id),
            ]);
        }

        $search = $filters['search'] ?? null;

        if (is_string($search) && $search !== '') {
            $query->where(
                static function (Builder $nested) use ($search): void {
                    $nested->whereLike('name', "%{$search}%", false)
                        ->orWhereLike('description', "%{$search}%", false);
                }
            );
        }

        $isActive = $filters['is_active'] ?? null;

        if (is_bool($isActive)) {
            $query->where('is_active', $isActive);
        }

        if ($sort === null) {
            $query->orderBy('name')->orderBy('id');
        } else {
            Sorting::apply($query, $sort);
        }

        $page = (int) ($filters['page'] ?? 1);

        if ($page < 1) {
            $page = 1;
        }

        $perPage = (int) ($filters['per_page'] ?? 20);

        if ($perPage < 1) {
            $perPage = 20;
        }

        return $query->paginate($perPage, ['*'], 'page', $page)->withQueryString();
    }

    /**
     * @param  array{sort?: mixed, direction?: mixed, page?: int|null, per_page?: int|null}  $filters
     */
    public function attributeTypes(array $filters = []): LengthAwarePaginator
    {
        $query = $this->attributeTypeQuery($filters);

        $page = (int) ($filters['page'] ?? 1);

        if ($page < 1) {
            $page = 1;
        }

        $perPage = (int) ($filters['per_page'] ?? 20);

        if ($perPage < 1) {
            $perPage = 20;
        }

        return $query->paginate($perPage, ['*'], 'page', $page)->withQueryString();
    }

    /**
     * @param  array{sort?: mixed, direction?: mixed}  $filters
     * @return Collection<int, AttributeType>
     */
    public function allAttributeTypes(array $filters = []): Collection
    {
        return $this->attributeTypeQuery($filters)->get();
    }

    /**
     * @param  array{sort?: mixed, direction?: mixed}  $filters
     * @return Builder<AttributeType>
     */
    private function attributeTypeQuery(array $filters = []): Builder
    {
        $sort = Sorting::resolve($filters, '', ['name', 'slug', 'sort_order', 'is_active'], []);

        $query = AttributeType::query();

        if ($sort === null) {
            $query->orderBy('sort_order')->orderBy('name')->orderBy('id');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query;
    }

    /**
     * @param  array{search?: string|null, type?: string|null, is_active?: bool|null, sort?: mixed, direction?: mixed, page?: int|null, per_page?: int|null}  $filters
     * @return Collection<int, Attribute>|LengthAwarePaginator
     */
    public function attributes(User $actor, ?string $branchId, array $filters = []): Collection|LengthAwarePaginator
    {
        $sort = Sorting::resolve($filters, $actor->role, ['name', 'price', 'cost', 'is_active'], []);

        $query = Attribute::query()->with(['branch', 'typeInfo']);

        if ($actor->role === 'owner') {
            if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } else {
            $query->where('branch_id', $actor->branch_id);
        }

        $search = $filters['search'] ?? null;

        if (is_string($search) && $search !== '') {
            $query->whereLike('name', "%{$search}%", false);
        }

        $type = $filters['type'] ?? null;

        if (is_string($type) && $type !== '') {
            $query->where('type', $type);
        }

        $isActive = $filters['is_active'] ?? null;

        if (is_bool($isActive)) {
            $query->where('is_active', $isActive);
        }

        if ($sort === null) {
            $query->orderBy('name');
        } else {
            Sorting::apply($query, $sort);
        }

        if (! array_key_exists('page', $filters) && ! array_key_exists('per_page', $filters)) {
            return $query->get();
        }

        $perPage = (int) ($filters['per_page'] ?? 20);

        if ($perPage < 1) {
            $perPage = 20;
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @param  array{branch_id?: string|null, search?: string|null, category_id?: string|null, is_active?: bool|null, include_deleted?: bool, per_page?: int, sort?: string|null, direction?: string|null}  $filters
     */
    public function products(User $actor, array $filters): LengthAwarePaginator
    {
        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            ['name', 'selling_unit', 'is_active', 'price', 'cost', 'created_at'],
            ['price' => ['production'], 'cost' => ['cashier', 'designer', 'production']]
        );

        $query = Product::query()->with([
            'branch',
            'category',
            'materials',
            'attributeTypes',
            'compatibleAttributes.typeInfo',
            'quantityDiscounts',
            'bomItems',
            'variants',
        ]);

        if ($actor->role === 'owner') {
            $branchId = $filters['branch_id'] ?? null;

            if (is_string($branchId) && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } else {
            BranchScope::apply($query, $actor);
        }

        if (($filters['include_deleted'] ?? false) === true) {
            $query->withTrashed();
        }

        $isActive = $filters['is_active'] ?? null;

        if (is_bool($isActive)) {
            $query->where('is_active', $isActive);
        }

        $query->when(
            $filters['category_id'] ?? null,
            fn (Builder $query, string $categoryId) => $query->where(
                'product_category_id',
                $categoryId
            )
        )->when(
            $filters['search'] ?? null,
            fn (Builder $query, string $search) => $query->where(
                function (Builder $nested) use ($search): void {
                    $nested->whereLike('name', "%{$search}%", false)
                        ->orWhereLike('sku', "%{$search}%", false)
                        ->orWhereHas(
                            'category',
                            fn (Builder $categoryQuery) => $categoryQuery->whereLike('name', "%{$search}%", false)
                        );
                }
            )
        );

        if ($sort === null) {
            $query->orderBy('name')->orderBy('id');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate($filters['per_page'] ?? 20)->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function stockLedgers(User $actor, array $filters): LengthAwarePaginator
    {
        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            ['logged_at', 'type', 'reason', 'branch_id', 'notes', 'reference_type', 'created_at']
        );

        $query = $this->stockLedgerQuery($actor, $filters);

        if ($sort === null) {
            $query->orderByDesc('logged_at')->orderByDesc('id');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate((int) ($filters['per_page'] ?? 20))->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<StockLedger>
     */
    public function stockLedgerExportQuery(User $actor, array $filters): Builder
    {
        return $this->stockLedgerQuery($actor, $filters)
            ->orderByDesc('logged_at')
            ->orderByDesc('id');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<StockLedger>
     */
    private function stockLedgerQuery(User $actor, array $filters): Builder
    {
        $query = StockLedger::query()->with(['material', 'branch', 'user']);

        if ($actor->role === 'owner') {
            $branchId = $filters['branch_id'] ?? null;

            if (is_string($branchId) && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } else {
            BranchScope::apply($query, $actor);
        }

        $materialId = $filters['material_id'] ?? null;

        if (is_string($materialId) && $materialId !== '') {
            $query->where('material_id', $materialId);
        }

        $type = $filters['type'] ?? null;

        if (is_string($type) && $type !== '') {
            $query->where('type', $type);
        }

        $from = $filters['from'] ?? null;

        if (is_string($from) && $from !== '') {
            $query->whereDate('logged_at', '>=', $from);
        }

        $to = $filters['to'] ?? null;

        if (is_string($to) && $to !== '') {
            $query->whereDate('logged_at', '<=', $to);
        }

        $search = $filters['search'] ?? null;

        if (is_string($search) && $search !== '') {
            $pattern = '%'.$search.'%';

            $query->where(function (Builder $nested) use ($pattern): void {
                $nested->whereLike('reason', $pattern, false)
                    ->orWhereLike('notes', $pattern, false)
                    ->orWhereHas(
                        'material',
                        fn (Builder $materialQuery) => $materialQuery->whereLike('name', $pattern, false)
                    );
            });
        }

        return $query;
    }
}
