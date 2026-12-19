<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class Batch3SchemaMigrationTest extends TestCase
{
    /** @var list<string> */
    private const BATCH3_MIGRATIONS = [
        '2026_12_15_000001_create_suppliers_table.php',
        '2026_12_15_000002_add_purchase_conversion_to_materials_table.php',
        '2026_12_15_000003_upgrade_purchases_and_purchase_items_tables.php',
        '2026_12_15_000004_create_purchase_payments_and_returns_tables.php',
        '2026_12_15_000005_create_stock_transfers_tables.php',
        '2026_12_15_000006_create_stock_opnames_tables.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // PostgreSQL alters tables in place inside a transaction, so wrap
        // each test in a transaction that tearDown rolls back for isolation.
        // SQLite rebuilds rely on PRAGMA foreign_keys toggles that are no-ops
        // inside a transaction (dropping a rebuilt parent would cascade-delete
        // its children), and the in-memory database is recreated per test, so
        // SQLite deliberately runs without this transaction — the same reason
        // RefreshDatabase cannot be used unconditionally here.
        if (DB::connection()->getDriverName() === 'pgsql') {
            Artisan::call('migrate:fresh');
            DB::beginTransaction();
        }
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        parent::tearDown();
    }

    public function test_upgrade_migration_backfills_existing_purchases_as_paid_cash(): void
    {
        Artisan::call('migrate');
        $this->rollbackBatch3Migrations();

        $this->assertFalse(Schema::hasTable('suppliers'));
        $this->assertFalse(Schema::hasColumn('materials', 'purchase_unit'));
        $this->assertFalse(Schema::hasColumn('purchases', 'paid_amount'));
        $this->assertFalse(Schema::hasColumn('purchase_items', 'conversion_factor'));

        $now = now()->toDateTimeString();
        $branchId = (string) Str::uuid();
        $userId = (string) Str::uuid();
        $categoryId = (string) Str::uuid();
        $materialId = (string) Str::uuid();
        $purchaseId = (string) Str::uuid();
        $purchaseItemId = (string) Str::uuid();

        DB::table('branches')->insert([
            'id' => $branchId,
            'name' => 'Migration Branch',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('users')->insert([
            'id' => $userId,
            'name' => 'Migration User',
            'username' => 'migration-user',
            'password' => 'secret',
            'role' => 'owner',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('product_categories')->insert([
            'id' => $categoryId,
            'name' => 'Migration Category',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('materials')->insert([
            'id' => $materialId,
            'product_category_id' => $categoryId,
            'name' => 'Migration Material',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('purchases')->insert([
            'id' => $purchaseId,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'purchased_at' => $now,
            'supplier' => 'Legacy Supplier',
            'total_amount' => 250000,
            'notes' => null,
            'idempotency_key' => (string) Str::uuid(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('purchase_items')->insert([
            'id' => $purchaseItemId,
            'purchase_id' => $purchaseId,
            'material_id' => $materialId,
            'quantity' => 10,
            'unit_cost' => 25000,
            'subtotal' => 250000,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->migration(self::BATCH3_MIGRATIONS[0])->up();
        $this->migration(self::BATCH3_MIGRATIONS[1])->up();
        $this->migration(self::BATCH3_MIGRATIONS[2])->up();
        $this->migration('2026_12_15_000007_add_deadline_and_outsource_columns_to_orders_table.php')->up();

        $purchase = DB::table('purchases')->where('id', $purchaseId)->first();
        $this->assertNotNull($purchase);
        $this->assertSame('Cash', $purchase->payment_method);
        $this->assertSame('paid', $purchase->payment_status);
        $this->assertEqualsWithDelta(250000.0, (float) $purchase->paid_amount, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $purchase->returned_amount, 0.001);
        $this->assertNull($purchase->supplier_id);
        $this->assertNull($purchase->voided_at);

        $item = DB::table('purchase_items')->where('id', $purchaseItemId)->first();
        $this->assertNotNull($item);
        $this->assertEqualsWithDelta(1.0, (float) $item->conversion_factor, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $item->returned_quantity, 0.001);
        $this->assertNull($item->purchase_unit);
        $this->assertNull($item->purchase_quantity);
        $this->assertNull($item->purchase_unit_cost);
        $this->assertNull($item->previous_branch_cost);
    }

    public function test_batch3_migrations_rollback_and_reapply_cleanly(): void
    {
        Artisan::call('migrate');

        foreach (self::BATCH3_MIGRATIONS as $file) {
            $this->assertTrue(Schema::hasTable($this->tablesFor($file)[0]));
        }

        $this->rollbackBatch3Migrations();

        $this->assertFalse(Schema::hasTable('suppliers'));
        $this->assertFalse(Schema::hasTable('purchase_payments'));
        $this->assertFalse(Schema::hasTable('purchase_returns'));
        $this->assertFalse(Schema::hasTable('purchase_return_items'));
        $this->assertFalse(Schema::hasTable('stock_transfers'));
        $this->assertFalse(Schema::hasTable('stock_transfer_items'));
        $this->assertFalse(Schema::hasTable('stock_opnames'));
        $this->assertFalse(Schema::hasTable('stock_opname_items'));
        $this->assertFalse(Schema::hasColumn('materials', 'purchase_unit'));
        $this->assertFalse(Schema::hasColumn('materials', 'conversion_factor'));
        $this->assertFalse(Schema::hasColumn('purchases', 'supplier_id'));
        $this->assertFalse(Schema::hasColumn('purchases', 'voided_by'));
        $this->assertFalse(Schema::hasColumn('purchase_items', 'conversion_factor'));

        foreach (self::BATCH3_MIGRATIONS as $file) {
            $this->migration($file)->up();
        }
        $this->migration('2026_12_15_000007_add_deadline_and_outsource_columns_to_orders_table.php')->up();

        foreach (self::BATCH3_MIGRATIONS as $file) {
            foreach ($this->tablesFor($file) as $table) {
                $this->assertTrue(Schema::hasTable($table), "Expected table {$table} to be recreated.");
            }
        }

        $this->assertTrue(Schema::hasIndex('suppliers', 'suppliers_code_unique'));
        $this->assertTrue(Schema::hasColumns('purchases', ['supplier_id', 'voided_by']));
        $this->assertTrue(Schema::hasColumns('purchase_items', ['conversion_factor', 'returned_quantity']));
        $this->assertTrue(Schema::hasColumns('materials', ['purchase_unit', 'conversion_factor']));
    }

    private function rollbackBatch3Migrations(): void
    {
        // Batch 5 adds orders.outsource_supplier_id referencing suppliers; it
        // must be removed before suppliers can be dropped on PostgreSQL.
        $this->migration('2026_12_15_000007_add_deadline_and_outsource_columns_to_orders_table.php')->down();

        foreach (array_reverse(self::BATCH3_MIGRATIONS) as $file) {
            $this->migration($file)->down();
        }
    }

    private function migration(string $file): Migration
    {
        $path = database_path('migrations/'.$file);
        $this->assertFileExists($path);

        return require $path;
    }

    /** @return list<string> */
    private function tablesFor(string $file): array
    {
        return match ($file) {
            self::BATCH3_MIGRATIONS[0] => ['suppliers'],
            self::BATCH3_MIGRATIONS[1] => ['materials'],
            self::BATCH3_MIGRATIONS[2] => ['purchases', 'purchase_items'],
            self::BATCH3_MIGRATIONS[3] => ['purchase_payments', 'purchase_returns', 'purchase_return_items'],
            self::BATCH3_MIGRATIONS[4] => ['stock_transfers', 'stock_transfer_items'],
            self::BATCH3_MIGRATIONS[5] => ['stock_opnames', 'stock_opname_items'],
        };
    }
}
