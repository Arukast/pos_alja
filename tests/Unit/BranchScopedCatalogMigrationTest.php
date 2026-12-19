<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductQuantityDiscount;
use App\Services\AuditLogger;
use Database\Seeders\Builders\AuditRecorder;
use Database\Seeders\Builders\CatalogBuilder;
use Database\Seeders\Builders\LedgerRecorder;
use Database\Seeders\PrintShopCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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

        $foreignKey = collect(Schema::getForeignKeys('products'))
            ->first(static fn (array $foreign): bool => ($foreign['columns'] ?? null) === ['branch_id']);

        $this->assertNotNull($foreignKey, 'Expected a foreign key on products.branch_id.');
        $this->assertSame('branches', $foreignKey['foreign_table']);

        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->assertSame('products_branch_id_foreign', $foreignKey['name']);
        }
    }

    public function test_catalog_builder_copies_products_and_stock_per_branch(): void
    {
        $builder = new CatalogBuilder(new AuditRecorder, app(AuditLogger::class));
        $result = $builder->seedCatalog(
            ['BDG', 'JKT'],
            Carbon::parse('2026-01-01 08:00:00'),
            new LedgerRecorder,
        );

        $branches = collect($result['branches'])->sortBy('code')->values();

        $this->assertSame(['BDG', 'JKT'], $branches->pluck('code')->all());

        // The builder also stocks the soft-deleted legacy material, so each
        // branch holds one stock row per catalog material plus that legacy row.
        $expectedStockRows = count(PrintShopCatalog::materials()) + 1;
        $expectedTierCount = 0;
        foreach (PrintShopCatalog::products() as $productDefinition) {
            $expectedTierCount += count($productDefinition['tiers']);
        }

        foreach ($branches as $branch) {
            $this->assertSame(
                $expectedStockRows,
                MaterialBranchStock::query()->where('branch_id', $branch->id)->count(),
                $branch->code.' stock rows',
            );
            $this->assertSame(
                count(PrintShopCatalog::products()),
                Product::query()->where('branch_id', $branch->id)->count(),
                $branch->code.' products',
            );
            $this->assertSame(
                count(PrintShopCatalog::attributes()),
                Attribute::query()->where('branch_id', $branch->id)->count(),
                $branch->code.' attributes',
            );
            $this->assertSame(
                $expectedTierCount,
                ProductQuantityDiscount::query()
                    ->whereHas('product', static fn ($query) => $query->where('branch_id', $branch->id))
                    ->count(),
                $branch->code.' tiers',
            );
        }

        $this->assertSame($expectedTierCount * 2, ProductQuantityDiscount::query()->count());
        $this->assertSame(0, MaterialBranchStock::query()->whereNotNull('price')->count());
        $this->assertSame(0, MaterialBranchStock::query()->whereNotNull('cost')->count());
    }

    public function test_additive_migrations_add_all_pricing_yield_and_design_columns(): void
    {
        $expected = [
            ['attributes', 'pricing_unit', 'varchar', false, 'per_pcs'],
            ['attributes', 'material_usage_per_unit', 'numeric', true, null],
            ['attribute_product', 'pricing_unit', 'varchar', true, null],
            ['attribute_product', 'material_usage_per_unit', 'numeric', true, null],
            ['material_product', 'yield_quantity', 'numeric', false, '1.0000'],
            ['orders', 'design_mode', 'varchar', false, 'design_service'],
            ['orders', 'design_fee', 'numeric', false, '0.00'],
        ];

        foreach ($expected as [$table, $column, $type, $nullable, $default]) {
            $metadata = collect(Schema::getColumns($table))->keyBy('name')->get($column);

            $this->assertNotNull($metadata, "{$table}.{$column} is missing");
            $this->assertSame($type, Schema::getColumnType($table, $column));
            $this->assertSame($nullable, (bool) $metadata['nullable']);
            $this->assertSame(
                $default,
                $this->normalizeDefault($metadata['default'] ?? null)
            );
        }
    }

    public function test_pricing_unit_migration_backfills_known_names_and_laminating_usage(): void
    {
        $migration = $this->migration('2026_12_04_000001_add_pricing_unit_and_material_usage_to_attributes.php');
        $migration->down();

        $branchId = $this->branchId();
        $otherBranchId = $this->branchId('Other Pricing Branch');
        $bannerId = $this->product('Banner', 'm2', $branchId);
        $liquidId = $this->material('Laminating Cair');

        $known = [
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

        foreach ($known as $name => $unit) {
            $attributeId = $this->attribute(
                $name,
                $branchId,
                $name === 'Laminating Glossy' ? $liquidId : null
            );
            $this->linkAttribute($bannerId, $attributeId);
        }

        $unlinkedLaminateId = $this->attribute('Laminating Glossy', $otherBranchId);

        Log::spy();
        $migration->up();

        foreach ($known as $name => $unit) {
            $this->assertSame($unit, DB::table('attributes')
                ->where('name', $name)
                ->where('branch_id', $branchId)
                ->value('pricing_unit'));
        }

        $this->assertSame('0.0200', number_format((float) DB::table('attributes')
            ->where('name', 'Laminating Glossy')
            ->where('branch_id', $branchId)
            ->value('material_usage_per_unit'), 4, '.', ''));
        $this->assertNull(DB::table('attributes')->where('id', $unlinkedLaminateId)->value('material_usage_per_unit'));
        Log::shouldHaveReceived('error')->once()->with(
            'Laminating Glossy usage needs owner review.',
            $this->callback(static fn (array $context): bool => ($context['attribute_id'] ?? null) === $unlinkedLaminateId
                && ($context['branch_id'] ?? null) === $otherBranchId
                && array_key_exists('user_id', $context))
        );
    }

    public function test_unknown_attribute_unit_falls_back_to_linked_products_and_is_logged(): void
    {
        $migration = $this->migration('2026_12_04_000001_add_pricing_unit_and_material_usage_to_attributes.php');
        $migration->down();

        $branchId = $this->branchId();
        $bannerId = $this->product('Banner', 'm2', $branchId);
        $cardId = $this->product('Kartu', 'pcs', $branchId);
        $m2AttributeId = $this->attribute('Unknown M2 Finish', $branchId);
        $mixedAttributeId = $this->attribute('Unknown Mixed Finish', $branchId);

        $this->linkAttribute($bannerId, $m2AttributeId);
        $this->linkAttribute($bannerId, $mixedAttributeId);
        $this->linkAttribute($cardId, $mixedAttributeId);

        $loggedIds = [];
        Log::spy();
        $migration->up();

        $this->assertSame('per_m2', DB::table('attributes')->where('id', $m2AttributeId)->value('pricing_unit'));
        $this->assertSame('per_pcs', DB::table('attributes')->where('id', $mixedAttributeId)->value('pricing_unit'));

        Log::shouldHaveReceived('error')->twice()->with(
            'Attribute pricing unit inferred from linked products.',
            $this->callback(static function (array $context) use (&$loggedIds, $branchId): bool {
                $loggedIds[] = $context['attribute_id'] ?? null;

                return ($context['branch_id'] ?? null) === $branchId
                    && array_key_exists('user_id', $context);
            })
        );
        $this->assertEqualsCanonicalizing([$m2AttributeId, $mixedAttributeId], $loggedIds);
    }

    public function test_yield_migration_backfills_only_exact_product_material_pairs(): void
    {
        $migration = $this->migration('2026_12_04_000002_add_yield_quantity_to_material_product.php');
        $migration->down();

        $branchId = $this->branchId();
        $paperId = $this->material('Art Paper 150g A4');
        $hvsId = $this->material('HVS 80g A4');
        $brosurId = $this->product('Brosur A5 Full Colour', 'pcs', $branchId);
        $flyerId = $this->product('Flyer A5', 'pcs', $branchId);
        $otherId = $this->product('Brosur A4 Full Colour', 'pcs', $branchId);

        $this->linkMaterial($brosurId, $paperId);
        $this->linkMaterial($flyerId, $paperId);
        $this->linkMaterial($otherId, $paperId);
        $this->linkMaterial($brosurId, $hvsId);

        $migration->up();

        $yield = static fn (string $productId, string $materialId) => DB::table('material_product')
            ->where('product_id', $productId)
            ->where('material_id', $materialId)
            ->value('yield_quantity');

        $this->assertSame('2.0000', number_format((float) $yield($brosurId, $paperId), 4, '.', ''));
        $this->assertSame('2.0000', number_format((float) $yield($flyerId, $paperId), 4, '.', ''));
        $this->assertSame('1.0000', number_format((float) $yield($otherId, $paperId), 4, '.', ''));
        $this->assertSame('1.0000', number_format((float) $yield($brosurId, $hvsId), 4, '.', ''));
    }

    public function test_design_migration_backfills_file_ready_orders_and_zero_fee(): void
    {
        $migration = $this->migration('2026_12_04_000003_add_design_mode_and_fee_to_orders.php');
        $migration->down();

        $readyId = $this->order(false);
        $serviceId = $this->order(true);

        $migration->up();

        $this->assertSame('file_ready', DB::table('orders')->where('id', $readyId)->value('design_mode'));
        $this->assertSame('design_service', DB::table('orders')->where('id', $serviceId)->value('design_mode'));
        $this->assertSame('0.00', number_format((float) DB::table('orders')->where('id', $readyId)->value('design_fee'), 2, '.', ''));
        $this->assertSame('0.00', number_format((float) DB::table('orders')->where('id', $serviceId)->value('design_fee'), 2, '.', ''));
    }

    public function test_pricing_migrations_roll_back_and_reapply_with_orders_intact(): void
    {
        $migrations = [
            $this->migration('2026_12_04_000001_add_pricing_unit_and_material_usage_to_attributes.php'),
            $this->migration('2026_12_04_000002_add_yield_quantity_to_material_product.php'),
            $this->migration('2026_12_04_000003_add_design_mode_and_fee_to_orders.php'),
        ];
        $orderId = $this->order(true);

        foreach (array_reverse($migrations) as $migration) {
            $migration->down();
        }

        $this->assertFalse(Schema::hasColumn('attributes', 'pricing_unit'));
        $this->assertFalse(Schema::hasColumn('attribute_product', 'pricing_unit'));
        $this->assertFalse(Schema::hasColumn('material_product', 'yield_quantity'));
        $this->assertFalse(Schema::hasColumn('orders', 'design_mode'));

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumn('attributes', 'pricing_unit'));
        $this->assertTrue(Schema::hasColumn('attribute_product', 'material_usage_per_unit'));
        $this->assertTrue(Schema::hasColumn('material_product', 'yield_quantity'));
        $this->assertTrue(Schema::hasColumn('orders', 'design_fee'));
        $this->assertSame(1, DB::table('orders')->where('id', $orderId)->count());
    }

    public function test_attribute_branch_rebuild_preserves_attribute_product_pivots(): void
    {
        $migration = $this->migration('2026_12_04_000005_require_attribute_branch_and_add_catalog_unique_indexes.php');
        $migration->down();

        $branchId = $this->branchId('Attribute Rebuild Branch');
        $productId = $this->product('Rebuild Product', 'pcs', $branchId);
        $attributeId = $this->attribute('Rebuild Attribute', $branchId);
        $this->linkAttribute($productId, $attributeId);
        DB::table('attribute_product')->where('product_id', $productId)
            ->update(['pricing_unit' => 'per_pcs', 'material_usage_per_unit' => '0.0005']);

        foreach ([$migration, $migration, $migration] as $step) {
            $step->up();
            $this->assertSame(1, DB::table('attribute_product')
                ->where('product_id', $productId)->where('attribute_id', $attributeId)->count());
            $this->assertSame('0.0005', number_format((float) DB::table('attribute_product')
                ->where('product_id', $productId)->value('material_usage_per_unit'), 4, '.', ''));
            $step->down();
            $this->assertSame(1, DB::table('attribute_product')
                ->where('product_id', $productId)->where('attribute_id', $attributeId)->count());
        }
    }

    private function normalizeDefault(mixed $default): ?string
    {
        if ($default === null) {
            return null;
        }

        $value = (string) $default;
        $castPosition = strpos($value, '::');
        if ($castPosition !== false) {
            $value = substr($value, 0, $castPosition);
        }

        return trim($value, "'\"");
    }

    private function migration(string $file): Migration
    {
        $path = database_path('migrations/'.$file);
        $this->assertFileExists($path);

        return require $path;
    }

    private function branchId(string $name = 'Pricing Migration Branch'): string
    {
        return (string) Branch::create(['name' => $name])->id;
    }

    private function product(string $name, string $sellingUnit, string $branchId): string
    {
        $id = (string) Str::uuid();
        DB::table('products')->insert([
            'id' => $id,
            'branch_id' => $branchId,
            'name' => $name,
            'selling_unit' => $sellingUnit,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function attribute(string $name, string $branchId, ?string $materialId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('attributes')->insert([
            'id' => $id,
            'branch_id' => $branchId,
            'name' => $name,
            'type' => 'finishing',
            'price' => 0,
            'cost' => 0,
            'is_active' => true,
            'material_id' => $materialId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function material(string $name): string
    {
        $categoryId = (string) Str::uuid();
        DB::table('product_categories')->insert([
            'id' => $categoryId,
            'name' => $name.' Category',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $id = (string) Str::uuid();
        DB::table('materials')->insert([
            'id' => $id,
            'product_category_id' => $categoryId,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function linkAttribute(string $productId, string $attributeId): void
    {
        DB::table('attribute_product')->insert([
            'product_id' => $productId,
            'attribute_id' => $attributeId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function linkMaterial(string $productId, string $materialId): void
    {
        DB::table('material_product')->insert([
            'product_id' => $productId,
            'material_id' => $materialId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function order(bool $requiresDesign): string
    {
        $branchId = $this->branchId('Order Migration Branch '.Str::uuid());
        $customerId = (string) Customer::create(['name' => 'Migration Customer'])->id;
        $invoiceId = (string) Invoice::create([
            'invoice_number' => 'INV-MIG-'.Str::uuid(),
            'branch_id' => $branchId,
            'created_date' => now()->toDateString(),
            'customer_id' => $customerId,
        ])->id;

        return (string) Order::create([
            'invoice_id' => $invoiceId,
            'ordered_at' => now()->toDateString(),
            'requires_design' => $requiresDesign,
        ])->id;
    }
}
