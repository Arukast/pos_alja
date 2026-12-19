<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class DesignQueueApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const MONEY_KEYS = [
        'unit_price',
        'subtotal',
        'cost',
        'profit',
        'discount',
        'dp_amount',
        'accounts_receivable',
        'grand_total',
        'total_cost',
        'total_profit',
    ];

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $designer;

    private User $cashier;

    private User $production;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Queue Customer',
            'type' => 'Reguler',
        ]);
    }

    public function test_guest_cashier_production_and_unassigned_staff_are_denied(): void
    {
        $this->getJson('/api/v1/design/queue')->assertUnauthorized();

        foreach ([$this->cashier, $this->production] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/design/queue')
                ->assertForbidden();
        }

        $unassignedDesigner = $this->user('designer', null);
        $this->actingAs($unassignedDesigner)
            ->getJson('/api/v1/design/queue')
            ->assertForbidden();

        $unassignedManager = $this->user('manager', null);
        $this->actingAs($unassignedManager)
            ->getJson('/api/v1/design/queue')
            ->assertForbidden();
    }

    public function test_queue_is_scoped_by_branch_for_staff_and_filterable_by_owner(): void
    {
        $branchOneOrder = $this->order($this->invoice($this->branchOne, 'INV-B1-QUEUE'));
        $branchTwoOrder = $this->order($this->invoice($this->branchTwo, 'INV-B2-QUEUE'));

        $designerIds = $this->ids($this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->json('data'));
        $this->assertSame([$branchOneOrder->id], $designerIds);

        $managerIds = $this->ids($this->actingAs($this->manager)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->json('data'));
        $this->assertSame([$branchOneOrder->id], $managerIds);

        $branchTwoManager = $this->user('manager', $this->branchTwo);
        $this->assertSame(
            [$branchTwoOrder->id],
            $this->ids($this->actingAs($branchTwoManager)
                ->getJson('/api/v1/design/queue')
                ->assertOk()
                ->json('data'))
        );

        $this->assertCount(2, $this->actingAs($this->owner)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->json('data'));

        $this->assertSame(
            [$branchOneOrder->id],
            $this->ids($this->actingAs($this->owner)
                ->getJson('/api/v1/design/queue?branch_id='.$this->branchOne->id)
                ->assertOk()
                ->json('data'))
        );

        $this->assertCount(2, $this->actingAs($this->owner)
            ->getJson('/api/v1/design/queue?branch_id=all')
            ->assertOk()
            ->json('data'));
    }

    public function test_owner_sees_every_branch_and_manager_sees_only_its_own(): void
    {
        $branchOneOrder = $this->order($this->invoice($this->branchOne, 'INV-SCOPE-B1'));
        $branchTwoOrder = $this->order($this->invoice($this->branchTwo, 'INV-SCOPE-B2'));

        $ownerIds = $this->ids($this->actingAs($this->owner)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->json('data'));
        $expected = [$branchOneOrder->id, $branchTwoOrder->id];
        sort($ownerIds);
        sort($expected);
        $this->assertSame($expected, $ownerIds);

        $this->assertSame(
            [$branchOneOrder->id],
            $this->ids($this->actingAs($this->manager)
                ->getJson('/api/v1/design/queue')
                ->assertOk()
                ->json('data'))
        );
    }

    public function test_default_queue_returns_only_actionable_design_statuses(): void
    {
        $pending = $this->order($this->invoice($this->branchOne, 'INV-DESIGN-0'), 0, true, 0, 0, '2026-01-01');
        $inProgress = $this->order($this->invoice($this->branchOne, 'INV-DESIGN-1'), 1, true, 0, 0, '2026-01-02');
        $this->order($this->invoice($this->branchOne, 'INV-DESIGN-2'), 2);

        $response = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertSame(
            [$pending->id, $inProgress->id],
            $this->ids($response->json('data'))
        );
    }

    public function test_queue_excludes_no_design_cancelled_invoice_and_cancelled_order_rows(): void
    {
        $visible = $this->order($this->invoice($this->branchOne, 'INV-QUEUE-VISIBLE'));

        $cancelledInvoice = $this->invoice($this->branchOne, 'INV-QUEUE-CANCEL-INVOICE', 3);
        $this->order($cancelledInvoice);

        $cancelledOrder = $this->invoice($this->branchOne, 'INV-QUEUE-CANCEL-ORDER');
        $this->order($cancelledOrder, 0, true, 4);

        $noDesign = $this->invoice($this->branchOne, 'INV-QUEUE-NO-DESIGN');
        $this->order($noDesign, 0, false);

        $response = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame([$visible->id], $this->ids($response->json('data')));
    }

    public function test_status_filter_returns_approved_rows_and_rejects_unknown_status(): void
    {
        $approved = $this->order($this->invoice($this->branchOne, 'INV-QUEUE-APPROVED'), 2);
        $this->order($this->invoice($this->branchOne, 'INV-QUEUE-PENDING'), 0);

        $response = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?status=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.design_status', 2);

        $this->assertSame([$approved->id], $this->ids($response->json('data')));

        $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?status=3')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?status=abc')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_search_matches_invoice_number_file_name_and_customer_name(): void
    {
        $invoiceMatch = $this->order(
            $this->invoice($this->branchOne, 'INV-QUEUE-FINDME'),
            0,
            true,
            0,
            0,
            null,
            'alpha.pdf'
        );

        $fileMatch = $this->order(
            $this->invoice($this->branchOne, 'INV-QUEUE-FILE'),
            0,
            true,
            0,
            0,
            null,
            'logo-findme.pdf'
        );

        $customer = Customer::create(['name' => 'Findme Customer', 'type' => 'Reguler']);
        $customerInvoice = Invoice::create([
            'invoice_number' => 'INV-QUEUE-CUSTOMER',
            'branch_id' => $this->branchOne->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'designer_id' => $this->designer->id,
            'status' => 2,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 50000,
            'grand_total' => 50000,
            'total_cost' => 0,
            'total_profit' => 50000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);
        $customerMatch = $this->order($customerInvoice, 0, true, 0, 0, null, 'beta.pdf');

        $this->assertSame(
            [$invoiceMatch->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue?search=INV-QUEUE-FINDME')
                ->assertOk()
                ->json('data'))
        );

        $this->assertSame(
            [$fileMatch->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue?search=logo-findme')
                ->assertOk()
                ->json('data'))
        );

        $this->assertSame(
            [$customerMatch->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue?search=Findme Customer')
                ->assertOk()
                ->json('data'))
        );

        $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?search='.str_repeat('a', 101))
            ->assertStatus(422)
            ->assertJsonValidationErrors('search');
    }

    public function test_sort_options_are_accepted_and_ordered(): void
    {
        $low = $this->order(
            $this->invoice($this->branchOne, 'INV-SORT-LOW', 2, now()->addDay()->toDateString()),
            0,
            true,
            0,
            1,
            '2026-02-01'
        );

        $high = $this->order(
            $this->invoice($this->branchOne, 'INV-SORT-HIGH', 2, now()->addDays(2)->toDateString()),
            1,
            true,
            0,
            5,
            '2026-02-02'
        );

        $nullDeadline = $this->order(
            $this->invoice($this->branchOne, 'INV-SORT-NULL', 2, null),
            0,
            true,
            0,
            3,
            '2026-01-31'
        );

        $this->assertSame(
            [$high->id, $nullDeadline->id, $low->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue?sort=priority&direction=desc')
                ->assertOk()
                ->json('data'))
        );

        $this->assertSame(
            [$low->id, $nullDeadline->id, $high->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue?sort=priority&direction=asc')
                ->assertOk()
                ->json('data'))
        );

        // Null deadlines stay last in both directions.
        $this->assertSame(
            [$low->id, $high->id, $nullDeadline->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue?sort=deadline&direction=asc')
                ->assertOk()
                ->json('data'))
        );

        $this->assertSame(
            [$high->id, $low->id, $nullDeadline->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue?sort=deadline&direction=desc')
                ->assertOk()
                ->json('data'))
        );

        $this->assertSame(
            [$nullDeadline->id, $low->id, $high->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue?sort=ordered_at&direction=asc')
                ->assertOk()
                ->json('data'))
        );

        $designStatusRows = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?sort=design_status&direction=desc')
            ->assertOk()
            ->json('data');

        $this->assertSame($high->id, $designStatusRows[0]['id']);

        $remaining = [$designStatusRows[1]['id'], $designStatusRows[2]['id']];
        sort($remaining);
        $expectedRemaining = [$low->id, $nullDeadline->id];
        sort($expectedRemaining);
        $this->assertSame($expectedRemaining, $remaining);

        $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?sort=unit_price')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?sort=priority&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_default_order_is_priority_then_deadline_with_nulls_last_then_ordered_at(): void
    {
        $topPriority = $this->order(
            $this->invoice($this->branchOne, 'INV-DEFAULT-TOP', 2, null),
            0,
            true,
            0,
            5,
            '2026-01-01'
        );

        $lateOrdered = $this->order(
            $this->invoice($this->branchOne, 'INV-DEFAULT-LATE', 2, now()->addDay()->toDateString()),
            0,
            true,
            0,
            0,
            '2026-02-02'
        );

        $earlyOrdered = $this->order(
            $this->invoice($this->branchOne, 'INV-DEFAULT-EARLY', 2, now()->addDay()->toDateString()),
            0,
            true,
            0,
            0,
            '2026-02-01'
        );

        $laterDeadline = $this->order(
            $this->invoice($this->branchOne, 'INV-DEFAULT-LATER', 2, now()->addDays(2)->toDateString()),
            0,
            true,
            0,
            0,
            '2026-01-15'
        );

        $noDeadline = $this->order(
            $this->invoice($this->branchOne, 'INV-DEFAULT-NULL', 2, null),
            0,
            true,
            0,
            0,
            '2025-12-01'
        );

        $this->assertSame(
            [$topPriority->id, $earlyOrdered->id, $lateOrdered->id, $laterDeadline->id, $noDeadline->id],
            $this->ids($this->actingAs($this->designer)
                ->getJson('/api/v1/design/queue')
                ->assertOk()
                ->json('data'))
        );
    }

    public function test_invoice_status_is_exposed_without_money_or_gating_change(): void
    {
        $this->order($this->invoice($this->branchOne, 'INV-STATUS-UNPAID', 0));
        $this->order($this->invoice($this->branchOne, 'INV-STATUS-DP', 1));
        $this->order($this->invoice($this->branchOne, 'INV-STATUS-PAID', 2));
        $this->order($this->invoice($this->branchTwo, 'INV-STATUS-OTHER', 2));

        $this->getJson('/api/v1/design/queue')->assertUnauthorized();
        $this->actingAs($this->cashier)
            ->getJson('/api/v1/design/queue')
            ->assertForbidden();

        $rows = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->json('data');

        $statuses = [];
        foreach ($rows as $row) {
            $statuses[$row['invoice_number']] = $row['invoice_status'];

            foreach (self::MONEY_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $row);
            }
        }

        $this->assertSame(0, $statuses['INV-STATUS-UNPAID']);
        $this->assertSame(1, $statuses['INV-STATUS-DP']);
        $this->assertSame(2, $statuses['INV-STATUS-PAID']);
        $this->assertArrayNotHasKey('INV-STATUS-OTHER', $statuses);
    }

    public function test_response_has_no_money_keys(): void
    {
        $product = Product::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Banner Queue',
        ]);

        $invoice = $this->invoice($this->branchOne, 'INV-QUEUE-MONEY');
        $invoice->update(['designer_id' => null]);

        $order = $this->order(
            $invoice,
            0,
            true,
            0,
            0,
            null,
            'money.pdf',
            $product
        );

        $response = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk();

        $rows = $response->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame(0, $rows[0]['status']);
        $this->assertSame([
            'id',
            'designer_id',
            'designer',
            'invoice_designer',
            'invoice_number',
            'customer_name',
            'customer_phone',
            'product_name',
            'file_name',
            'notes',
            'area',
            'quantity',
            'ordered_at',
            'status',
            'deadline',
            'effective_deadline',
            'priority',
            'invoice_status',
            'design_status',
            'design_mode',
            'design_fee',
        ], array_keys($rows[0]));

        foreach ($rows as $row) {
            foreach (self::MONEY_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $row);
            }
        }

        $this->assertSame($order->id, $rows[0]['id']);
        $this->assertSame('INV-QUEUE-MONEY', $rows[0]['invoice_number']);
        $this->assertSame('Queue Customer', $rows[0]['customer_name']);
        $this->assertSame('Banner Queue', $rows[0]['product_name']);
        $this->assertSame('money.pdf', $rows[0]['file_name']);
        $this->assertNull($rows[0]['designer_id']);
        $this->assertNull($rows[0]['designer']);
        $this->assertNull($rows[0]['invoice_designer']);
    }

    public function test_queue_exposes_designer_id_for_unclaimed_and_claimed_orders(): void
    {
        $unclaimed = $this->order($this->invoice($this->branchOne, 'INV-QUEUE-ID-NULL'));
        $claimed = $this->order($this->invoice($this->branchOne, 'INV-QUEUE-ID-CLAIMED'));
        $claimed->update(['designer_id' => $this->manager->id]);

        $rows = $this->actingAs($this->owner)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->json('data');

        $byInvoice = [];
        foreach ($rows as $row) {
            $byInvoice[$row['invoice_number']] = $row;
        }

        $this->assertSame($unclaimed->id, $byInvoice['INV-QUEUE-ID-NULL']['id']);
        $this->assertNull($byInvoice['INV-QUEUE-ID-NULL']['designer_id']);
        $this->assertSame($claimed->id, $byInvoice['INV-QUEUE-ID-CLAIMED']['id']);
        $this->assertSame($this->manager->id, $byInvoice['INV-QUEUE-ID-CLAIMED']['designer_id']);
    }

    public function test_queue_exposes_claimant_and_submitter_identities(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-QUEUE-IDENTITY');
        $order = $this->order($invoice);
        $order->update(['designer_id' => $this->manager->id]);

        $rows = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame([
            'id' => $this->manager->id,
            'name' => $this->manager->name,
        ], $rows[0]['designer']);
        $this->assertSame([
            'id' => $this->designer->id,
            'name' => $this->designer->name,
        ], $rows[0]['invoice_designer']);
    }

    public function test_file_ready_orders_are_excluded_and_design_service_orders_are_included(): void
    {
        $fileReady = $this->order($this->invoice($this->branchOne, 'INV-QUEUE-FILE-READY'), 2, false);
        $fileReady->update(['design_mode' => 'file_ready']);

        $service = $this->order($this->invoice($this->branchOne, 'INV-QUEUE-DESIGN-SERVICE'));
        $service->update(['design_mode' => 'design_service']);

        $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $service->id)
            ->assertJsonPath('data.0.design_mode', 'design_service');
    }

    public function test_status_2_excludes_file_ready_orders_even_when_requires_design_is_true(): void
    {
        $fileReady = $this->order($this->invoice($this->branchOne, 'INV-QUEUE-FILE-READY-APPROVED'), 2, true);
        $fileReady->update(['design_mode' => 'file_ready']);

        $service = $this->order($this->invoice($this->branchOne, 'INV-QUEUE-SERVICE-APPROVED'), 2, true);
        $service->update(['design_mode' => 'design_service']);

        $response = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue?status=2')
            ->assertOk();

        $this->assertSame([$service->id], $this->ids($response->json('data')));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    private function invoice(
        Branch $branch,
        string $number,
        int $status = 2,
        ?string $deadline = 'default'
    ): Invoice {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 50000,
            'grand_total' => 50000,
            'total_cost' => 0,
            'total_profit' => 50000,
            'deadline' => $deadline === 'default' ? now()->addDay()->toDateString() : $deadline,
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    private function order(
        Invoice $invoice,
        int $designStatus = 0,
        bool $requiresDesign = true,
        int $status = 0,
        int $priority = 1,
        ?string $orderedAt = null,
        ?string $fileName = null,
        ?Product $product = null
    ): Order {
        return Order::create([
            'invoice_id' => $invoice->id,
            'product_id' => $product?->id,
            'file_name' => $fileName ?? 'design-'.Str::upper(Str::random(6)).'.pdf',
            'notes' => 'Design queue job',
            'area' => 1,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 50000,
            'cost' => 0,
            'profit' => 50000,
            'ordered_at' => $orderedAt ?? now()->toDateString(),
            'status' => $status,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => $requiresDesign,
            'design_status' => $designStatus,
            'design_approved_at' => $designStatus === 2 ? now() : null,
            'priority' => $priority,
        ]);
    }
}
