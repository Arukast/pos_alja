<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PrintShopCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class BranchScopedCatalogMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_scoping_migration_adds_the_expected_columns(): void
    {
        $products = collect(Schema::getColumns('products'))->keyBy('name');
        $stock = collect(Schema::getColumns('material_branch_stock'))->keyBy('name');

        $this->assertTrue(Schema::hasColumn('products', 'branch_id'));
        $this->assertFalse($products['branch_id']['nullable']);

        $this->assertTrue(Schema::hasColumn('material_branch_stock', 'price'));
        $this->assertTrue(Schema::hasColumn('material_branch_stock', 'cost'));
        $this->assertTrue($stock['price']['nullable']);
        $this->assertTrue($stock['cost']['nullable']);
    }

    public function test_original_seeder_copies_products_and_stock_per_branch(): void
    {
        (new DatabaseSeeder)->seedOriginal();

        $branchCodes = collect(array_keys(PrintShopCatalog::branches()))->sort()->values()->all();
        $branches = Branch::query()->orderBy('code')->get();

        $this->assertSame($branchCodes, $branches->pluck('code')->all());

        foreach ($branches as $branch) {
            $this->assertSame(
                count(PrintShopCatalog::materials()),
                MaterialBranchStock::query()->where('branch_id', $branch->id)->count()
            );
        }

        $mainBranchId = $branches->firstWhere('code', 'JKT')->id;

        $this->assertSame(count(PrintShopCatalog::products()), Product::query()->count());
        $this->assertSame(
            count(PrintShopCatalog::products()),
            Product::query()->where('branch_id', $mainBranchId)->count()
        );
        $this->assertSame(
            count(PrintShopCatalog::attributes()),
            Attribute::query()->where('branch_id', $mainBranchId)->count()
        );
        $this->assertSame(count(PrintShopCatalog::quantityDiscounts()), ProductQuantityDiscount::query()
            ->whereIn('product_id', Product::query()->where('branch_id', $mainBranchId)->pluck('id'))
            ->count());

        $this->assertSame(0, MaterialBranchStock::query()->whereNotNull('price')->count());
        $this->assertSame(0, MaterialBranchStock::query()->whereNotNull('cost')->count());
    }
}
