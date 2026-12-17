<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ReportWasteCostTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $production;

    private Material $material;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Branch One');
        $this->owner = $this->user('owner', null);
        $this->production = $this->user('production', $this->branch);

        $customer = Customer::create([
            'name' => 'Jane Customer',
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
            'cost' => 100,
            'price' => 15000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 10,
            'min_stock' => 0,
            'cost' => 100,
        ]);

        $invoice = Invoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'branch_id' => $this->branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'status' => 2,
            'discount' => 0,
            'dp_amount' => 100000,
            'accounts_receivable' => 0,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);

        $this->order = Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'job-0.pdf',
            'notes' => 'Order fixture',
            'area' => 2,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 100000,
            'cost' => 60000,
            'profit' => 40000,
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
            'is_manual_price' => false,
        ]);
    }

    public function test_historical_waste_cost_does_not_move_when_branch_cost_changes(): void
    {
        $this->actingAs($this->production)
            ->postJson('/api/v1/waste', [
                'material_id' => $this->material->id,
                'order_id' => $this->order->id,
                'quantity' => 2,
            ])
            ->assertCreated();

        $waste = WastedMaterial::query()->firstOrFail();
        $this->assertSame('100.00', Decimal::money($waste->unit_cost));

        $this->assertDatabaseHas('stock_ledgers', [
            'reference_type' => 'order',
            'reference_id' => $this->order->id,
        ]);

        $this->material->update(['cost' => 250]);
        MaterialBranchStock::query()
            ->where('material_id', $this->material->id)
            ->where('branch_id', $this->branch->id)
            ->update(['cost' => 250]);

        $range = 'branch_id='.$this->branch->id
            .'&start_date='.now()->toDateString()
            .'&end_date='.now()->toDateString();

        $baseCost = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/base-cost?'.$range)
            ->assertOk()
            ->assertJsonPath('wasted_cost_total', '200.00')
            ->assertJsonPath('total_hpp', '60200.00');

        $this->assertSame('200.00', $this->wasteRow($baseCost->json('wasted_materials.data'), $waste->id)['wasted_cost']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/net-profit?'.$range)
            ->assertOk()
            ->assertJsonPath('total_hpp', '60200.00');

        $legacy = WastedMaterial::create([
            'branch_id' => $this->branch->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'order_id' => null,
            'quantity' => 2,
            'unit_cost' => null,
            'notes' => 'Legacy waste row',
        ]);

        $baseCost = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/base-cost?'.$range)
            ->assertOk()
            ->assertJsonPath('wasted_cost_total', '700.00')
            ->assertJsonPath('total_hpp', '60700.00');

        $this->assertSame('500.00', $this->wasteRow($baseCost->json('wasted_materials.data'), $legacy->id)['wasted_cost']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/net-profit?'.$range)
            ->assertOk()
            ->assertJsonPath('total_hpp', '60700.00');

        $this->actingAs($this->production)
            ->getJson('/api/v1/waste')
            ->assertOk()
            ->assertJsonMissingPath('data.0.cost')
            ->assertJsonMissingPath('data.0.unit_cost');
    }

    public function test_waste_payload_uses_the_frozen_unit_cost_not_the_current_branch_price(): void
    {
        MaterialBranchStock::query()
            ->where('material_id', $this->material->id)
            ->where('branch_id', $this->branch->id)
            ->update(['cost' => 999]);

        $waste = WastedMaterial::create([
            'branch_id' => $this->branch->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'order_id' => null,
            'quantity' => 3,
            'unit_cost' => '123.45',
            'notes' => 'Frozen unit cost',
        ]);

        $range = 'branch_id='.$this->branch->id
            .'&start_date='.now()->toDateString()
            .'&end_date='.now()->toDateString();

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/base-cost?'.$range)
            ->assertOk()
            ->assertJsonPath('wasted_cost_total', '370.35')
            ->assertJsonPath('total_hpp', '60370.35');

        $row = $this->wasteRow($response->json('wasted_materials.data'), $waste->id);

        $this->assertSame('123.45', $row['material']['cost']);
        $this->assertSame('370.35', $row['wasted_cost']);
    }

    public function test_waste_payload_query_count_does_not_grow_with_the_number_of_rows(): void
    {
        $this->actingAs($this->owner);

        $range = 'branch_id='.$this->branch->id
            .'&start_date='.now()->toDateString()
            .'&end_date='.now()->toDateString();

        $this->createWasteRow(1);

        // Warm up lazy-loaded framework state before counting.
        $this->getJson('/api/v1/reports/base-cost?'.$range)->assertOk();
        $queriesWithOneRow = $this->countBaseCostQueries($range);

        foreach (range(1, 4) as $index) {
            $this->createWasteRow($index + 1);
        }

        $queriesWithFiveRows = $this->countBaseCostQueries($range);

        $this->assertSame(
            $queriesWithOneRow,
            $queriesWithFiveRows,
            'The base-cost report must not issue per-waste-row queries.'
        );
    }

    public function test_legacy_null_unit_cost_query_count_does_not_grow_with_the_number_of_rows(): void
    {
        $this->actingAs($this->owner);

        $range = 'branch_id='.$this->branch->id
            .'&start_date='.now()->toDateString()
            .'&end_date='.now()->toDateString();
        $baseCost = '/api/v1/reports/base-cost?'.$range;
        $netProfit = '/api/v1/reports/net-profit?'.$range;

        $this->createLegacyWasteRow(1);

        // Warm up lazy-loaded framework state before counting.
        $this->getJson($baseCost)->assertOk();
        $this->getJson($netProfit)->assertOk();
        $baseQueriesWithOneRow = $this->countQueries($baseCost);
        $netProfitQueriesWithOneRow = $this->countQueries($netProfit);

        foreach (range(1, 4) as $index) {
            $this->createLegacyWasteRow($index + 1);
        }

        $this->assertSame(
            $baseQueriesWithOneRow,
            $this->countQueries($baseCost),
            'The base-cost report must not issue per-legacy-row queries.'
        );
        $this->assertSame(
            $netProfitQueriesWithOneRow,
            $this->countQueries($netProfit),
            'The net-profit report must not issue per-legacy-row queries.'
        );
    }

    private function countBaseCostQueries(string $range): int
    {
        return $this->countQueries('/api/v1/reports/base-cost?'.$range);
    }

    private function countQueries(string $uri): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->getJson($uri)->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function createWasteRow(int $quantity): WastedMaterial
    {
        return WastedMaterial::create([
            'branch_id' => $this->branch->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'quantity' => $quantity,
            'unit_cost' => '10.00',
            'notes' => 'Query count fixture',
        ]);
    }

    private function createLegacyWasteRow(int $quantity): WastedMaterial
    {
        return WastedMaterial::create([
            'branch_id' => $this->branch->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'quantity' => $quantity,
            'unit_cost' => null,
            'notes' => 'Legacy query count fixture',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function wasteRow(array $rows, string $id): array
    {
        foreach ($rows as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }

        $this->fail("Waste row {$id} was not present in the report.");
    }
}
