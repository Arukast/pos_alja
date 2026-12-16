<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Actions\ExportReport;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ReportApiTest extends TestCase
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

    private User $otherDesigner;

    private Customer $customer;

    private Invoice $invoiceOne;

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
        $this->production = $this->user('production', $this->branchOne);
        $this->otherDesigner = $this->user('designer', $this->branchTwo);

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

        $this->invoiceOne = $this->invoice($this->branchOne, $this->designer);
        $this->invoice($this->branchTwo, $this->otherDesigner);

        $this->payment($this->invoiceOne, $this->branchOne, 40000, 'Cash');
        $this->payment($this->invoiceOne, $this->branchOne, 30000, 'Transfer');
        $this->payment($this->invoiceOne, $this->branchOne, 30000, 'QRIS');

        Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 10000,
            'description' => 'Paper',
            'cashier_name' => $this->cashier->name,
            'category' => 'Supplies',
            'payment_method' => 'Cash',
        ]);

        WastedMaterial::create([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 2,
            'notes' => 'Failed print',
        ]);
    }

    public function test_dashboard_returns_a_role_shaped_payload(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'owner')
            ->assertJsonPath('period', 'daily')
            ->assertJsonStructure([
                'finance' => ['revenue', 'cash_collected', 'total_cost', 'net_profit', 'expenses', 'receivables'],
                'order_count',
                'production' => ['queued', 'processing', 'completed', 'failed'],
                'sparkline' => ['points', 'labels'],
            ]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'manager')
            ->assertJsonPath('period', 'daily')
            ->assertJsonStructure([
                'finance' => ['revenue', 'cash_collected', 'expenses', 'receivables'],
                'order_count',
                'production' => ['queued', 'processing', 'completed', 'failed'],
                'counts',
                'stock_ledgers',
                'expenses',
                'leaderboard',
            ]);

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'cashier')
            ->assertJsonStructure(['stats', 'billing_queue', 'pickup_queue', 'expenses']);

        $this->actingAs($this->designer)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'designer')
            ->assertJsonStructure(['stats', 'recent_invoices']);

        $this->actingAs($this->production)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'production')
            ->assertJsonStructure(['queued', 'processing', 'completed_today', 'waste_today_by_unit', 'queue'])
            ->assertJsonMissingPath('finance')
            ->assertJsonMissingPath('queue.data.0.unit_price')
            ->assertJsonMissingPath('queue.data.0.invoice.grand_total');
    }

    public function test_cashier_pickup_queue_includes_not_picked_up_and_partially_picked_up_paid_invoices(): void
    {
        $ready = $this->invoice($this->branchOne, $this->designer, 2);
        $partiallyPickedUp = $this->invoice($this->branchOne, $this->designer, 2);
        $partiallyPickedUp->update(['pickup_status' => 2]);
        $pickedUp = $this->invoice($this->branchOne, $this->designer, 2);
        $pickedUp->update(['pickup_status' => 1]);
        $unpaid = $this->invoice($this->branchOne, $this->designer, 0);
        $cancelled = $this->invoice($this->branchOne, $this->designer, 3);

        $response = $this->actingAs($this->cashier)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'cashier');

        $ids = collect($response->json('pickup_queue'))->pluck('id')->all();

        $this->assertContains($ready->id, $ids);
        $this->assertContains($partiallyPickedUp->id, $ids);
        $this->assertNotContains($pickedUp->id, $ids);
        $this->assertNotContains($unpaid->id, $ids);
        $this->assertNotContains($cancelled->id, $ids);
    }

    public function test_dashboard_requires_authentication_and_validates_period(): void
    {
        $this->getJson('/api/v1/dashboard')
            ->assertUnauthorized();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?period=yearly')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['period']);
    }

    public function test_dashboard_enforces_branch_scope_for_non_owners(): void
    {
        $branchlessManager = $this->user('manager', null);
        $branchlessProduction = $this->user('production', null);

        $this->actingAs($branchlessManager)
            ->getJson('/api/v1/dashboard')
            ->assertForbidden();

        $this->actingAs($branchlessProduction)
            ->getJson('/api/v1/dashboard')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('role', 'manager');
    }

    public function test_dashboard_and_report_filters_keep_cross_branch_403_but_reject_malformed_or_unknown_branches(): void
    {
        $today = now()->toDateString();
        $range = "start_date={$today}&end_date={$today}";

        $endpoints = ['/api/v1/dashboard'];
        foreach (['gross-revenue', 'base-cost', 'net-profit', 'expenses'] as $report) {
            $endpoints[] = "/api/v1/reports/{$report}?{$range}";
        }

        foreach ($endpoints as $endpoint) {
            $separator = str_contains($endpoint, '?') ? '&' : '?';

            $this->actingAs($this->manager)
                ->getJson($endpoint.$separator.'branch_id=all')
                ->assertForbidden();

            $this->actingAs($this->manager)
                ->getJson($endpoint.$separator.'branch_id='.$this->branchTwo->id)
                ->assertForbidden();

            $this->actingAs($this->manager)
                ->getJson($endpoint.$separator.'branch_id=not-a-uuid')
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['branch_id']);
        }

        $unknown = (string) Str::uuid();

        foreach ($endpoints as $endpoint) {
            $separator = str_contains($endpoint, '?') ? '&' : '?';

            foreach (['not-a-uuid', $unknown] as $branchId) {
                $this->actingAs($this->owner)
                    ->getJson($endpoint.$separator.'branch_id='.$branchId)
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors(['branch_id']);
            }

            $this->actingAs($this->owner)
                ->getJson($endpoint.$separator.'branch_id=all')
                ->assertOk();

            $this->actingAs($this->owner)
                ->getJson($endpoint.$separator.'branch_id='.$this->branchOne->id)
                ->assertOk();
        }

        $softDeletedId = $this->branchTwo->id;
        $this->branchTwo->delete();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id='.$softDeletedId)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);
    }

    public function test_owner_and_manager_dashboards_compute_receivables_orders_and_production_counts(): void
    {
        $unpaidBranchOne = $this->invoice($this->branchOne, $this->designer, 1, 25000);
        $unpaidBranchTwo = $this->invoice($this->branchTwo, $this->otherDesigner, 0, 15000);

        $this->order($unpaidBranchOne, 0);
        $this->order($unpaidBranchOne, 1);
        $this->order($unpaidBranchOne, 2);
        $this->order($unpaidBranchOne, 3);
        $this->order($unpaidBranchTwo, 0);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('finance.receivables', '40000.00')
            ->assertJsonPath('order_count', 4)
            ->assertJsonPath('production', [
                'queued' => 1,
                'processing' => 1,
                'completed' => 1,
                'failed' => 1,
                'outsourced_active' => 0,
            ]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('finance.receivables', '25000.00')
            ->assertJsonPath('order_count', 4)
            ->assertJsonPath('production', [
                'queued' => 1,
                'processing' => 1,
                'completed' => 1,
                'failed' => 1,
                'outsourced_active' => 0,
            ]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('period', 'daily')
            ->assertJsonPath('finance.revenue', '200000.00')
            ->assertJsonPath('finance.cash_collected', '100000.00')
            ->assertJsonPath('finance.expenses', '10000.00')
            ->assertJsonPath('finance.receivables', '25000.00')
            ->assertJsonPath('order_count', 4)
            ->assertJsonPath('production', [
                'queued' => 1,
                'processing' => 1,
                'completed' => 1,
                'failed' => 1,
                'outsourced_active' => 0,
            ]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard?period=monthly')
            ->assertOk()
            ->assertJsonPath('period', 'monthly')
            ->assertJsonPath('order_count', 4);
    }

    public function test_dashboard_queued_excludes_design_pending_orders(): void
    {
        $invoice = $this->invoice($this->branchOne, $this->designer);

        $this->order($invoice, 0, true, 0);
        $this->order($invoice, 0, true, 2);
        $this->order($invoice, 0, false, 0);
        $this->order($invoice, 1);
        $this->order($invoice, 2);
        $this->order($invoice, 3);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('order_count', 6)
            ->assertJsonPath('production', [
                'queued' => 2,
                'processing' => 1,
                'completed' => 1,
                'failed' => 1,
                'outsourced_active' => 0,
            ]);
    }

    public function test_owner_gross_revenue_report_scopes_by_branch_and_period(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/gross-revenue?branch_id='.$this->branchOne->id.'&start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('grand_total', '100000.00')
            ->assertJsonPath('cash_total', '40000.00')
            ->assertJsonPath('transfer_total', '30000.00')
            ->assertJsonPath('qris_total', '30000.00');

        $this->assertCount(3, $response->json('payments'));
    }

    public function test_manager_cannot_read_owner_reports(): void
    {
        $today = now()->toDateString();
        $query = "?start_date={$today}&end_date={$today}";

        // Guest assertions must run before actingAs() mutates the in-memory auth guard.
        foreach (['gross-revenue', 'base-cost', 'net-profit', 'expenses'] as $report) {
            $this->getJson('/api/v1/reports/'.$report.$query)
                ->assertUnauthorized();
        }

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/sparkline')
            ->assertForbidden();

        $branchlessManager = $this->user('manager', null);

        foreach (['gross-revenue', 'base-cost', 'net-profit', 'expenses'] as $report) {
            foreach ([$this->cashier, $this->designer, $this->production, $branchlessManager] as $actor) {
                $this->actingAs($actor)
                    ->getJson('/api/v1/reports/'.$report.$query)
                    ->assertForbidden();
            }
        }
    }

    public function test_manager_can_read_own_branch_financial_reports_and_is_denied_cross_branch(): void
    {
        $today = now()->toDateString();
        $range = "start_date={$today}&end_date={$today}";

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/gross-revenue?{$range}")
            ->assertOk()
            ->assertJsonPath('grand_total', '100000.00');

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/base-cost?{$range}")
            ->assertOk()
            ->assertJsonPath('total_hpp', '80000.00');

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/net-profit?{$range}")
            ->assertOk()
            ->assertJsonPath('net_profit', '10000.00')
            ->assertJsonPath('wasted_materials.0.branch_name', 'Branch One');

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/expenses?{$range}")
            ->assertOk()
            ->assertJsonPath('expenses_total', '10000.00');

        foreach (['gross-revenue', 'base-cost', 'net-profit', 'expenses'] as $report) {
            $this->actingAs($this->manager)
                ->getJson("/api/v1/reports/{$report}?branch_id={$this->branchOne->id}&{$range}")
                ->assertOk();

            $this->actingAs($this->manager)
                ->getJson("/api/v1/reports/{$report}?branch_id=all&{$range}")
                ->assertForbidden();

            $this->actingAs($this->manager)
                ->getJson("/api/v1/reports/{$report}?branch_id={$this->branchTwo->id}&{$range}")
                ->assertForbidden();
        }
    }

    public function test_financial_reports_support_period_presets_and_validate_date_ranges(): void
    {
        foreach (['daily', 'weekly', 'monthly'] as $preset) {
            $this->actingAs($this->owner)
                ->getJson("/api/v1/reports/gross-revenue?period={$preset}")
                ->assertOk()
                ->assertJsonPath('grand_total', '100000.00');

            $this->actingAs($this->manager)
                ->getJson("/api/v1/reports/expenses?period={$preset}")
                ->assertOk()
                ->assertJsonPath('expenses_total', '10000.00');
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/gross-revenue?period=yearly')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['period']);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/gross-revenue?period=custom')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date', 'end_date']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/net-profit?start_date=2026-11-10&end_date=2026-11-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date']);
    }

    public function test_owner_net_profit_subtracts_cost_waste_and_expenses(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/net-profit?branch_id='.$this->branchOne->id.'&start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('revenue', '100000.00')
            ->assertJsonPath('cash_collected', '100000.00')
            ->assertJsonPath('total_hpp', '80000.00')
            ->assertJsonPath('invoice_cost_total', '60000.00')
            ->assertJsonPath('wasted_cost_total', '20000.00')
            ->assertJsonPath('outsource_cost_total', '0.00')
            ->assertJsonPath('inhouse_cost_total', '60000.00')
            ->assertJsonPath('expenses_total', '10000.00')
            ->assertJsonPath('net_profit', '10000.00');

        $this->assertEquals(10.0, (float) $response->json('margin_rate'));
    }

    public function test_net_profit_totals_match_the_returned_collections(): void
    {
        $cancelled = $this->invoice($this->branchOne, $this->designer, 3);
        $otherBranch = $this->invoice($this->branchTwo, $this->otherDesigner);

        $this->invoice($this->branchOne, $this->designer, 1, 25000);

        $waste = WastedMaterial::create([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 3,
            'unit_cost' => '17.25',
            'notes' => 'Frozen cost',
        ]);

        $voided = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 9000,
            'description' => 'Salah input',
            'cashier_name' => $this->cashier->name,
            'category' => 'Rent',
            'payment_method' => 'Cash',
        ]);
        $voided->voided_at = now();
        $voided->voided_by = $this->owner->id;
        $voided->void_reason = 'Salah input nominal';
        $voided->save();

        $today = now()->toDateString();

        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk();

        $data = $response->json();
        $invoiceIds = collect($data['invoices'])->pluck('id')->all();

        $this->assertContains($this->invoiceOne->id, $invoiceIds);
        $this->assertNotContains($cancelled->id, $invoiceIds);
        $this->assertNotContains($otherBranch->id, $invoiceIds);
        $this->assertContains($waste->id, collect($data['wasted_materials'])->pluck('id')->all());
        $this->assertNotContains($voided->id, collect($data['expenses'])->pluck('id')->all());

        $revenue = array_sum(array_map(
            static fn (array $invoice): float => (float) $invoice['grand_total'],
            $data['invoices']
        ));
        $invoiceCost = array_sum(array_map(
            static fn (array $invoice): float => (float) $invoice['total_cost'],
            $data['invoices']
        ));
        $wasteCost = array_sum(array_map(
            static fn (array $row): float => (float) $row['wasted_cost'],
            $data['wasted_materials']
        ));
        $expensesTotal = array_sum(array_map(
            static fn (array $expense): float => (float) $expense['amount'],
            $data['expenses']
        ));
        $cashCollected = (float) Payment::query()
            ->where('branch_id', $this->branchOne->id)
            ->whereBetween('created_at', [now()->startOfDay(), now()->endOfDay()])
            ->sum('amount');
        $netProfit = $revenue - ($invoiceCost + $wasteCost) - $expensesTotal;

        $this->assertSame(Decimal::money($revenue), $data['revenue']);
        $this->assertSame(Decimal::money($invoiceCost + $wasteCost), $data['total_hpp']);
        $this->assertSame(Decimal::money($invoiceCost), $data['invoice_cost_total']);
        $this->assertSame(Decimal::money($wasteCost), $data['wasted_cost_total']);
        $this->assertSame(Decimal::money(0.0), $data['outsource_cost_total']);
        $this->assertSame(Decimal::money($invoiceCost), $data['inhouse_cost_total']);
        $this->assertSame(
            Decimal::money((float) $data['inhouse_cost_total'] + (float) $data['outsource_cost_total']),
            $data['invoice_cost_total']
        );
        $this->assertSame(Decimal::money($expensesTotal), $data['expenses_total']);
        $this->assertSame(Decimal::money($cashCollected), $data['cash_collected']);
        $this->assertSame(Decimal::money($netProfit), $data['net_profit']);
        $this->assertEqualsWithDelta(
            $revenue > 0 ? ($netProfit / $revenue) * 100 : 0.0,
            (float) $data['margin_rate'],
            0.01
        );
    }

    public function test_owner_base_cost_and_expense_reports(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/base-cost?branch_id='.$this->branchOne->id.'&start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('total_hpp', '80000.00')
            ->assertJsonPath('invoice_cost_total', '60000.00')
            ->assertJsonPath('wasted_cost_total', '20000.00')
            ->assertJsonPath('outsource_cost_total', '0.00')
            ->assertJsonPath('inhouse_cost_total', '60000.00')
            ->assertJsonPath('wasted_materials.0.material.unit', 'm2')
            ->assertJsonPath('wasted_materials.0.branch_name', 'Branch One');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/expenses?branch_id='.$this->branchOne->id.'&start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('expenses_total', '10000.00')
            ->assertJsonPath('by_category.Supplies', '10000.00');
    }

    public function test_dated_expenses_with_a_time_component_stay_in_the_daily_report(): void
    {
        $expense = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => '2026-05-12 17:45:00',
            'amount' => 17500,
            'description' => 'Iklan malam',
            'cashier_name' => $this->cashier->name,
            'category' => 'Marketing',
            'payment_method' => 'Transfer',
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/expenses?branch_id='.$this->branchOne->id.'&start_date=2026-05-12&end_date=2026-05-12')
            ->assertOk()
            ->assertJsonPath('expenses_total', '17500.00')
            ->assertJsonPath('by_category.Marketing', '17500.00')
            ->assertJsonPath('by_payment_method.Transfer', '17500.00');

        $this->assertContains($expense->id, collect($response->json('expenses'))->pluck('id')->all());

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/net-profit?branch_id='.$this->branchOne->id.'&start_date=2026-05-12&end_date=2026-05-12')
            ->assertOk()
            ->assertJsonPath('expenses_total', '17500.00');
    }

    public function test_report_values_waste_at_branch_override_cost(): void
    {
        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 0,
            'min_stock' => 0,
            'cost' => 90,
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/base-cost?branch_id='.$this->branchOne->id.'&start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('wasted_materials.0.material.cost', '90.00')
            ->assertJsonPath('wasted_materials.0.wasted_cost', '180.00');

        $report = $response->json();

        // Waste quantity is 2 in setUp; the global material cost of 10000 must not be used.
        $this->assertSame(2 * 90.0, (float) $report['total_hpp'] - (float) $report['invoice_cost_total']);
        $this->assertSame('180.00', $report['wasted_cost_total']);
    }

    public function test_export_waste_rows_use_the_branch_cost_override(): void
    {
        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 0,
            'min_stock' => 0,
            'cost' => 90,
        ]);

        $export = app(ExportReport::class);
        $buildReport = new ReflectionMethod($export, 'buildReport');
        $buildReport->setAccessible(true);
        $today = now()->toDateString();

        foreach (['base-cost', 'net-profit'] as $type) {
            $report = $buildReport->invoke($export, $type, $this->branchOne->id, 'Branch One', $today, $today);
            $wasteSection = collect($report['sections'])
                ->first(fn (array $section): bool => $section['title'] === 'Bahan Terbuang');

            $this->assertNotNull($wasteSection);
            $row = $wasteSection['rows'][0];
            $wasteCost = end($row);
            // Waste quantity is 2 in setUp; the global material cost of 10000 must not be used.
            $this->assertTrue(is_int($wasteCost) || is_float($wasteCost));
            $this->assertEqualsWithDelta(180.0, (float) $wasteCost, 0.0001);
        }
    }

    public function test_owner_reports_tolerate_waste_from_a_soft_deleted_material(): void
    {
        $this->material->delete();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/base-cost?branch_id='.$this->branchOne->id.'&start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('total_hpp', '80000.00')
            ->assertJsonPath('wasted_cost_total', '20000.00')
            ->assertJsonPath('wasted_materials.0.material.id', $this->material->id)
            ->assertJsonPath('wasted_materials.0.material.name', 'Vinyl Roll')
            ->assertJsonPath('wasted_materials.0.material.unit', 'm2')
            ->assertJsonPath('wasted_materials.0.material.cost', '10000.00')
            ->assertJsonPath('wasted_materials.0.wasted_cost', '20000.00');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/net-profit?branch_id='.$this->branchOne->id.'&start_date='.now()->toDateString().'&end_date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('total_hpp', '80000.00')
            ->assertJsonPath('net_profit', '10000.00')
            ->assertJsonPath('wasted_materials.0.wasted_cost', '20000.00');
    }

    public function test_sparkline_returns_period_shapes(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/sparkline?period=daily')
            ->assertOk()
            ->assertJsonCount(6, 'points')
            ->assertJsonCount(6, 'labels');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/sparkline?period=weekly')
            ->assertOk()
            ->assertJsonCount(7, 'points');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/sparkline?period=monthly')
            ->assertOk()
            ->assertJsonCount(4, 'points');
    }

    public function test_sparkline_last_bucket_matches_net_profit_including_expenses_and_waste(): void
    {
        $branch = $this->branch('Branch Sparkline');
        $designer = $this->user('designer', $branch);

        $invoice = $this->invoice($branch, $designer);
        $this->payment($invoice, $branch, 40000, 'Cash');

        Expense::create([
            'branch_id' => $branch->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 5000,
            'description' => 'Sticker paper',
            'cashier_name' => $this->cashier->name,
            'category' => 'Supplies',
            'payment_method' => 'Cash',
        ]);

        WastedMaterial::create([
            'branch_id' => $branch->id,
            'logged_at' => now(),
            'material_id' => $this->material->id,
            'designer_id' => $designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 2,
            'notes' => 'Failed print',
        ]);

        $today = now()->toDateString();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$branch->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('revenue', '100000.00')
            ->assertJsonPath('cash_collected', '40000.00')
            ->assertJsonPath('total_hpp', '80000.00')
            ->assertJsonPath('expenses_total', '5000.00')
            ->assertJsonPath('net_profit', '15000.00');

        $weekly = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/sparkline?period=weekly&branch_id={$branch->id}")
            ->assertOk()
            ->assertJsonCount(7, 'points');

        $this->assertEqualsWithDelta(15000.0, $weekly->json('points.6'), 0.001);

        $voided = Expense::create([
            'branch_id' => $branch->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 7000,
            'description' => 'Salah input',
            'cashier_name' => $this->cashier->name,
            'category' => 'Rent',
            'payment_method' => 'Cash',
        ]);
        $voided->voided_at = now();
        $voided->voided_by = $this->owner->id;
        $voided->void_reason = 'Salah input nominal';
        $voided->save();

        $weeklyAfter = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/sparkline?period=weekly&branch_id={$branch->id}")
            ->assertOk();

        $this->assertEqualsWithDelta(15000.0, $weeklyAfter->json('points.6'), 0.001);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/sparkline?period=monthly&branch_id={$branch->id}")
            ->assertOk()
            ->assertJsonCount(4, 'points');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/sparkline?period=daily&branch_id={$branch->id}")
            ->assertOk()
            ->assertJsonCount(6, 'points');
    }

    public function test_sparkline_labels_are_in_indonesian(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/sparkline?period=monthly')
            ->assertOk()
            ->assertJsonPath('labels.0', '3 mgg lalu')
            ->assertJsonPath('labels.1', '2 mgg lalu')
            ->assertJsonPath('labels.2', '1 mgg lalu')
            ->assertJsonPath('labels.3', 'Minggu Ini');

        $labels = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/sparkline?period=weekly')
            ->assertOk()
            ->json('labels');

        $this->assertContains($labels[6], ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab']);
    }

    public function test_sparkline_rejects_malformed_or_unknown_branch(): void
    {
        $unknown = (string) Str::uuid();

        foreach (['not-a-uuid', $unknown] as $branchId) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/reports/sparkline?branch_id='.$branchId)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['branch_id']);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/sparkline?branch_id=all')
            ->assertOk()
            ->assertJsonCount(6, 'points');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/sparkline?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(6, 'points');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/sparkline')
            ->assertForbidden();
    }

    public function test_manager_leaderboard_is_branch_scoped(): void
    {
        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk();

        $ids = collect($response->json('leaders'))->pluck('id')->all();

        $this->assertSame([$this->designer->id], $ids);
        $this->assertArrayHasKey('revenue', $response->json('leaders.0'));
        $this->assertArrayHasKey('order_count', $response->json('leaders.0'));
        $this->assertArrayNotHasKey('grand_total', $response->json('leaders.0'));
    }

    public function test_manager_staff_count_excludes_inactive_users(): void
    {
        User::factory()->create([
            'role' => 'cashier',
            'branch_id' => $this->branchOne->id,
            'is_active' => false,
        ]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('counts.staff', 3);
    }

    public function test_leaderboard_keeps_historical_inactive_designers(): void
    {
        $this->designer->update(['is_active' => false]);

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk();

        $this->assertContains(
            $this->designer->id,
            collect($response->json('leaders'))->pluck('id')->all()
        );
    }

    public function test_expenses_report_excludes_voided_rows_from_total_breakdowns_but_keeps_them_in_detail(): void
    {
        $active = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 25000,
            'description' => 'Iklan transfer',
            'cashier_name' => $this->cashier->name,
            'category' => 'Marketing',
            'payment_method' => 'Transfer',
        ]);
        $voided = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 40000,
            'description' => 'Salah input',
            'cashier_name' => $this->cashier->name,
            'category' => 'Rent',
        ]);
        $voided->voided_at = now();
        $voided->voided_by = $this->owner->id;
        $voided->void_reason = 'Salah input nominal';
        $voided->save();

        $date = now()->toDateString();
        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?branch_id={$this->branchOne->id}&start_date={$date}&end_date={$date}")
            ->assertOk();

        $response->assertJsonPath('expenses_total', '35000.00')
            ->assertJsonPath('by_category.Supplies', '10000.00')
            ->assertJsonPath('by_category.Marketing', '25000.00')
            ->assertJsonMissingPath('by_category.Rent')
            ->assertJsonPath('by_payment_method.Cash', '10000.00')
            ->assertJsonPath('by_payment_method.Transfer', '25000.00');

        $this->assertContains($active->id, collect($response->json('expenses'))->pluck('id')->all());

        $detail = collect($response->json('expenses'))->firstWhere('id', $voided->id);
        $this->assertNotNull($detail);
        $this->assertSame($this->owner->id, $detail['voided_by']['id']);
        $this->assertSame('Salah input nominal', $detail['void_reason']);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$this->branchOne->id}&start_date={$date}&end_date={$date}")
            ->assertOk()
            ->assertJsonPath('expenses_total', '35000.00');
    }

    public function test_manager_dashboard_counts_only_own_branch_tiers(): void
    {
        $category = ProductCategory::create([
            'name' => 'Tier Category',
            'calculation_archetype' => 'per_piece',
        ]);

        $ownProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Own Tier Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);

        $foreignProduct = Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Foreign Tier Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);

        ProductQuantityDiscount::create([
            'product_id' => $ownProduct->id,
            'min_qty' => 5,
            'discount_percent' => 10,
        ]);

        ProductQuantityDiscount::create([
            'product_id' => $foreignProduct->id,
            'min_qty' => 5,
            'discount_percent' => 20,
        ]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('counts.product_quantity_discounts', 1);
    }

    public function test_branchless_manager_is_denied_the_leaderboard(): void
    {
        $this->actingAs($this->user('manager', null))
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertForbidden();
    }

    public function test_manager_leaderboard_rejects_foreign_or_all_branch_filters(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.$this->branchOne->id)
            ->assertOk();
    }

    public function test_manager_leaderboard_rejects_malformed_or_unknown_branch_ids(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard?branch_id='.(string) Str::uuid())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_expenses_report_filters_by_category_and_payment_method_with_voided_matching_detail(): void
    {
        $today = now()->toDateString();

        $suppliesTransfer = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => $today,
            'amount' => 25000,
            'description' => 'Paper transfer',
            'cashier_name' => $this->cashier->name,
            'category' => 'Supplies',
            'payment_method' => 'Transfer',
        ]);
        $marketingCash = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => $today,
            'amount' => 5000,
            'description' => 'Ads cash',
            'cashier_name' => $this->cashier->name,
            'category' => 'Marketing',
            'payment_method' => 'Cash',
        ]);
        $marketingTransfer = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => $today,
            'amount' => 7000,
            'description' => 'Ads transfer',
            'cashier_name' => $this->cashier->name,
            'category' => 'Marketing',
            'payment_method' => 'Transfer',
        ]);
        $voidedMatching = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => $today,
            'amount' => 40000,
            'description' => 'Voided supplies cash',
            'cashier_name' => $this->cashier->name,
            'category' => 'Supplies',
            'payment_method' => 'Cash',
        ]);
        $voidedMatching->voided_at = now();
        $voidedMatching->voided_by = $this->owner->id;
        $voidedMatching->void_reason = 'Salah input nominal';
        $voidedMatching->save();

        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}&category=Supplies&payment_method=Cash")
            ->assertOk()
            ->assertJsonPath('expenses_total', '10000.00')
            ->assertJsonPath('by_category', ['Supplies' => '10000.00'])
            ->assertJsonPath('by_payment_method', ['Cash' => '10000.00']);

        $ids = collect($response->json('expenses'))->pluck('id')->all();
        $paper = Expense::query()->where('description', 'Paper')->firstOrFail();

        $this->assertCount(2, $ids);
        $this->assertContains($paper->id, $ids);
        $this->assertContains($voidedMatching->id, $ids);
        $this->assertNotContains($suppliesTransfer->id, $ids);
        $this->assertNotContains($marketingCash->id, $ids);
        $this->assertNotContains($marketingTransfer->id, $ids);
    }

    public function test_expenses_report_applies_each_filter_independently_and_rejects_invalid_values(): void
    {
        $today = now()->toDateString();
        $range = "branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}";

        Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => $today,
            'amount' => 20000,
            'description' => 'Ads transfer',
            'cashier_name' => $this->cashier->name,
            'category' => 'Marketing',
            'payment_method' => 'Transfer',
        ]);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?{$range}&category=Marketing")
            ->assertOk()
            ->assertJsonPath('expenses_total', '20000.00')
            ->assertJsonPath('by_category', ['Marketing' => '20000.00'])
            ->assertJsonPath('by_payment_method', ['Transfer' => '20000.00']);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?{$range}&payment_method=Transfer")
            ->assertOk()
            ->assertJsonPath('expenses_total', '20000.00')
            ->assertJsonPath('by_category', ['Marketing' => '20000.00'])
            ->assertJsonPath('by_payment_method', ['Transfer' => '20000.00']);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?{$range}&category=Invalid")
            ->assertStatus(422)
            ->assertJsonValidationErrors('category');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?{$range}&payment_method=Crypto")
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_method');
    }

    public function test_expenses_report_filters_require_authorized_roles_and_branch_scope(): void
    {
        $today = now()->toDateString();
        $range = "start_date={$today}&end_date={$today}";

        $this->getJson("/api/v1/reports/expenses?{$range}&category=Supplies")
            ->assertUnauthorized();

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/reports/expenses?{$range}&category=Supplies")
            ->assertForbidden();

        $this->actingAs($this->user('manager', null))
            ->getJson("/api/v1/reports/expenses?{$range}&category=Supplies")
            ->assertForbidden();

        foreach (['all', $this->branchTwo->id] as $branchId) {
            $this->actingAs($this->manager)
                ->getJson("/api/v1/reports/expenses?{$range}&category=Supplies&branch_id={$branchId}")
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/expenses?{$range}&category=Supplies")
            ->assertOk()
            ->assertJsonPath('expenses_total', '10000.00')
            ->assertJsonPath('by_category', ['Supplies' => '10000.00']);
    }

    private function invoice(
        Branch $branch,
        User $designer,
        int $status = 2,
        int $accountsReceivable = 0,
    ): Invoice {
        return Invoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $designer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => 100000 - $accountsReceivable,
            'accounts_receivable' => $accountsReceivable,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    private function order(Invoice $invoice, int $status, bool $requiresDesign = false, int $designStatus = 0): void
    {
        Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'job-'.$status.'.pdf',
            'notes' => 'Order fixture',
            'area' => 2,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 100000,
            'cost' => 60000,
            'profit' => 40000,
            'ordered_at' => now()->toDateString(),
            'status' => $status,
            'requires_design' => $requiresDesign,
            'design_status' => $designStatus,
            'pickup_status' => 0,
            'is_manual_price' => false,
        ]);
    }

    private function payment(Invoice $invoice, Branch $branch, int $amount, string $method): void
    {
        Payment::create([
            'branch_id' => $branch->id,
            'invoice_id' => $invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => $amount,
            'payment_method' => $method,
            'type' => 'settlement',
            'cashier_name' => $this->cashier->name,
        ]);
    }
}
