<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Material;
use App\Models\ProductCategory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventorySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchases_table_has_the_required_columns(): void
    {
        $this->assertTrue(Schema::hasTable('purchases'));
        $this->assertTrue(Schema::hasColumns('purchases', [
            'id',
            'branch_id',
            'user_id',
            'purchased_at',
            'supplier',
            'total_amount',
            'notes',
            'idempotency_key',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_purchases_branch_and_idempotency_key_are_unique_together(): void
    {
        $indexes = collect(Schema::getIndexes('purchases'));

        $unique = $indexes->first(fn (array $index): bool => $index['unique']
            && $index['columns'] === ['branch_id', 'idempotency_key']);

        $this->assertNotNull($unique, 'Expected a unique index on (branch_id, idempotency_key).');
    }

    public function test_purchase_items_table_has_the_required_columns(): void
    {
        $this->assertTrue(Schema::hasTable('purchase_items'));
        $this->assertTrue(Schema::hasColumns('purchase_items', [
            'id',
            'purchase_id',
            'material_id',
            'quantity',
            'unit_cost',
            'subtotal',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_purchase_items_cascade_with_their_purchase(): void
    {
        $foreignKeys = collect(Schema::getForeignKeys('purchase_items'));

        $purchaseKey = $foreignKeys->first(fn (array $foreign): bool => $foreign['columns'] === ['purchase_id']);

        $this->assertNotNull($purchaseKey);
        $this->assertSame('purchases', $purchaseKey['foreign_table']);
        $this->assertSame('cascade', strtolower((string) $purchaseKey['on_delete']));
    }

    public function test_materials_table_has_a_unit_column_defaulting_to_pcs(): void
    {
        $this->assertTrue(Schema::hasColumn('materials', 'unit'));

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);

        $materialId = (string) Str::uuid();

        DB::table('materials')->insert([
            'id' => $materialId,
            'product_category_id' => $category->id,
            'name' => 'Unitless Material',
            'cost' => 0,
            'price' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame('pcs', DB::table('materials')->where('id', $materialId)->value('unit'));
    }

    public function test_machine_and_pricing_matrix_tables_are_dropped(): void
    {
        $this->assertFalse(Schema::hasTable('machines'));
        $this->assertFalse(Schema::hasTable('machine_pricing'));
        $this->assertFalse(Schema::hasTable('pricing'));
        $this->assertFalse(Schema::hasTable('attribute_pricing'));
        $this->assertTrue(Schema::hasTable('product_quantity_discounts'));
    }

    public function test_wasted_materials_has_no_machine_column_but_keeps_order_link(): void
    {
        $this->assertTrue(Schema::hasTable('wasted_materials'));
        $this->assertTrue(Schema::hasColumn('wasted_materials', 'order_id'));
        $this->assertFalse(Schema::hasColumn('wasted_materials', 'machine_id'));
    }

    public function test_stock_ledgers_has_traceability_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('stock_ledgers', [
            'type',
            'reason',
            'user_id',
            'reference_type',
            'reference_id',
        ]));
    }

    public function test_stock_ledgers_reference_columns_are_indexed_together(): void
    {
        $indexes = collect(Schema::getIndexes('stock_ledgers'));

        $composite = $indexes->first(fn (array $index): bool => $index['columns'] === ['reference_type', 'reference_id']);

        $this->assertNotNull($composite, 'Expected an index on (reference_type, reference_id).');
    }

    public function test_batch3_tables_and_columns_exist(): void
    {
        $tables = [
            'suppliers' => [
                'id',
                'name',
                'code',
                'phone',
                'email',
                'address',
                'payment_terms_days',
                'notes',
                'is_active',
                'created_at',
                'updated_at',
                'deleted_at',
            ],
            'purchase_payments' => [
                'id',
                'purchase_id',
                'branch_id',
                'user_id',
                'amount',
                'payment_method',
                'paid_at',
                'reference_number',
                'notes',
                'created_at',
                'updated_at',
            ],
            'purchase_returns' => [
                'id',
                'purchase_id',
                'branch_id',
                'user_id',
                'returned_at',
                'total_amount',
                'reason',
                'notes',
                'created_at',
                'updated_at',
            ],
            'purchase_return_items' => [
                'id',
                'purchase_return_id',
                'purchase_item_id',
                'material_id',
                'quantity',
                'unit_cost',
                'subtotal',
                'created_at',
                'updated_at',
            ],
            'stock_transfers' => [
                'id',
                'transfer_number',
                'source_branch_id',
                'destination_branch_id',
                'status',
                'created_by',
                'received_by',
                'cancelled_by',
                'sent_at',
                'received_at',
                'cancelled_at',
                'notes',
                'cancel_reason',
                'created_at',
                'updated_at',
            ],
            'stock_transfer_items' => [
                'id',
                'stock_transfer_id',
                'material_id',
                'quantity',
                'unit_cost',
                'created_at',
                'updated_at',
            ],
            'stock_opnames' => [
                'id',
                'opname_number',
                'branch_id',
                'status',
                'created_by',
                'finalized_by',
                'finalized_at',
                'notes',
                'total_variance_value',
                'created_at',
                'updated_at',
            ],
            'stock_opname_items' => [
                'id',
                'stock_opname_id',
                'material_id',
                'system_quantity',
                'physical_quantity',
                'variance_quantity',
                'unit_cost',
                'variance_value',
                'notes',
                'created_at',
                'updated_at',
            ],
        ];

        foreach ($tables as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), "Expected table {$table} to exist.");
            $this->assertTrue(Schema::hasColumns($table, $columns), "Expected table {$table} to have all batch 3 columns.");
        }

        $this->assertTrue(Schema::hasIndex('purchase_payments', ['purchase_id', 'paid_at']));
        $this->assertTrue(Schema::hasIndex('stock_transfers', ['source_branch_id']));
        $this->assertTrue(Schema::hasIndex('stock_transfers', ['destination_branch_id']));
        $this->assertTrue(Schema::hasIndex('stock_transfers', ['status']));
        $this->assertTrue(Schema::hasIndex('stock_opnames', ['branch_id']));
        $this->assertTrue(Schema::hasIndex('stock_opnames', ['status']));
        $this->assertTrue(Schema::hasIndex('stock_opname_items', ['stock_opname_id', 'material_id'], 'unique'));
    }

    public function test_suppliers_code_partial_unique_index_exists(): void
    {
        $indexes = collect(Schema::getIndexes('suppliers'));

        $unique = $indexes->first(fn (array $index): bool => $index['unique']
            && $index['columns'] === ['code']);

        $this->assertNotNull($unique, 'Expected a unique index on suppliers.code.');
        $this->assertSame('suppliers_code_unique', $unique['name']);

        $now = now()->toDateTimeString();

        DB::table('suppliers')->insert([
            'id' => (string) Str::uuid(),
            'name' => 'Active Supplier',
            'code' => 'SUP-001',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $duplicateId = (string) Str::uuid();
            DB::transaction(static function () use ($now, $duplicateId): void {
                DB::table('suppliers')->insert([
                    'id' => $duplicateId,
                    'name' => 'Duplicate Active Supplier',
                    'code' => 'SUP-001',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
            $this->fail('Expected a duplicate active supplier code to violate the partial unique index.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('suppliers')->where('code', 'SUP-001')->count());
        }

        DB::table('suppliers')->insert([
            'id' => (string) Str::uuid(),
            'name' => 'Deleted Supplier',
            'code' => 'SUP-001',
            'is_active' => true,
            'deleted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->assertSame(2, DB::table('suppliers')->where('code', 'SUP-001')->count());
    }

    public function test_materials_and_purchase_tables_have_conversion_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('materials', ['purchase_unit', 'conversion_factor']));

        $materialColumns = collect(Schema::getColumns('materials'))->keyBy('name');
        $this->assertTrue($materialColumns['purchase_unit']['nullable']);
        $this->assertFalse($materialColumns['conversion_factor']['nullable']);
        $this->assertEqualsWithDelta(
            1.0,
            (float) trim(explode('::', (string) $materialColumns['conversion_factor']['default'], 2)[0], "'\""),
            0.0001
        );

        $this->assertTrue(Schema::hasColumns('purchases', [
            'supplier_id',
            'invoice_number',
            'payment_method',
            'payment_status',
            'paid_amount',
            'returned_amount',
            'due_date',
            'voided_at',
            'voided_by',
            'void_reason',
        ]));

        $this->assertTrue(Schema::hasColumns('purchase_items', [
            'purchase_unit',
            'purchase_quantity',
            'purchase_unit_cost',
            'conversion_factor',
            'previous_branch_cost',
            'returned_quantity',
        ]));

        $category = ProductCategory::create([
            'name' => 'Batch 3 Materials',
            'calculation_archetype' => 'surface_area',
        ]);

        $material = Material::create([
            'name' => 'Conversion Default Material',
            'product_category_id' => $category->id,
            'cost' => 0,
            'price' => 0,
        ]);

        $this->assertSame('1.0000', $material->conversion_factor);
        $this->assertNull($material->purchase_unit);
    }

    public function test_batch3_foreign_keys_use_expected_delete_behaviors(): void
    {
        $assertForeignKey = function (string $table, string $column, string $foreignTable, string $onDelete): void {
            $foreignKey = collect(Schema::getForeignKeys($table))
                ->first(fn (array $foreign): bool => $foreign['columns'] === [$column]);

            $this->assertNotNull($foreignKey, "Expected foreign key {$table}.{$column} to exist.");
            $this->assertSame($foreignTable, $foreignKey['foreign_table']);
            $this->assertSame($onDelete, strtolower((string) $foreignKey['on_delete']), "{$table}.{$column}");
        };

        $assertForeignKey('purchases', 'supplier_id', 'suppliers', 'set null');
        $assertForeignKey('purchases', 'voided_by', 'users', 'set null');

        $assertForeignKey('purchase_payments', 'purchase_id', 'purchases', 'cascade');
        $assertForeignKey('purchase_payments', 'branch_id', 'branches', 'restrict');
        $assertForeignKey('purchase_payments', 'user_id', 'users', 'set null');

        $assertForeignKey('purchase_returns', 'purchase_id', 'purchases', 'cascade');
        $assertForeignKey('purchase_returns', 'branch_id', 'branches', 'restrict');
        $assertForeignKey('purchase_returns', 'user_id', 'users', 'set null');

        $assertForeignKey('purchase_return_items', 'purchase_return_id', 'purchase_returns', 'cascade');
        $assertForeignKey('purchase_return_items', 'purchase_item_id', 'purchase_items', 'restrict');
        $assertForeignKey('purchase_return_items', 'material_id', 'materials', 'restrict');

        $assertForeignKey('stock_transfers', 'source_branch_id', 'branches', 'restrict');
        $assertForeignKey('stock_transfers', 'destination_branch_id', 'branches', 'restrict');
        $assertForeignKey('stock_transfers', 'created_by', 'users', 'set null');
        $assertForeignKey('stock_transfers', 'received_by', 'users', 'set null');
        $assertForeignKey('stock_transfers', 'cancelled_by', 'users', 'set null');

        $assertForeignKey('stock_transfer_items', 'stock_transfer_id', 'stock_transfers', 'cascade');
        $assertForeignKey('stock_transfer_items', 'material_id', 'materials', 'restrict');

        $assertForeignKey('stock_opnames', 'branch_id', 'branches', 'restrict');
        $assertForeignKey('stock_opnames', 'created_by', 'users', 'set null');
        $assertForeignKey('stock_opnames', 'finalized_by', 'users', 'set null');

        $assertForeignKey('stock_opname_items', 'stock_opname_id', 'stock_opnames', 'cascade');
        $assertForeignKey('stock_opname_items', 'material_id', 'materials', 'restrict');
    }
}
