<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Modules\Reporting\Actions\ExportReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ReportCancelledInvoiceApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private Customer $customer;

    private Invoice $paidInvoice;

    private Invoice $cancelledInvoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Branch One');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branch);
        $this->cashier = $this->user('cashier', $this->branch);
        $this->designer = $this->user('designer', $this->branch);
        $this->user('production', $this->branch);

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $this->paidInvoice = $this->invoice('INV-PAID', 2, 100000, 60000, 40000, 0);
        $this->payment($this->paidInvoice, 100000);
        $this->order($this->paidInvoice, 0);

        // Phase 1 cancellations never carry payments; the cost and total remain
        // on the row so an unfiltered aggregation would still count them.
        $this->cancelledInvoice = $this->invoice('INV-CANCELLED', 3, 70000, 50000, 20000, 70000);
        $this->order($this->cancelledInvoice, 0);
    }

    public function test_cancelled_invoice_is_excluded_from_financial_report_aggregates_and_lists(): void
    {
        $today = now()->toDateString();
        $range = "start_date={$today}&end_date={$today}&branch_id={$this->branch->id}";

        $netProfit = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?{$range}")
            ->assertOk()
            ->assertJsonPath('revenue', '100000.00')
            ->assertJsonPath('cash_collected', '100000.00')
            ->assertJsonPath('total_hpp', '60000.00')
            ->assertJsonPath('expenses_total', '0.00')
            ->assertJsonPath('net_profit', '40000.00');

        $this->assertSame(
            ['INV-PAID'],
            collect($netProfit->json('invoices.data'))->pluck('invoice_number')->all()
        );

        $baseCost = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/base-cost?{$range}")
            ->assertOk()
            ->assertJsonPath('total_hpp', '60000.00')
            ->assertJsonPath('invoice_cost_total', '60000.00')
            ->assertJsonPath('wasted_cost_total', '0.00');

        $this->assertSame(
            ['INV-PAID'],
            collect($baseCost->json('invoices.data'))->pluck('invoice_number')->all()
        );
    }

    public function test_cancelled_invoice_is_excluded_from_the_sparkline(): void
    {
        // Sparkline compares created_date against datetime buckets; store full
        // timestamps so SQLite's text comparison exercises the cost side too.
        $timestamp = now()->toDateTimeString();
        $this->paidInvoice->update(['created_date' => $timestamp]);
        $this->cancelledInvoice->update(['created_date' => $timestamp]);

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/sparkline?period=daily')
            ->assertOk()
            ->assertJsonCount(6, 'points');

        $points = $response->json('points');

        $this->assertEqualsWithDelta(40000.0, array_sum($points), 0.001);
    }

    public function test_cancelled_invoice_is_excluded_from_the_designer_leaderboard(): void
    {
        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/reports/designer-leaderboard')
            ->assertOk();

        $leaders = collect($response->json('leaders.data'));
        $leader = $leaders->firstWhere('id', $this->designer->id);

        $this->assertNotNull($leader);
        $this->assertSame(1, $leader['order_count']);
        $this->assertSame('100000.00', $leader['revenue']);
        $this->assertSame('100000.00', $leader['average_order_value']);
    }

    public function test_cancelled_invoice_is_excluded_from_dashboard_receivables_and_order_counts(): void
    {
        $unpaid = $this->invoice('INV-UNPAID', 0, 25000, 5000, 0, 25000);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branch->id)
            ->assertOk()
            ->assertJsonPath('finance.receivables', '25000.00')
            ->assertJsonPath('order_count', 1)
            ->assertJsonPath('production', [
                'queued' => 1,
                'processing' => 0,
                'completed' => 0,
                'failed' => 0,
                'outsourced_active' => 0,
            ]);

        $this->assertNotNull($unpaid);
    }

    public function test_cancelled_invoice_is_excluded_from_the_designer_dashboard_stats(): void
    {
        $this->actingAs($this->designer)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('role', 'designer')
            ->assertJsonPath('stats.invoices_today', 1)
            ->assertJsonPath('stats.grand_total_today', '100000.00');
    }

    public function test_gross_revenue_reads_payments_only_so_cancellation_does_not_change_it(): void
    {
        $today = now()->toDateString();

        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/gross-revenue?start_date={$today}&end_date={$today}&branch_id={$this->branch->id}")
            ->assertOk()
            ->assertJsonPath('grand_total', '100000.00')
            ->assertJsonPath('cash_total', '100000.00');

        $payments = collect($response->json('payments.data'));

        $this->assertCount(1, $payments);
        $this->assertSame('INV-PAID', $payments->first()['invoice_number']);
    }

    public function test_exports_contain_no_cancelled_invoice_row(): void
    {
        $today = now()->toDateString();

        foreach (['base-cost', 'net-profit'] as $type) {
            $this->actingAs($this->owner)
                ->get("/api/v1/reports/{$type}/export?format=xlsx&branch_id={$this->branch->id}&start_date={$today}&end_date={$today}")
                ->assertOk();

            $export = app(ExportReport::class);
            $buildReport = new ReflectionMethod($export, 'buildReport');
            $buildReport->setAccessible(true);

            $report = $buildReport->invoke($export, $type, $this->branch->id, 'Branch One', $today, $today);
            $invoiceSection = collect($report['sections'])
                ->first(fn (array $section): bool => in_array($section['title'], ['Invoice HPP', 'Catatan Invoice'], true));

            $this->assertNotNull($invoiceSection);

            $numbers = array_map(
                static fn (array $row): string => (string) ($row[1] ?? ''),
                $invoiceSection['rows']
            );

            $this->assertContains('INV-PAID', $numbers);
            $this->assertNotContains('INV-CANCELLED', $numbers);
        }
    }

    private function invoice(
        string $number,
        int $status,
        int $grandTotal,
        int $totalCost,
        int $totalProfit,
        int $accountsReceivable,
    ): Invoice {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $this->branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => $status === 3 ? 0 : $grandTotal - $accountsReceivable,
            'accounts_receivable' => $accountsReceivable,
            'grand_total' => $grandTotal,
            'total_cost' => $totalCost,
            'total_profit' => $totalProfit,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    private function order(Invoice $invoice, int $status): void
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
            'requires_design' => false,
            'pickup_status' => 0,
            'is_manual_price' => false,
        ]);
    }

    private function payment(Invoice $invoice, int $amount): void
    {
        Payment::create([
            'branch_id' => $this->branch->id,
            'invoice_id' => $invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => $amount,
            'payment_method' => 'Cash',
            'type' => 'settlement',
            'cashier_name' => $this->cashier->name,
        ]);
    }
}
