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
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\WastedMaterial;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class WasteReportApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $managerWithoutBranch;

    private User $cashier;

    private User $designer;

    private User $designerTwo;

    private User $otherBranchDesigner;

    private User $production;

    private Customer $customer;

    private ProductCategory $category;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00'));

        $this->branchOne = Branch::create([
            'name' => 'Branch One',
            'code' => 'B1',
        ]);
        $this->branchTwo = Branch::create([
            'name' => 'Branch Two',
            'code' => 'B2',
        ]);

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->managerWithoutBranch = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->designerTwo = $this->user('designer', $this->branchOne);
        $this->otherBranchDesigner = $this->user('designer', $this->branchTwo);
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Budi Pelanggan',
            'phone' => '081234567890',
            'type' => 'Reguler',
        ]);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);

        $this->material = $this->createMaterial('Vinyl Roll', 'm2', 10000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_guest_and_unauthorized_roles_are_rejected(): void
    {
        $url = $this->wasteUrl();

        $this->getJson($url)->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production, $this->managerWithoutBranch] as $actor) {
            $this->actingAs($actor)
                ->getJson($url)
                ->assertForbidden();
        }
    }

    public function test_manager_branch_scope_and_owner_branch_filtering(): void
    {
        $this->createWaste(['branch_id' => $this->branchOne->id]);
        $this->createWaste([
            'branch_id' => $this->branchTwo->id,
            'designer_id' => $this->otherBranchDesigner->id,
        ]);

        $this->actingAs($this->manager)
            ->getJson($this->wasteUrl())
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1)
            ->assertJsonPath('items.meta.total', 1)
            ->assertJsonPath('items.data.0.branch_name', 'Branch One');

        $this->actingAs($this->manager)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1);

        $this->actingAs($this->manager)
            ->getJson($this->wasteUrl(['branch_id' => 'all']))
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchTwo->id]))
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson($this->wasteUrl(['branch_id' => 'not-a-uuid']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->manager)
            ->getJson($this->wasteUrl(['branch_id' => (string) Str::uuid()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->getJson($this->wasteUrl())
            ->assertOk()
            ->assertJsonPath('summary.total_records', 2);

        $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => 'all']))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 2);

        $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1);

        $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchTwo->id]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1)
            ->assertJsonPath('items.data.0.branch_name', 'Branch Two');

        $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => 'not-a-uuid']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => (string) Str::uuid()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);
    }

    public function test_validation_rejects_invalid_filters_pagination_and_sorting(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/waste')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date', 'end_date']);

        $cases = [
            [['material_id' => 'not-a-uuid'], 'material_id'],
            [['designer_id' => 'not-a-uuid'], 'designer_id'],
            [['search' => str_repeat('a', 256)], 'search'],
            [['per_page' => 0], 'per_page'],
            [['per_page' => 101], 'per_page'],
            [['per_page' => 'abc'], 'per_page'],
            [['sort' => 'created_at'], 'sort'],
            [['direction' => 'sideways'], 'direction'],
            [['start_date' => '2026-12-17', 'end_date' => '2026-12-16'], 'end_date'],
        ];

        foreach ($cases as [$params, $field]) {
            $this->actingAs($this->owner)
                ->getJson($this->wasteUrl($params))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }
    }

    public function test_frozen_unit_cost_is_used_over_changed_branch_cost(): void
    {
        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 0,
            'cost' => 999,
        ]);

        $frozen = $this->createWaste([
            'quantity' => 3,
            'unit_cost' => '123.45',
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk()
            ->assertJsonPath('summary.total_waste_cost', '370.35');

        $row = collect($response->json('items.data'))->firstWhere('id', $frozen->id);
        $this->assertNotNull($row);
        $this->assertSame('123.45', $row['unit_cost']);
        $this->assertSame('370.35', $row['wasted_cost']);

        $this->material->update(['cost' => 5000]);

        $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk()
            ->assertJsonPath('summary.total_waste_cost', '370.35')
            ->assertJsonPath('items.data.0.unit_cost', '123.45');
    }

    public function test_legacy_null_unit_cost_falls_back_to_branch_override_cost(): void
    {
        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 0,
            'cost' => 90,
        ]);

        $legacy = $this->createWaste([
            'quantity' => 2,
            'unit_cost' => null,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk()
            ->assertJsonPath('summary.total_waste_cost', '180.00');

        $row = collect($response->json('items.data'))->firstWhere('id', $legacy->id);
        $this->assertNotNull($row);
        $this->assertSame('90.00', $row['unit_cost']);
        $this->assertSame('180.00', $row['wasted_cost']);

        MaterialBranchStock::query()
            ->where('material_id', $this->material->id)
            ->where('branch_id', $this->branchOne->id)
            ->update(['cost' => 50]);

        $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk()
            ->assertJsonPath('summary.total_waste_cost', '100.00')
            ->assertJsonPath('items.data.0.unit_cost', '50.00')
            ->assertJsonPath('items.data.0.wasted_cost', '100.00');
    }

    public function test_soft_deleted_material_resolves_costs_and_search(): void
    {
        $material = $this->createMaterial('Old Vinyl', 'm2', 10000);

        MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 0,
            'cost' => 90,
        ]);

        $waste = $this->createWaste([
            'material_id' => $material->id,
            'quantity' => 2,
            'unit_cost' => null,
            'notes' => 'Legacy archived material',
        ]);

        $material->delete();

        $response = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl([
                'branch_id' => $this->branchOne->id,
                'search' => 'OLD VINYL',
            ]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1)
            ->assertJsonPath('summary.total_waste_cost', '180.00');

        $row = collect($response->json('items.data'))->firstWhere('id', $waste->id);
        $this->assertNotNull($row);
        $this->assertSame([
            'id' => $material->id,
            'name' => 'Old Vinyl',
            'unit' => 'm2',
        ], $row['material']);
        $this->assertSame('90.00', $row['unit_cost']);
        $this->assertSame('180.00', $row['wasted_cost']);
        $this->assertSame('Old Vinyl', $response->json('by_material.0.material_name'));
        $this->assertSame('m2', $response->json('by_material.0.unit'));
        $this->assertEquals(
            [['unit' => 'm2', 'quantity' => 2.0]],
            $response->json('summary.total_quantity_by_unit')
        );
    }

    public function test_summary_totals_quantity_by_unit_and_by_material(): void
    {
        $pcsMaterial = $this->createMaterial('Sticker Sheet', 'pcs', 50);
        $smallMaterial = $this->createMaterial('Tinta', 'm2', 10);

        $this->createWaste([
            'material_id' => $this->material->id,
            'quantity' => 2,
            'unit_cost' => '100.00',
        ]);
        $this->createWaste([
            'material_id' => $pcsMaterial->id,
            'quantity' => 5,
            'unit_cost' => '50.00',
        ]);
        $this->createWaste([
            'material_id' => $this->material->id,
            'quantity' => 1.5,
            'unit_cost' => '100.00',
        ]);
        $this->createWaste([
            'material_id' => $smallMaterial->id,
            'quantity' => 2,
            'unit_cost' => '10.00',
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl([
                'branch_id' => $this->branchOne->id,
                'per_page' => 1,
                'page' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('summary.total_waste_cost', '620.00')
            ->assertJsonPath('summary.total_records', 4)
            ->assertJsonCount(1, 'items.data');

        $this->assertEquals([
            ['unit' => 'm2', 'quantity' => 5.5],
            ['unit' => 'pcs', 'quantity' => 5.0],
        ], $response->json('summary.total_quantity_by_unit'));

        $byMaterial = $response->json('by_material');
        $this->assertCount(3, $byMaterial);
        $this->assertSame($this->material->id, $byMaterial[0]['material_id']);
        $this->assertSame('Vinyl Roll', $byMaterial[0]['material_name']);
        $this->assertSame('m2', $byMaterial[0]['unit']);
        $this->assertEquals(3.5, $byMaterial[0]['total_quantity']);
        $this->assertSame('350.00', $byMaterial[0]['total_cost']);

        $this->assertSame($pcsMaterial->id, $byMaterial[1]['material_id']);
        $this->assertSame('Sticker Sheet', $byMaterial[1]['material_name']);
        $this->assertSame('pcs', $byMaterial[1]['unit']);
        $this->assertEquals(5.0, $byMaterial[1]['total_quantity']);
        $this->assertSame('250.00', $byMaterial[1]['total_cost']);

        $this->assertSame($smallMaterial->id, $byMaterial[2]['material_id']);
        $this->assertSame('20.00', $byMaterial[2]['total_cost']);
    }

    public function test_by_material_returns_top_ten_ordered_by_locked_tie_breakers(): void
    {
        $entries = [
            ['A High', 'm2', '100.00', 5],
            ['B Mid', 'm2', '90.00', 5],
            ['C Mid', 'm2', '80.00', 3],
            ['Tie High Qty', 'm2', '100.00', 2],
            ['Tie Low Qty', 'm2', '200.00', 1],
            ['Alpha Same', 'm2', '50.00', 2],
            ['Beta Same', 'm2', '50.00', 2],
            ['Duplicate Name', 'm2', '50.00', 2],
            ['Duplicate Name', 'm2', '50.00', 2],
            ['Filler A', 'm2', '10.00', 1],
            ['Filler B', 'm2', '10.00', 1],
            ['Filler C', 'm2', '10.00', 1],
        ];

        $created = [];

        foreach ($entries as [$name, $unit, $unitCost, $quantity]) {
            $material = $this->createMaterial($name, $unit, (float) $unitCost);
            $created[] = $material;

            $this->createWaste([
                'material_id' => $material->id,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
            ]);
        }

        $duplicates = array_values(array_filter(
            $created,
            static fn (Material $material): bool => $material->name === 'Duplicate Name'
        ));
        usort($duplicates, static fn (Material $left, Material $right): int => strcmp($left->id, $right->id));

        $expectedIds = [
            $created[0]->id,
            $created[1]->id,
            $created[2]->id,
            $created[3]->id,
            $created[4]->id,
            $created[5]->id,
            $created[6]->id,
            $duplicates[0]->id,
            $duplicates[1]->id,
            $created[9]->id,
        ];

        $response = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk();

        $byMaterial = $response->json('by_material');
        $this->assertCount(10, $byMaterial);
        $this->assertSame(
            $expectedIds,
            collect($byMaterial)->pluck('material_id')->all()
        );

        $this->assertSame(['Tie High Qty', 'Tie Low Qty'], [
            $byMaterial[3]['material_name'],
            $byMaterial[4]['material_name'],
        ]);
        $this->assertSame(['Alpha Same', 'Beta Same', 'Duplicate Name', 'Duplicate Name'], [
            $byMaterial[5]['material_name'],
            $byMaterial[6]['material_name'],
            $byMaterial[7]['material_name'],
            $byMaterial[8]['material_name'],
        ]);
    }

    public function test_filters_material_designer_and_search_matching_material_notes_and_invoice(): void
    {
        $sticker = $this->createMaterial('Sticker Sheet', 'pcs', 5000);
        $orderOne = $this->createOrderWithInvoice('INV-Abc-001');

        $rowOne = $this->createWaste([
            'material_id' => $this->material->id,
            'designer_id' => $this->designer->id,
            'order_id' => $orderOne->id,
            'notes' => 'Salah POTONG',
        ]);
        $rowTwo = $this->createWaste([
            'material_id' => $sticker->id,
            'designer_id' => $this->designerTwo->id,
            'notes' => 'Tumpah tinta',
        ]);
        $rowThree = $this->createWaste([
            'material_id' => $this->material->id,
            'designer_id' => $this->designerTwo->id,
            'notes' => 'Rusak',
        ]);

        $materialFiltered = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl([
                'branch_id' => $this->branchOne->id,
                'material_id' => $this->material->id,
            ]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 2);
        $this->assertEqualsCanonicalizing(
            [$rowOne->id, $rowThree->id],
            collect($materialFiltered->json('items.data'))->pluck('id')->all()
        );

        $designerFiltered = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl([
                'branch_id' => $this->branchOne->id,
                'designer_id' => $this->designerTwo->id,
            ]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 2);
        $this->assertEqualsCanonicalizing(
            [$rowTwo->id, $rowThree->id],
            collect($designerFiltered->json('items.data'))->pluck('id')->all()
        );

        $searchCases = [
            'vinyl' => [$rowOne->id, $rowThree->id],
            'STICKER' => [$rowTwo->id],
            'salah potong' => [$rowOne->id],
            'TINTA' => [$rowTwo->id],
            'inv-abc' => [$rowOne->id],
        ];

        foreach ($searchCases as $search => $expectedIds) {
            $response = $this->actingAs($this->owner)
                ->getJson($this->wasteUrl([
                    'branch_id' => $this->branchOne->id,
                    'search' => $search,
                ]))
                ->assertOk();

            $this->assertEqualsCanonicalizing(
                $expectedIds,
                collect($response->json('items.data'))->pluck('id')->all(),
                "Search [{$search}] did not match expected waste rows."
            );
            $this->assertSame(count($expectedIds), $response->json('summary.total_records'));
        }

        $combined = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl([
                'branch_id' => $this->branchOne->id,
                'material_id' => $this->material->id,
                'designer_id' => $this->designerTwo->id,
                'search' => 'rusak',
            ]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1);
        $this->assertSame($rowThree->id, $combined->json('items.data.0.id'));
    }

    public function test_date_range_and_period_presets_filter_rows(): void
    {
        $today = $this->createWaste([
            'logged_at' => '2026-12-16 23:30:00',
            'quantity' => 1,
            'unit_cost' => '10.00',
        ]);
        $yesterday = $this->createWaste([
            'logged_at' => '2026-12-15 10:00:00',
            'quantity' => 2,
            'unit_cost' => '10.00',
        ]);
        $earlier = $this->createWaste([
            'logged_at' => '2026-12-01 10:00:00',
            'quantity' => 3,
            'unit_cost' => '10.00',
        ]);

        $onlyToday = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1);
        $this->assertSame($today->id, $onlyToday->json('items.data.0.id'));

        $twoDays = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl([
                'branch_id' => $this->branchOne->id,
                'start_date' => '2026-12-15',
                'end_date' => '2026-12-16',
            ]))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 2);
        $this->assertEqualsCanonicalizing(
            [$today->id, $yesterday->id],
            collect($twoDays->json('items.data'))->pluck('id')->all()
        );

        $daily = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/waste?period=daily&branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1);
        $this->assertSame($today->id, $daily->json('items.data.0.id'));

        $weekly = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/waste?period=weekly&branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('summary.total_records', 2);
        $this->assertEqualsCanonicalizing(
            [$today->id, $yesterday->id],
            collect($weekly->json('items.data'))->pluck('id')->all()
        );

        $monthly = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/waste?period=monthly&branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('summary.total_records', 3);
        $this->assertEqualsCanonicalizing(
            [$today->id, $yesterday->id, $earlier->id],
            collect($monthly->json('items.data'))->pluck('id')->all()
        );
    }

    public function test_sorting_and_pagination(): void
    {
        $rowA = $this->createWaste(['logged_at' => '2026-12-16 08:00:00', 'quantity' => 5, 'unit_cost' => '10.00']);
        $rowB = $this->createWaste(['logged_at' => '2026-12-16 09:00:00', 'quantity' => 2, 'unit_cost' => '10.00']);
        $rowC = $this->createWaste(['logged_at' => '2026-12-16 10:00:00', 'quantity' => 5, 'unit_cost' => '10.00']);
        $rowD = $this->createWaste(['logged_at' => '2026-12-16 10:00:00', 'quantity' => 1, 'unit_cost' => '10.00']);
        $rowE = $this->createWaste(['logged_at' => '2026-12-16 07:00:00', 'quantity' => 2, 'unit_cost' => '10.00']);

        $cdDesc = $rowC->id > $rowD->id ? [$rowC->id, $rowD->id] : [$rowD->id, $rowC->id];
        $cdAsc = array_reverse($cdDesc);
        $beDesc = $rowB->id > $rowE->id ? [$rowB->id, $rowE->id] : [$rowE->id, $rowB->id];
        $acDesc = $rowA->id > $rowC->id ? [$rowA->id, $rowC->id] : [$rowC->id, $rowA->id];

        $default = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk()
            ->assertJsonPath('items.meta.per_page', 20);
        $this->assertSame(
            [...$cdDesc, $rowB->id, $rowA->id, $rowE->id],
            collect($default->json('items.data'))->pluck('id')->all()
        );

        $cases = [
            ['sort' => 'logged_at', 'direction' => 'asc', 'expected' => [$rowE->id, $rowA->id, $rowB->id, ...$cdDesc]],
            ['sort' => 'logged_at', 'direction' => 'desc', 'expected' => [...$cdDesc, $rowB->id, $rowA->id, $rowE->id]],
            ['sort' => 'quantity', 'direction' => 'asc', 'expected' => [$rowD->id, ...$beDesc, ...$acDesc]],
            ['sort' => 'quantity', 'direction' => 'desc', 'expected' => [...$acDesc, ...$beDesc, $rowD->id]],
        ];

        foreach ($cases as $case) {
            $response = $this->actingAs($this->owner)
                ->getJson($this->wasteUrl([
                    'branch_id' => $this->branchOne->id,
                    'sort' => $case['sort'],
                    'direction' => $case['direction'],
                ]))
                ->assertOk();

            $this->assertSame(
                $case['expected'],
                collect($response->json('items.data'))->pluck('id')->all(),
                "{$case['sort']} {$case['direction']} ordering mismatch."
            );
        }

        $pageTwo = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl([
                'branch_id' => $this->branchOne->id,
                'per_page' => 2,
                'page' => 2,
            ]))
            ->assertOk()
            ->assertJsonPath('items.meta.current_page', 2)
            ->assertJsonPath('items.meta.per_page', 2)
            ->assertJsonPath('items.meta.last_page', 3)
            ->assertJsonPath('items.meta.total', 5)
            ->assertJsonCount(2, 'items.data');

        $this->assertSame([$rowB->id, $rowA->id], collect($pageTwo->json('items.data'))->pluck('id')->all());

        $links = $pageTwo->json('items.links');
        $this->assertSame(['first', 'last', 'prev', 'next'], array_keys($links));
        $this->assertStringContainsString('page=1', (string) $links['first']);
        $this->assertStringContainsString('page=3', (string) $links['last']);
        $this->assertStringContainsString('page=1', (string) $links['prev']);
        $this->assertStringContainsString('page=3', (string) $links['next']);
        $this->assertStringContainsString('per_page=2', (string) $links['next']);

        $filteredLinks = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl([
                'branch_id' => $this->branchOne->id,
                'per_page' => 2,
                'page' => 1,
                'material_id' => $this->material->id,
                'search' => 'waste',
            ]))
            ->assertOk();
        $this->assertStringContainsString('material_id='.$this->material->id, (string) $filteredLinks->json('items.links.next'));
        $this->assertStringContainsString('search=waste', (string) $filteredLinks->json('items.links.next'));
        $this->assertStringContainsString('per_page=2', (string) $filteredLinks->json('items.links.next'));
    }

    public function test_item_resource_returns_exact_keys_and_values(): void
    {
        $material = $this->createMaterial('Digital Print', 'm2', 10000);
        $order = $this->createOrderWithInvoice('INV-ROW-001');
        $waste = $this->createWaste([
            'material_id' => $material->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'order_id' => $order->id,
            'quantity' => 2.5,
            'unit_cost' => '100.00',
            'dimensions' => '100x200',
            'notes' => 'Salah cetak',
            'logged_at' => '2026-12-16 09:30:00',
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk();

        $row = $response->json('items.data.0');
        $this->assertSame([
            'id',
            'logged_at',
            'branch_name',
            'material',
            'order_id',
            'invoice_number',
            'quantity',
            'unit_cost',
            'wasted_cost',
            'operator_name',
            'designer_name',
            'dimensions',
            'notes',
        ], array_keys($row));

        $this->assertSame($waste->id, $row['id']);
        $this->assertSame(Carbon::parse('2026-12-16 09:30:00')->toIso8601String(), $row['logged_at']);
        $this->assertSame('Branch One', $row['branch_name']);
        $this->assertSame([
            'id' => $material->id,
            'name' => 'Digital Print',
            'unit' => 'm2',
        ], $row['material']);
        $this->assertSame($order->id, $row['order_id']);
        $this->assertSame('INV-ROW-001', $row['invoice_number']);
        $this->assertSame((string) $waste->fresh()->quantity, $row['quantity']);
        $this->assertSame('100.00', $row['unit_cost']);
        $this->assertSame('250.00', $row['wasted_cost']);
        $this->assertSame($this->production->name, $row['operator_name']);
        $this->assertSame($this->designer->name, $row['designer_name']);
        $this->assertSame('100x200', $row['dimensions']);
        $this->assertSame('Salah cetak', $row['notes']);
    }

    public function test_item_resource_handles_missing_relations(): void
    {
        $waste = $this->createWaste([
            'designer_id' => null,
            'operator_id' => null,
            'order_id' => null,
            'quantity' => 1,
            'unit_cost' => null,
            'dimensions' => null,
            'notes' => null,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson($this->wasteUrl(['branch_id' => $this->branchOne->id]))
            ->assertOk();

        $row = $response->json('items.data.0');
        $this->assertSame($waste->id, $row['id']);
        $this->assertNull($row['order_id']);
        $this->assertNull($row['invoice_number']);
        $this->assertNull($row['operator_name']);
        $this->assertNull($row['designer_name']);
        $this->assertNull($row['dimensions']);
        $this->assertNull($row['notes']);
        $this->assertSame('10000.00', $row['unit_cost']);
        $this->assertSame('10000.00', $row['wasted_cost']);
    }

    public function test_query_count_does_not_grow_with_the_number_of_rows(): void
    {
        $this->actingAs($this->owner);

        $this->createWasteWithOrder('INV-N1-1');

        $params = ['branch_id' => $this->branchOne->id];

        // Warm up lazy-loaded framework state before counting.
        $this->getJson($this->wasteUrl($params))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 1);

        $queriesWithOneRow = $this->countWasteQueries($params);

        foreach (range(2, 5) as $index) {
            $this->createWasteWithOrder('INV-N1-'.$index);
        }

        $this->getJson($this->wasteUrl($params))
            ->assertOk()
            ->assertJsonPath('summary.total_records', 5);

        $queriesWithFiveRows = $this->countWasteQueries($params);

        $this->assertSame(
            $queriesWithOneRow,
            $queriesWithFiveRows,
            'The waste report must not issue per-waste-row queries.'
        );
    }

    public function test_export_xlsx_and_pdf_apply_filters_and_record_audit_metadata(): void
    {
        $otherMaterial = $this->createMaterial('Sticker Sheet', 'pcs', 5000);
        $orderOne = $this->createOrderWithInvoice('INV-EXP-A');
        $orderTwo = $this->createOrderWithInvoice('INV-EXP-B');

        $this->createWaste([
            'material_id' => $this->material->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'order_id' => $orderOne->id,
            'quantity' => 2,
            'unit_cost' => '100.00',
            'notes' => 'Keep this row',
        ]);
        $this->createWaste([
            'material_id' => $this->material->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'order_id' => $orderTwo->id,
            'quantity' => 3,
            'unit_cost' => '100.00',
            'notes' => 'Discard this row',
        ]);
        $this->createWaste([
            'branch_id' => $this->branchTwo->id,
            'material_id' => $otherMaterial->id,
            'designer_id' => $this->otherBranchDesigner->id,
            'operator_id' => $this->production->id,
            'quantity' => 4,
            'unit_cost' => '50.00',
            'notes' => 'Keep other branch',
        ]);

        $filters = [
            'material_id' => $this->material->id,
            'designer_id' => $this->designer->id,
            'search' => 'keep',
        ];

        $query = http_build_query(array_merge([
            'format' => 'xlsx',
            'period' => 'custom',
            'branch_id' => $this->branchOne->id,
            'start_date' => '2026-12-16',
            'end_date' => '2026-12-16',
        ], $filters));

        $xlsx = $this->actingAs($this->owner)
            ->get('/api/v1/reports/waste/export?'.$query)
            ->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsx->headers->get('Content-Type')
        );
        $this->assertSame(
            'attachment; filename="laporan-waste-b1-2026-12-16_2026-12-16.xlsx"',
            $xlsx->headers->get('Content-Disposition')
        );

        $content = (string) $xlsx->streamedContent();
        $this->assertStringStartsWith('PK', $content);

        $rows = $this->readXlsx($content);
        $this->assertSame(['Laporan', 'Riwayat Bahan Terbuang'], $rows[0]);

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(200, $summary['Total Biaya Sisa Bahan'] ?? null);
        $this->assertNumericEquals(1, $summary['Total Catatan'] ?? null);

        $materialSection = $this->sectionRows($rows, 'Ringkasan per Bahan');
        $this->assertSame(['Bahan', 'Satuan', 'Total Jumlah', 'Total Biaya'], $materialSection['headers']);
        $this->assertCount(1, $materialSection['rows']);
        $this->assertSame('Vinyl Roll', $materialSection['rows'][0][0]);
        $this->assertNumericEquals(2, $materialSection['rows'][0][2]);
        $this->assertNumericEquals(200, $materialSection['rows'][0][3]);

        $itemSection = $this->sectionRows($rows, 'Catatan Bahan Terbuang');
        $this->assertSame(
            ['Tanggal', 'Bahan', 'Satuan', 'Invoice', 'Jumlah', 'Biaya Satuan', 'Total Biaya', 'Operator', 'Desainer', 'Dimensi', 'Catatan'],
            $itemSection['headers']
        );
        $this->assertCount(1, $itemSection['rows']);
        $itemRow = $itemSection['rows'][0];
        $this->assertSame('Vinyl Roll', $itemRow[1]);
        $this->assertSame('INV-EXP-A', $itemRow[3]);
        $this->assertNumericEquals(2, $itemRow[4]);
        $this->assertNumericEquals(100, $itemRow[5]);
        $this->assertNumericEquals(200, $itemRow[6]);
        $this->assertSame('Keep this row', $itemRow[10]);

        $audit = $this->exportAudit($this->owner, static fn (ActivityLog $log): bool => ($log->payload['report_type'] ?? null) === 'waste');
        $this->assertNotNull($audit);
        $this->assertSame('owner', $audit->role);
        $this->assertSame('waste', $audit->payload['report_type'] ?? null);
        $this->assertSame('xlsx', $audit->payload['format'] ?? null);
        $this->assertSame($this->branchOne->id, $audit->payload['branch_id'] ?? null);
        $this->assertSame('2026-12-16', $audit->payload['start_date'] ?? null);
        $this->assertSame('2026-12-16', $audit->payload['end_date'] ?? null);
        $this->assertSame($filters, $audit->payload['filters'] ?? null);
        $this->assertStringContainsString('Riwayat Bahan Terbuang', $audit->description);
        $this->assertStringContainsString('pencarian keep', $audit->description);

        $pdfQuery = http_build_query(array_merge([
            'format' => 'pdf',
            'branch_id' => $this->branchOne->id,
            'start_date' => '2026-12-16',
            'end_date' => '2026-12-16',
        ], $filters));

        $pdf = $this->actingAs($this->owner)
            ->get('/api/v1/reports/waste/export?'.$pdfQuery)
            ->assertOk();

        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertSame(
            'attachment; filename="laporan-waste-b1-2026-12-16_2026-12-16.pdf"',
            $pdf->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());

        $managerXlsx = $this->actingAs($this->manager)
            ->get('/api/v1/reports/waste/export?'.http_build_query([
                'format' => 'xlsx',
                'branch_id' => $this->branchOne->id,
                'start_date' => '2026-12-16',
                'end_date' => '2026-12-16',
            ]))
            ->assertOk();
        $this->assertSame(
            'attachment; filename="laporan-waste-b1-2026-12-16_2026-12-16.xlsx"',
            $managerXlsx->headers->get('Content-Disposition')
        );

        // Ensure all matching filtered rows are exported to XLSX even beyond the PDF cap.
        for ($index = 1; $index <= 201; $index++) {
            $this->createWaste([
                'material_id' => $this->material->id,
                'designer_id' => $this->designer->id,
                'order_id' => null,
                'quantity' => 1,
                'unit_cost' => '1.00',
                'notes' => 'Bulk '.$index,
            ]);
        }

        $bulkQuery = http_build_query([
            'format' => 'xlsx',
            'branch_id' => $this->branchOne->id,
            'start_date' => '2026-12-16',
            'end_date' => '2026-12-16',
            'search' => 'bulk',
        ]);
        $bulk = $this->actingAs($this->owner)
            ->get('/api/v1/reports/waste/export?'.$bulkQuery)
            ->assertOk();
        $bulkSection = $this->sectionRows($this->readXlsx((string) $bulk->streamedContent()), 'Catatan Bahan Terbuang');
        $this->assertCount(201, $bulkSection['rows']);
    }

    public function test_export_enforces_roles_and_manager_branch_scope(): void
    {
        $baseUrl = '/api/v1/reports/waste/export?format=xlsx&start_date=2026-12-16&end_date=2026-12-16';

        $this->getJson($baseUrl)->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production, $this->managerWithoutBranch] as $actor) {
            $this->actingAs($actor)
                ->get($baseUrl)
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->get($baseUrl.'&branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->get($baseUrl.'&branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->get($baseUrl.'&branch_id=not-a-uuid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->getJson($baseUrl.'&material_id=not-a-uuid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['material_id']);

        $this->actingAs($this->owner)
            ->getJson($baseUrl.'&designer_id=not-a-uuid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['designer_id']);

        $this->actingAs($this->owner)
            ->getJson($baseUrl.'&search='.str_repeat('a', 256))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['search']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/waste/export?format=xlsx&period=custom')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date', 'end_date']);
    }

    public function test_production_waste_endpoints_remain_money_free_and_production_only(): void
    {
        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 0,
            'cost' => 10000,
        ]);
        $this->createWaste([
            'material_id' => $this->material->id,
            'operator_id' => $this->production->id,
            'quantity' => 2,
        ]);

        $list = $this->actingAs($this->production)
            ->getJson('/api/v1/waste')
            ->assertOk();

        $payload = $list->json();
        $this->assertIsArray($payload);
        $this->assertArrayHasKey('data', $payload);
        $this->assertNotEmpty($payload['data']);
        $this->assertNoMoneyKeys($payload);

        $this->actingAs($this->production)
            ->getJson('/api/v1/waste/options')
            ->assertOk();

        foreach ([$this->owner, $this->manager, $this->cashier, $this->designer] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/waste')
                ->assertForbidden();

            $this->actingAs($actor)
                ->getJson('/api/v1/waste/options')
                ->assertForbidden();
        }

        $this->actingAs($this->production)
            ->getJson($this->wasteUrl())
            ->assertForbidden();
    }

    private function createMaterial(string $name, string $unit, float $cost): Material
    {
        return Material::create([
            'name' => $name,
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => $unit,
            'cost' => $cost,
            'price' => $cost * 2,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createWaste(array $attributes = []): WastedMaterial
    {
        return WastedMaterial::create(array_merge([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'order_id' => null,
            'quantity' => 1,
            'unit_cost' => '10.00',
            'dimensions' => null,
            'notes' => 'Waste row',
        ], $attributes));
    }

    private function createOrderWithInvoice(string $invoiceNumber): Order
    {
        $invoice = Invoice::create([
            'invoice_number' => $invoiceNumber,
            'branch_id' => $this->branchOne->id,
            'created_date' => '2026-12-16',
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => 2,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 0,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => '2026-12-17',
            'pickup_status' => 0,
            'source' => 0,
        ]);

        return Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'job-0.pdf',
            'notes' => 'Order fixture',
            'area' => 2,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 100000,
            'cost' => 60000,
            'profit' => 40000,
            'ordered_at' => '2026-12-16',
            'status' => 0,
            'pickup_status' => 0,
            'is_manual_price' => false,
        ]);
    }

    private function createWasteWithOrder(string $invoiceNumber): WastedMaterial
    {
        $order = $this->createOrderWithInvoice($invoiceNumber);

        return $this->createWaste([
            'order_id' => $order->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 2,
            'unit_cost' => '10.00',
            'notes' => 'N+1 row '.$invoiceNumber,
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function wasteUrl(array $params = []): string
    {
        $params = array_merge([
            'start_date' => '2026-12-16',
            'end_date' => '2026-12-16',
        ], $params);

        return '/api/v1/reports/waste?'.http_build_query($params);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function countWasteQueries(array $params): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->getJson($this->wasteUrl($params))->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * @param  callable(ActivityLog): bool  $callback
     */
    private function exportAudit(User $actor, callable $callback): ?ActivityLog
    {
        return ActivityLog::query()
            ->where('action', 'EXPORT')
            ->where('user_id', $actor->id)
            ->get()
            ->first($callback);
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function assertNoMoneyKeys(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, ['cost', 'wasted_cost', 'unit_cost', 'total_cost', 'profit']);
            }

            if (is_array($value)) {
                $this->assertNoMoneyKeys($value);
            }
        }
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'waste_report_export_');

        if ($path === false) {
            $this->fail('Unable to create a temporary file for the XLSX export.');
        }

        try {
            file_put_contents($path, $content);

            $reader = new XlsxReader;
            $reader->open($path);

            $rows = [];

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }

                break;
            }

            $reader->close();
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        return $rows;
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summaryValues(array $rows): array
    {
        $start = null;

        foreach ($rows as $index => $row) {
            if ($row === ['Ringkasan', 'Nilai']) {
                $start = $index + 1;
                break;
            }
        }

        $this->assertNotNull($start, 'Summary header row not found.');

        $values = [];

        for ($index = $start; $index < count($rows); $index++) {
            if (count($rows[$index]) !== 2) {
                break;
            }

            $values[(string) $rows[$index][0]] = $rows[$index][1];
        }

        return $values;
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return array{headers: list<mixed>, rows: list<list<mixed>>}
     */
    private function sectionRows(array $rows, string $title): array
    {
        foreach ($rows as $index => $row) {
            if ($row !== [$title]) {
                continue;
            }

            $headers = $rows[$index + 1] ?? [];
            $sectionRows = [];

            for ($rowIndex = $index + 2; $rowIndex < count($rows); $rowIndex++) {
                if (count($rows[$rowIndex]) !== count($headers)) {
                    break;
                }

                $sectionRows[] = $rows[$rowIndex];
            }

            return [
                'headers' => $headers,
                'rows' => $sectionRows,
            ];
        }

        $this->fail("Section [{$title}] not found.");
    }

    private function assertNumericEquals(int|float $expected, mixed $actual): void
    {
        $this->assertTrue(
            is_int($actual) || is_float($actual),
            'Expected a numeric cell, got '.get_debug_type($actual).'.'
        );
        $this->assertEqualsWithDelta((float) $expected, (float) $actual, 0.0001);
    }
}
