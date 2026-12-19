<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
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

class PerItemDeadlineApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $designer;

    private User $otherDesigner;

    private User $cashier;

    private User $production;

    private User $branchlessDesigner;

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
        $this->designer = $this->user('designer', $this->branchOne);
        $this->otherDesigner = $this->user('designer', $this->branchTwo);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
        $this->branchlessDesigner = $this->user('designer', null);

        $this->customer = Customer::create([
            'name' => 'Deadline Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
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

    public function test_create_invoice_persists_per_item_deadline_and_null_when_omitted(): void
    {
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'deadline' => '2026-12-20',
                'items' => [
                    $this->item(['deadline' => '2026-12-18']),
                    $this->item(['deadline' => '2026-12-19 14:30:00']),
                    $this->item(),
                ],
            ]))
            ->assertCreated();

        $responseOrders = $response->json('invoice.orders');
        $this->assertCount(3, $responseOrders);

        $byDeadline = collect($responseOrders)
            ->keyBy(static fn (array $order): string => $order['deadline'] ?? 'null');

        $this->assertArrayHasKey('2026-12-18', $byDeadline);
        $this->assertSame('2026-12-18', $byDeadline['2026-12-18']['deadline']);
        $this->assertSame('2026-12-18', $byDeadline['2026-12-18']['effective_deadline']);
        $this->assertArrayHasKey('2026-12-19', $byDeadline);
        $this->assertSame('2026-12-19', $byDeadline['2026-12-19']['deadline']);
        $this->assertSame('2026-12-19', $byDeadline['2026-12-19']['effective_deadline']);
        $this->assertArrayHasKey('null', $byDeadline);
        $this->assertNull($byDeadline['null']['deadline']);
        $this->assertSame('2026-12-20', $byDeadline['null']['effective_deadline']);

        $dbByDeadline = Order::query()
            ->where('invoice_id', $response->json('invoice.id'))
            ->get()
            ->keyBy(static fn (Order $order): string => $order->deadline ?? 'null');

        $this->assertArrayHasKey('2026-12-18', $dbByDeadline);
        $this->assertSame('2026-12-18', $dbByDeadline['2026-12-18']->deadline);
        $this->assertArrayHasKey('2026-12-19', $dbByDeadline);
        $this->assertSame('2026-12-19', $dbByDeadline['2026-12-19']->deadline);
        $this->assertArrayHasKey('null', $dbByDeadline);
        $this->assertNull($dbByDeadline['null']->deadline);
    }

    public function test_invalid_per_item_deadline_returns_422_on_create_and_update(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['deadline' => 'not-a-date'])],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.deadline');

        $this->assertDatabaseCount('invoices', 0);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'deadline' => '2026-99-99'])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.deadline');

        $this->assertNull(Order::query()->findOrFail($orderId)->deadline);
    }

    public function test_update_items_persists_per_item_deadline_on_an_unlocked_line(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'deadline' => '2026-12-20',
                'items' => [$this->item()],
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->assertNull(Order::query()->findOrFail($orderId)->deadline);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'deadline' => '2026-12-25'])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.deadline', '2026-12-25')
            ->assertJsonPath('invoice.orders.0.effective_deadline', '2026-12-25');

        $this->assertSame('2026-12-25', Order::query()->findOrFail($orderId)->deadline);

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoiceId)
            ->latest('created_at')
            ->firstOrFail();

        $this->assertNull($log->payload['before']['orders'][0]['deadline']);
        $this->assertSame('2026-12-25', $log->payload['after']['orders'][0]['deadline']);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'deadline' => null])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.deadline', null)
            ->assertJsonPath('invoice.orders.0.effective_deadline', '2026-12-20');

        $this->assertNull(Order::query()->findOrFail($orderId)->deadline);
    }

    public function test_changing_deadline_on_a_locked_line_returns_409(): void
    {
        foreach (['production', 'approved_design'] as $lockMode) {
            $created = $this->actingAs($this->designer)
                ->postJson('/api/v1/invoices', $this->payload([
                    'items' => [$this->item(['deadline' => '2026-12-20'])],
                ]))
                ->assertCreated();
            $invoiceId = (string) $created->json('invoice.id');
            $orderId = (string) $created->json('invoice.orders.0.id');

            if ($lockMode === 'production') {
                Order::query()->whereKey($orderId)->update(['status' => 1]);
            } else {
                Order::query()->whereKey($orderId)->update(['design_approved_at' => now()]);
            }

            $this->actingAs($this->designer)
                ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                    'items' => [$this->item(['id' => $orderId, 'deadline' => '2026-12-21'])],
                ])
                ->assertStatus(409)
                ->assertJsonPath(
                    'message',
                    'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.'
                );

            $this->assertSame('2026-12-20', Order::query()->findOrFail($orderId)->deadline);
        }
    }

    public function test_unchanged_deadline_on_a_locked_line_is_accepted(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['deadline' => '2026-12-20'])],
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update(['status' => 1]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'deadline' => '2026-12-20 00:00:00'])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.deadline', '2026-12-20')
            ->assertJsonPath('invoice.orders.0.effective_deadline', '2026-12-20');

        $order = Order::query()->findOrFail($orderId);

        $this->assertSame('2026-12-20', $order->deadline);
        $this->assertSame(1, (int) $order->status);
    }

    public function test_order_and_production_resources_expose_deadlines_with_fallback(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'deadline' => '2026-12-20',
                'items' => [
                    $this->item(['deadline' => '2026-12-18']),
                    $this->item(),
                ],
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $overrideOrder = Order::query()->where('invoice_id', $invoiceId)->whereNotNull('deadline')->sole();
        $fallbackOrder = Order::query()->where('invoice_id', $invoiceId)->whereNull('deadline')->sole();
        $overrideId = (string) $overrideOrder->id;
        $fallbackId = (string) $fallbackOrder->id;

        $ownerOrders = collect($this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->json('invoice.orders'))
            ->keyBy('id');

        $this->assertSame('2026-12-18', $ownerOrders[$overrideId]['deadline']);
        $this->assertSame('2026-12-18', $ownerOrders[$overrideId]['effective_deadline']);
        $this->assertNull($ownerOrders[$fallbackId]['deadline']);
        $this->assertSame('2026-12-20', $ownerOrders[$fallbackId]['effective_deadline']);

        $productionResponse = $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk();

        $productionOrders = collect($productionResponse->json('invoice.orders'))->keyBy('id');

        $this->assertSame('2026-12-18', $productionOrders[$overrideId]['deadline']);
        $this->assertSame('2026-12-18', $productionOrders[$overrideId]['effective_deadline']);
        $this->assertNull($productionOrders[$fallbackId]['deadline']);
        $this->assertSame('2026-12-20', $productionOrders[$fallbackId]['effective_deadline']);

        $this->assertNoMoneyKeys($productionResponse->json('invoice'));
    }

    public function test_design_queue_resource_exposes_deadlines_and_customer_phone(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'deadline' => '2026-12-20',
                'items' => [
                    $this->item(['deadline' => '2026-12-18']),
                    $this->item(),
                ],
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $overrideOrder = Order::query()->where('invoice_id', $invoiceId)->whereNotNull('deadline')->sole();
        $fallbackOrder = Order::query()->where('invoice_id', $invoiceId)->whereNull('deadline')->sole();
        $overrideId = (string) $overrideOrder->id;
        $fallbackId = (string) $fallbackOrder->id;

        $rows = collect($this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->json('data'))
            ->keyBy('id');

        $this->assertSame('2026-12-18', $rows[$overrideId]['deadline']);
        $this->assertSame('2026-12-18', $rows[$overrideId]['effective_deadline']);
        $this->assertNull($rows[$fallbackId]['deadline']);
        $this->assertSame('2026-12-20', $rows[$fallbackId]['effective_deadline']);
        $this->assertSame('08123456789', $rows[$overrideId]['customer_phone']);
        $this->assertSame('08123456789', $rows[$fallbackId]['customer_phone']);
    }

    public function test_production_queue_sorts_by_coalesced_deadline_with_override_precedence_and_nulls_last(): void
    {
        $branch = $this->branch('Production Deadline Branch');
        $actor = $this->user('production', $branch);

        $sameDeadlineA = $this->makeInvoice($branch, 'INV-PROD-DEAD-A', 2, '2026-06-10');
        $sameDeadlineB = $this->makeInvoice($branch, 'INV-PROD-DEAD-B', 2, '2026-06-10');
        $sameDeadlineC = $this->makeInvoice($branch, 'INV-PROD-DEAD-C', 2, '2026-06-10');
        $nullInvoice = $this->makeInvoice($branch, 'INV-PROD-DEAD-NULL', 2, null);
        $laterInvoice = $this->makeInvoice($branch, 'INV-PROD-DEAD-LATER', 2, '2026-06-12');

        $overrideLater = $this->makeOrder($sameDeadlineA, '2026-06-15');
        $overrideEarlier = $this->makeOrder($sameDeadlineB, '2026-06-05');
        $fallback = $this->makeOrder($sameDeadlineC, null);
        $nullBoth = $this->makeOrder($nullInvoice, null);
        $overrideOnOtherInvoice = $this->makeOrder($laterInvoice, '2026-06-02');

        $ascending = collect($this->actingAs($actor)
            ->getJson('/api/v1/production/queue?sort=deadline&direction=asc')
            ->assertOk()
            ->json('data'));

        $this->assertSame([
            $overrideOnOtherInvoice->id,
            $overrideEarlier->id,
            $fallback->id,
            $overrideLater->id,
            $nullBoth->id,
        ], $ascending->pluck('id')->all());

        $byId = $ascending->keyBy('id');
        $this->assertSame('2026-06-15', $byId[$overrideLater->id]['deadline']);
        $this->assertSame('2026-06-15', $byId[$overrideLater->id]['effective_deadline']);
        $this->assertNull($byId[$fallback->id]['deadline']);
        $this->assertSame('2026-06-10', $byId[$fallback->id]['effective_deadline']);
        $this->assertNull($byId[$nullBoth->id]['deadline']);
        $this->assertNull($byId[$nullBoth->id]['effective_deadline']);

        $this->assertNoMoneyKeys($ascending->all());

        $descending = collect($this->actingAs($actor)
            ->getJson('/api/v1/production/queue?sort=deadline&direction=desc')
            ->assertOk()
            ->json('data'));

        $this->assertSame([
            $overrideLater->id,
            $fallback->id,
            $overrideEarlier->id,
            $overrideOnOtherInvoice->id,
            $nullBoth->id,
        ], $descending->pluck('id')->all());
    }

    public function test_design_queue_sorts_by_coalesced_deadline_with_override_precedence_and_nulls_last(): void
    {
        $sameDeadlineA = $this->makeInvoice($this->branchOne, 'INV-DES-DEAD-A', 2, '2026-06-10');
        $sameDeadlineB = $this->makeInvoice($this->branchOne, 'INV-DES-DEAD-B', 2, '2026-06-10');
        $sameDeadlineC = $this->makeInvoice($this->branchOne, 'INV-DES-DEAD-C', 2, '2026-06-10');
        $nullInvoice = $this->makeInvoice($this->branchOne, 'INV-DES-DEAD-NULL', 2, null);
        $laterInvoice = $this->makeInvoice($this->branchOne, 'INV-DES-DEAD-LATER', 2, '2026-06-12');

        $overrideLater = $this->makeOrder($sameDeadlineA, '2026-06-15', true, 0, 0);
        $overrideEarlier = $this->makeOrder($sameDeadlineB, '2026-06-05', true, 0, 0);
        $fallback = $this->makeOrder($sameDeadlineC, null, true, 0, 0);
        $nullBoth = $this->makeOrder($nullInvoice, null, true, 0, 0);
        $overrideOnOtherInvoice = $this->makeOrder($laterInvoice, '2026-06-02', true, 0, 0);

        $ascending = collect($this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?sort=deadline&direction=asc')
            ->assertOk()
            ->json('data'));

        $this->assertSame([
            $overrideOnOtherInvoice->id,
            $overrideEarlier->id,
            $fallback->id,
            $overrideLater->id,
            $nullBoth->id,
        ], $ascending->pluck('id')->all());

        $descending = collect($this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?sort=deadline&direction=desc')
            ->assertOk()
            ->json('data'));

        $this->assertSame([
            $overrideLater->id,
            $fallback->id,
            $overrideEarlier->id,
            $overrideOnOtherInvoice->id,
            $nullBoth->id,
        ], $descending->pluck('id')->all());
    }

    public function test_create_and_update_endpoints_enforce_auth_and_branch_scope(): void
    {
        $payload = $this->payload([
            'items' => [$this->item(['deadline' => '2026-12-20'])],
        ]);

        $this->postJson('/api/v1/invoices', $payload)->assertUnauthorized();
        $this->putJson('/api/v1/invoices/'.Str::uuid().'/items', $payload)->assertUnauthorized();

        foreach ([$this->cashier, $this->manager, $this->owner, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/invoices', $payload)
                ->assertForbidden();
        }

        $this->actingAs($this->branchlessDesigner)
            ->postJson('/api/v1/invoices', $payload)
            ->assertForbidden();

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $payload)
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');
        $updatePayload = [
            'items' => [$this->item(['id' => $orderId, 'deadline' => '2026-12-21'])],
        ];

        $this->actingAs($this->cashier)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", $updatePayload)
            ->assertForbidden();

        $this->actingAs($this->otherDesigner)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", $updatePayload)
            ->assertForbidden();

        $this->actingAs($this->branchlessDesigner)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", $updatePayload)
            ->assertForbidden();
    }

    private function assertNoMoneyKeys(mixed $payload): void
    {
        if (! is_array($payload)) {
            return;
        }

        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, [
                    'unit_price',
                    'subtotal',
                    'cost',
                    'profit',
                    'total_cost',
                    'total_profit',
                    'grand_total',
                ]);
                $this->assertDoesNotMatchRegularExpression(
                    '/price|cost|profit|discount|receivable|payment|total|subtotal|dp_amount|grand_total/i',
                    $key
                );
            }

            if (is_array($value)) {
                $this->assertNoMoneyKeys($value);
            }
        }
    }

    private function makeInvoice(Branch $branch, string $number, int $status, ?string $deadline): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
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
            'deadline' => $deadline,
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    private function makeOrder(
        Invoice $invoice,
        ?string $deadline,
        bool $requiresDesign = false,
        int $status = 0,
        int $designStatus = 2,
    ): Order {
        return Order::create([
            'invoice_id' => $invoice->id,
            'designer_id' => $requiresDesign ? $this->designer->id : null,
            'file_name' => 'deadline-'.Str::lower(Str::random(8)).'.pdf',
            'notes' => 'Deadline job',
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
            'requires_design' => $requiresDesign,
            'design_mode' => $requiresDesign ? 'design_service' : 'file_ready',
            'design_status' => $designStatus,
            'priority' => 1,
            'deadline' => $deadline,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'discount' => 0,
            'deadline' => '2026-12-20',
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
            'notes' => 'Deadline item',
            'quantity' => 2,
            'width' => 2,
            'length' => 3,
            'is_manual_price' => false,
        ], $overrides);
    }
}
