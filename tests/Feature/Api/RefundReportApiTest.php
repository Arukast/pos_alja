<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Payment;
use App\Models\User;
use App\Modules\Reporting\Actions\ExportReport;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class RefundReportApiTest extends TestCase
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

    private Customer $customer;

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

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);
    }

    public function test_same_window_refunds_net_each_method_and_are_exposed_in_gross_revenue_and_net_profit(): void
    {
        $today = now()->toDateString();
        $invoice = $this->invoice($this->branchOne, 'INV-REFUND-1', 2, 100000, 60000, 40000);

        $this->payment($invoice, 40000, 'Cash');
        $this->payment($invoice, 30000, 'Transfer');
        $this->payment($invoice, 30000, 'QRIS');

        $this->refund($invoice, 10000, 'Cash', 'Kesalahan cetak', now()->subMinutes(3));
        $this->refund($invoice, 5000, 'Transfer', 'Salah warna', now()->subMinutes(2));
        $latest = $this->refund($invoice, 2500, 'QRIS', 'Salah ukuran', now()->subMinute());

        $gross = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/gross-revenue?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('grand_total', '82500.00')
            ->assertJsonPath('cash_total', '30000.00')
            ->assertJsonPath('transfer_total', '25000.00')
            ->assertJsonPath('qris_total', '27500.00')
            ->assertJsonPath('refunds_total', '17500.00')
            ->assertJsonPath('refunds.data.0.id', $latest->id)
            ->assertJsonPath('refunds.data.0.invoice_number', 'INV-REFUND-1')
            ->assertJsonPath('refunds.data.0.customer_name', 'Jane Customer')
            ->assertJsonPath('refunds.data.0.branch_name', 'Branch One')
            ->assertJsonPath('refunds.data.0.refund_method', 'QRIS')
            ->assertJsonPath('refunds.data.0.amount', '2500.00')
            ->assertJsonPath('refunds.data.0.reason', 'Salah ukuran');

        $this->assertCount(3, $gross->json('refunds.data'));
        $this->assertNotNull($gross->json('refunds.data.0.refunded_at'));

        $methodSum = (float) $gross->json('cash_total')
            + (float) $gross->json('transfer_total')
            + (float) $gross->json('qris_total');

        $this->assertEqualsWithDelta((float) $gross->json('grand_total'), $methodSum, 0.001);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('revenue', '100000.00')
            ->assertJsonPath('total_hpp', '60000.00')
            ->assertJsonPath('net_profit', '40000.00')
            ->assertJsonPath('cash_collected', '82500.00')
            ->assertJsonPath('refunds_total', '17500.00');
    }

    public function test_refund_in_window_after_payment_window_goes_negative_and_is_not_clamped(): void
    {
        $today = now()->toDateString();
        $invoice = $this->invoice(
            $this->branchOne,
            'INV-OLD-PAYMENT',
            2,
            100000,
            60000,
            40000,
            now()->subDays(5)->toDateString()
        );

        $this->payment($invoice, 100000, 'Cash', now()->subDays(5));
        $this->refund($invoice, 30000, 'Cash', 'Refund di luar jendela pembayaran');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/gross-revenue?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('cash_total', '-30000.00')
            ->assertJsonPath('transfer_total', '0.00')
            ->assertJsonPath('qris_total', '0.00')
            ->assertJsonPath('grand_total', '-30000.00')
            ->assertJsonPath('refunds_total', '30000.00')
            ->assertJsonCount(0, 'payments.data')
            ->assertJsonCount(1, 'refunds.data')
            ->assertJsonPath('payments.meta.total', 0)
            ->assertJsonPath('refunds.meta.total', 1);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('revenue', '0.00')
            ->assertJsonPath('total_hpp', '0.00')
            ->assertJsonPath('net_profit', '0.00')
            ->assertJsonPath('cash_collected', '-30000.00')
            ->assertJsonPath('refunds_total', '30000.00');
    }

    public function test_cancelled_invoice_stays_excluded_from_accrual_while_refund_reduces_cash_collected(): void
    {
        $today = now()->toDateString();
        $cancelled = $this->invoice($this->branchOne, 'INV-CANCELLED-SHOP', 3, 70000, 50000, 20000, null, [
            'cancel_fault' => 'shop_fault',
            'refunded_amount' => '50000.00',
            'forfeited_amount' => '20000.00',
        ]);

        $this->payment($cancelled, 70000, 'Cash');
        $this->refund($cancelled, 50000, 'Cash', 'Kesalahan percetakan');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/gross-revenue?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('grand_total', '20000.00')
            ->assertJsonPath('cash_total', '20000.00')
            ->assertJsonPath('refunds_total', '50000.00');

        $netProfit = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('revenue', '0.00')
            ->assertJsonPath('total_hpp', '0.00')
            ->assertJsonPath('net_profit', '0.00')
            ->assertJsonPath('cash_collected', '20000.00')
            ->assertJsonPath('refunds_total', '50000.00');

        $this->assertNotContains(
            $cancelled->id,
            collect($netProfit->json('invoices.data'))->pluck('id')->all()
        );
    }

    public function test_customer_fault_forfeited_cash_remains_in_cash_collected(): void
    {
        $today = now()->toDateString();
        $forfeited = $this->invoice($this->branchOne, 'INV-FORFEIT', 3, 40000, 30000, 10000, null, [
            'cancel_fault' => 'customer_fault',
            'forfeited_amount' => '40000.00',
            'refunded_amount' => '0.00',
        ]);

        $this->payment($forfeited, 40000, 'Cash');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/gross-revenue?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('grand_total', '40000.00')
            ->assertJsonPath('cash_total', '40000.00')
            ->assertJsonPath('refunds_total', '0.00')
            ->assertJsonPath('refunds.data', []);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('revenue', '0.00')
            ->assertJsonPath('total_hpp', '0.00')
            ->assertJsonPath('net_profit', '0.00')
            ->assertJsonPath('cash_collected', '40000.00')
            ->assertJsonPath('refunds_total', '0.00');
    }

    public function test_owner_and_manager_dashboards_report_cash_collected_net_of_refunds(): void
    {
        $branchOneInvoice = $this->invoice($this->branchOne, 'INV-DASH-ONE', 2, 100000, 60000, 40000);
        $this->payment($branchOneInvoice, 100000, 'Cash');
        $this->refund($branchOneInvoice, 30000, 'Cash');

        $branchTwoInvoice = $this->invoice($this->branchTwo, 'INV-DASH-TWO', 2, 50000, 30000, 20000);
        $this->payment($branchTwoInvoice, 50000, 'Transfer');
        $this->refund($branchTwoInvoice, 10000, 'Transfer');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('finance.cash_collected', '70000.00')
            ->assertJsonPath('finance.refunds_total', '30000.00');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('finance.cash_collected', '110000.00')
            ->assertJsonPath('finance.refunds_total', '40000.00');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('finance.cash_collected', '70000.00')
            ->assertJsonPath('finance.refunds_total', '30000.00');
    }

    public function test_exports_include_refund_summary_rows_and_section_for_gross_revenue_and_net_profit(): void
    {
        $today = now()->toDateString();
        $refundedAt = now()->startOfDay()->addHours(10)->addMinutes(30);
        $invoice = $this->invoice($this->branchOne, 'INV-EXPORT-REFUND', 2, 100000, 60000, 40000);
        $this->payment($invoice, 100000, 'Cash');
        $this->refund($invoice, 30000, 'Cash', 'Kesalahan cetak', $refundedAt);

        $export = app(ExportReport::class);
        $buildReport = new ReflectionMethod($export, 'buildReport');
        $buildReport->setAccessible(true);

        $gross = $buildReport->invoke($export, 'gross-revenue', $this->branchOne->id, 'Branch One', $today, $today);

        $this->assertContains(['Pengembalian Dana', 30000.0], $gross['summary']);

        $refundSection = collect($gross['sections'])
            ->first(fn (array $section): bool => $section['title'] === 'Catatan Pengembalian Dana');

        $this->assertNotNull($refundSection);
        $this->assertSame(
            ['Tanggal', 'Invoice', 'Pelanggan', 'Cabang', 'Metode', 'Jumlah', 'Alasan'],
            $refundSection['headers']
        );
        $this->assertSame([[
            $refundedAt->format('Y-m-d H:i'),
            'INV-EXPORT-REFUND',
            'Jane Customer',
            'Branch One',
            'Cash',
            30000.0,
            'Kesalahan cetak',
        ]], $refundSection['rows']);

        $netProfit = $buildReport->invoke($export, 'net-profit', $this->branchOne->id, 'Branch One', $today, $today);

        $this->assertContains(['Pengembalian Dana', 30000.0], $netProfit['summary']);
        $this->assertContains(['Kas Diterima', 70000.0], $netProfit['summary']);

        foreach (['gross-revenue', 'net-profit'] as $type) {
            $xlsx = $this->actingAs($this->owner)
                ->get("/api/v1/reports/{$type}/export?format=xlsx&branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
                ->assertOk();

            $this->assertSame(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                $xlsx->headers->get('Content-Type')
            );
            $this->assertStringStartsWith('PK', $xlsx->streamedContent());

            $pdf = $this->actingAs($this->owner)
                ->get("/api/v1/reports/{$type}/export?format=pdf&branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
                ->assertOk();

            $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
        }
    }

    public function test_refund_reports_enforce_auth_roles_branch_scope_and_validation(): void
    {
        $today = now()->toDateString();
        $range = "start_date={$today}&end_date={$today}";

        $branchOneInvoice = $this->invoice($this->branchOne, 'INV-SCOPE-ONE', 2, 100000, 60000, 40000);
        $this->payment($branchOneInvoice, 100000, 'Cash');
        $this->refund($branchOneInvoice, 30000, 'Cash');

        $branchTwoInvoice = $this->invoice($this->branchTwo, 'INV-SCOPE-TWO', 2, 50000, 30000, 20000);
        $this->payment($branchTwoInvoice, 50000, 'Cash');
        $this->refund($branchTwoInvoice, 10000, 'Cash');

        $reportUrls = [
            "/api/v1/reports/gross-revenue?{$range}",
            "/api/v1/reports/net-profit?{$range}",
        ];
        $exportUrls = [
            "/api/v1/reports/gross-revenue/export?format=xlsx&{$range}",
            "/api/v1/reports/net-profit/export?format=xlsx&{$range}",
        ];

        // Guest assertions must run before actingAs() mutates the in-memory auth guard.
        foreach (array_merge($reportUrls, $exportUrls) as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        $branchlessManager = $this->user('manager', null);

        foreach ([$this->cashier, $this->designer, $this->production, $branchlessManager] as $actor) {
            foreach (array_merge($reportUrls, $exportUrls) as $url) {
                $this->actingAs($actor)->getJson($url)->assertForbidden();
            }
        }

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/gross-revenue?{$range}")
            ->assertOk()
            ->assertJsonPath('grand_total', '70000.00')
            ->assertJsonPath('refunds_total', '30000.00')
            ->assertJsonCount(1, 'refunds.data')
            ->assertJsonPath('refunds.data.0.invoice_number', 'INV-SCOPE-ONE');

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/net-profit?{$range}")
            ->assertOk()
            ->assertJsonPath('cash_collected', '70000.00')
            ->assertJsonPath('refunds_total', '30000.00');

        foreach (['gross-revenue', 'net-profit'] as $report) {
            foreach (['all', $this->branchTwo->id] as $branchFilter) {
                $this->actingAs($this->manager)
                    ->getJson("/api/v1/reports/{$report}?branch_id={$branchFilter}&{$range}")
                    ->assertForbidden();
            }

            $this->actingAs($this->manager)
                ->getJson("/api/v1/reports/{$report}?branch_id={$this->branchOne->id}&{$range}")
                ->assertOk();

            $this->actingAs($this->owner)
                ->getJson("/api/v1/reports/{$report}?branch_id={$this->branchOne->id}&{$range}")
                ->assertOk();

            $this->actingAs($this->owner)
                ->getJson("/api/v1/reports/{$report}?branch_id={$this->branchTwo->id}&{$range}")
                ->assertOk();

            $all = $this->actingAs($this->owner)
                ->getJson("/api/v1/reports/{$report}?branch_id=all&{$range}")
                ->assertOk();

            if ($report === 'gross-revenue') {
                $this->assertSame('110000.00', $all->json('grand_total'));
                $this->assertSame('40000.00', $all->json('refunds_total'));
                $this->assertCount(2, $all->json('refunds.data'));
            } else {
                $this->assertSame('110000.00', $all->json('cash_collected'));
                $this->assertSame('40000.00', $all->json('refunds_total'));
            }
        }

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/gross-revenue?branch_id={$this->branchOne->id}&start_date=invalid-date&end_date={$today}")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['start_date']);

        foreach (['gross-revenue', 'net-profit'] as $report) {
            $this->actingAs($this->owner)
                ->getJson("/api/v1/reports/{$report}?start_date=2026-11-10&end_date=2026-11-01")
                ->assertStatus(422)
                ->assertJsonValidationErrors(['end_date']);

            $this->actingAs($this->owner)
                ->getJson("/api/v1/reports/{$report}?period=yearly")
                ->assertStatus(422)
                ->assertJsonValidationErrors(['period']);
        }
    }

    private function invoice(
        Branch $branch,
        string $number,
        int $status,
        int $grandTotal,
        int $totalCost,
        int $totalProfit,
        ?string $createdDate = null,
        array $overrides = [],
    ): Invoice {
        return Invoice::create(array_merge([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => $createdDate ?? now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => $status === 3 ? 0 : $grandTotal,
            'accounts_receivable' => 0,
            'grand_total' => $grandTotal,
            'total_cost' => $totalCost,
            'total_profit' => $totalProfit,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ], $overrides));
    }

    private function payment(
        Invoice $invoice,
        int $amount,
        string $method = 'Cash',
        ?CarbonInterface $createdAt = null,
    ): Payment {
        $payment = Payment::create([
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => $amount,
            'payment_method' => $method,
            'type' => 'settlement',
            'cashier_name' => $this->cashier->name,
        ]);

        if ($createdAt !== null) {
            $payment->forceFill(['created_at' => $createdAt])->saveQuietly();
        }

        return $payment;
    }

    private function refund(
        Invoice $invoice,
        int $amount,
        string $method = 'Cash',
        string $reason = 'Kesalahan percetakan',
        ?CarbonInterface $refundedAt = null,
    ): InvoiceRefund {
        return InvoiceRefund::create([
            'invoice_id' => $invoice->id,
            'branch_id' => $invoice->branch_id,
            'user_id' => $this->owner->id,
            'amount' => $amount,
            'refund_method' => $method,
            'refunded_at' => $refundedAt ?? now(),
            'reason' => $reason,
        ]);
    }
}
