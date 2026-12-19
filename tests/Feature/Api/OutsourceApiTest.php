<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class OutsourceApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const WAITING_MESSAGE = 'Hanya pesanan berstatus menunggu yang dapat dikirim ke makloon.';

    private const NOT_SENT_MESSAGE = 'Pesanan ini tidak sedang dikirim ke makloon.';

    private const CANCELLED_MESSAGE = 'Invoice pesanan ini sudah dibatalkan.';

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $otherManager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->otherManager = $this->user('manager', $this->branchTwo);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);
    }

    public function test_guest_is_unauthorized_on_all_outsource_routes(): void
    {
        $order = $this->order($this->invoice($this->branchOne, 'INV-GUEST'));

        $this->getJson('/api/v1/outsource/queue')->assertUnauthorized();
        $this->postJson("/api/v1/orders/{$order->id}/outsource", [
            'vendor_name' => 'Vendor',
            'outsource_cost' => 100000,
        ])->assertUnauthorized();
        $this->postJson("/api/v1/orders/{$order->id}/outsource-receive")->assertUnauthorized();
        $this->deleteJson("/api/v1/orders/{$order->id}/outsource")->assertUnauthorized();
    }

    public function test_non_owner_roles_and_branchless_manager_are_forbidden(): void
    {
        $order = $this->order($this->invoice($this->branchOne, 'INV-FORBIDDEN'));

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/outsource/queue')
            ->assertForbidden();
        $this->actingAs($this->designer)
            ->getJson('/api/v1/outsource/queue')
            ->assertForbidden();
        $this->actingAs($this->production)
            ->getJson('/api/v1/outsource/queue')
            ->assertForbidden();
        $this->actingAs($this->branchlessManager)
            ->getJson('/api/v1/outsource/queue')
            ->assertForbidden();

        foreach ([$this->cashier, $this->designer, $this->production, $this->otherManager, $this->branchlessManager] as $actor) {
            $this->actingAs($actor)
                ->postJson("/api/v1/orders/{$order->id}/outsource", [
                    'vendor_name' => 'Vendor',
                    'outsource_cost' => 100000,
                ])
                ->assertForbidden();
            $this->actingAs($actor)
                ->postJson("/api/v1/orders/{$order->id}/outsource-receive")
                ->assertForbidden();
            $this->actingAs($actor)
                ->deleteJson("/api/v1/orders/{$order->id}/outsource")
                ->assertForbidden();
        }

        $this->assertFalse((bool) $order->fresh()->is_outsourced);
        $this->assertSame(0, (int) $order->fresh()->status);
    }

    public function test_owner_can_manage_any_branch_and_manager_only_own_branch(): void
    {
        $branchTwoOrder = $this->order($this->invoice($this->branchTwo, 'INV-OWNER-B2'));
        $branchOneOrder = $this->order($this->invoice($this->branchOne, 'INV-MANAGER-B1'));

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$branchTwoOrder->id}/outsource", [
                'vendor_name' => 'Vendor B2',
                'outsource_cost' => 110000,
            ])
            ->assertCreated()
            ->assertJsonPath('order.is_outsourced', true);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$branchTwoOrder->id}/outsource", [
                'vendor_name' => 'Vendor B2',
                'outsource_cost' => 110000,
            ])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$branchOneOrder->id}/outsource", [
                'vendor_name' => 'Vendor B1',
                'outsource_cost' => 120000,
            ])
            ->assertCreated();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$branchTwoOrder->id}/outsource-receive", [])
            ->assertOk()
            ->assertJsonPath('order.status', 2);

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/orders/{$branchTwoOrder->id}/outsource")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::NOT_SENT_MESSAGE);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$branchOneOrder->id}/outsource-receive", [])
            ->assertOk()
            ->assertJsonPath('order.outsource_status', 'received');
    }

    public function test_assign_with_supplier_updates_costs_status_log_audit_and_broadcast_without_stock_deduction(): void
    {
        Event::fake([OrderUpdated::class]);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);
        $material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $category->id,
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 15000,
        ]);
        $stock = MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 5,
            'min_stock' => 1,
        ]);
        $supplier = $this->supplier('CV Makloon Jaya');

        $invoice = $this->invoice($this->branchOne, 'INV-ASSIGN-SUPPLIER', 2, [
            'grand_total' => 200000,
            'total_cost' => 60000,
            'total_profit' => 140000,
        ]);
        $order = $this->order($invoice, 'buku.pdf', [
            'material_id' => $material->id,
            'subtotal' => 200000,
            'cost' => 60000,
            'profit' => 140000,
        ]);

        $response = $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$order->id}/outsource", [
                'supplier_id' => $supplier->id,
                'vendor_name' => 'Nama Manual Diabaikan',
                'outsource_cost' => 150000,
                'notes' => '  Dicetak di vendor  ',
            ])
            ->assertCreated()
            ->assertJsonPath('order.id', $order->id)
            ->assertJsonPath('order.status', 1)
            ->assertJsonPath('order.is_outsourced', true)
            ->assertJsonPath('order.outsource_status', 'at_vendor')
            ->assertJsonPath('order.outsource_vendor_name', 'CV Makloon Jaya')
            ->assertJsonPath('order.outsource_supplier_id', $supplier->id)
            ->assertJsonPath('order.outsource_cost', '150000.00')
            ->assertJsonPath('order.outsource_notes', 'Dicetak di vendor')
            ->assertJsonPath('order.cost', '150000.00')
            ->assertJsonPath('order.profit', '50000.00');

        $this->assertNotNull($response->json('order.outsource_sent_at'));

        $freshOrder = $order->fresh();
        $this->assertTrue((bool) $freshOrder->is_outsourced);
        $this->assertSame('at_vendor', $freshOrder->outsource_status);
        $this->assertSame($supplier->id, $freshOrder->outsource_supplier_id);
        $this->assertSame('CV Makloon Jaya', $freshOrder->outsource_vendor_name);
        $this->assertSame('150000.00', Decimal::money($freshOrder->outsource_cost));
        $this->assertSame('60000.00', Decimal::money($freshOrder->outsource_original_cost));
        $this->assertNotNull($freshOrder->outsource_sent_at);
        $this->assertNull($freshOrder->outsource_received_at);
        $this->assertSame('Dicetak di vendor', $freshOrder->outsource_notes);
        $this->assertSame(1, (int) $freshOrder->status);
        $this->assertSame('150000.00', Decimal::money($freshOrder->cost));
        $this->assertSame('50000.00', Decimal::money($freshOrder->profit));

        $freshInvoice = $invoice->fresh();
        $this->assertSame('150000.00', Decimal::money($freshInvoice->total_cost));
        $this->assertSame('50000.00', Decimal::money($freshInvoice->total_profit));

        $this->assertSame(0, StockLedger::query()->count());
        $this->assertSame(5.0, (float) $stock->fresh()->current_stock);

        $statusLog = OrderStatusLog::query()->where('order_id', $order->id)->sole();
        $this->assertSame(1, (int) $statusLog->status);
        $this->assertSame($this->manager->id, $statusLog->user_id);
        $this->assertSame($this->manager->name, $statusLog->user_name);
        $this->assertSame('Outsource assigned', $statusLog->notes);

        $audit = ActivityLog::query()
            ->where('action', 'ORDER_OUTSOURCE')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->sole();

        $this->assertSame($this->manager->id, $audit->user_id);
        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame('CV Makloon Jaya', $audit->payload['vendor_name']);
        $this->assertSame($supplier->id, $audit->payload['supplier_id']);
        $this->assertSame('150000.00', $audit->payload['cost']);
        $this->assertSame('60000.00', $audit->payload['original_cost']);
        $this->assertSame(0, $audit->payload['status_before']);
        $this->assertSame(1, $audit->payload['status_after']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_assign_with_manual_vendor_name_uses_trimmed_name(): void
    {
        $invoice = $this->invoice($this->branchTwo, 'INV-MANUAL', 2);
        $order = $this->order($invoice, 'manual.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$order->id}/outsource", [
                'vendor_name' => '  CV Manual Vendor  ',
                'outsource_cost' => '125000.50',
            ])
            ->assertCreated()
            ->assertJsonPath('order.outsource_vendor_name', 'CV Manual Vendor')
            ->assertJsonPath('order.outsource_supplier_id', null)
            ->assertJsonPath('order.outsource_cost', '125000.50');

        $fresh = $order->fresh();
        $this->assertSame('CV Manual Vendor', $fresh->outsource_vendor_name);
        $this->assertNull($fresh->outsource_supplier_id);
        $this->assertSame('60000.00', Decimal::money($fresh->outsource_original_cost));
        $this->assertSame('125000.50', Decimal::money($fresh->cost));
        $this->assertSame('74999.50', Decimal::money($fresh->profit));
    }

    public function test_assign_validation_rejects_invalid_supplier_vendor_cost_and_notes(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-ASSIGN-VALIDATION', 2);
        $order = $this->order($invoice);

        $inactive = $this->supplier('Inactive Vendor', ['is_active' => false]);
        $deleted = $this->supplier('Deleted Vendor');
        $deleted->delete();

        $cases = [
            [
                'payload' => ['supplier_id' => (string) Str::uuid(), 'outsource_cost' => 100000],
                'field' => 'supplier_id',
            ],
            [
                'payload' => ['supplier_id' => 'not-a-uuid', 'outsource_cost' => 100000],
                'field' => 'supplier_id',
            ],
            [
                'payload' => ['supplier_id' => $inactive->id, 'outsource_cost' => 100000],
                'field' => 'supplier_id',
            ],
            [
                'payload' => ['supplier_id' => $deleted->id, 'outsource_cost' => 100000],
                'field' => 'supplier_id',
            ],
            [
                'payload' => ['outsource_cost' => 100000],
                'field' => 'vendor_name',
            ],
            [
                'payload' => ['vendor_name' => 'Vendor'],
                'field' => 'outsource_cost',
            ],
            [
                'payload' => ['vendor_name' => 'Vendor', 'outsource_cost' => -1],
                'field' => 'outsource_cost',
            ],
            [
                'payload' => ['vendor_name' => 'Vendor', 'outsource_cost' => 'abc'],
                'field' => 'outsource_cost',
            ],
            [
                'payload' => ['vendor_name' => 'Vendor', 'outsource_cost' => 10000000000],
                'field' => 'outsource_cost',
            ],
            [
                'payload' => [
                    'vendor_name' => 'Vendor',
                    'outsource_cost' => 100000,
                    'notes' => str_repeat('a', 501),
                ],
                'field' => 'notes',
            ],
            [
                'payload' => [
                    'vendor_name' => str_repeat('v', 256),
                    'outsource_cost' => 100000,
                ],
                'field' => 'vendor_name',
            ],
        ];

        foreach ($cases as $case) {
            $this->actingAs($this->manager)
                ->postJson("/api/v1/orders/{$order->id}/outsource", $case['payload'])
                ->assertStatus(422)
                ->assertJsonValidationErrors($case['field']);
        }

        $fresh = $order->fresh();
        $this->assertFalse((bool) $fresh->is_outsourced);
        $this->assertSame(0, (int) $fresh->status);
        $this->assertSame('60000.00', Decimal::money($fresh->cost));
    }

    public function test_assign_guards_reject_cancelled_unpaid_unapproved_and_non_pending_orders(): void
    {
        $cancelledInvoice = $this->invoice($this->branchOne, 'INV-OUTSOURCE-CANCELLED', 3);
        $cancelledOrder = $this->order($cancelledInvoice);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$cancelledOrder->id}/outsource", [
                'vendor_name' => 'Vendor',
                'outsource_cost' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);

        $unpaidInvoice = $this->invoice($this->branchOne, 'INV-OUTSOURCE-UNPAID', 0);
        $unpaidOrder = $this->order($unpaidInvoice);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$unpaidOrder->id}/outsource", [
                'vendor_name' => 'Vendor',
                'outsource_cost' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Pesanan belum memiliki DP atau pembayaran lunas.');

        $designInvoice = $this->invoice($this->branchOne, 'INV-OUTSOURCE-DESIGN', 2);
        $designOrder = $this->order($designInvoice, 'design.pdf', [
            'requires_design' => true,
            'design_status' => 1,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$designOrder->id}/outsource", [
                'vendor_name' => 'Vendor',
                'outsource_cost' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.design_status.0', 'Desain belum disetujui customer.');

        $processingInvoice = $this->invoice($this->branchOne, 'INV-OUTSOURCE-PROCESSING', 2);
        $processingOrder = $this->order($processingInvoice, 'processing.pdf', ['status' => 1]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$processingOrder->id}/outsource", [
                'vendor_name' => 'Vendor',
                'outsource_cost' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::WAITING_MESSAGE);

        $alreadyInvoice = $this->invoice($this->branchOne, 'INV-OUTSOURCE-ALREADY', 2);
        $alreadyOrder = $this->order($alreadyInvoice, 'already.pdf', [
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
            'outsource_vendor_name' => 'Vendor Lama',
            'outsource_cost' => '90000.00',
            'outsource_original_cost' => '60000.00',
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$alreadyOrder->id}/outsource", [
                'vendor_name' => 'Vendor Baru',
                'outsource_cost' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::WAITING_MESSAGE);

        foreach ([$cancelledOrder, $unpaidOrder, $designOrder, $processingOrder] as $unchanged) {
            $this->assertFalse((bool) $unchanged->fresh()->is_outsourced);
        }
        $this->assertSame(1, (int) $processingOrder->fresh()->status);
        $this->assertSame('Vendor Lama', $alreadyOrder->fresh()->outsource_vendor_name);
    }

    public function test_receive_without_actual_cost_completes_order_and_unlocks_cashier_pickup(): void
    {
        Event::fake([OrderUpdated::class]);

        $invoice = $this->invoice($this->branchOne, 'INV-RECEIVE', 2, [
            'grand_total' => 200000,
            'total_cost' => 150000,
            'total_profit' => 50000,
            'accounts_receivable' => 0,
        ]);
        $order = $this->outsourcedOrder($invoice, 'receive.pdf', [
            'outsource_notes' => 'Catatan asli',
        ]);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$order->id}/outsource-receive", [
                'notes' => '   ',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 2)
            ->assertJsonPath('order.is_outsourced', true)
            ->assertJsonPath('order.outsource_status', 'received')
            ->assertJsonPath('order.outsource_notes', 'Catatan asli')
            ->assertJsonPath('order.cost', '150000.00')
            ->assertJsonPath('order.profit', '50000.00');

        $freshOrder = $order->fresh();
        $this->assertSame(2, (int) $freshOrder->status);
        $this->assertSame('received', $freshOrder->outsource_status);
        $this->assertNotNull($freshOrder->outsource_received_at);
        $this->assertSame('Catatan asli', $freshOrder->outsource_notes);
        $this->assertSame('150000.00', Decimal::money($freshOrder->cost));
        $this->assertSame('50000.00', Decimal::money($freshOrder->profit));

        $freshInvoice = $invoice->fresh();
        $this->assertSame('150000.00', Decimal::money($freshInvoice->total_cost));
        $this->assertSame('50000.00', Decimal::money($freshInvoice->total_profit));

        $statusLog = OrderStatusLog::query()->where('order_id', $order->id)->sole();
        $this->assertSame(2, (int) $statusLog->status);
        $this->assertSame('Outsource received', $statusLog->notes);
        $this->assertSame($this->manager->id, $statusLog->user_id);

        $audit = ActivityLog::query()
            ->where('action', 'ORDER_OUTSOURCE_RECEIVE')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->sole();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->manager->id, $audit->user_id);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$invoice->id}/pickup")
            ->assertOk()
            ->assertJsonPath('invoice.pickup_status', 1);

        $this->assertSame(1, (int) $order->fresh()->pickup_status);
        $this->assertSame(1, (int) $invoice->fresh()->pickup_status);
    }

    public function test_receive_with_actual_cost_recalculates_order_and_invoice_totals_and_updates_notes(): void
    {
        Event::fake([OrderUpdated::class]);

        $invoice = $this->invoice($this->branchOne, 'INV-RECEIVE-ACTUAL', 2, [
            'grand_total' => 200000,
            'total_cost' => 150000,
            'total_profit' => 50000,
        ]);
        $order = $this->outsourcedOrder($invoice, 'actual.pdf', [
            'subtotal' => 200000,
            'cost' => 150000,
            'profit' => 50000,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/orders/{$order->id}/outsource-receive", [
                'actual_cost' => 140000,
                'notes' => '  Biaya aktual  ',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 2)
            ->assertJsonPath('order.outsource_cost', '140000.00')
            ->assertJsonPath('order.cost', '140000.00')
            ->assertJsonPath('order.profit', '60000.00')
            ->assertJsonPath('order.outsource_notes', 'Biaya aktual');

        $freshOrder = $order->fresh();
        $this->assertSame('140000.00', Decimal::money($freshOrder->outsource_cost));
        $this->assertSame('140000.00', Decimal::money($freshOrder->cost));
        $this->assertSame('60000.00', Decimal::money($freshOrder->profit));
        $this->assertSame('Biaya aktual', $freshOrder->outsource_notes);

        $freshInvoice = $invoice->fresh();
        $this->assertSame('140000.00', Decimal::money($freshInvoice->total_cost));
        $this->assertSame('60000.00', Decimal::money($freshInvoice->total_profit));

        $audit = ActivityLog::query()
            ->where('action', 'ORDER_OUTSOURCE_RECEIVE')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->sole();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame('150000.00', $audit->payload['cost_before']);
        $this->assertSame('140000.00', $audit->payload['cost_after']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_receive_validation_rejects_invalid_actual_cost_and_notes(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-RECEIVE-VALIDATION', 2);
        $order = $this->outsourcedOrder($invoice);

        $cases = [
            [['actual_cost' => -1], 'actual_cost'],
            [['actual_cost' => 'abc'], 'actual_cost'],
            [['actual_cost' => 10000000000], 'actual_cost'],
            [['notes' => str_repeat('n', 501)], 'notes'],
        ];

        foreach ($cases as [$payload, $field]) {
            $this->actingAs($this->manager)
                ->postJson("/api/v1/orders/{$order->id}/outsource-receive", $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $fresh = $order->fresh();
        $this->assertSame(1, (int) $fresh->status);
        $this->assertSame('at_vendor', $fresh->outsource_status);
        $this->assertNull($fresh->outsource_received_at);
    }

    public function test_receive_guards_reject_cancelled_invoice_and_invalid_outsource_state(): void
    {
        $cancelledInvoice = $this->invoice($this->branchOne, 'INV-RECEIVE-CANCELLED', 3);
        $cancelledOrder = $this->outsourcedOrder($cancelledInvoice);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$cancelledOrder->id}/outsource-receive")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);

        $plainInvoice = $this->invoice($this->branchOne, 'INV-RECEIVE-PLAIN', 2);
        $plainOrder = $this->order($plainInvoice);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$plainOrder->id}/outsource-receive")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::NOT_SENT_MESSAGE);

        $receivedInvoice = $this->invoice($this->branchOne, 'INV-RECEIVE-RECEIVED', 2);
        $receivedOrder = $this->outsourcedOrder($receivedInvoice, 'received.pdf', [
            'outsource_status' => 'received',
            'outsource_received_at' => now(),
            'status' => 2,
        ]);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$receivedOrder->id}/outsource-receive")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::NOT_SENT_MESSAGE);

        $pendingInvoice = $this->invoice($this->branchOne, 'INV-RECEIVE-PENDING', 2);
        $pendingOrder = $this->outsourcedOrder($pendingInvoice, 'pending.pdf', [
            'status' => 0,
        ]);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$pendingOrder->id}/outsource-receive")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::NOT_SENT_MESSAGE);

        $this->assertSame('at_vendor', $cancelledOrder->fresh()->outsource_status);
        $this->assertFalse((bool) $plainOrder->fresh()->is_outsourced);
        $this->assertSame('received', $receivedOrder->fresh()->outsource_status);
        $this->assertSame(0, (int) $pendingOrder->fresh()->status);
    }

    public function test_cancel_outsource_restores_original_cost_clears_fields_and_logs(): void
    {
        Event::fake([OrderUpdated::class]);

        $invoice = $this->invoice($this->branchOne, 'INV-CANCEL-OUTSOURCE', 2, [
            'grand_total' => 200000,
            'total_cost' => 150000,
            'total_profit' => 50000,
        ]);
        $order = $this->outsourcedOrder($invoice, 'cancel.pdf');

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/orders/{$order->id}/outsource")
            ->assertOk()
            ->assertJsonPath('order.status', 0)
            ->assertJsonPath('order.is_outsourced', false)
            ->assertJsonPath('order.outsource_status', null)
            ->assertJsonPath('order.outsource_vendor_name', null)
            ->assertJsonPath('order.outsource_supplier_id', null)
            ->assertJsonPath('order.outsource_cost', null)
            ->assertJsonPath('order.outsource_sent_at', null)
            ->assertJsonPath('order.outsource_received_at', null)
            ->assertJsonPath('order.outsource_notes', null)
            ->assertJsonPath('order.cost', '60000.00')
            ->assertJsonPath('order.profit', '140000.00');

        $freshOrder = $order->fresh();
        $this->assertSame(0, (int) $freshOrder->status);
        $this->assertFalse((bool) $freshOrder->is_outsourced);
        $this->assertNull($freshOrder->outsource_status);
        $this->assertNull($freshOrder->outsource_supplier_id);
        $this->assertNull($freshOrder->outsource_vendor_name);
        $this->assertNull($freshOrder->outsource_cost);
        $this->assertNull($freshOrder->outsource_original_cost);
        $this->assertNull($freshOrder->outsource_sent_at);
        $this->assertNull($freshOrder->outsource_received_at);
        $this->assertNull($freshOrder->outsource_notes);
        $this->assertSame('60000.00', Decimal::money($freshOrder->cost));
        $this->assertSame('140000.00', Decimal::money($freshOrder->profit));

        $freshInvoice = $invoice->fresh();
        $this->assertSame('60000.00', Decimal::money($freshInvoice->total_cost));
        $this->assertSame('140000.00', Decimal::money($freshInvoice->total_profit));

        $statusLog = OrderStatusLog::query()->where('order_id', $order->id)->sole();
        $this->assertSame(0, (int) $statusLog->status);
        $this->assertSame('Outsource cancelled', $statusLog->notes);
        $this->assertSame($this->manager->id, $statusLog->user_id);

        $audit = ActivityLog::query()
            ->where('action', 'ORDER_OUTSOURCE_CANCEL')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->sole();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->manager->id, $audit->user_id);
        $this->assertSame(1, $audit->payload['status_before']);
        $this->assertSame(0, $audit->payload['status_after']);
        $this->assertSame('60000.00', $audit->payload['restored_cost']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_cancel_outsource_falls_back_to_current_cost_when_original_snapshot_missing(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-CANCEL-FALLBACK', 2, [
            'grand_total' => 200000,
            'total_cost' => 150000,
            'total_profit' => 50000,
        ]);
        $order = $this->outsourcedOrder($invoice, 'fallback.pdf', [
            'outsource_original_cost' => null,
        ]);

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/orders/{$order->id}/outsource")
            ->assertOk()
            ->assertJsonPath('order.status', 0)
            ->assertJsonPath('order.cost', '150000.00')
            ->assertJsonPath('order.profit', '50000.00');

        $freshInvoice = $invoice->fresh();
        $this->assertSame('150000.00', Decimal::money($freshInvoice->total_cost));
        $this->assertSame('50000.00', Decimal::money($freshInvoice->total_profit));
    }

    public function test_cancel_outsource_guards_reject_cancelled_invoice_and_invalid_outsource_state(): void
    {
        $cancelledInvoice = $this->invoice($this->branchOne, 'INV-CANCEL-GUARD-CANCELLED', 3);
        $cancelledOrder = $this->outsourcedOrder($cancelledInvoice);

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/orders/{$cancelledOrder->id}/outsource")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);

        $plainInvoice = $this->invoice($this->branchOne, 'INV-CANCEL-GUARD-PLAIN', 2);
        $plainOrder = $this->order($plainInvoice);

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/orders/{$plainOrder->id}/outsource")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::NOT_SENT_MESSAGE);

        $receivedInvoice = $this->invoice($this->branchOne, 'INV-CANCEL-GUARD-RECEIVED', 2);
        $receivedOrder = $this->outsourcedOrder($receivedInvoice, 'received.pdf', [
            'outsource_status' => 'received',
            'outsource_received_at' => now(),
            'status' => 2,
        ]);

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/orders/{$receivedOrder->id}/outsource")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::NOT_SENT_MESSAGE);

        $pendingInvoice = $this->invoice($this->branchOne, 'INV-CANCEL-GUARD-PENDING', 2);
        $pendingOrder = $this->outsourcedOrder($pendingInvoice, 'pending.pdf', ['status' => 0]);

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/orders/{$pendingOrder->id}/outsource")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::NOT_SENT_MESSAGE);

        $this->assertSame('at_vendor', $cancelledOrder->fresh()->outsource_status);
        $this->assertFalse((bool) $plainOrder->fresh()->is_outsourced);
        $this->assertSame('received', $receivedOrder->fresh()->outsource_status);
        $this->assertSame('at_vendor', $pendingOrder->fresh()->outsource_status);
    }

    public function test_queue_default_filters_and_resource_fields(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:00');

        $supplier = $this->supplier('Vendor Satu');
        $product = Product::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Buku Cetak',
            'selling_unit' => 'pcs',
            'price' => 50000,
            'cost' => 30000,
        ]);

        $branchOneAtVendor = $this->outsourcedOrder(
            $this->invoice($this->branchOne, 'INV-QUEUE-AT-B1', 2, ['deadline' => '2026-12-25']),
            'buku.pdf',
            [
                'deadline' => '2026-12-20',
                'outsource_sent_at' => Carbon::parse('2026-12-10 08:00:00'),
                'outsource_supplier_id' => $supplier->id,
                'outsource_vendor_name' => $supplier->name,
                'outsource_cost' => '150000.00',
                'outsource_notes' => 'Siap',
                'product_id' => $product->id,
                'notes' => 'Order notes',
                'quantity' => 3,
            ]
        );

        $branchTwoAtVendor = $this->outsourcedOrder(
            $this->invoice($this->branchTwo, 'INV-QUEUE-AT-B2', 2, ['deadline' => '2026-12-22']),
            'banner.pdf',
            [
                'outsource_sent_at' => Carbon::parse('2026-12-12 09:00:00'),
                'outsource_cost' => '175000.00',
            ]
        );

        $receivedOrder = $this->outsourcedOrder(
            $this->invoice($this->branchOne, 'INV-QUEUE-RECEIVED', 2),
            'received.pdf',
            [
                'status' => 2,
                'outsource_status' => 'received',
                'outsource_sent_at' => Carbon::parse('2026-12-09 08:00:00'),
                'outsource_received_at' => Carbon::parse('2026-12-13 08:00:00'),
            ]
        );

        $cancelledInvoiceOrder = $this->outsourcedOrder(
            $this->invoice($this->branchOne, 'INV-QUEUE-CANCELLED-INVOICE', 3),
            'cancelled-invoice.pdf',
            ['outsource_sent_at' => Carbon::parse('2026-12-14 08:00:00')]
        );

        $cancelledOrder = $this->outsourcedOrder(
            $this->invoice($this->branchOne, 'INV-QUEUE-CANCELLED-ORDER', 2),
            'cancelled-order.pdf',
            [
                'status' => 4,
                'outsource_sent_at' => Carbon::parse('2026-12-14 09:00:00'),
            ]
        );

        $notOutsourced = $this->order(
            $this->invoice($this->branchOne, 'INV-QUEUE-NOT-OUTSOURCED', 2)
        );

        $defaultResponse = $this->actingAs($this->owner)
            ->getJson('/api/v1/outsource/queue')
            ->assertOk();

        $defaultIds = collect($defaultResponse->json('data'))->pluck('id')->all();
        $this->assertSame([$branchTwoAtVendor->id, $branchOneAtVendor->id], $defaultIds);
        $this->assertNotContains($receivedOrder->id, $defaultIds);
        $this->assertNotContains($cancelledInvoiceOrder->id, $defaultIds);
        $this->assertNotContains($cancelledOrder->id, $defaultIds);
        $this->assertNotContains($notOutsourced->id, $defaultIds);

        $rows = collect($defaultResponse->json('data'))->keyBy('id');
        $first = $rows[$branchOneAtVendor->id];

        $this->assertSame($branchOneAtVendor->id, $first['id']);
        $this->assertSame($branchOneAtVendor->id, $first['order_id']);
        $this->assertSame($branchOneAtVendor->invoice_id, $first['invoice_id']);
        $this->assertSame('INV-QUEUE-AT-B1', $first['invoice_number']);
        $this->assertSame(['id' => $this->branchOne->id, 'name' => 'Branch One'], $first['branch']);
        $this->assertSame([
            'id' => $this->customer->id,
            'name' => $this->customer->name,
            'phone' => $this->customer->phone,
        ], $first['customer']);
        $this->assertSame('Buku Cetak', $first['product']);
        $this->assertSame('buku.pdf', $first['file_name']);
        $this->assertSame('Order notes', $first['notes']);
        $this->assertSame(3, (int) $first['quantity']);
        $this->assertSame(1, (int) $first['order_status']);
        $this->assertSame('at_vendor', $first['outsource_status']);
        $this->assertSame($supplier->name, $first['outsource_vendor_name']);
        $this->assertSame($supplier->id, $first['outsource_supplier_id']);
        $this->assertSame('150000.00', $first['outsource_cost']);
        $this->assertNotNull($first['outsource_sent_at']);
        $this->assertNull($first['outsource_received_at']);
        $this->assertSame('Siap', $first['outsource_notes']);
        $this->assertNotNull($first['ordered_at']);
        $this->assertSame('2026-12-20', $first['effective_deadline']);

        $branchTwoRow = $rows[$branchTwoAtVendor->id];
        $this->assertSame('2026-12-22', $branchTwoRow['effective_deadline']);

        $receivedIds = collect($this->actingAs($this->owner)
            ->getJson('/api/v1/outsource/queue?outsource_status=received')
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$receivedOrder->id], $receivedIds);

        $allIds = collect($this->actingAs($this->owner)
            ->getJson('/api/v1/outsource/queue?outsource_status=all')
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertContains($branchOneAtVendor->id, $allIds);
        $this->assertContains($branchTwoAtVendor->id, $allIds);
        $this->assertContains($receivedOrder->id, $allIds);
        $this->assertNotContains($cancelledInvoiceOrder->id, $allIds);
        $this->assertNotContains($cancelledOrder->id, $allIds);
        $this->assertNotContains($notOutsourced->id, $allIds);

        $supplierIds = collect($this->actingAs($this->owner)
            ->getJson('/api/v1/outsource/queue?supplier_id='.$supplier->id)
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$branchOneAtVendor->id], $supplierIds);

        Carbon::setTestNow();
    }

    public function test_queue_search_and_branch_scoping_and_pagination_and_sorting(): void
    {
        $otherCustomer = Customer::create([
            'name' => 'Budi Pencarian',
            'phone' => '089999888777',
            'type' => 'Reguler',
        ]);

        $alpha = $this->outsourcedOrder(
            $this->invoice($this->branchOne, 'INV-SEARCH-ALPHA', 2, [
                'customer_id' => $otherCustomer->id,
            ]),
            'Alpha.pdf',
            [
                'outsource_sent_at' => Carbon::parse('2026-12-11 08:00:00'),
                'ordered_at' => '2026-12-01',
            ]
        );
        $beta = $this->outsourcedOrder(
            $this->invoice($this->branchOne, 'INV-SEARCH-BETA', 2),
            'Beta.pdf',
            [
                'outsource_sent_at' => Carbon::parse('2026-12-12 08:00:00'),
                'ordered_at' => '2026-12-02',
            ]
        );
        $gamma = $this->outsourcedOrder(
            $this->invoice($this->branchOne, 'INV-SEARCH-GAMMA', 2),
            'Gamma.pdf',
            [
                'outsource_sent_at' => Carbon::parse('2026-12-10 08:00:00'),
                'ordered_at' => '2026-12-03',
            ]
        );
        $branchTwo = $this->outsourcedOrder(
            $this->invoice($this->branchTwo, 'INV-SEARCH-B2', 2),
            'BranchTwo.pdf',
            [
                'outsource_sent_at' => Carbon::parse('2026-12-13 08:00:00'),
                'ordered_at' => '2026-12-04',
            ]
        );

        $this->assertSame(
            [$alpha->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/outsource/queue?search=Alpha')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$alpha->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/outsource/queue?search=INV-SEARCH-ALPHA')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$alpha->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/outsource/queue?search=Budi')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$alpha->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/outsource/queue?search=089999888777')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );

        $this->assertSame(
            [$alpha->id, $beta->id, $gamma->id],
            collect($this->actingAs($this->manager)
                ->getJson('/api/v1/outsource/queue?sort=file_name&direction=asc')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );

        $this->assertSame(
            [$gamma->id, $beta->id, $alpha->id],
            collect($this->actingAs($this->manager)
                ->getJson('/api/v1/outsource/queue?sort=ordered_at&direction=desc')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );

        $managerDefault = collect($this->actingAs($this->manager)
            ->getJson('/api/v1/outsource/queue')
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$beta->id, $alpha->id, $gamma->id], $managerDefault);
        $this->assertNotContains($branchTwo->id, $managerDefault);

        $otherManagerIds = collect($this->actingAs($this->otherManager)
            ->getJson('/api/v1/outsource/queue')
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$branchTwo->id], $otherManagerIds);

        $ownerBranchFiltered = collect($this->actingAs($this->owner)
            ->getJson('/api/v1/outsource/queue?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$beta->id, $alpha->id, $gamma->id], $ownerBranchFiltered);

        $ownerAll = collect($this->actingAs($this->owner)
            ->getJson('/api/v1/outsource/queue?branch_id=all')
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$branchTwo->id, $beta->id, $alpha->id, $gamma->id], $ownerAll);

        $paginated = $this->actingAs($this->manager)
            ->getJson('/api/v1/outsource/queue?sort=file_name&direction=asc&per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3);
        $this->assertSame(['Alpha.pdf', 'Beta.pdf'], collect($paginated->json('data'))->pluck('file_name')->all());

        $secondPage = $this->actingAs($this->manager)
            ->getJson('/api/v1/outsource/queue?sort=file_name&direction=asc&per_page=2&page=2')
            ->assertOk();
        $this->assertSame(['Gamma.pdf'], collect($secondPage->json('data'))->pluck('file_name')->all());

        $this->actingAs($this->manager)
            ->getJson('/api/v1/outsource/queue?branch_id='.$this->branchTwo->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        foreach ([
            'outsource_status=invalid',
            'sort=outsource_cost',
            'direction=sideways',
            'supplier_id=not-a-uuid',
            'per_page=0',
            'per_page=101',
            'search='.str_repeat('a', 256),
            'branch_id=not-a-uuid',
        ] as $query) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/outsource/queue?'.$query)
                ->assertStatus(422);
        }
    }

    public function test_order_resource_outsource_visibility_by_role_and_production_redaction(): void
    {
        $supplier = $this->supplier('Vendor Resource');
        $invoice = $this->invoice($this->branchOne, 'INV-RESOURCE', 2, [
            'grand_total' => 200000,
            'total_cost' => 60000,
            'total_profit' => 140000,
        ]);
        $order = $this->order($invoice, 'resource.pdf');
        $inHouseOrder = $this->order(
            $this->invoice($this->branchOne, 'INV-RESOURCE-INHOUSE', 2),
            'inhouse.pdf'
        );

        $this->actingAs($this->manager)
            ->postJson("/api/v1/orders/{$order->id}/outsource", [
                'supplier_id' => $supplier->id,
                'outsource_cost' => 150000,
                'notes' => 'Catatan vendor',
            ])
            ->assertCreated();

        foreach ([$this->owner, $this->manager] as $actor) {
            $this->actingAs($actor)
                ->getJson("/api/v1/invoices/{$invoice->id}")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.is_outsourced', true)
                ->assertJsonPath('invoice.orders.0.outsource_status', 'at_vendor')
                ->assertJsonPath('invoice.orders.0.outsource_vendor_name', 'Vendor Resource')
                ->assertJsonPath('invoice.orders.0.outsource_notes', 'Catatan vendor')
                ->assertJsonPath('invoice.orders.0.outsource_cost', '150000.00')
                ->assertJsonPath('invoice.orders.0.outsource_supplier_id', $supplier->id);
        }

        foreach ([$this->cashier, $this->designer] as $actor) {
            $response = $this->actingAs($actor)
                ->getJson("/api/v1/invoices/{$invoice->id}")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.is_outsourced', true)
                ->assertJsonPath('invoice.orders.0.outsource_status', 'at_vendor')
                ->assertJsonPath('invoice.orders.0.outsource_vendor_name', 'Vendor Resource')
                ->assertJsonPath('invoice.orders.0.outsource_notes', 'Catatan vendor');

            $this->assertNotNull($response->json('invoice.orders.0.outsource_sent_at'));
            $response->assertJsonMissingPath('invoice.orders.0.outsource_cost');
            $response->assertJsonMissingPath('invoice.orders.0.outsource_supplier_id');
        }

        $forbiddenOutsourceKeys = [
            'outsource_cost',
            'outsource_supplier_id',
            'outsource_vendor_name',
            'outsource_status',
            'outsource_notes',
            'outsource_sent_at',
            'outsource_received_at',
            'outsource_original_cost',
        ];
        $forbiddenMoneyKeys = [
            'unit_price',
            'subtotal',
            'cost',
            'profit',
            'quantity_discount_percent',
            'discount_amount',
            'design_fee',
            'setup_fee',
            'discount',
            'dp_amount',
            'accounts_receivable',
            'grand_total',
            'total_cost',
            'total_profit',
            'priority_fee',
            'priority_fee_value',
        ];

        foreach ([
            "/api/v1/invoices/{$invoice->id}",
            "/api/v1/invoices/{$invoice->id}/ticket",
        ] as $url) {
            $productionResponse = $this->actingAs($this->production)
                ->getJson($url)
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.is_outsourced', true);

            $this->assertKeysAbsentRecursively(
                $productionResponse->json(),
                array_merge($forbiddenOutsourceKeys, $forbiddenMoneyKeys)
            );
        }

        $productionQueue = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        $queueOrder = collect($productionQueue->json('data'))
            ->firstWhere('id', $inHouseOrder->id);

        $this->assertNotNull($queueOrder);
        $this->assertFalse((bool) $queueOrder['is_outsourced']);
        $this->assertArrayNotHasKey('outsource_cost', $queueOrder);
        $this->assertKeysAbsentRecursively(
            $productionQueue->json(),
            array_merge($forbiddenOutsourceKeys, $forbiddenMoneyKeys)
        );
    }

    private function invoice(Branch $branch, string $number, int $status = 2, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 0,
            'grand_total' => 200000,
            'total_cost' => 60000,
            'total_profit' => 140000,
            'deadline' => now()->addDays(3)->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ], $overrides));
    }

    private function order(Invoice $invoice, string $fileName = 'job.pdf', array $overrides = []): Order
    {
        return Order::create(array_merge([
            'invoice_id' => $invoice->id,
            'file_name' => $fileName,
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
            'quantity' => 1,
            'unit_price' => 200000,
            'subtotal' => 200000,
            'cost' => 60000,
            'profit' => 140000,
            'requires_design' => false,
            'design_status' => 2,
        ], $overrides));
    }

    private function outsourcedOrder(Invoice $invoice, string $fileName = 'outsource.pdf', array $overrides = []): Order
    {
        return $this->order($invoice, $fileName, array_merge([
            'status' => 1,
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
            'outsource_vendor_name' => 'Vendor Makloon',
            'outsource_cost' => '150000.00',
            'outsource_original_cost' => '60000.00',
            'outsource_sent_at' => now()->subDay(),
            'outsource_notes' => 'Dikirim ke vendor',
            'cost' => 150000,
            'profit' => 50000,
        ], $overrides));
    }

    private function supplier(string $name, array $overrides = []): Supplier
    {
        return Supplier::create(array_merge([
            'name' => $name,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  list<string>  $forbidden
     */
    private function assertKeysAbsentRecursively(mixed $payload, array $forbidden, string $path = ''): void
    {
        if (! is_array($payload)) {
            return;
        }

        foreach ($payload as $key => $value) {
            $current = $path === '' ? (string) $key : "{$path}.{$key}";

            if (is_string($key)) {
                $this->assertNotContains(
                    $key,
                    $forbidden,
                    "Unexpected key [{$current}] present in response."
                );
            }

            if (is_array($value)) {
                $this->assertKeysAbsentRecursively($value, $forbidden, $current);
            }
        }
    }
}
