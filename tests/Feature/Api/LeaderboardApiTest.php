<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\WastedMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class LeaderboardApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $production;

    private User $designerOne;

    private User $designerTwo;

    private Customer $customer;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
        $this->designerOne = $this->designer('Andi Designer', $this->branchOne);
        $this->designerTwo = $this->designer('Budi Designer', $this->branchTwo);

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 15000,
        ]);
    }

    public function test_leaderboard_requires_authentication(): void
    {
        $this->getJson('/api/v1/reports/designer-leaderboard')
            ->assertUnauthorized();
    }

    public function test_leaderboard_forbids_non_manager_roles_and_branchless_manager(): void
    {
        $branchlessManager = $this->user('manager', null);

        foreach ([$this->cashier, $this->designerOne, $this->production, $branchlessManager] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/reports/designer-leaderboard')
                ->assertForbidden();
        }
    }

    public function test_manager_leaderboard_defaults_to_current_month_and_own_branch_with_extended_keys(): void
    {
        $today = now()->toDateString();
        $previousMonth = now()->startOfMonth()->subMonth()->toDateString();

        $this->makeInvoice($this->branchOne, $this->designerOne, $today, 2, 120000);
        $this->makeInvoice($this->branchOne, $this->designerOne, $previousMonth, 2, 500000);
        $this->makeInvoice($this->branchTwo, $this->designerTwo, $today, 2, 80000);

        $this->makeWaste($this->branchOne, $this->designerOne, now()->toDateTimeString(), 2);
        $this->makeWaste($this->branchOne, $this->designerOne, $previousMonth.' 10:00:00', 5);

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk();

        $leaders = $response->json('leaders.data');

        $this->assertCount(1, $leaders);
        $this->assertSame([
            'id' => $this->designerOne->id,
            'name' => 'Andi Designer',
            'branch_name' => 'Branch One',
            'order_count' => 1,
            'revenue' => '120000.00',
            'average_order_value' => '120000.00',
            'waste_count' => 1,
            'waste_cost' => '20000.00',
        ], $leaders[0]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('leaders.data.0.id', $this->designerOne->id);
    }

    public function test_manager_leaderboard_denies_all_foreign_malformed_and_unknown_branches(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        foreach (['not-a-uuid', (string) Str::uuid()] as $branchId) {
            $this->actingAs($this->manager)
                ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.$branchId)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['branch_id']);
        }
    }

    public function test_owner_leaderboard_defaults_to_current_month_across_all_branches_with_branch_names(): void
    {
        $today = now()->toDateString();

        $this->makeInvoice($this->branchOne, $this->designerOne, $today, 2, 100000);
        $this->makeInvoice($this->branchTwo, $this->designerTwo, $today, 2, 200000);

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk();

        $leaders = $response->json('leaders.data');

        $this->assertCount(2, $leaders);
        $this->assertSame($this->designerTwo->id, $leaders[0]['id']);
        $this->assertSame('Branch Two', $leaders[0]['branch_name']);
        $this->assertSame('200000.00', $leaders[0]['revenue']);
        $this->assertSame($this->designerOne->id, $leaders[1]['id']);
        $this->assertSame('Branch One', $leaders[1]['branch_name']);
        $this->assertSame('100000.00', $leaders[1]['revenue']);
    }

    public function test_owner_can_filter_by_branch_and_rejects_malformed_or_unknown_branches(): void
    {
        $today = now()->toDateString();

        $this->makeInvoice($this->branchOne, $this->designerOne, $today, 2, 100000);
        $this->makeInvoice($this->branchTwo, $this->designerTwo, $today, 2, 200000);

        $this->makeWaste($this->branchOne, $this->designerOne, now()->toDateTimeString(), 2);
        $this->makeWaste($this->branchTwo, $this->designerTwo, now()->toDateTimeString(), 3);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 0,
            'min_stock' => 0,
            'cost' => 90,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 0,
            'min_stock' => 0,
            'cost' => 500,
        ]);

        $branchOneResponse = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.$this->branchOne->id)
            ->assertOk();

        $branchOneLeaders = $branchOneResponse->json('leaders.data');

        $this->assertCount(1, $branchOneLeaders);
        $this->assertSame($this->designerOne->id, $branchOneLeaders[0]['id']);
        $this->assertSame('Branch One', $branchOneLeaders[0]['branch_name']);
        $this->assertSame('100000.00', $branchOneLeaders[0]['revenue']);
        $this->assertSame(1, $branchOneLeaders[0]['waste_count']);
        $this->assertSame('180.00', $branchOneLeaders[0]['waste_cost']);

        $branchTwoResponse = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.$this->branchTwo->id)
            ->assertOk();

        $branchTwoLeaders = $branchTwoResponse->json('leaders.data');

        $this->assertCount(1, $branchTwoLeaders);
        $this->assertSame($this->designerTwo->id, $branchTwoLeaders[0]['id']);
        $this->assertSame('200000.00', $branchTwoLeaders[0]['revenue']);
        $this->assertSame('1500.00', $branchTwoLeaders[0]['waste_cost']);

        $allResponse = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id=all')
            ->assertOk();

        $allLeaders = $allResponse->json('leaders.data');

        $this->assertCount(2, $allLeaders);
        $this->assertSame($this->designerTwo->id, $allLeaders[0]['id']);
        $this->assertSame('1500.00', $allLeaders[0]['waste_cost']);
        $this->assertSame($this->designerOne->id, $allLeaders[1]['id']);
        $this->assertSame('180.00', $allLeaders[1]['waste_cost']);

        foreach (['not-a-uuid', (string) Str::uuid()] as $branchId) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.$branchId)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['branch_id']);
        }
    }

    public function test_owner_custom_date_range_excludes_out_of_range_invoices_and_waste(): void
    {
        $this->makeInvoice($this->branchOne, $this->designerOne, '2026-03-10', 2, 100000);
        $this->makeInvoice($this->branchOne, $this->designerOne, '2026-04-10', 2, 250000);

        $this->makeWaste($this->branchOne, $this->designerOne, '2026-03-15 23:45:00', 2);
        $this->makeWaste($this->branchOne, $this->designerOne, '2026-04-15 01:00:00', 4);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?start_date=2026-03-01&end_date=2026-03-31')
            ->assertOk()
            ->assertJsonPath('leaders.data.0.order_count', 1)
            ->assertJsonPath('leaders.data.0.revenue', '100000.00')
            ->assertJsonPath('leaders.data.0.average_order_value', '100000.00')
            ->assertJsonPath('leaders.data.0.waste_count', 1)
            ->assertJsonPath('leaders.data.0.waste_cost', '20000.00');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?period=custom&start_date=2026-04-01&end_date=2026-04-30')
            ->assertOk()
            ->assertJsonPath('leaders.data.0.order_count', 1)
            ->assertJsonPath('leaders.data.0.revenue', '250000.00')
            ->assertJsonPath('leaders.data.0.average_order_value', '250000.00')
            ->assertJsonPath('leaders.data.0.waste_count', 1)
            ->assertJsonPath('leaders.data.0.waste_cost', '40000.00');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?start_date=2026-03-01&end_date=2026-03-31')
            ->assertOk()
            ->assertJsonPath('leaders.data.0.id', $this->designerOne->id)
            ->assertJsonPath('leaders.data.0.revenue', '100000.00')
            ->assertJsonPath('leaders.data.0.waste_cost', '20000.00');
    }

    public function test_leaderboard_supports_period_presets_and_validates_custom_dates(): void
    {
        $this->makeInvoice($this->branchOne, $this->designerOne, now()->toDateString(), 2, 100000);
        $this->makeInvoice(
            $this->branchOne,
            $this->designerOne,
            now()->startOfMonth()->subMonth()->toDateString(),
            2,
            500000
        );
        $this->makeWaste($this->branchOne, $this->designerOne, now()->toDateTimeString(), 2);

        foreach (['daily', 'weekly', 'monthly'] as $preset) {
            $this->actingAs($this->owner)
                ->getJson("/api/v1/reports/designer-leaderboard?period={$preset}")
                ->assertOk()
                ->assertJsonPath('leaders.data.0.revenue', '100000.00')
                ->assertJsonPath('leaders.data.0.waste_cost', '20000.00');
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?period=custom')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date', 'end_date']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?period=yearly')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['period']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?start_date=2026-03-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard?start_date=2026-03-10&end_date=2026-03-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date']);
    }

    public function test_leaderboard_computes_revenue_average_waste_and_excludes_cancelled_invoices(): void
    {
        $today = now()->toDateString();

        $this->makeInvoice($this->branchOne, $this->designerOne, $today, 2, 100000);
        $this->makeInvoice($this->branchOne, $this->designerOne, $today, 1, 50000);
        $this->makeInvoice($this->branchOne, $this->designerOne, $today, 0, 25000);
        $this->makeInvoice($this->branchOne, $this->designerOne, $today, 3, 999999);

        $this->makeWaste($this->branchOne, $this->designerOne, now()->toDateTimeString(), 2);
        $this->makeWaste($this->branchOne, $this->designerOne, now()->toDateTimeString(), 3, '17.25');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk()
            ->assertJsonPath('leaders.data.0.order_count', 3)
            ->assertJsonPath('leaders.data.0.revenue', '175000.00')
            ->assertJsonPath('leaders.data.0.average_order_value', '58333.33')
            ->assertJsonPath('leaders.data.0.waste_count', 2)
            ->assertJsonPath('leaders.data.0.waste_cost', '20051.75');
    }

    public function test_leaderboard_includes_inactive_historical_designers(): void
    {
        $this->designerOne->update(['is_active' => false]);

        $this->makeInvoice($this->branchOne, $this->designerOne, now()->toDateString(), 2, 100000);

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk();

        $leader = collect($response->json('leaders.data'))->firstWhere('id', $this->designerOne->id);

        $this->assertNotNull($leader);
        $this->assertSame('Andi Designer', $leader['name']);
        $this->assertSame('Branch One', $leader['branch_name']);
        $this->assertSame('100000.00', $leader['revenue']);
    }

    public function test_leaderboard_orders_by_revenue_desc_then_name_asc_then_id_asc(): void
    {
        $today = now()->toDateString();

        $high = $this->designer('Zed Designer', $this->branchOne);
        $alpha = $this->designer('Alpha Designer', $this->branchOne);
        $lowZeta = $this->designer('Zeta Low', $this->branchOne);
        $twinA = $this->designer('Twin Designer', $this->branchOne);
        $twinB = $this->designer('Twin Designer', $this->branchOne);

        $this->makeInvoice($this->branchOne, $high, $today, 2, 200000);
        $this->makeInvoice($this->branchOne, $alpha, $today, 2, 100000);
        $this->makeInvoice($this->branchOne, $lowZeta, $today, 2, 100000);

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk();

        $twinIds = [$twinA->id, $twinB->id];
        sort($twinIds, SORT_STRING);

        $expectedIds = array_merge(
            [$high->id, $alpha->id, $lowZeta->id, $this->designerOne->id],
            $twinIds
        );

        $this->assertSame(
            $expectedIds,
            collect($response->json('leaders.data'))->pluck('id')->all()
        );
    }

    public function test_leaderboard_paginates_stably_across_pages_and_dashboard_keeps_top_three(): void
    {
        $today = now()->toDateString();

        $high = $this->designer('Zed Designer', $this->branchOne);
        $alpha = $this->designer('Alpha Designer', $this->branchOne);
        $lowZeta = $this->designer('Zeta Low', $this->branchOne);
        $twinA = $this->designer('Twin Designer', $this->branchOne);
        $twinB = $this->designer('Twin Designer', $this->branchOne);

        $this->makeInvoice($this->branchOne, $high, $today, 2, 200000);
        $this->makeInvoice($this->branchOne, $alpha, $today, 2, 100000);
        $this->makeInvoice($this->branchOne, $lowZeta, $today, 2, 100000);

        $twinIds = [$twinA->id, $twinB->id];
        sort($twinIds, SORT_STRING);
        $expectedIds = array_merge([$high->id, $alpha->id, $lowZeta->id, $this->designerOne->id], $twinIds);

        $default = $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk()
            ->assertJsonPath('leaders.meta.per_page', 20)
            ->assertJsonPath('leaders.meta.current_page', 1)
            ->assertJsonPath('leaders.meta.total', 6)
            ->assertJsonStructure(['leaders' => ['data', 'links' => ['first', 'last', 'prev', 'next'], 'meta' => ['current_page', 'last_page', 'per_page', 'total']]]);

        $this->assertSame($expectedIds, collect($default->json('leaders.data'))->pluck('id')->all());

        $collected = [];
        foreach ([1, 2, 3] as $page) {
            $response = $this->actingAs($this->manager)
                ->getJson("/api/v1/reports/designer-leaderboard?page={$page}&per_page=2")
                ->assertOk()
                ->assertJsonPath('leaders.meta.current_page', $page)
                ->assertJsonPath('leaders.meta.last_page', 3)
                ->assertJsonPath('leaders.meta.total', 6);

            $collected = array_merge($collected, collect($response->json('leaders.data'))->pluck('id')->all());
        }

        $this->assertSame($expectedIds, $collected);

        $page1 = $this->actingAs($this->manager)->getJson('/api/v1/reports/designer-leaderboard?page=1&per_page=2')->assertOk();
        $this->assertStringContainsString('page=2', (string) $page1->json('leaders.links.next'));
        $this->assertStringContainsString('per_page=2', (string) $page1->json('leaders.links.next'));
        $this->assertNull($page1->json('leaders.links.prev'));

        foreach (['page' => ['0', '-1', 'abc'], 'per_page' => ['0', '-1', '101', 'abc']] as $param => $values) {
            foreach ($values as $value) {
                $this->actingAs($this->manager)
                    ->getJson("/api/v1/reports/designer-leaderboard?{$param}={$value}")
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors([$param]);
            }
        }

        $dashboard = $this->actingAs($this->manager)->getJson('/api/v1/dashboard')->assertOk();
        $this->assertSame(
            array_slice($expectedIds, 0, 3),
            collect($dashboard->json('leaderboard'))->pluck('id')->all()
        );
    }

    public function test_leaderboard_empty_branch_returns_empty_envelope(): void
    {
        $emptyBranch = $this->branch('Empty Branch');
        $emptyManager = $this->user('manager', $emptyBranch);

        $this->actingAs($emptyManager)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk()
            ->assertJsonPath('leaders.data', [])
            ->assertJsonPath('leaders.meta.total', 0)
            ->assertJsonPath('leaders.meta.per_page', 20)
            ->assertJsonPath('leaders.links.prev', null)
            ->assertJsonPath('leaders.links.next', null);
    }

    private function designer(string $name, ?Branch $branch): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => 'designer',
            'branch_id' => $branch?->id,
        ]);
    }

    private function makeInvoice(
        Branch $branch,
        User $designer,
        string $date,
        int $status,
        float $grandTotal,
    ): Invoice {
        return Invoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'branch_id' => $branch->id,
            'created_date' => $date,
            'customer_id' => $this->customer->id,
            'designer_id' => $designer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => $grandTotal,
            'accounts_receivable' => 0,
            'grand_total' => $grandTotal,
            'total_cost' => 0,
            'total_profit' => $grandTotal,
            'deadline' => $date,
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    private function makeWaste(
        Branch $branch,
        User $designer,
        string $loggedAt,
        float $quantity,
        ?string $unitCost = null,
    ): WastedMaterial {
        return WastedMaterial::create([
            'branch_id' => $branch->id,
            'logged_at' => $loggedAt,
            'material_id' => $this->material->id,
            'designer_id' => $designer->id,
            'operator_id' => $this->production->id,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'notes' => 'Failed print',
        ]);
    }
}
