<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\StockLedger;
use App\Models\User;
use App\Models\WastedMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ProductionApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private User $otherProduction;

    private Material $materialOne;

    private Material $materialTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
        $this->otherProduction = $this->user('production', $this->branchTwo);

        $customer = Customer::create(['name' => 'Jane Customer', 'type' => 'Reguler']);

        $invoiceOne = $this->invoice($this->branchOne, $customer, 'INV-B1-001');
        $invoiceTwo = $this->invoice($this->branchTwo, $customer, 'INV-B2-001');

        $branchOneOrder = $this->order($invoiceOne, 0);
        $this->order($invoiceOne, 1);
        $this->order($invoiceOne, 2);
        $this->order($invoiceOne, 3);
        $branchTwoOrder = $this->order($invoiceTwo, 0);
        $this->order($invoiceTwo, 3);

        $this->materialOne = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => ProductCategory::create([
                'name' => 'Large Format',
                'calculation_archetype' => 'surface_area',
            ])->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 15000,
        ]);

        $this->materialTwo = Material::create([
            'name' => 'Paper Roll',
            'product_category_id' => $this->materialOne->product_category_id,
            'type' => 'roll',
            'cost' => 5000,
            'price' => 7000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->materialOne->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 2,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->materialTwo->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 4,
            'min_stock' => 1,
        ]);

        WastedMaterial::create([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $this->materialOne->id,
            'order_id' => $branchOneOrder->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 2,
            'dimensions' => '1.2m',
            'notes' => 'Failed print',
        ]);

        WastedMaterial::create([
            'branch_id' => $this->branchTwo->id,
            'logged_at' => now(),
            'material_id' => $this->materialTwo->id,
            'order_id' => $branchTwoOrder->id,
            'designer_id' => $this->otherProduction->id,
            'operator_id' => $this->otherProduction->id,
            'quantity' => 5,
            'notes' => 'Other branch waste',
        ]);
    }

    public function test_queue_is_branch_scoped_and_has_no_money(): void
    {
        $profileResponse = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?sort=created_at&direction=desc')
            ->assertOk()
            ->assertJsonMissingPath('data.0.unit_price')
            ->assertJsonMissingPath('data.0.subtotal')
            ->assertJsonMissingPath('data.0.cost')
            ->assertJsonMissingPath('data.0.profit')
            ->assertJsonMissingPath('data.0.invoice.grand_total');

        $this->assertCount(3, $profileResponse->json('data'));
        $this->assertContains(3, collect($profileResponse->json('data'))->pluck('status')->all());
        $this->assertMoneyFree($profileResponse->json('data'));

        $ownerResponse = $this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        $this->assertCount(5, $ownerResponse->json('data'));

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->assertJsonMissingPath('data.0.unit_price');
    }

    public function test_queue_exposes_integer_priority_without_priority_fee(): void
    {
        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->assertJsonMissingPath('data.0.priority_fee')
            ->assertJsonMissingPath('data.0.priority_fee_type')
            ->assertJsonMissingPath('data.0.priority_fee_value')
            ->assertJsonMissingPath('data.0.invoice.priority_fee')
            ->assertJsonMissingPath('data.0.invoice.priority_fee_type')
            ->assertJsonMissingPath('data.0.invoice.priority_fee_value');

        foreach ($response->json('data') as $row) {
            $this->assertIsInt($row['priority']);
        }
    }

    public function test_queue_filters_by_status_and_rejects_unknown_status(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?status=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 0);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?status=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 1);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?status=3')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 3);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue?status=3')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?status=2')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?status=abc')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_queue_hides_orders_on_unpaid_invoices_for_branch_and_owner_all(): void
    {
        $customer = Customer::create(['name' => 'Unpaid Customer', 'type' => 'Reguler']);

        $unpaidOne = $this->invoice($this->branchOne, $customer, 'INV-B1-UNPAID');
        $unpaidOne->update(['status' => 0]);
        $unpaidOrderOne = $this->order($unpaidOne, 0);

        $unpaidTwo = $this->invoice($this->branchTwo, $customer, 'INV-B2-UNPAID');
        $unpaidTwo->update(['status' => 0]);
        $unpaidOrderTwo = $this->order($unpaidTwo, 0);

        $branchIds = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertCount(3, $branchIds);
        $this->assertNotContains($unpaidOrderOne->id, $branchIds);

        $paidBranchTwoId = Order::query()
            ->whereHas('invoice', fn ($query) => $query->where('branch_id', $this->branchTwo->id)->where('status', 1))
            ->value('id');
        $this->assertNotContains($paidBranchTwoId, $branchIds);

        $ownerIds = collect($this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertCount(5, $ownerIds);
        $this->assertNotContains($unpaidOrderOne->id, $ownerIds);
        $this->assertNotContains($unpaidOrderTwo->id, $ownerIds);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue?branch_id=all')
            ->assertOk()->assertJsonCount(5, 'data');
    }

    public function test_summary_counts_exclude_orders_on_unpaid_invoices(): void
    {
        $customer = Customer::create(['name' => 'Unpaid Customer', 'type' => 'Reguler']);

        $unpaidOne = $this->invoice($this->branchOne, $customer, 'INV-B1-UNPAID');
        $unpaidOne->update(['status' => 0]);
        foreach ([0, 1, 2, 3] as $status) {
            $this->order($unpaidOne, $status);
        }

        $unpaidTwo = $this->invoice($this->branchTwo, $customer, 'INV-B2-UNPAID');
        $unpaidTwo->update(['status' => 0]);
        $this->order($unpaidTwo, 0);
        $this->order($unpaidTwo, 3);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('processing', 1)
            ->assertJsonPath('completed_today', 1)
            ->assertJsonPath('failed', 1);

        $this->actingAs($this->otherProduction)
            ->getJson('/api/v1/production/summary')->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('failed', 1);
    }

    public function test_unassigned_staff_see_no_queue_rows_or_summary_counts(): void
    {
        $customer = Customer::create(['name' => 'Global Customer', 'type' => 'Reguler']);
        $orphanInvoice = $this->invoice(null, $customer, 'INV-GLOBAL-001');
        $this->order($orphanInvoice, 0);

        $unassigned = $this->user('production', null);

        $this->actingAs($unassigned)
            ->getJson('/api/v1/production/queue')
            ->assertForbidden();

        $this->actingAs($unassigned)
            ->getJson('/api/v1/production/summary')
            ->assertForbidden();

        $this->actingAs($this->user('owner', null))
            ->getJson('/api/v1/production/queue')
            ->assertOk();
    }

    public function test_non_owner_cannot_escape_branch_or_pass_all_to_the_queue(): void
    {
        $branchOneIds = $this->queueOrderIds($this->branchOne);
        $branchTwoIds = $this->queueOrderIds($this->branchTwo);
        $allIds = array_merge($branchOneIds, $branchTwoIds);

        $this->assertCount(3, $branchOneIds);
        $this->assertCount(2, $branchTwoIds);

        foreach ([$this->production, $this->cashier] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/production/queue?branch_id=all')
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');

            $this->actingAs($actor)
                ->getJson('/api/v1/production/queue?branch_id='.$this->branchTwo->id)
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');

            $ownBranch = $this->actingAs($actor)
                ->getJson('/api/v1/production/queue?branch_id='.$this->branchOne->id)
                ->assertOk();

            $this->assertEqualsCanonicalizing($branchOneIds, $this->queueIds($ownBranch));

            $omitted = $this->actingAs($actor)
                ->getJson('/api/v1/production/queue')
                ->assertOk();

            $this->assertEqualsCanonicalizing($branchOneIds, $this->queueIds($omitted));
            $this->assertMoneyFree($omitted->json('data'));
        }

        $ownerBranchTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue?branch_id='.$this->branchTwo->id)
            ->assertOk();

        $this->assertEqualsCanonicalizing($branchTwoIds, $this->queueIds($ownerBranchTwo));

        $ownerAll = $this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue?branch_id=all')
            ->assertOk();

        $this->assertEqualsCanonicalizing($allIds, $this->queueIds($ownerAll));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/production/queue?branch_id=00000000-0000-0000-0000-000000000000')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->user('production', null))
            ->getJson('/api/v1/production/queue')
            ->assertForbidden();
    }

    public function test_queue_searches_invoice_number_and_file_name(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?search=INV-B1-001')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?search=job-1.pdf')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 1);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?search=job-3.pdf&status=3')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 3);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?search=no-such-job')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_queue_search_guards_the_uuid_id_column_from_non_uuid_text(): void
    {
        $orderId = (string) Order::query()->where('file_name', 'job-1.pdf')->value('id');

        $this->assertNotSame('', $orderId);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?search=not-a-uuid')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?search='.$orderId)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $orderId);
    }

    public function test_summary_counts_match_fixtures_and_are_production_only(): void
    {
        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('processing', 1)
            ->assertJsonPath('completed_today', 1)
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('waste_today_by_unit.0.unit', 'm2')
            ->assertJsonMissingPath('waste_today');

        $this->assertEquals([['unit' => 'm2', 'quantity' => 2]], $response->json('waste_today_by_unit'));

        $otherResponse = $this->actingAs($this->otherProduction)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('processing', 0)
            ->assertJsonPath('completed_today', 0)
            ->assertJsonPath('failed', 1);

        $this->assertEquals([['unit' => 'pcs', 'quantity' => 5]], $otherResponse->json('waste_today_by_unit'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/production/summary')
            ->assertForbidden();

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/production/summary')
            ->assertForbidden();
    }

    public function test_waste_kpi_groups_by_unit_and_keeps_soft_deleted_units(): void
    {
        $lembar = Material::create([
            'name' => 'Sticker Sheet',
            'product_category_id' => $this->materialOne->product_category_id,
            'type' => 'sheet',
            'unit' => 'lembar',
            'cost' => 1000,
            'price' => 2000,
        ]);

        WastedMaterial::create([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $lembar->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 1.5,
            'notes' => 'Trim waste',
        ]);

        $expected = [
            ['unit' => 'lembar', 'quantity' => 1.5],
            ['unit' => 'm2', 'quantity' => 2],
        ];

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('waste_today_by_unit.0.unit', 'lembar')
            ->assertJsonPath('waste_today_by_unit.1.unit', 'm2');

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonMissingPath('waste_today');

        $this->assertEquals($expected, $response->json('waste_today_by_unit'));

        $this->materialOne->delete();

        $this->assertEquals($expected, $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->json('waste_today_by_unit'));
    }

    public function test_waste_list_is_branch_scoped_and_production_only(): void
    {
        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/waste?sort=created_at&direction=desc')
            ->assertOk()
            ->assertJsonMissingPath('data.0.cost')
            ->assertJsonMissingPath('data.0.machine');

        $this->assertCount(1, $response->json('data'));
        $this->assertSame($this->materialOne->id, $response->json('data.0.material.id'));
        $this->assertSame('m2', $response->json('data.0.material.unit'));
        $this->assertNotNull($response->json('data.0.order_id'));

        foreach ([$this->owner, $this->manager, $this->cashier, $this->designer] as $user) {
            $this->actingAs($user)->getJson('/api/v1/waste')->assertForbidden();
        }
    }

    public function test_waste_list_resolves_a_soft_deleted_material(): void
    {
        $this->materialOne->delete();

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/waste')
            ->assertOk()
            ->assertJsonMissingPath('data.0.material.cost');

        $this->assertCount(1, $response->json('data'));
        $this->assertSame($this->materialOne->id, $response->json('data.0.material.id'));
        $this->assertSame('Vinyl Roll', $response->json('data.0.material.name'));
        $this->assertSame('m2', $response->json('data.0.material.unit'));
    }

    public function test_queue_marks_a_failed_order_without_waste_as_has_waste_false(): void
    {
        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        $failed = collect($response->json('data'))->firstWhere('status', 3);

        $this->assertNotNull($failed);
        $this->assertArrayHasKey('has_waste', $failed);
        $this->assertFalse($failed['has_waste']);
    }

    public function test_queue_marks_has_waste_true_after_waste_is_recorded_for_the_failed_order(): void
    {
        $queue = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        $failed = collect($queue->json('data'))->firstWhere('status', 3);

        $this->assertNotNull($failed);

        WastedMaterial::create([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $this->materialOne->id,
            'order_id' => $failed['id'],
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 1,
        ]);

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        $row = collect($response->json('data'))->firstWhere('id', $failed['id']);

        $this->assertNotNull($row);
        $this->assertTrue($row['has_waste']);
    }

    public function test_waste_on_a_non_failed_order_does_not_mark_other_orders(): void
    {
        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        $rows = collect($response->json('data'));

        foreach ([0 => true, 1 => false, 3 => false] as $status => $hasWaste) {
            $row = $rows->firstWhere('status', $status);

            $this->assertNotNull($row);
            $this->assertSame($hasWaste, $row['has_waste']);
        }
    }

    public function test_waste_options_exclude_money_and_ignore_cross_branch_filter(): void
    {
        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/waste/options?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonMissingPath('materials.0.cost')
            ->assertJsonMissingPath('materials.0.price')
            ->assertJsonMissingPath('machines');

        $materialIds = collect($response->json('materials'))->pluck('id')->all();
        $designerIds = collect($response->json('designers'))->pluck('id')->all();

        $this->assertSame([$this->materialOne->id], $materialIds);
        $this->assertSame('m2', $response->json('materials.0.unit'));
        $this->assertSame([$this->designer->id], $designerIds);
    }

    public function test_waste_options_exclude_inactive_designers(): void
    {
        $this->designer->update(['is_active' => false]);

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/waste/options')
            ->assertOk();

        $this->assertNotContains(
            $this->designer->id,
            collect($response->json('designers'))->pluck('id')->all()
        );
    }

    public function test_queue_keeps_created_at_then_id_default_order_without_sort(): void
    {
        $customer = Customer::create(['name' => 'Default Order Customer', 'type' => 'Reguler']);
        $invoice = $this->invoice($this->branchOne, $customer, 'INV-B1-DEFAULT');

        $older = $this->order($invoice, 0);
        $older->forceFill(['created_at' => now()->subDay()])->save();

        $sameTime = now()->subHour();
        $first = $this->order($invoice, 0);
        $second = $this->order($invoice, 1);

        foreach ([$first, $second] as $order) {
            $order->forceFill(['created_at' => $sameTime])->save();
        }

        $ids = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $newIds = [$older->id, $first->id, $second->id];

        $actual = collect($ids)
            ->filter(fn (string $id): bool => in_array($id, $newIds, true))
            ->values()
            ->all();

        $expected = collect([$first->id, $second->id])
            ->sort()
            ->values()
            ->prepend($older->id)
            ->all();

        $this->assertSame($expected, $actual);
    }

    public function test_queue_rejects_unknown_sort_column(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_queue_rejects_invalid_direction(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?sort=file_name&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_queue_sorts_by_allowed_column_in_both_directions(): void
    {
        $ascending = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?sort=file_name&direction=asc')
            ->assertOk()
            ->json('data.0.file_name');

        $descending = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?sort=file_name&direction=desc')
            ->assertOk()
            ->json('data.0.file_name');

        $this->assertSame('job-0.pdf', $ascending);
        $this->assertSame('job-3.pdf', $descending);
    }

    public function test_production_cannot_sort_queue_by_a_money_field(): void
    {
        foreach (['unit_price', 'subtotal', 'cost', 'profit'] as $column) {
            $this->actingAs($this->production)
                ->getJson('/api/v1/production/queue?sort='.$column)
                ->assertStatus(422)
                ->assertJsonValidationErrors('sort');
        }
    }

    public function test_waste_list_validates_sort_params_and_rejects_money_fields(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/waste?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->actingAs($this->production)
            ->getJson('/api/v1/waste?sort=quantity&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');

        foreach (['cost', 'price'] as $column) {
            $this->actingAs($this->production)
                ->getJson('/api/v1/waste?sort='.$column)
                ->assertStatus(422)
                ->assertJsonValidationErrors('sort');
        }
    }

    public function test_waste_list_sorts_by_allowed_column_in_both_directions(): void
    {
        WastedMaterial::create([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $this->materialOne->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 9,
        ]);

        $ascending = $this->actingAs($this->production)
            ->getJson('/api/v1/waste?sort=quantity&direction=asc')
            ->assertOk()
            ->json('data.0.quantity');

        $descending = $this->actingAs($this->production)
            ->getJson('/api/v1/waste?sort=quantity&direction=desc')
            ->assertOk()
            ->json('data.0.quantity');

        $this->assertEquals(2, $ascending);
        $this->assertEquals(9, $descending);
    }

    public function test_main_m2_material_deducts_area_times_quantity_divided_by_yield(): void
    {
        $product = $this->product('Yield Banner', 'm2');
        $product->materials()->sync([$this->materialOne->id => ['yield_quantity' => '2.0000']]);

        $order = $this->order($this->invoiceOne(), 0, [
            'product_id' => $product->id,
            'material_id' => $this->materialOne->id,
            'area' => 2,
            'quantity' => 3,
        ]);

        $this->startOrder($order)->assertOk();

        $this->assertSame(7.0, $this->stock($this->materialOne));
        $this->assertEquals(3, (float) StockLedger::query()
            ->where('material_id', $this->materialOne->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'));
    }

    public function test_pcs_product_with_m2_material_deducts_quantity_divided_by_yield(): void
    {
        $product = $this->product('Yield X Banner', 'pcs');
        $product->materials()->sync([$this->materialOne->id => ['yield_quantity' => '2.0000']]);

        $order = $this->order($this->invoiceOne(), 0, [
            'product_id' => $product->id,
            'material_id' => $this->materialOne->id,
            'area' => 0,
            'quantity' => 2,
        ]);

        $this->startOrder($order)->assertOk();

        $this->assertSame(9.0, $this->stock($this->materialOne));
        $this->assertEquals(1, (float) StockLedger::query()
            ->where('material_id', $this->materialOne->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'));
    }

    public function test_non_positive_yield_falls_back_to_one(): void
    {
        $product = $this->product('Zero Yield Banner', 'm2');
        $product->materials()->sync([$this->materialOne->id => ['yield_quantity' => '0']]);

        $order = $this->order($this->invoiceOne(), 0, [
            'product_id' => $product->id,
            'material_id' => $this->materialOne->id,
            'area' => 2,
            'quantity' => 1,
        ]);

        $this->startOrder($order)->assertOk();

        $this->assertSame(8.0, $this->stock($this->materialOne));
    }

    public function test_production_responses_have_no_design_fee(): void
    {
        $queue = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk();

        foreach ($queue->json('data') as $row) {
            $this->assertArrayNotHasKey('design_fee', $row);
            $this->assertArrayNotHasKey('design_fee', $row['invoice'] ?? []);
        }

        $order = $this->order($this->invoiceOne(), 0, [
            'material_id' => null,
            'quantity' => 1,
        ]);

        $started = $this->startOrder($order)->assertOk();

        $this->assertArrayNotHasKey('design_fee', $started->json('order'));
    }

    public function test_start_deducts_main_bom_variant_and_attribute_materials(): void
    {
        $main = $this->stockedMaterial('Main V2', 'pcs');
        $bomMaterial = $this->stockedMaterial('BOM V2', 'pcs');
        $variantMaterial = $this->stockedMaterial('Variant V2', 'pcs');
        $attributeMaterial = $this->stockedMaterial('Attribute V2', 'pcs');
        $product = $this->product('V2 Composite', 'pcs');
        $product->update(['requires_material' => true]);
        $product->materials()->sync([$main->id => ['yield_quantity' => '1.0000']]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '0.5',
            'usage_basis' => 'per_unit',
            'include_price' => false,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'material_id' => $variantMaterial->id,
            'is_active' => true,
        ]);
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Finishing V2',
            'type' => 'finishing',
            'price' => 0,
            'cost' => 0,
            'material_id' => $attributeMaterial->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '1.0000',
            'is_active' => true,
        ]);
        $order = $this->order($this->invoiceOne(), 0, [
            'product_id' => $product->id,
            'material_id' => $main->id,
            'variant_id' => $variant->id,
            'variant_name' => $variant->name,
            'area' => 0,
            'quantity' => 2,
            'selected_attributes' => [$attribute->id],
            'attribute_quantities' => [$attribute->id => 1],
        ]);

        $response = $this->startOrder($order)
            ->assertOk()
            ->assertJsonPath('order.status', 1);

        // Main 2, BOM per_unit 0.5x2, variant blank 1x2, attribute per_pcs 1x1x2.
        $this->assertSame([
            $main->id => 2.0,
            $bomMaterial->id => 1.0,
            $variantMaterial->id => 2.0,
            $attributeMaterial->id => 2.0,
        ], [
            $main->id => 10.0 - $this->stock($main),
            $bomMaterial->id => 10.0 - $this->stock($bomMaterial),
            $variantMaterial->id => 10.0 - $this->stock($variantMaterial),
            $attributeMaterial->id => 10.0 - $this->stock($attributeMaterial),
        ]);

        foreach ([
            $main->id => 2,
            $bomMaterial->id => 1,
            $variantMaterial->id => 2,
            $attributeMaterial->id => 2,
        ] as $materialId => $used) {
            $this->assertEquals($used, (float) StockLedger::query()
                ->where('material_id', $materialId)
                ->where('reference_id', $order->id)
                ->where('type', 'usage')
                ->value('used_stock'));
        }

        $this->assertMoneyFree($response->json('order'));

        foreach ([
            'setup_fee',
            'setup_cost',
            'bom_sell',
            'bom_cost',
            'min_charge_amount',
            'applied_unit_price',
            'price_delta',
            'cost_delta',
            'tier_pricing_mode',
        ] as $moneyKey) {
            $this->assertArrayNotHasKey($moneyKey, $response->json('order'));
        }
    }

    public function test_unavailable_main_bom_and_variant_materials_return_materials_error_without_stock_movement(): void
    {
        $main = $this->stockedMaterial('Unavailable Main', 'pcs');
        $main->update(['is_active' => false]);
        $mainProduct = $this->product('Unavailable Main Product', 'pcs');
        $mainProduct->update(['requires_material' => true]);
        $mainOrder = $this->order($this->invoiceOne(), 0, [
            'product_id' => $mainProduct->id,
            'material_id' => $main->id,
            'area' => 0,
            'quantity' => 1,
        ]);

        $this->assertMaterialsUnavailable($mainOrder, [$main]);

        $bomMaterial = $this->stockedMaterial('Unavailable BOM', 'pcs');
        $bomMaterial->update(['is_active' => false]);
        $bomProduct = $this->product('Unavailable BOM Product', 'pcs');
        $bomProduct->update(['requires_material' => false]);
        ProductBomItem::create([
            'product_id' => $bomProduct->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1',
            'usage_basis' => 'per_unit',
            'include_price' => false,
        ]);
        $bomOrder = $this->order($this->invoiceOne(), 0, [
            'product_id' => $bomProduct->id,
            'material_id' => null,
            'area' => 0,
            'quantity' => 1,
        ]);

        $this->assertMaterialsUnavailable($bomOrder, [$bomMaterial]);

        $variantMaterial = $this->stockedMaterial('Unavailable Variant', 'pcs');
        $variantMaterial->update(['is_active' => false]);
        $variantProduct = $this->product('Unavailable Variant Product', 'pcs');
        $variantProduct->update(['requires_material' => false]);
        $variant = ProductVariant::create([
            'product_id' => $variantProduct->id,
            'name' => 'XL',
            'material_id' => $variantMaterial->id,
            'is_active' => true,
        ]);
        $variantOrder = $this->order($this->invoiceOne(), 0, [
            'product_id' => $variantProduct->id,
            'material_id' => null,
            'variant_id' => $variant->id,
            'area' => 0,
            'quantity' => 1,
        ]);

        $this->assertMaterialsUnavailable($variantOrder, [$variantMaterial]);
    }

    private function stockedMaterial(string $name, string $unit): Material
    {
        $material = Material::create([
            'name' => $name,
            'product_category_id' => $this->materialOne->product_category_id,
            'type' => 'roll',
            'unit' => $unit,
            'cost' => 1000,
            'price' => 2000,
            'is_active' => true,
        ]);
        MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        return $material;
    }

    /**
     * @param  list<Material>  $materials
     */
    private function assertMaterialsUnavailable(Order $order, array $materials): void
    {
        $this->startOrder($order)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['materials' => 'Bahan pada pesanan ini tidak tersedia.']);

        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 0,
            'operator_id' => null,
        ]);

        foreach ($materials as $material) {
            $this->assertSame(10.0, $this->stock($material));
        }
    }

    private function product(string $name, string $sellingUnit): Product
    {
        return Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => $name,
            'selling_unit' => $sellingUnit,
            'product_category_id' => $this->materialOne->product_category_id,
        ]);
    }

    private function invoiceOne(): Invoice
    {
        return Invoice::query()->where('invoice_number', 'INV-B1-001')->firstOrFail();
    }

    private function startOrder(Order $order): TestResponse
    {
        return $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$order->id}/start");
    }

    private function stock(Material $material): float
    {
        return (float) $material->stocks()
            ->where('branch_id', $this->branchOne->id)
            ->value('current_stock');
    }

    /**
     * @return list<string>
     */
    private function queueOrderIds(Branch $branch): array
    {
        return Order::query()
            ->whereHas('invoice', fn ($query) => $query->where('branch_id', $branch->id))
            ->whereIn('status', [0, 1, 3])
            ->pluck('id')
            ->all();
    }

    /**
     * @return list<string>
     */
    private function queueIds(TestResponse $response): array
    {
        return collect($response->json('data'))->pluck('id')->values()->all();
    }

    private function assertMoneyFree(mixed $payload): void
    {
        if (! is_array($payload)) {
            return;
        }

        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertDoesNotMatchRegularExpression(
                    '/price|cost|profit|discount|receivable|payment|total|subtotal|dp_amount|grand_total/i',
                    $key
                );
            }

            $this->assertMoneyFree($value);
        }
    }

    private function invoice(?Branch $branch, Customer $customer, string $number): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch?->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'designer_id' => $this->designer->id,
            'status' => 2,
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(Invoice $invoice, int $status, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'invoice_id' => $invoice->id,
            'file_name' => 'job-'.$status.'.pdf',
            'notes' => 'Production job',
            'area' => 2,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 100000,
            'cost' => 60000,
            'profit' => 40000,
            'ordered_at' => now()->toDateString(),
            'status' => $status,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => false,
            'design_status' => 2,
        ], $overrides));
    }
}
