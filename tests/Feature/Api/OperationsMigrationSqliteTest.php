<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Runs migration 000003 outside a transaction, the way `php artisan migrate` does.
 * SQLite then honours PRAGMA foreign_keys = 0, so the invoices rebuild must not
 * duplicate children that were never cascaded. RefreshDatabase's transaction hides
 * that path, so this class deliberately does not use it.
 *
 * Skipped on PostgreSQL, where tables alter in place and the fixtures would
 * persist without a transaction to roll them back.
 */
class OperationsMigrationSqliteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite PRAGMA foreign-key table rebuild behavior is SQLite-only.');
        }
    }

    public function test_invoice_rebuild_outside_a_transaction_preserves_children(): void
    {
        Artisan::call('migrate');

        $migration = require database_path(
            'migrations/2026_11_30_000003_add_cancellation_and_follow_up_to_invoices_table.php'
        );

        // Roll the new columns back so the fixtures match a legacy install and up() rebuilds with data present.
        $migration->down();

        $branch = Branch::create(['name' => 'Migration Branch']);
        $customer = Customer::create(['name' => 'Migration Customer']);

        $invoice = Invoice::create([
            'invoice_number' => 'INV-MIGRATION-1',
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'status' => 1,
            'pickup_status' => 0,
        ]);

        $order = Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'migration-job.pdf',
            'ordered_at' => now()->toDateString(),
            'status' => 1,
            'pickup_status' => 0,
        ]);

        $paymentId = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $paymentId,
            'branch_id' => $branch->id,
            'invoice_id' => $invoice->id,
            'amount' => 10000,
            'payment_method' => 'Cash',
            'type' => 'down_payment',
            'cashier_name' => 'Kasir',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $statusLogId = (string) Str::uuid();
        DB::table('order_status_logs')->insert([
            'id' => $statusLogId,
            'order_id' => $order->id,
            'status' => 1,
            'user_name' => 'Produksi',
            'notes' => 'Mulai dikerjakan',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $categoryId = (string) Str::uuid();
        DB::table('product_categories')->insert([
            'id' => $categoryId,
            'name' => 'Migration Category',
            'calculation_archetype' => 'per_piece',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $materialId = (string) Str::uuid();
        DB::table('materials')->insert([
            'id' => $materialId,
            'product_category_id' => $categoryId,
            'name' => 'Migration Material',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $wastedId = (string) Str::uuid();
        DB::table('wasted_materials')->insert([
            'id' => $wastedId,
            'branch_id' => $branch->id,
            'logged_at' => now(),
            'material_id' => $materialId,
            'order_id' => $order->id,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(0, DB::transactionLevel());

        $migration->up();

        $this->assertSame(1, DB::table('invoices')->where('id', $invoice->id)->count());
        $this->assertSame(1, DB::table('orders')->where('id', $order->id)->count());
        $this->assertSame(1, DB::table('payments')->where('id', $paymentId)->count());
        $this->assertSame(1, DB::table('order_status_logs')->where('id', $statusLogId)->count());
        $this->assertSame(
            $order->id,
            DB::table('wasted_materials')->where('id', $wastedId)->value('order_id')
        );
    }
}
