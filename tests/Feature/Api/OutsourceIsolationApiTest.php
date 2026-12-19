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
use App\Modules\Reporting\Queries\DashboardQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class OutsourceIsolationApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const MAKLOON_MESSAGE = 'Pesanan makloon dikelola oleh pemilik atau manajer.';

    private const LOCKED_CHANGE_MESSAGE = 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.';

    private const LOCKED_DELETE_MESSAGE = 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat dihapus.';

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $otherDesigner;

    private User $production;

    private User $otherProduction;

    private Customer $customer;

    private Product $product;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->otherDesigner = $this->user('designer', $this->branchTwo);
        $this->production = $this->user('production', $this->branchOne);
        $this->otherProduction = $this->user('production', $this->branchTwo);

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);

        $this->product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Vinyl Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $category->id,
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->product->materials()->sync([$this->material->id]);
    }

    public function test_outsourced_orders_are_excluded_from_production_queue_summary_and_dashboard(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-PROD-OUTSOURCE', 2);
        $inHouse = [];

        foreach ([0, 1, 2, 3] as $status) {
            $inHouse[$status] = $this->order($invoice, $status, [
                'file_name' => 'in-house-'.$status.'.pdf',
            ]);
        }

        $outsourced = [];

        foreach ([0, 1, 2, 3] as $status) {
            $outsourced[$status] = $this->order($invoice, $status, [
                'file_name' => 'outsourced-'.$status.'.pdf',
                'is_outsourced' => true,
                'outsource_status' => 'at_vendor',
                'outsource_vendor_name' => 'Vendor Makloon',
                'outsource_cost' => '90000.00',
            ]);
        }

        $expectedQueueIds = [
            $inHouse[0]->id,
            $inHouse[1]->id,
            $inHouse[3]->id,
        ];

        foreach ([$this->production, $this->manager, $this->owner] as $actor) {
            $response = $this->actingAs($actor)
                ->getJson('/api/v1/production/queue')
                ->assertOk();

            $ids = collect($response->json('data'))->pluck('id')->all();

            $this->assertEqualsCanonicalizing($expectedQueueIds, $ids);
            $this->assertNotContains($outsourced[0]->id, $ids);
            $this->assertNotContains($outsourced[1]->id, $ids);
            $this->assertNotContains($outsourced[3]->id, $ids);
        }

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('waiting_payment', 0)
            ->assertJsonPath('waiting_design', 0)
            ->assertJsonPath('processing', 1)
            ->assertJsonPath('completed_today', 1)
            ->assertJsonPath('failed', 1);

        $dashboard = $this->actingAs($this->production)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('waiting_payment', 0)
            ->assertJsonPath('waiting_design', 0)
            ->assertJsonPath('processing', 1)
            ->assertJsonPath('completed_today', 1);

        $queueRows = $dashboard->json('queue.data');

        if (! is_array($queueRows)) {
            $queueRows = $dashboard->json('queue');
        }

        $this->assertIsArray($queueRows);
        $this->assertEqualsCanonicalizing(
            $expectedQueueIds,
            collect($queueRows)->pluck('id')->all()
        );

        foreach ($outsourced as $order) {
            $this->assertNotContains(
                $order->id,
                collect($queueRows)->pluck('id')->all()
            );
        }
    }

    public function test_owner_and_manager_dashboard_order_summary_isolates_outsourced_counts(): void
    {
        $inHouseInvoice = $this->invoice($this->branchOne, 'INV-SUMMARY-INHOUSE', 2);

        foreach ([0, 1, 2, 3] as $status) {
            $this->order($inHouseInvoice, $status, [
                'file_name' => 'summary-inhouse-'.$status.'.pdf',
            ]);
        }

        $activeInvoice = $this->invoice($this->branchOne, 'INV-SUMMARY-ACTIVE', 2);
        $this->order($activeInvoice, 1, [
            'file_name' => 'summary-active.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);
        $this->order($activeInvoice, 2, [
            'file_name' => 'summary-received.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'received',
        ]);

        $unpaidInvoice = $this->invoice($this->branchOne, 'INV-SUMMARY-UNPAID', 0);
        $this->order($unpaidInvoice, 1, [
            'file_name' => 'summary-unpaid-active.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);

        $cancelledOrderInvoice = $this->invoice($this->branchOne, 'INV-SUMMARY-CANCELLED-ORDER', 2);
        $this->order($cancelledOrderInvoice, 4, [
            'file_name' => 'summary-cancelled-order.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);

        $cancelledInvoice = $this->invoice($this->branchOne, 'INV-SUMMARY-CANCELLED-INVOICE', 3);
        $this->order($cancelledInvoice, 1, [
            'file_name' => 'summary-cancelled-invoice.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);

        $oldInvoice = $this->invoice($this->branchOne, 'INV-SUMMARY-OLD', 2, [
            'created_date' => now()->subDays(40)->toDateString(),
        ]);
        $this->order($oldInvoice, 1, [
            'file_name' => 'summary-old-active.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);

        $branchTwoInvoice = $this->invoice($this->branchTwo, 'INV-SUMMARY-B2', 2);
        $this->order($branchTwoInvoice, 1, [
            'file_name' => 'summary-b2-active.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);

        $expectedBranchOneProduction = [
            'queued' => 1,
            'processing' => 1,
            'completed' => 1,
            'failed' => 1,
            'outsourced_active' => 2,
        ];

        $expectedAllProduction = [
            'queued' => 1,
            'processing' => 1,
            'completed' => 1,
            'failed' => 1,
            'outsourced_active' => 3,
        ];

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('order_count', 7)
            ->assertJsonPath('production', $expectedAllProduction);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('order_count', 6)
            ->assertJsonPath('production', $expectedBranchOneProduction);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('order_count', 6)
            ->assertJsonPath('production', $expectedBranchOneProduction);

        $branchless = app(DashboardQuery::class)->for($this->branchlessManager, 'daily');

        $this->assertSame(0, $branchless['order_count']);
        $this->assertSame([
            'queued' => 0,
            'processing' => 0,
            'completed' => 0,
            'failed' => 0,
            'outsourced_active' => 0,
        ], $branchless['production']);
    }

    public function test_production_actions_reject_outsourced_orders_before_status_guards(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-ACTION-OUTSOURCE', 2);

        $pending = $this->order($invoice, 0, [
            'file_name' => 'outsourced-pending.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);
        $processing = $this->order($invoice, 1, [
            'file_name' => 'outsourced-processing.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);
        $failed = $this->order($invoice, 3, [
            'file_name' => 'outsourced-failed.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);

        $calls = [
            ['start', $pending, []],
            ['start', $processing, []],
            ['complete', $processing, []],
            ['complete', $pending, []],
            ['fail', $processing, ['note' => 'Bahan rusak']],
            ['fail', $pending, ['note' => 'Bahan rusak']],
            ['reopen', $failed, []],
            ['reopen', $pending, []],
        ];

        foreach ($calls as [$action, $order, $payload]) {
            $this->actingAs($this->production)
                ->postJson("/api/v1/orders/{$order->id}/{$action}", $payload)
                ->assertStatus(422)
                ->assertJsonPath('errors.order.0', self::MAKLOON_MESSAGE);
        }

        $this->assertSame(0, (int) $pending->fresh()->status);
        $this->assertSame(1, (int) $processing->fresh()->status);
        $this->assertSame(3, (int) $failed->fresh()->status);
        $this->assertNull($pending->fresh()->operator_id);
        $this->assertNull($processing->fresh()->operator_id);
        $this->assertDatabaseCount('order_status_logs', 0);
        $this->assertDatabaseCount('stock_ledgers', 0);
    }

    public function test_update_invoice_items_locks_outsourced_lines_but_keeps_unchanged_resubmission(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->invoicePayload([
                'items' => [$this->item()],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');
        $originalQuantity = $this->orderRow($orderId)->quantity;

        $this->markOutsourced($orderId);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'quantity' => 3])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', self::LOCKED_CHANGE_MESSAGE);

        $this->assertSame($originalQuantity, $this->orderRow($orderId)->quantity);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.is_outsourced', true);

        $preserved = $this->orderRow($orderId);

        $this->assertTrue((bool) $preserved->is_outsourced);
        $this->assertSame('at_vendor', $preserved->outsource_status);
        $this->assertSame('Vendor Makloon', $preserved->outsource_vendor_name);
        $this->assertSame('75000.00', (string) $preserved->outsource_cost);
        $this->assertSame('30000.00', (string) $preserved->outsource_original_cost);

        $twoLine = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->invoicePayload([
                'items' => [
                    $this->item(['file_name' => 'first.pdf', 'notes' => 'First item']),
                    $this->item(['file_name' => 'second.pdf', 'notes' => 'Second item']),
                ],
            ]))
            ->assertCreated();

        $twoLineInvoiceId = (string) $twoLine->json('invoice.id');
        $outsourcedLineId = (string) $twoLine->json('invoice.orders.0.id');
        $inHouseLineId = (string) $twoLine->json('invoice.orders.1.id');

        $this->markOutsourced($outsourcedLineId);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$twoLineInvoiceId}/items", [
                'items' => [
                    $this->item([
                        'id' => $inHouseLineId,
                        'file_name' => 'second.pdf',
                        'notes' => 'Second item',
                    ]),
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', self::LOCKED_DELETE_MESSAGE);

        $this->assertNotNull(Order::query()->find($outsourcedLineId));
        $this->assertNotNull(Order::query()->find($inHouseLineId));
        $this->assertTrue((bool) $this->orderRow($outsourcedLineId)->is_outsourced);
    }

    public function test_production_endpoints_keep_role_branch_guards_and_money_free_resources(): void
    {
        $branchOneInvoice = $this->invoice($this->branchOne, 'INV-AUTH-B1', 2);
        $inHouse = $this->order($branchOneInvoice, 0, ['file_name' => 'auth-inhouse.pdf']);
        $outsourced = $this->order($branchOneInvoice, 0, [
            'file_name' => 'auth-outsourced.pdf',
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
        ]);

        $branchTwoInvoice = $this->invoice($this->branchTwo, 'INV-AUTH-B2', 2);
        $branchTwoInHouse = $this->order($branchTwoInvoice, 0, ['file_name' => 'auth-b2.pdf']);

        $this->getJson('/api/v1/production/queue')->assertUnauthorized();
        $this->getJson('/api/v1/production/summary')->assertUnauthorized();
        $this->postJson("/api/v1/orders/{$inHouse->id}/start")->assertUnauthorized();
        $this->postJson("/api/v1/orders/{$inHouse->id}/complete")->assertUnauthorized();
        $this->postJson("/api/v1/orders/{$inHouse->id}/fail", ['note' => 'Bahan rusak'])->assertUnauthorized();
        $this->postJson("/api/v1/orders/{$inHouse->id}/reopen")->assertUnauthorized();

        $queue = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        $ids = collect($queue->json('data'))->pluck('id')->all();

        $this->assertSame([$inHouse->id], $ids);
        $this->assertArrayHasKey('is_outsourced', $queue->json('data.0'));
        $this->assertIsBool($queue->json('data.0.is_outsourced'));
        $this->assertFalse($queue->json('data.0.is_outsourced'));
        $this->assertMoneyFree($queue->json('data'));
        $this->assertNotContains($outsourced->id, $ids);
        $this->assertNotContains($branchTwoInHouse->id, $ids);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('processing', 0)
            ->assertJsonPath('completed_today', 0)
            ->assertJsonPath('failed', 0);

        foreach ([$this->owner, $this->cashier] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/production/summary')
                ->assertForbidden();
            $this->actingAs($actor)
                ->postJson("/api/v1/orders/{$inHouse->id}/start")
                ->assertForbidden();
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->otherProduction)
            ->postJson("/api/v1/orders/{$inHouse->id}/start")
            ->assertForbidden();

        $otherQueue = $this->actingAs($this->otherProduction)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        $this->assertSame([$branchTwoInHouse->id], collect($otherQueue->json('data'))->pluck('id')->all());

        $this->actingAs($this->user('production', null))
            ->getJson('/api/v1/production/queue')
            ->assertForbidden();
        $this->actingAs($this->user('production', null))
            ->getJson('/api/v1/production/summary')
            ->assertForbidden();

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?status=2')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$inHouse->id}/fail", ['note' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('note');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(Branch $branch, string $number, int $status, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $branch->is($this->branchOne) ? $this->designer->id : $this->otherDesigner->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => $status === 2 ? 0 : 100000,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(Invoice $invoice, int $status, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'invoice_id' => $invoice->id,
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'file_name' => 'job-'.$status.'-'.Str::lower(Str::random(6)).'.pdf',
            'notes' => 'Production job',
            'area' => 1,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 50000,
            'cost' => 30000,
            'profit' => 20000,
            'ordered_at' => now()->toDateString(),
            'status' => $status,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => false,
            'design_status' => 2,
            'priority' => 1,
        ], $overrides));
    }

    private function markOutsourced(string $orderId): void
    {
        Order::query()->whereKey($orderId)->update([
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
            'outsource_vendor_name' => 'Vendor Makloon',
            'outsource_cost' => '75000.00',
            'outsource_original_cost' => '30000.00',
        ]);
    }

    private function orderRow(string $orderId): Order
    {
        return Order::query()->findOrFail($orderId);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function invoicePayload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'discount' => 0,
            'deadline' => now()->addDays(5)->toDateString(),
            'source' => 'Offline',
            'items' => [$this->item()],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(array $overrides = []): array
    {
        return array_merge([
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'file_name' => 'banner.pdf',
            'notes' => 'Isolation item',
            'quantity' => 2,
            'width' => 2,
            'length' => 3,
            'is_manual_price' => false,
        ], $overrides);
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function assertMoneyFree(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertDoesNotMatchRegularExpression(
                    '/price|cost|profit|discount|receivable|payment|total|subtotal|dp_amount|grand_total/i',
                    $key
                );
            }

            if (is_array($value)) {
                $this->assertMoneyFree($value);
            }
        }
    }
}
