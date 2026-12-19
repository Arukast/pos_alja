<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationsBackfillTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{products: object, orders: object, invoices: object, priority: object, priority_compress: object}
     */
    private function migrations(): array
    {
        return [
            'products' => require database_path(
                'migrations/2026_11_30_000001_add_requires_design_to_products_table.php'
            ),
            'orders' => require database_path(
                'migrations/2026_11_30_000002_add_design_and_priority_to_orders_table.php'
            ),
            'invoices' => require database_path(
                'migrations/2026_11_30_000003_add_cancellation_and_follow_up_to_invoices_table.php'
            ),
            'priority' => require database_path(
                'migrations/2026_12_01_000001_normalize_order_priority_scale.php'
            ),
            'priority_compress' => require database_path(
                'migrations/2026_12_01_000002_compress_order_priority_scale.php'
            ),
        ];
    }

    public function test_migrations_backfill_design_and_cancellation_columns(): void
    {
        $migrations = $this->migrations();

        $migrations['priority']->down();
        $migrations['invoices']->down();
        $migrations['orders']->down();
        $migrations['products']->down();

        $this->assertFalse(Schema::hasColumn('products', 'requires_design'));
        $this->assertFalse(Schema::hasColumn('orders', 'design_status'));
        $this->assertFalse(Schema::hasColumn('invoices', 'follow_up'));

        $branch = Branch::create(['name' => 'Backfill Branch']);
        $customer = Customer::create(['name' => 'Backfill Customer']);

        $productId = (string) Str::uuid();
        DB::table('products')->insert([
            'id' => $productId,
            'branch_id' => $branch->id,
            'name' => 'Legacy Product',
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);

        $invoiceId = (string) Str::uuid();
        DB::table('invoices')->insert([
            'id' => $invoiceId,
            'invoice_number' => 'INV-BACKFILL-1',
            'created_date' => '2026-11-01 08:00:00',
            'customer_id' => $customer->id,
            'status' => 1,
            'pickup_status' => 0,
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);

        $orderIds = [];
        foreach ([0, 1, 2, 3] as $status) {
            $orderId = (string) Str::uuid();
            $orderIds[$status] = $orderId;
            DB::table('orders')->insert([
                'id' => $orderId,
                'invoice_id' => $invoiceId,
                'ordered_at' => '2026-11-01 09:00:00',
                'status' => $status,
                'created_at' => '2026-11-01 09:00:00',
                'updated_at' => '2026-11-02 10:0'.$status.':00',
            ]);
        }

        $paymentId = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $paymentId,
            'branch_id' => $branch->id,
            'invoice_id' => $invoiceId,
            'amount' => 10000,
            'payment_method' => 'Cash',
            'type' => 'down_payment',
            'cashier_name' => 'Kasir',
            'created_at' => '2026-11-01 09:30:00',
            'updated_at' => '2026-11-01 09:30:00',
        ]);

        $statusLogId = (string) Str::uuid();
        DB::table('order_status_logs')->insert([
            'id' => $statusLogId,
            'order_id' => $orderIds[1],
            'status' => 1,
            'user_name' => 'Produksi',
            'notes' => 'Mulai dikerjakan',
            'created_at' => '2026-11-02 11:00:00',
            'updated_at' => '2026-11-02 11:00:00',
        ]);

        $categoryId = (string) Str::uuid();
        DB::table('product_categories')->insert([
            'id' => $categoryId,
            'name' => 'Backfill Category',
            'calculation_archetype' => 'per_piece',
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);

        $materialId = (string) Str::uuid();
        DB::table('materials')->insert([
            'id' => $materialId,
            'product_category_id' => $categoryId,
            'name' => 'Backfill Material',
            'created_at' => '2026-11-01 08:00:00',
            'updated_at' => '2026-11-01 08:00:00',
        ]);

        $wastedId = (string) Str::uuid();
        DB::table('wasted_materials')->insert([
            'id' => $wastedId,
            'branch_id' => $branch->id,
            'logged_at' => '2026-11-02 11:30:00',
            'material_id' => $materialId,
            'order_id' => $orderIds[1],
            'quantity' => 1,
            'created_at' => '2026-11-02 11:30:00',
            'updated_at' => '2026-11-02 11:30:00',
        ]);

        $migrations['products']->up();
        $migrations['orders']->up();
        $migrations['invoices']->up();
        $migrations['priority']->up();

        // The invoices foreign key rebuild must not cascade-delete its children.
        $this->assertSame(4, DB::table('orders')->count());
        $this->assertSame(1, DB::table('payments')->where('id', $paymentId)->count());
        $this->assertSame(1, DB::table('order_status_logs')->where('id', $statusLogId)->count());
        $this->assertSame(
            $orderIds[1],
            DB::table('wasted_materials')->where('id', $wastedId)->value('order_id')
        );

        $product = DB::table('products')->where('id', $productId)->first();
        $this->assertSame(1, (int) $product->requires_design);

        foreach ([1, 2, 3] as $status) {
            $order = DB::table('orders')->where('id', $orderIds[$status])->first();
            $this->assertSame(1, (int) $order->requires_design, "status {$status} requires_design");
            $this->assertSame(2, (int) $order->design_status, "status {$status} design_status");
            $this->assertTrue(
                Carbon::parse('2026-11-02 10:0'.$status.':00')->equalTo(Carbon::parse((string) $order->design_approved_at)),
                "status {$status} design_approved_at"
            );
            $this->assertSame(1, (int) $order->priority);
        }

        $pending = DB::table('orders')->where('id', $orderIds[0])->first();
        $this->assertSame(1, (int) $pending->requires_design);
        $this->assertSame(0, (int) $pending->design_status);
        $this->assertNull($pending->design_approved_at);
        $this->assertSame(1, (int) $pending->priority);

        $invoice = DB::table('invoices')->where('id', $invoiceId)->first();
        $this->assertSame(1, (int) $invoice->status);
        $this->assertSame(0, (int) $invoice->pickup_status);
        $this->assertNull($invoice->pickup_date);
        $this->assertSame(0, (int) $invoice->follow_up);
        $this->assertNull($invoice->cancelled_at);
        $this->assertNull($invoice->cancelled_by);
        $this->assertNull($invoice->cancel_reason);
        $this->assertNull($invoice->follow_up_note);
    }

    public function test_priority_scale_migration_maps_zero_to_one_and_rolls_back_default_only(): void
    {
        $migration = $this->migrations()['priority'];
        $migration->down();

        Branch::create(['name' => 'Priority Scale Branch']);
        $customer = Customer::create(['name' => 'Priority Scale Customer']);
        $invoiceId = (string) Str::uuid();

        DB::table('invoices')->insert([
            'id' => $invoiceId,
            'invoice_number' => 'INV-PRIORITY-SCALE',
            'created_date' => '2026-12-01 08:00:00',
            'customer_id' => $customer->id,
            'status' => 1,
            'pickup_status' => 0,
            'created_at' => '2026-12-01 08:00:00',
            'updated_at' => '2026-12-01 08:00:00',
        ]);

        $insertOrder = function (?int $priority = null) use ($invoiceId): string {
            $id = (string) Str::uuid();
            $row = [
                'id' => $id,
                'invoice_id' => $invoiceId,
                'ordered_at' => '2026-12-01 09:00:00',
                'status' => 0,
                'created_at' => '2026-12-01 09:00:00',
                'updated_at' => '2026-12-01 09:00:00',
            ];

            if ($priority !== null) {
                $row['priority'] = $priority;
            }

            DB::table('orders')->insert($row);

            return $id;
        };

        $legacyId = $insertOrder(0);
        $highId = $insertOrder(5);

        $migration->up();

        $this->assertSame(1, (int) DB::table('orders')->where('id', $legacyId)->value('priority'));
        $this->assertSame(5, (int) DB::table('orders')->where('id', $highId)->value('priority'));

        $defaultId = $insertOrder();
        $this->assertSame(1, (int) DB::table('orders')->where('id', $defaultId)->value('priority'));

        $migration->down();

        $rolledBackId = $insertOrder();
        $this->assertSame(0, (int) DB::table('orders')->where('id', $rolledBackId)->value('priority'));
        $this->assertSame(1, (int) DB::table('orders')->where('id', $legacyId)->value('priority'));
    }

    public function test_compress_priority_migration_remaps_legacy_values_and_down_spreads_lossily(): void
    {
        $migrations = $this->migrations();

        $migrations['priority']->down();
        $migrations['priority']->up();

        $branch = Branch::create(['name' => 'Priority Compress Branch']);
        $customer = Customer::create(['name' => 'Priority Compress Customer']);
        $invoiceId = (string) Str::uuid();

        DB::table('invoices')->insert([
            'id' => $invoiceId,
            'invoice_number' => 'INV-PRIORITY-COMPRESS',
            'created_date' => '2026-12-01 08:00:00',
            'customer_id' => $customer->id,
            'status' => 1,
            'pickup_status' => 0,
            'created_at' => '2026-12-01 08:00:00',
            'updated_at' => '2026-12-01 08:00:00',
        ]);

        $insertOrder = function (?int $priority) use ($invoiceId): string {
            $id = (string) Str::uuid();
            $row = [
                'id' => $id,
                'invoice_id' => $invoiceId,
                'ordered_at' => '2026-12-01 09:00:00',
                'status' => 0,
                'created_at' => '2026-12-01 09:00:00',
                'updated_at' => '2026-12-01 09:00:00',
            ];

            if ($priority !== null) {
                $row['priority'] = $priority;
            }

            DB::table('orders')->insert($row);

            return $id;
        };

        $orderIds = [];
        foreach ([0, 1, 2, 3, 4, 5] as $priority) {
            $orderIds[$priority] = $insertOrder($priority);
        }

        $statusLogId = (string) Str::uuid();
        DB::table('order_status_logs')->insert([
            'id' => $statusLogId,
            'order_id' => $orderIds[1],
            'status' => 1,
            'user_name' => 'Produksi',
            'notes' => 'Mulai dikerjakan',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ]);

        $categoryId = (string) Str::uuid();
        DB::table('product_categories')->insert([
            'id' => $categoryId,
            'name' => 'Compress Category',
            'calculation_archetype' => 'per_piece',
            'created_at' => '2026-12-01 08:00:00',
            'updated_at' => '2026-12-01 08:00:00',
        ]);

        $materialId = (string) Str::uuid();
        DB::table('materials')->insert([
            'id' => $materialId,
            'product_category_id' => $categoryId,
            'name' => 'Compress Material',
            'created_at' => '2026-12-01 08:00:00',
            'updated_at' => '2026-12-01 08:00:00',
        ]);

        $wastedId = (string) Str::uuid();
        DB::table('wasted_materials')->insert([
            'id' => $wastedId,
            'branch_id' => $branch->id,
            'logged_at' => '2026-12-01 10:30:00',
            'material_id' => $materialId,
            'order_id' => $orderIds[1],
            'quantity' => 1,
            'created_at' => '2026-12-01 10:30:00',
            'updated_at' => '2026-12-01 10:30:00',
        ]);

        $migrations['priority_compress']->up();

        $priorities = static function (array $ids): array {
            return array_map(
                static fn (string $id): int => (int) DB::table('orders')->where('id', $id)->value('priority'),
                $ids
            );
        };

        $this->assertSame(
            [1, 1, 1, 2, 3, 3],
            $priorities(array_values($orderIds)),
            'legacy 0..5 compress to 1,1,1,2,3,3'
        );

        $defaultId = $insertOrder(null);
        $this->assertSame(
            1,
            (int) DB::table('orders')->where('id', $defaultId)->value('priority'),
            'schema default stays 1'
        );

        $this->assertSame(1, DB::table('order_status_logs')->where('id', $statusLogId)->count());
        $this->assertSame(
            $orderIds[1],
            DB::table('wasted_materials')->where('id', $wastedId)->value('order_id')
        );

        $migrations['priority_compress']->down();

        $spread = $priorities(array_values($orderIds));
        $this->assertSame([3, 3, 3, 4, 5, 5], $spread, 'down spreads lossily to 3,4,5');
        $this->assertSame([3, 4, 5], array_values(array_unique($spread)));
    }

    public function test_models_expose_the_new_attributes(): void
    {
        $this->assertContains('requires_design', (new Product)->getFillable());
        $this->assertSame('boolean', (new Product)->getCasts()['requires_design']);

        $order = new Order;
        foreach (['requires_design', 'design_status', 'design_approved_at', 'priority'] as $column) {
            $this->assertContains($column, $order->getFillable(), $column);
        }
        $this->assertSame('boolean', $order->getCasts()['requires_design']);
        $this->assertSame('integer', $order->getCasts()['design_status']);
        $this->assertSame('integer', $order->getCasts()['priority']);
        $this->assertSame('datetime', $order->getCasts()['design_approved_at']);

        $invoice = new Invoice;
        foreach (['cancelled_at', 'cancelled_by', 'cancel_reason', 'follow_up', 'follow_up_note'] as $column) {
            $this->assertContains($column, $invoice->getFillable(), $column);
        }
        $this->assertSame('boolean', $invoice->getCasts()['follow_up']);
        $this->assertSame('datetime', $invoice->getCasts()['cancelled_at']);
    }
}
