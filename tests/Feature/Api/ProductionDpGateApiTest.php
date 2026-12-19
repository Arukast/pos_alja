<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ProductionDpGateApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const DP_MESSAGE = 'Pesanan belum memiliki DP atau pembayaran lunas.';

    private Branch $branch;

    private User $production;

    private User $owner;

    private User $designer;

    private Customer $customer;

    private Product $product;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('DP Gate Branch');
        $this->production = $this->user('production', $this->branch);
        $this->owner = $this->user('owner', null);
        $this->designer = $this->user('designer', $this->branch);

        $this->customer = Customer::create([
            'name' => 'DP Customer',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create([
            'name' => 'DP Category',
            'calculation_archetype' => 'surface_area',
        ]);

        $this->product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'DP Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $category->id,
        ]);

        $this->material = Material::create([
            'name' => 'DP Vinyl',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 15000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);
    }

    public function test_all_production_writes_require_a_down_payment_or_settled_invoice(): void
    {
        $invoice = $this->invoice(0);

        $start = $this->order($invoice, 0);
        $complete = $this->order($invoice, 1);
        $fail = $this->order($invoice, 1);
        $reopen = $this->order($invoice, 3);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$start->id}/start")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::DP_MESSAGE);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$complete->id}/complete")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::DP_MESSAGE);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$fail->id}/fail", ['note' => 'Bahan rusak'])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::DP_MESSAGE);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$reopen->id}/reopen")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::DP_MESSAGE);

        $this->assertDatabaseHas('orders', ['id' => $start->id, 'status' => 0, 'operator_id' => null]);
        $this->assertDatabaseHas('orders', ['id' => $complete->id, 'status' => 1]);
        $this->assertDatabaseHas('orders', ['id' => $fail->id, 'status' => 1]);
        $this->assertDatabaseHas('orders', ['id' => $reopen->id, 'status' => 3]);
        $this->assertDatabaseCount('order_status_logs', 0);
        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertSame(100.0, $this->stock());
    }

    public function test_all_production_writes_succeed_on_down_payment_and_paid_invoices(): void
    {
        foreach ([1, 2] as $invoiceStatus) {
            $invoice = $this->invoice($invoiceStatus, 'INV-DP-'.$invoiceStatus);

            $start = $this->order($invoice, 0);
            $this->actingAs($this->production)
                ->postJson("/api/v1/orders/{$start->id}/start")
                ->assertOk()
                ->assertJsonPath('order.status', 1);

            $complete = $this->order($invoice, 1);
            $this->actingAs($this->production)
                ->postJson("/api/v1/orders/{$complete->id}/complete")
                ->assertOk()
                ->assertJsonPath('order.status', 2);

            $fail = $this->order($invoice, 1);
            $this->actingAs($this->production)
                ->postJson("/api/v1/orders/{$fail->id}/fail", ['note' => 'Bahan rusak'])
                ->assertOk()
                ->assertJsonPath('order.status', 3);

            $reopen = $this->order($invoice, 3);
            $this->actingAs($this->production)
                ->postJson("/api/v1/orders/{$reopen->id}/reopen")
                ->assertOk()
                ->assertJsonPath('order.status', 0);
        }
    }

    public function test_start_rejects_design_not_approved_by_customer(): void
    {
        $invoice = $this->invoice(1, 'INV-DESIGN-GATE');
        $order = $this->order($invoice, 0, true, 1);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$order->id}/start")
            ->assertStatus(422)
            ->assertJsonPath('errors.design_status.0', 'Desain belum disetujui customer.');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 0, 'operator_id' => null]);
        $this->assertDatabaseCount('order_status_logs', 0);
        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertSame(100.0, $this->stock());
    }

    public function test_dashboard_counts_exclude_orders_on_unpaid_invoices(): void
    {
        $paid = $this->invoice(2, 'INV-PAID');
        $downPayment = $this->invoice(1, 'INV-DP');
        $unpaid = $this->invoice(0, 'INV-UNPAID');

        foreach ([$paid, $downPayment, $unpaid] as $invoice) {
            foreach ([0, 1, 2, 3] as $status) {
                $this->order($invoice, $status);
            }
        }

        $this->actingAs($this->production)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('queued', 2)
            ->assertJsonPath('processing', 2)
            ->assertJsonPath('completed_today', 2);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('order_count', 8)
            ->assertJsonPath('production', [
                'queued' => 2,
                'processing' => 2,
                'completed' => 2,
                'failed' => 2,
                'outsourced_active' => 0,
            ]);
    }

    public function test_zero_min_dp_invoice_is_production_cleared_without_payment(): void
    {
        $this->branch->update(['min_dp_percent' => 0]);
        $cashier = $this->user('cashier', $this->branch);

        $invoice = $this->invoice(0, 'INV-ZERO-DP');

        $start = $this->order($invoice, 0);
        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$start->id}/start")
            ->assertOk()
            ->assertJsonPath('order.status', 1);

        $complete = $this->order($invoice, 1);
        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$complete->id}/complete")
            ->assertOk()
            ->assertJsonPath('order.status', 2);

        $fail = $this->order($invoice, 1);
        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$fail->id}/fail", ['note' => 'Bahan rusak'])
            ->assertOk()
            ->assertJsonPath('order.status', 3);

        $reopen = $this->order($invoice, 3);
        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$reopen->id}/reopen")
            ->assertOk()
            ->assertJsonPath('order.status', 0);

        $this->actingAs($cashier)
            ->postJson("/api/v1/invoices/{$invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Hanya invoice yang sudah lunas yang dapat diambil.');

        $this->assertSame(0, $invoice->fresh()->pickup_status);
    }

    public function test_invoice_dp_override_zero_clears_production_gate(): void
    {
        $invoice = $this->invoice(0, 'INV-OVERRIDE-ZERO');
        $invoice->update([
            'min_dp_override_percent' => 0,
            'min_dp_override_reason' => 'Pelanggan langganan',
            'min_dp_override_by' => $this->owner->id,
        ]);
        $order = $this->order($invoice, 0);

        $rows = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->json('data'))->keyBy('id');

        $this->assertTrue($rows[$order->id]['is_actionable']);
        $this->assertSame([], $rows[$order->id]['blocked_reasons']);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('waiting_payment', 0);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$order->id}/start")
            ->assertOk()
            ->assertJsonPath('order.status', 1);
    }

    public function test_nonzero_min_dp_keeps_unpaid_invoice_blocked(): void
    {
        $invoice = $this->invoice(0, 'INV-OVERRIDE-TWENTYFIVE');
        $invoice->update([
            'min_dp_override_percent' => 25,
            'min_dp_override_reason' => 'Kesepakatan khusus',
        ]);
        $order = $this->order($invoice, 0);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$order->id}/start")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::DP_MESSAGE);

        $rows = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?blocked=1')
            ->assertOk()
            ->json('data'))->keyBy('id');

        $this->assertFalse($rows[$order->id]['is_actionable']);
        $this->assertSame(['payment'], $rows[$order->id]['blocked_reasons']);

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 0, 'operator_id' => null]);
    }

    public function test_dashboard_counts_zero_min_dp_branch_orders_as_queued(): void
    {
        $this->branch->update(['min_dp_percent' => 0]);
        $invoice = $this->invoice(0, 'INV-ZERO-DASH');
        $this->order($invoice, 0);

        $this->actingAs($this->production)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('waiting_payment', 0);
    }

    public function test_owner_dashboard_counts_zero_min_dp_orders_as_queued(): void
    {
        $this->branch->update(['min_dp_percent' => 0]);
        $zeroDpInvoice = $this->invoice(0, 'INV-ZERO-OWNER');
        $this->order($zeroDpInvoice, 0);

        $defaultBranch = $this->branch('Default DP Branch');
        $defaultInvoice = $this->invoice(0, 'INV-DEFAULT-OWNER', $defaultBranch);
        $this->order($defaultInvoice, 0);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/dashboard?branch_id={$this->branch->id}")
            ->assertOk()
            ->assertJsonPath('production.queued', 1);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/dashboard?branch_id={$defaultBranch->id}")
            ->assertOk()
            ->assertJsonPath('production.queued', 0);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('production.queued', 1)
            ->assertJsonPath('order_count', 1);
    }

    public function test_zero_min_dp_unpaid_orders_stay_counted_across_production_statuses(): void
    {
        $this->branch->update(['min_dp_percent' => 0]);
        $manager = $this->user('manager', $this->branch);
        $invoice = $this->invoice(0, 'INV-ZERO-PROGRESS');

        foreach ([0, 1, 2, 3] as $status) {
            $this->order($invoice, $status);
        }

        $expected = [
            'queued' => 1,
            'processing' => 1,
            'completed' => 1,
            'failed' => 1,
            'outsourced_active' => 0,
        ];

        foreach ([$manager, $this->owner] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/dashboard')
                ->assertOk()
                ->assertJsonPath('order_count', 4)
                ->assertJsonPath('production', $expected);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branch->id)
            ->assertOk()
            ->assertJsonPath('order_count', 4)
            ->assertJsonPath('production', $expected);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('order_count', 4)
            ->assertJsonPath('production', $expected);
    }

    private function invoice(int $status, ?string $number = null, ?Branch $branch = null): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number ?? 'INV-'.Str::upper(Str::random(8)),
            'branch_id' => ($branch ?? $this->branch)->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 100000,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    private function order(Invoice $invoice, int $status, bool $requiresDesign = false, int $designStatus = 2): Order
    {
        return Order::create([
            'invoice_id' => $invoice->id,
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'file_name' => 'job-'.$status.'.pdf',
            'notes' => 'Production job',
            'area' => 3,
            'quantity' => 2,
            'unit_price' => 50000,
            'subtotal' => 100000,
            'cost' => 60000,
            'profit' => 40000,
            'ordered_at' => now()->toDateString(),
            'status' => $status,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => $requiresDesign,
            'design_status' => $designStatus,
        ]);
    }

    private function stock(): float
    {
        return (float) MaterialBranchStock::query()
            ->where('material_id', $this->material->id)
            ->where('branch_id', $this->branch->id)
            ->value('current_stock');
    }
}
