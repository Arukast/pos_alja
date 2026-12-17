<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class MakloonHppReportApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $otherDesigner;

    private User $production;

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
        $this->designer = $this->user('designer', $this->branchOne);
        $this->otherDesigner = $this->user('designer', $this->branchTwo);
        $this->production = $this->user('production', $this->branchOne);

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

    public function test_base_cost_breaks_down_inhouse_and_outsource_costs_with_branch_and_date_scope(): void
    {
        $this->seedScopedReports();
        $today = now()->toDateString();

        $this->getJson("/api/v1/reports/base-cost?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertUnauthorized();

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/reports/base-cost?start_date={$today}&end_date={$today}")
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/base-cost?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('total_hpp', '70000.00')
            ->assertJsonPath('invoice_cost_total', '60000.00')
            ->assertJsonPath('outsource_cost_total', '30000.00')
            ->assertJsonPath('inhouse_cost_total', '30000.00');

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/base-cost?start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('invoice_cost_total', '60000.00')
            ->assertJsonPath('outsource_cost_total', '30000.00')
            ->assertJsonPath('inhouse_cost_total', '30000.00');

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/base-cost?branch_id=all&start_date={$today}&end_date={$today}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/base-cost?branch_id={$this->branchTwo->id}&start_date={$today}&end_date={$today}")
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/base-cost?branch_id=all&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('invoice_cost_total', '100000.00')
            ->assertJsonPath('outsource_cost_total', '70000.00')
            ->assertJsonPath('inhouse_cost_total', '30000.00');

        $from = now()->subDays(30)->toDateString();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/base-cost?branch_id={$this->branchOne->id}&start_date={$from}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('invoice_cost_total', '90000.00')
            ->assertJsonPath('outsource_cost_total', '50000.00')
            ->assertJsonPath('inhouse_cost_total', '40000.00');
    }

    public function test_net_profit_breaks_down_hpp_and_preserves_invariants(): void
    {
        $this->seedScopedReports();
        $today = now()->toDateString();

        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('total_hpp', '70000.00')
            ->assertJsonPath('invoice_cost_total', '60000.00')
            ->assertJsonPath('wasted_cost_total', '10000.00')
            ->assertJsonPath('outsource_cost_total', '30000.00')
            ->assertJsonPath('inhouse_cost_total', '30000.00');

        $data = $response->json();

        $this->assertSame(
            Decimal::money((float) $data['invoice_cost_total'] + (float) $data['wasted_cost_total']),
            $data['total_hpp']
        );
        $this->assertSame(
            Decimal::money((float) $data['inhouse_cost_total'] + (float) $data['outsource_cost_total']),
            $data['invoice_cost_total']
        );
    }

    public function test_outsourced_orders_count_for_all_non_cancelled_statuses(): void
    {
        $invoice = $this->invoice($this->branchOne, $this->designer, 2, 10000);

        foreach ([0, 1, 2, 3] as $status) {
            $this->order($invoice, [
                'cost' => 1000,
                'is_outsourced' => true,
                'status' => $status,
            ]);
        }

        $this->order($invoice, [
            'cost' => 5000,
            'is_outsourced' => true,
            'status' => 4,
        ]);

        $today = now()->toDateString();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/base-cost?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('invoice_cost_total', '10000.00')
            ->assertJsonPath('outsource_cost_total', '4000.00')
            ->assertJsonPath('inhouse_cost_total', '6000.00');
    }

    public function test_legacy_invoice_without_orders_reports_zero_outsource_and_full_inhouse(): void
    {
        $this->invoice($this->branchOne, $this->designer, 2, 45000);
        $today = now()->toDateString();
        $range = "branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}";

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/base-cost?{$range}")
            ->assertOk()
            ->assertJsonPath('invoice_cost_total', '45000.00')
            ->assertJsonPath('outsource_cost_total', '0.00')
            ->assertJsonPath('inhouse_cost_total', '45000.00');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?{$range}")
            ->assertOk()
            ->assertJsonPath('total_hpp', '45000.00')
            ->assertJsonPath('invoice_cost_total', '45000.00')
            ->assertJsonPath('wasted_cost_total', '0.00')
            ->assertJsonPath('outsource_cost_total', '0.00')
            ->assertJsonPath('inhouse_cost_total', '45000.00');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$this->branchOne->id}&start_date=2020-01-01&end_date=2020-01-01")
            ->assertOk()
            ->assertJsonPath('total_hpp', '0.00')
            ->assertJsonPath('invoice_cost_total', '0.00')
            ->assertJsonPath('wasted_cost_total', '0.00')
            ->assertJsonPath('outsource_cost_total', '0.00')
            ->assertJsonPath('inhouse_cost_total', '0.00');
    }

    public function test_export_summary_includes_inhouse_and_makloon_hpp_rows_as_numeric_cells(): void
    {
        $this->seedScopedReports();
        $today = now()->toDateString();
        $range = "format=xlsx&period=daily&branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}";

        $baseCostResponse = $this->actingAs($this->owner)
            ->get("/api/v1/reports/base-cost/export?{$range}")
            ->assertOk();
        $baseCostSummary = $this->summaryValues($this->readXlsx((string) $baseCostResponse->streamedContent()));

        $this->assertNumericEquals(70000, $baseCostSummary['Total HPP'] ?? null);
        $this->assertNumericEquals(60000, $baseCostSummary['Invoice HPP'] ?? null);
        $this->assertNumericEquals(10000, $baseCostSummary['HPP Bahan Terbuang'] ?? null);
        $this->assertNumericEquals(30000, $baseCostSummary['Biaya Produksi Internal'] ?? null);
        $this->assertNumericEquals(30000, $baseCostSummary['Biaya Makloon / Vendor'] ?? null);

        $netProfitResponse = $this->actingAs($this->owner)
            ->get("/api/v1/reports/net-profit/export?{$range}")
            ->assertOk();
        $netProfitSummary = $this->summaryValues($this->readXlsx((string) $netProfitResponse->streamedContent()));

        $this->assertNumericEquals(70000, $netProfitSummary['Total HPP'] ?? null);
        $this->assertNumericEquals(60000, $netProfitSummary['Invoice HPP'] ?? null);
        $this->assertNumericEquals(10000, $netProfitSummary['Biaya Bahan Terbuang'] ?? null);
        $this->assertNumericEquals(30000, $netProfitSummary['Biaya Produksi Internal'] ?? null);
        $this->assertNumericEquals(30000, $netProfitSummary['Biaya Makloon / Vendor'] ?? null);
    }

    public function test_paginated_sections_keep_hpp_totals_unchanged_on_page_two(): void
    {
        $this->seedScopedReports();
        $today = now()->toDateString();
        $range = "branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}";

        $page1 = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/base-cost?{$range}&invoices_page=1&invoices_per_page=1&wasted_materials_page=1&wasted_materials_per_page=1")
            ->assertOk()
            ->assertJsonPath('invoices.meta.total', 1)
            ->assertJsonPath('wasted_materials.meta.total', 1)
            ->assertJsonPath('invoice_cost_total', '60000.00')
            ->assertJsonPath('outsource_cost_total', '30000.00')
            ->assertJsonPath('inhouse_cost_total', '30000.00');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/base-cost?{$range}&invoices_page=2&invoices_per_page=1&wasted_materials_page=2&wasted_materials_per_page=1")
            ->assertOk()
            ->assertJsonPath('invoices.data', [])
            ->assertJsonPath('invoices.meta.total', 1)
            ->assertJsonPath('total_hpp', $page1->json('total_hpp'))
            ->assertJsonPath('invoice_cost_total', '60000.00')
            ->assertJsonPath('outsource_cost_total', '30000.00')
            ->assertJsonPath('inhouse_cost_total', '30000.00');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?{$range}&invoices_page=2&invoices_per_page=1")
            ->assertOk()
            ->assertJsonPath('invoices.meta.total', 1)
            ->assertJsonPath('total_hpp', '70000.00')
            ->assertJsonPath('invoice_cost_total', '60000.00');
    }

    private function seedScopedReports(): void
    {
        $today = now()->toDateString();

        $main = $this->invoice($this->branchOne, $this->designer, 2, 60000, $today);
        $this->order($main, [
            'cost' => 30000,
            'is_outsourced' => true,
            'status' => 1,
        ]);
        $this->order($main, [
            'cost' => 20000,
            'is_outsourced' => false,
            'status' => 2,
        ]);
        $this->order($main, [
            'cost' => 15000,
            'is_outsourced' => true,
            'status' => 4,
        ]);

        $cancelled = $this->invoice($this->branchOne, $this->designer, 3, 50000, $today);
        $this->order($cancelled, [
            'cost' => 40000,
            'is_outsourced' => true,
            'status' => 0,
        ]);

        $otherBranch = $this->invoice($this->branchTwo, $this->otherDesigner, 2, 40000, $today);
        $this->order($otherBranch, [
            'cost' => 40000,
            'is_outsourced' => true,
            'status' => 0,
        ]);

        $otherDate = $this->invoice(
            $this->branchOne,
            $this->designer,
            2,
            30000,
            now()->subDays(10)->toDateString()
        );
        $this->order($otherDate, [
            'cost' => 20000,
            'is_outsourced' => true,
            'status' => 0,
        ]);

        WastedMaterial::create([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 1,
            'notes' => 'Trim offcut',
        ]);
    }

    private function invoice(
        Branch $branch,
        User $designer,
        int $status,
        int $totalCost,
        ?string $createdDate = null,
    ): Invoice {
        return Invoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'branch_id' => $branch->id,
            'created_date' => $createdDate ?? now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $designer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => 100000,
            'accounts_receivable' => 0,
            'grand_total' => 100000,
            'total_cost' => $totalCost,
            'total_profit' => 100000 - $totalCost,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    /**
     * @param  array{cost: int, is_outsourced: bool, status: int}  $attributes
     */
    private function order(Invoice $invoice, array $attributes): Order
    {
        return Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'job-'.$attributes['status'].'.pdf',
            'notes' => 'Order fixture',
            'area' => 2,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 100000,
            'cost' => $attributes['cost'],
            'profit' => 100000 - $attributes['cost'],
            'ordered_at' => now()->toDateString(),
            'status' => $attributes['status'],
            'requires_design' => false,
            'design_status' => 0,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'is_outsourced' => $attributes['is_outsourced'],
        ]);
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'makloon_hpp_export_');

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

    private function assertNumericEquals(int|float $expected, mixed $actual): void
    {
        $this->assertTrue(
            is_int($actual) || is_float($actual),
            'Expected a numeric cell, got '.get_debug_type($actual).'.'
        );
        $this->assertEqualsWithDelta((float) $expected, (float) $actual, 0.0001);
    }
}
