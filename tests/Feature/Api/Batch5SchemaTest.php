<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Order;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class Batch5SchemaTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    public function test_batch_five_tables_columns_indexes_and_nullability_exist(): void
    {
        $this->assertTrue(Schema::hasTable('invoice_refunds'));
        $this->assertTrue(Schema::hasTable('cashier_shifts'));

        $this->assertTrue(Schema::hasColumns('orders', [
            'deadline',
            'is_outsourced',
            'outsource_status',
            'outsource_supplier_id',
            'outsource_vendor_name',
            'outsource_cost',
            'outsource_original_cost',
            'outsource_sent_at',
            'outsource_received_at',
            'outsource_notes',
        ]));

        $this->assertTrue(Schema::hasColumns('invoices', [
            'cancel_fault',
            'forfeited_amount',
            'refunded_amount',
            'delivery_method',
            'delivery_fee',
            'delivery_address',
            'delivery_courier',
            'delivery_tracking_number',
        ]));

        $this->assertTrue(Schema::hasColumns('invoice_refunds', [
            'id',
            'invoice_id',
            'branch_id',
            'user_id',
            'amount',
            'refund_method',
            'refunded_at',
            'reason',
            'notes',
            'created_at',
            'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('cashier_shifts', [
            'id',
            'branch_id',
            'cashier_id',
            'closed_by',
            'status',
            'opened_at',
            'closed_at',
            'opening_cash',
            'cash_payments_total',
            'transfer_payments_total',
            'qris_payments_total',
            'cash_expenses_total',
            'cash_refunds_total',
            'expected_cash',
            'counted_cash',
            'variance',
            'notes',
            'created_at',
            'updated_at',
        ]));

        $orderColumns = collect(Schema::getColumns('orders'))->keyBy('name');
        $this->assertTrue((bool) $orderColumns->get('deadline')['nullable']);
        $this->assertFalse((bool) $orderColumns->get('is_outsourced')['nullable']);
        $this->assertTrue((bool) $orderColumns->get('outsource_status')['nullable']);
        $this->assertTrue((bool) $orderColumns->get('outsource_supplier_id')['nullable']);
        $this->assertTrue((bool) $orderColumns->get('outsource_vendor_name')['nullable']);
        $this->assertTrue((bool) $orderColumns->get('outsource_cost')['nullable']);
        $this->assertTrue((bool) $orderColumns->get('outsource_original_cost')['nullable']);
        $this->assertTrue((bool) $orderColumns->get('outsource_sent_at')['nullable']);
        $this->assertTrue((bool) $orderColumns->get('outsource_received_at')['nullable']);
        $this->assertTrue((bool) $orderColumns->get('outsource_notes')['nullable']);

        $invoiceColumns = collect(Schema::getColumns('invoices'))->keyBy('name');
        $this->assertTrue((bool) $invoiceColumns->get('cancel_fault')['nullable']);
        $this->assertFalse((bool) $invoiceColumns->get('forfeited_amount')['nullable']);
        $this->assertFalse((bool) $invoiceColumns->get('refunded_amount')['nullable']);
        $this->assertFalse((bool) $invoiceColumns->get('delivery_method')['nullable']);
        $this->assertFalse((bool) $invoiceColumns->get('delivery_fee')['nullable']);
        $this->assertTrue((bool) $invoiceColumns->get('delivery_address')['nullable']);
        $this->assertTrue((bool) $invoiceColumns->get('delivery_courier')['nullable']);
        $this->assertTrue((bool) $invoiceColumns->get('delivery_tracking_number')['nullable']);

        $this->assertTrue(Schema::hasIndex('orders', 'orders_is_outsourced_index'));
        $this->assertTrue(Schema::hasIndex('invoice_refunds', 'invoice_refunds_branch_id_refunded_at_index'));
        $this->assertTrue(Schema::hasIndex('invoice_refunds', 'invoice_refunds_invoice_id_index'));
        $this->assertTrue(Schema::hasIndex('cashier_shifts', 'cashier_shifts_branch_id_status_opened_at_index'));
    }

    public function test_order_fills_outsource_fields_with_casts_and_relation(): void
    {
        $branch = $this->branch('Cabang Order');
        $customer = Customer::create(['name' => 'Pelanggan Order']);
        $invoice = $this->invoice($branch->id, $customer->id, 'INV-SCHEMA-ORDER');
        $supplier = Supplier::create(['name' => 'Vendor Makloon']);

        $defaultOrder = Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'default.pdf',
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
        ]);
        $defaultOrder->refresh();

        $this->assertFalse($defaultOrder->is_outsourced);
        $this->assertNull($defaultOrder->deadline);
        $this->assertNull($defaultOrder->outsource_status);
        $this->assertNull($defaultOrder->outsource_supplier_id);
        $this->assertNull($defaultOrder->outsource_vendor_name);
        $this->assertNull($defaultOrder->outsource_cost);
        $this->assertNull($defaultOrder->outsource_original_cost);
        $this->assertNull($defaultOrder->outsource_sent_at);
        $this->assertNull($defaultOrder->outsource_received_at);
        $this->assertNull($defaultOrder->outsource_notes);

        $sentAt = Carbon::parse('2026-12-15 09:30:00');

        $order = Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'outsource.pdf',
            'ordered_at' => now()->toDateString(),
            'status' => 1,
            'pickup_status' => 0,
            'deadline' => '2026-12-20',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
            'outsource_supplier_id' => $supplier->id,
            'outsource_vendor_name' => 'Vendor Makloon',
            'outsource_cost' => '150000.50',
            'outsource_original_cost' => '100000.00',
            'outsource_sent_at' => $sentAt,
            'outsource_notes' => 'Dikirim ke vendor',
        ]);
        $order->refresh();

        $this->assertSame('2026-12-20', $order->deadline);
        $this->assertTrue($order->is_outsourced);
        $this->assertSame('at_vendor', $order->outsource_status);
        $this->assertSame($supplier->id, $order->outsource_supplier_id);
        $this->assertSame('Vendor Makloon', $order->outsource_vendor_name);
        $this->assertSame('150000.50', $order->outsource_cost);
        $this->assertSame('100000.00', $order->outsource_original_cost);
        $this->assertInstanceOf(Carbon::class, $order->outsource_sent_at);
        $this->assertTrue($order->outsource_sent_at->equalTo($sentAt));
        $this->assertNull($order->outsource_received_at);
        $this->assertSame('Dikirim ke vendor', $order->outsource_notes);
        $this->assertTrue($order->outsourceSupplier?->is($supplier));

        DB::table('orders')->where('id', $order->id)->update(['deadline' => '2026-12-20 00:00:00']);
        $order->refresh();
        $this->assertSame('2026-12-20', $order->deadline);

        $order->update(['deadline' => null]);
        $order->refresh();
        $this->assertNull($order->deadline);
    }

    public function test_invoice_cancel_delivery_defaults_and_refund_relation(): void
    {
        $branch = $this->branch('Cabang Invoice');
        $cashier = $this->user('cashier', $branch);
        $customer = Customer::create(['name' => 'Pelanggan Invoice']);
        $invoice = $this->invoice($branch->id, $customer->id, 'INV-SCHEMA-REFUND');
        $invoice->refresh();

        $this->assertNull($invoice->cancel_fault);
        $this->assertSame('0.00', $invoice->forfeited_amount);
        $this->assertSame('0.00', $invoice->refunded_amount);
        $this->assertSame('pickup', $invoice->delivery_method);
        $this->assertSame('0.00', $invoice->delivery_fee);
        $this->assertNull($invoice->delivery_address);
        $this->assertNull($invoice->delivery_courier);
        $this->assertNull($invoice->delivery_tracking_number);

        $refundedAt = Carbon::parse('2026-12-15 11:15:00');
        $refund = InvoiceRefund::create([
            'invoice_id' => $invoice->id,
            'branch_id' => $branch->id,
            'user_id' => $cashier->id,
            'amount' => '125000.50',
            'refund_method' => 'Cash',
            'refunded_at' => $refundedAt,
            'reason' => 'Kesalahan cetak',
            'notes' => 'Refund penuh',
        ]);
        $refund->refresh();

        $this->assertTrue(Str::isUuid($refund->id));
        $this->assertSame($invoice->id, $refund->invoice_id);
        $this->assertSame($branch->id, $refund->branch_id);
        $this->assertSame($cashier->id, $refund->user_id);
        $this->assertSame('125000.50', $refund->amount);
        $this->assertSame('Cash', $refund->refund_method);
        $this->assertInstanceOf(Carbon::class, $refund->refunded_at);
        $this->assertTrue($refund->refunded_at->equalTo($refundedAt));
        $this->assertSame('Kesalahan cetak', $refund->reason);
        $this->assertSame('Refund penuh', $refund->notes);
        $this->assertTrue($refund->invoice?->is($invoice));
        $this->assertTrue($refund->user?->is($cashier));

        $invoice->load('refunds');
        $this->assertCount(1, $invoice->refunds);
        $this->assertTrue($invoice->refunds->first()?->is($refund));

        $invoice->update([
            'cancel_fault' => 'shop_fault',
            'forfeited_amount' => '0.00',
            'refunded_amount' => '125000.50',
            'delivery_method' => 'delivery',
            'delivery_fee' => '25000.00',
            'delivery_address' => 'Jl. Contoh No. 1',
            'delivery_courier' => 'JNE',
            'delivery_tracking_number' => 'JNE123456',
        ]);
        $invoice->refresh();

        $this->assertSame('shop_fault', $invoice->cancel_fault);
        $this->assertSame('0.00', $invoice->forfeited_amount);
        $this->assertSame('125000.50', $invoice->refunded_amount);
        $this->assertSame('delivery', $invoice->delivery_method);
        $this->assertSame('25000.00', $invoice->delivery_fee);
        $this->assertSame('Jl. Contoh No. 1', $invoice->delivery_address);
        $this->assertSame('JNE', $invoice->delivery_courier);
        $this->assertSame('JNE123456', $invoice->delivery_tracking_number);
    }

    public function test_cashier_shift_defaults_casts_and_relations(): void
    {
        $branch = $this->branch('Cabang Shift');
        $cashier = $this->user('cashier', $branch);
        $manager = $this->user('manager', $branch);
        $openedAt = Carbon::parse('2026-12-15 08:00:00');

        $shift = CashierShift::create([
            'branch_id' => $branch->id,
            'cashier_id' => $cashier->id,
            'opened_at' => $openedAt,
            'opening_cash' => '200000.00',
        ]);
        $shift->refresh();

        $this->assertTrue(Str::isUuid($shift->id));
        $this->assertSame('open', $shift->status);
        $this->assertInstanceOf(Carbon::class, $shift->opened_at);
        $this->assertTrue($shift->opened_at->equalTo($openedAt));
        $this->assertNull($shift->closed_at);
        $this->assertNull($shift->closed_by);
        $this->assertSame('200000.00', $shift->opening_cash);
        $this->assertSame('0.00', $shift->cash_payments_total);
        $this->assertSame('0.00', $shift->transfer_payments_total);
        $this->assertSame('0.00', $shift->qris_payments_total);
        $this->assertSame('0.00', $shift->cash_expenses_total);
        $this->assertSame('0.00', $shift->cash_refunds_total);
        $this->assertSame('0.00', $shift->expected_cash);
        $this->assertNull($shift->counted_cash);
        $this->assertNull($shift->variance);
        $this->assertNull($shift->notes);
        $this->assertTrue($shift->branch->is($branch));
        $this->assertTrue($shift->cashier->is($cashier));
        $this->assertNull($shift->closedByUser);

        $closedAt = Carbon::parse('2026-12-15 21:00:00');
        $shift->update([
            'status' => 'closed',
            'closed_at' => $closedAt,
            'closed_by' => $manager->id,
            'cash_payments_total' => '350000.00',
            'transfer_payments_total' => '100000.00',
            'qris_payments_total' => '50000.00',
            'cash_expenses_total' => '25000.00',
            'cash_refunds_total' => '10000.00',
            'expected_cash' => '515000.00',
            'counted_cash' => '515000.00',
            'variance' => '0.00',
            'notes' => 'Selesai',
        ]);
        $shift->refresh();

        $this->assertSame('closed', $shift->status);
        $this->assertInstanceOf(Carbon::class, $shift->closed_at);
        $this->assertTrue($shift->closed_at->equalTo($closedAt));
        $this->assertSame($manager->id, $shift->closed_by);
        $this->assertSame('350000.00', $shift->cash_payments_total);
        $this->assertSame('100000.00', $shift->transfer_payments_total);
        $this->assertSame('50000.00', $shift->qris_payments_total);
        $this->assertSame('25000.00', $shift->cash_expenses_total);
        $this->assertSame('10000.00', $shift->cash_refunds_total);
        $this->assertSame('515000.00', $shift->expected_cash);
        $this->assertSame('515000.00', $shift->counted_cash);
        $this->assertSame('0.00', $shift->variance);
        $this->assertSame('Selesai', $shift->notes);
        $this->assertTrue($shift->closedByUser?->is($manager));

        $deletedBranch = $this->branch('Cabang Terhapus');
        $deletedBranchShift = CashierShift::create([
            'branch_id' => $deletedBranch->id,
            'cashier_id' => $cashier->id,
            'opened_at' => $openedAt,
            'opening_cash' => '0.00',
        ]);
        $deletedBranch->delete();

        $resolved = CashierShift::query()->with('branch')->findOrFail($deletedBranchShift->id);
        $this->assertNotNull($resolved->branch);
        $this->assertSame($deletedBranch->id, $resolved->branch->id);
        $this->assertNotNull($resolved->branch->deleted_at);
    }

    public function test_batch_five_migrations_are_reversible(): void
    {
        $ordersMigration = require database_path('migrations/2026_12_15_000007_add_deadline_and_outsource_columns_to_orders_table.php');
        $invoicesMigration = require database_path('migrations/2026_12_15_000008_add_cancel_refund_and_delivery_columns_to_invoices_table.php');
        $refundsMigration = require database_path('migrations/2026_12_15_000009_create_invoice_refunds_table.php');
        $shiftsMigration = require database_path('migrations/2026_12_15_000010_create_cashier_shifts_table.php');

        $shiftsMigration->down();
        $this->assertFalse(Schema::hasTable('cashier_shifts'));
        $shiftsMigration->up();
        $this->assertTrue(Schema::hasTable('cashier_shifts'));

        $refundsMigration->down();
        $this->assertFalse(Schema::hasTable('invoice_refunds'));
        $refundsMigration->up();
        $this->assertTrue(Schema::hasTable('invoice_refunds'));

        $invoicesMigration->down();
        $this->assertFalse(Schema::hasColumns('invoices', [
            'cancel_fault',
            'forfeited_amount',
            'refunded_amount',
            'delivery_method',
            'delivery_fee',
            'delivery_address',
            'delivery_courier',
            'delivery_tracking_number',
        ]));
        $invoicesMigration->up();
        $this->assertTrue(Schema::hasColumns('invoices', [
            'cancel_fault',
            'forfeited_amount',
            'refunded_amount',
            'delivery_method',
            'delivery_fee',
            'delivery_address',
            'delivery_courier',
            'delivery_tracking_number',
        ]));

        $ordersMigration->down();
        $this->assertFalse(Schema::hasColumns('orders', [
            'deadline',
            'is_outsourced',
            'outsource_status',
            'outsource_supplier_id',
            'outsource_vendor_name',
            'outsource_cost',
            'outsource_original_cost',
            'outsource_sent_at',
            'outsource_received_at',
            'outsource_notes',
        ]));
        $this->assertFalse(Schema::hasIndex('orders', 'orders_is_outsourced_index'));
        $ordersMigration->up();
        $this->assertTrue(Schema::hasColumns('orders', [
            'deadline',
            'is_outsourced',
            'outsource_status',
            'outsource_supplier_id',
            'outsource_vendor_name',
            'outsource_cost',
            'outsource_original_cost',
            'outsource_sent_at',
            'outsource_received_at',
            'outsource_notes',
        ]));
        $this->assertTrue(Schema::hasIndex('orders', 'orders_is_outsourced_index'));
    }

    private function invoice(string $branchId, string $customerId, string $number): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branchId,
            'created_date' => now()->toDateString(),
            'customer_id' => $customerId,
            'status' => 0,
            'pickup_status' => 0,
        ]);
    }
}
