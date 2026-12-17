<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class CashflowReportApiTest extends TestCase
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

    private User $production;

    private Customer $customer;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->today = now()->toDateString();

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
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Budi Pelanggan',
            'phone' => '081234567890',
            'type' => 'Reguler',
        ]);
    }

    public function test_guest_wrong_roles_and_branch_scope_are_enforced(): void
    {
        $range = "start_date={$this->today}&end_date={$this->today}";
        $url = "/api/v1/reports/cashflow?{$range}";

        $this->getJson($url)->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production, $this->managerWithoutBranch] as $actor) {
            $this->actingAs($actor)
                ->getJson($url)
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->getJson($url)
            ->assertOk();

        $this->actingAs($this->manager)
            ->getJson("{$url}&branch_id={$this->branchOne->id}")
            ->assertOk();

        $this->actingAs($this->manager)
            ->getJson("{$url}&branch_id=all")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("{$url}&branch_id={$this->branchTwo->id}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("{$url}&branch_id=not-a-uuid")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->manager)
            ->getJson("{$url}&branch_id=".(string) Str::uuid())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->getJson("{$url}&branch_id=all")
            ->assertOk();

        $this->actingAs($this->owner)
            ->getJson("{$url}&branch_id={$this->branchOne->id}")
            ->assertOk();

        $this->actingAs($this->owner)
            ->getJson("{$url}&branch_id=not-a-uuid")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->getJson("{$url}&branch_id=".(string) Str::uuid())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);
    }

    public function test_cashflow_totals_method_breakdown_and_entries_follow_cash_basis(): void
    {
        $day = now()->startOfDay();
        $invoice = $this->invoice($this->branchOne, 'INV-CF-1');

        $this->payment($invoice, 40000, 'Cash', $day->copy()->addHours(8));
        $this->payment($invoice, 30000, 'Transfer', $day->copy()->addHours(9));
        $this->payment($invoice, 20000, 'QRIS', $day->copy()->addHours(10));

        $this->refund($invoice, 5000, 'Cash', 'Kesalahan cetak', $day->copy()->addHours(11));

        $this->expense(
            $this->branchOne,
            $day->copy()->addHours(12),
            7000,
            'Cash',
            'Supplies',
            'Tinta printer'
        );
        $this->expense(
            $this->branchOne,
            $day->copy()->addHours(12)->addMinutes(30),
            3000,
            'Transfer',
            'Marketing',
            'Ongkir'
        );
        $this->expense(
            $this->branchOne,
            $day->copy()->addHours(12),
            50000,
            'Cash',
            'Supplies',
            'Salah input',
            $day
        );

        $this->purchase($this->branchOne, [
            'purchased_at' => $day->copy()->addHours(13),
            'payment_method' => 'Cash',
            'total_amount' => '25000.00',
            'returned_amount' => '5000.00',
            'supplier' => 'Kertas Jaya',
            'invoice_number' => 'PO-1',
        ]);
        $this->purchase($this->branchOne, [
            'purchased_at' => $day->copy()->addHours(13)->addMinutes(30),
            'payment_method' => 'Transfer',
            'total_amount' => '15000.00',
            'returned_amount' => '0.00',
            'supplier' => 'Tinta Co',
            'invoice_number' => null,
        ]);
        $this->purchase($this->branchOne, [
            'purchased_at' => $day->copy()->addHours(14),
            'payment_method' => 'QRIS',
            'total_amount' => '12000.00',
            'returned_amount' => '0.00',
            'supplier' => 'Plastik',
            'invoice_number' => 'PO-3',
        ]);
        $this->purchase($this->branchOne, [
            'purchased_at' => $day->copy()->addHours(13),
            'payment_method' => 'Cash',
            'total_amount' => '40000.00',
            'supplier' => 'Void Supplier',
            'invoice_number' => 'PO-VOID',
            'voided_at' => $day->copy()->addHour(),
        ]);

        $tempoPurchase = $this->purchase($this->branchOne, [
            'purchased_at' => $day->copy()->addHours(13),
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'paid_amount' => '0.00',
            'total_amount' => '30000.00',
            'supplier' => 'Tempo Supplier',
            'invoice_number' => 'PO-TEMPO',
        ]);
        $this->supplierPayment($tempoPurchase, 10000, 'Cash', $this->today, 'SP-REF-1');
        $this->supplierPayment($tempoPurchase, 9999, 'Cash', now()->subDay()->toDateString(), 'SP-OLD');

        $voidedTempoPurchase = $this->purchase($this->branchOne, [
            'purchased_at' => $day->copy()->addHours(13),
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'paid_amount' => '0.00',
            'total_amount' => '25000.00',
            'supplier' => 'Void Tempo Supplier',
            'invoice_number' => 'PO-VOID-TEMPO',
            'voided_at' => $day->copy()->addHour(),
        ]);
        $this->supplierPayment($voidedTempoPurchase, 7777, 'Cash', $this->today, 'SP-VOID-PARENT');

        $foreignPurchase = $this->purchase($this->branchTwo, [
            'purchased_at' => $day->copy()->addHours(13),
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'paid_amount' => '0.00',
            'total_amount' => '20000.00',
            'supplier' => 'Foreign Tempo',
            'invoice_number' => 'PO-FOREIGN',
        ]);
        $this->supplierPayment($foreignPurchase, 8888, 'Cash', $this->today, 'SP-FOREIGN');
        $foreignInvoice = $this->invoice($this->branchTwo, 'INV-CF-FOREIGN');
        $this->payment($foreignInvoice, 99000, 'Cash', $day->copy()->addHours(15));

        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/cashflow?branch_id={$this->branchOne->id}&start_date={$this->today}&end_date={$this->today}")
            ->assertOk()
            ->assertJsonPath('total_in', '90000.00')
            ->assertJsonPath('total_out', '77000.00')
            ->assertJsonPath('net_cashflow', '13000.00')
            ->assertJsonPath('payments_total', '90000.00')
            ->assertJsonPath('refunds_total', '5000.00')
            ->assertJsonPath('expenses_total', '10000.00')
            ->assertJsonPath('direct_purchases_total', '52000.00')
            ->assertJsonPath('supplier_payments_total', '10000.00')
            ->assertJsonMissingPath('truncated');

        $this->assertSame([
            'Cash' => [
                'in' => '40000.00',
                'out' => '47000.00',
                'net' => '-7000.00',
                'refunds' => '5000.00',
                'expenses' => '7000.00',
                'purchases' => '35000.00',
            ],
            'Transfer' => [
                'in' => '30000.00',
                'out' => '18000.00',
                'net' => '12000.00',
                'refunds' => '0.00',
                'expenses' => '3000.00',
                'purchases' => '15000.00',
            ],
            'QRIS' => [
                'in' => '20000.00',
                'out' => '12000.00',
                'net' => '8000.00',
                'refunds' => '0.00',
                'expenses' => '0.00',
                'purchases' => '12000.00',
            ],
        ], $response->json('by_method'));

        $entries = $response->json('entries.data');
        $this->assertIsArray($entries);
        $this->assertCount(10, $entries);
        $this->assertNotContains('PO-VOID-TEMPO', array_column($entries, 'reference'));
        $this->assertNotContains('7777.00', array_column($entries, 'amount'));

        $this->assertSame('purchase', $entries[0]['category']);
        $this->assertSame('out', $entries[0]['direction']);
        $this->assertSame('Branch One', $entries[0]['branch_name']);
        $this->assertSame('PO-3', $entries[0]['reference']);
        $this->assertSame('Plastik', $entries[0]['description']);
        $this->assertSame('QRIS', $entries[0]['payment_method']);
        $this->assertSame('12000.00', $entries[0]['amount']);
        $this->assertIsoAt($entries[0]['date'], $day->copy()->addHours(14));

        $this->assertSame('purchase', $entries[1]['category']);
        $this->assertSame('Tinta Co', $entries[1]['reference']);
        $this->assertSame('Tinta Co', $entries[1]['description']);
        $this->assertSame('15000.00', $entries[1]['amount']);

        $this->assertSame('purchase', $entries[2]['category']);
        $this->assertSame('PO-1', $entries[2]['reference']);
        $this->assertSame('Kertas Jaya', $entries[2]['description']);
        $this->assertSame('Cash', $entries[2]['payment_method']);
        $this->assertSame('25000.00', $entries[2]['amount']);

        $this->assertSame('expense', $entries[3]['category']);
        $this->assertSame('Marketing', $entries[3]['reference']);
        $this->assertSame('Ongkir', $entries[3]['description']);
        $this->assertSame('Transfer', $entries[3]['payment_method']);
        $this->assertSame('3000.00', $entries[3]['amount']);

        $this->assertSame('expense', $entries[4]['category']);
        $this->assertSame('Supplies', $entries[4]['reference']);
        $this->assertSame('Tinta printer', $entries[4]['description']);
        $this->assertSame('7000.00', $entries[4]['amount']);

        $this->assertSame('refund', $entries[5]['category']);
        $this->assertSame('out', $entries[5]['direction']);
        $this->assertSame('INV-CF-1', $entries[5]['reference']);
        $this->assertSame('Kesalahan cetak', $entries[5]['description']);
        $this->assertSame('Cash', $entries[5]['payment_method']);
        $this->assertSame('5000.00', $entries[5]['amount']);

        $this->assertSame('payment', $entries[6]['category']);
        $this->assertSame('in', $entries[6]['direction']);
        $this->assertSame('INV-CF-1', $entries[6]['reference']);
        $this->assertSame('Budi Pelanggan', $entries[6]['description']);
        $this->assertSame('QRIS', $entries[6]['payment_method']);
        $this->assertSame('20000.00', $entries[6]['amount']);

        $this->assertSame('payment', $entries[7]['category']);
        $this->assertSame('Transfer', $entries[7]['payment_method']);
        $this->assertSame('30000.00', $entries[7]['amount']);

        $this->assertSame('payment', $entries[8]['category']);
        $this->assertSame('Cash', $entries[8]['payment_method']);
        $this->assertSame('40000.00', $entries[8]['amount']);

        $this->assertSame('supplier_payment', $entries[9]['category']);
        $this->assertSame('out', $entries[9]['direction']);
        $this->assertSame('PO-TEMPO', $entries[9]['reference']);
        $this->assertSame('Tempo Supplier', $entries[9]['description']);
        $this->assertSame('Cash', $entries[9]['payment_method']);
        $this->assertSame('10000.00', $entries[9]['amount']);
        $this->assertIsoAt($entries[9]['date'], $day->copy());

        $allBranches = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/cashflow?branch_id=all&start_date={$this->today}&end_date={$this->today}")
            ->assertOk()
            ->assertJsonPath('total_in', '189000.00')
            ->assertJsonPath('total_out', '85888.00')
            ->assertJsonPath('net_cashflow', '103112.00')
            ->assertJsonPath('payments_total', '189000.00')
            ->assertJsonPath('supplier_payments_total', '18888.00');

        $this->assertCount(12, $allBranches->json('entries.data'));

        $manager = $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/cashflow?start_date={$this->today}&end_date={$this->today}")
            ->assertOk()
            ->assertJsonPath('total_in', '90000.00')
            ->assertJsonPath('total_out', '77000.00');

        $this->assertCount(10, $manager->json('entries.data'));
    }

    public function test_cashflow_preserves_negative_net_and_always_returns_all_method_keys(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-CF-NEG');

        $this->payment($invoice, 4000, 'Cash');
        $this->expense(
            $this->branchOne,
            now()->startOfDay(),
            10000,
            'Transfer',
            'Supplies',
            'Pengeluaran besar'
        );

        $response = $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/cashflow?start_date={$this->today}&end_date={$this->today}")
            ->assertOk()
            ->assertJsonPath('total_in', '4000.00')
            ->assertJsonPath('total_out', '10000.00')
            ->assertJsonPath('net_cashflow', '-6000.00')
            ->assertJsonPath('payments_total', '4000.00')
            ->assertJsonPath('refunds_total', '0.00')
            ->assertJsonPath('expenses_total', '10000.00')
            ->assertJsonPath('direct_purchases_total', '0.00')
            ->assertJsonPath('supplier_payments_total', '0.00')
            ->assertJsonMissingPath('truncated')
            ->assertJsonPath('entries.meta.per_page', 20)
            ->assertJsonPath('entries.meta.total', 2);

        $byMethod = $response->json('by_method');

        $this->assertSame(['Cash', 'Transfer', 'QRIS'], array_keys($byMethod));

        foreach (['Cash', 'Transfer', 'QRIS'] as $method) {
            $this->assertSame(
                ['in', 'out', 'net', 'refunds', 'expenses', 'purchases'],
                array_keys($byMethod[$method])
            );
        }

        $this->assertSame([
            'in' => '4000.00',
            'out' => '0.00',
            'net' => '4000.00',
            'refunds' => '0.00',
            'expenses' => '0.00',
            'purchases' => '0.00',
        ], $byMethod['Cash']);
        $this->assertSame([
            'in' => '0.00',
            'out' => '10000.00',
            'net' => '-10000.00',
            'refunds' => '0.00',
            'expenses' => '10000.00',
            'purchases' => '0.00',
        ], $byMethod['Transfer']);
        $this->assertSame([
            'in' => '0.00',
            'out' => '0.00',
            'net' => '0.00',
            'refunds' => '0.00',
            'expenses' => '0.00',
            'purchases' => '0.00',
        ], $byMethod['QRIS']);
    }

    public function test_entries_are_paginated_in_json_without_truncation_while_xlsx_export_streams_all_rows(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-CF-CAP');
        $now = now();
        $rows = [];

        for ($index = 0; $index < 501; $index++) {
            $timestamp = $now->copy()->subSeconds($index)->toDateTimeString();

            $rows[] = [
                'id' => (string) Str::uuid(),
                'branch_id' => $this->branchOne->id,
                'invoice_id' => $invoice->id,
                'user_id' => $this->cashier->id,
                'amount' => 1,
                'payment_method' => 'Cash',
                'type' => 'settlement',
                'cashier_name' => $this->cashier->name,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        Payment::query()->insert($rows);

        $base = "/api/v1/reports/cashflow?branch_id={$this->branchOne->id}&start_date={$this->today}&end_date={$this->today}";

        $page1 = $this->actingAs($this->owner)
            ->getJson($base)
            ->assertOk()
            ->assertJsonPath('total_in', '501.00')
            ->assertJsonPath('payments_total', '501.00')
            ->assertJsonMissingPath('truncated')
            ->assertJsonPath('entries.meta.total', 501)
            ->assertJsonPath('entries.meta.per_page', 20)
            ->assertJsonPath('entries.meta.last_page', 26)
            ->assertJsonCount(20, 'entries.data');

        $this->assertStringContainsString('entries_page=2', (string) $page1->json('entries.links.next'));
        $this->assertStringContainsString('branch_id='.$this->branchOne->id, (string) $page1->json('entries.links.next'));

        $lastPage = $this->actingAs($this->owner)
            ->getJson($base.'&entries_page=26')
            ->assertOk()
            ->assertJsonPath('total_in', '501.00')
            ->assertJsonPath('entries.meta.total', 501)
            ->assertJsonCount(1, 'entries.data');

        $this->assertNotSame($page1->json('entries.data.0.date'), $lastPage->json('entries.data.0.date'));

        foreach (['entries_page' => ['0', '-1', 'abc'], 'entries_per_page' => ['0', '-1', '101', 'abc']] as $param => $values) {
            foreach ($values as $value) {
                $this->actingAs($this->owner)
                    ->getJson($base."&{$param}={$value}")
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors([$param]);
            }
        }

        $export = $this->actingAs($this->owner)
            ->get("/api/v1/reports/cashflow/export?format=xlsx&branch_id={$this->branchOne->id}&start_date={$this->today}&end_date={$this->today}")
            ->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $export->headers->get('Content-Type')
        );

        $rows = $this->readXlsx((string) $export->streamedContent());
        $section = $this->sectionRows($rows, 'Catatan Arus Kas');

        $this->assertSame(
            ['Tanggal', 'Cabang', 'Arah', 'Kategori', 'Referensi', 'Deskripsi', 'Metode', 'Jumlah'],
            $section['headers']
        );
        $this->assertCount(501, $section['rows']);
    }

    public function test_export_returns_headers_filenames_audit_payload_and_denies_cross_branch_manager(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-CF-EXPORT');
        $this->payment($invoice, 10000, 'Cash', now()->startOfDay()->addHour());
        $this->expense(
            $this->branchOne,
            now()->startOfDay()->addHours(2),
            2000,
            'Cash',
            'Supplies',
            'Kertas'
        );

        $xlsx = $this->actingAs($this->owner)
            ->get("/api/v1/reports/cashflow/export?format=xlsx&period=daily&branch_id=all&start_date={$this->today}&end_date={$this->today}")
            ->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsx->headers->get('Content-Type')
        );
        $this->assertSame(
            'attachment; filename="laporan-cashflow-all-'.$this->today.'_'.$this->today.'.xlsx"',
            $xlsx->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('PK', (string) $xlsx->streamedContent());

        $ownerAudit = ActivityLog::query()
            ->where('action', 'EXPORT')
            ->where('user_id', $this->owner->id)
            ->get()
            ->first(fn (ActivityLog $log): bool => ($log->payload['format'] ?? null) === 'xlsx');

        $this->assertNotNull($ownerAudit);
        $this->assertSame('owner', $ownerAudit->role);
        $this->assertNull($ownerAudit->branch_id);
        $this->assertSame('cashflow', $ownerAudit->payload['report_type'] ?? null);
        $this->assertSame('xlsx', $ownerAudit->payload['format'] ?? null);
        $this->assertSame('daily', $ownerAudit->payload['period'] ?? null);
        $this->assertSame('all', $ownerAudit->payload['branch_id'] ?? null);
        $this->assertSame($this->today, $ownerAudit->payload['start_date'] ?? null);
        $this->assertSame($this->today, $ownerAudit->payload['end_date'] ?? null);
        $this->assertSame([], $ownerAudit->payload['filters'] ?? null);
        $this->assertStringContainsString('Laporan Arus Kas', $ownerAudit->description);

        $pdf = $this->actingAs($this->owner)
            ->get("/api/v1/reports/cashflow/export?format=pdf&branch_id={$this->branchOne->id}&start_date={$this->today}&end_date={$this->today}")
            ->assertOk();

        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertSame(
            'attachment; filename="laporan-cashflow-b1-'.$this->today.'_'.$this->today.'.pdf"',
            $pdf->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());

        $managerXlsx = $this->actingAs($this->manager)
            ->get("/api/v1/reports/cashflow/export?format=xlsx&start_date={$this->today}&end_date={$this->today}")
            ->assertOk();

        $this->assertSame(
            'attachment; filename="laporan-cashflow-b1-'.$this->today.'_'.$this->today.'.xlsx"',
            $managerXlsx->headers->get('Content-Disposition')
        );

        $managerAudit = ActivityLog::query()
            ->where('action', 'EXPORT')
            ->where('user_id', $this->manager->id)
            ->first();

        $this->assertNotNull($managerAudit);
        $this->assertSame('manager', $managerAudit->role);
        $this->assertSame($this->branchOne->id, $managerAudit->branch_id);
        $this->assertSame('cashflow', $managerAudit->payload['report_type'] ?? null);
        $this->assertSame($this->branchOne->id, $managerAudit->payload['branch_id'] ?? null);
        $this->assertSame([], $managerAudit->payload['filters'] ?? null);

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/cashflow/export?format=xlsx&branch_id={$this->branchTwo->id}&start_date={$this->today}&end_date={$this->today}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/cashflow/export?format=xlsx&branch_id=all&start_date={$this->today}&end_date={$this->today}")
            ->assertForbidden();
    }

    public function test_entries_break_timestamp_ties_by_id_and_empty_scope_is_empty_envelope(): void
    {
        $at = now()->startOfDay()->addHours(5);
        $first = $this->expense($this->branchOne, $at, 111, 'Cash', 'Supplies', 'Tie A');
        $second = $this->expense($this->branchOne, $at, 222, 'Cash', 'Supplies', 'Tie B');
        $ids = [$first->id, $second->id];
        sort($ids, SORT_STRING);

        $descriptions = ['Tie A' => $first->id, 'Tie B' => $second->id];

        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/cashflow?branch_id={$this->branchOne->id}&start_date={$this->today}&end_date={$this->today}&entries_per_page=1&entries_page=1")
            ->assertOk()
            ->assertJsonPath('entries.meta.total', 2);

        $page1Ids = collect($response->json('entries.data'))->pluck('description')->map(static fn ($d) => $descriptions[$d])->all();
        $this->assertSame([$ids[0]], $page1Ids);

        $page2 = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/cashflow?branch_id={$this->branchOne->id}&start_date={$this->today}&end_date={$this->today}&entries_per_page=1&entries_page=2")
            ->assertOk()
            ->assertJsonPath('total_out', '333.00');

        $page2Ids = collect($page2->json('entries.data'))->pluck('description')->map(static fn ($d) => $descriptions[$d])->all();
        $this->assertSame([$ids[1]], $page2Ids);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/cashflow?start_date=2020-01-01&end_date=2020-01-01')
            ->assertOk()
            ->assertJsonPath('entries.data', [])
            ->assertJsonPath('entries.meta.total', 0)
            ->assertJsonPath('entries.meta.last_page', 1)
            ->assertJsonMissingPath('truncated');
    }

    private function invoice(Branch $branch, string $number): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => $this->today,
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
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
    }

    private function payment(
        Invoice $invoice,
        int $amount,
        string $method,
        ?CarbonInterface $createdAt = null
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
        string $method,
        string $reason,
        CarbonInterface $refundedAt
    ): InvoiceRefund {
        return InvoiceRefund::create([
            'invoice_id' => $invoice->id,
            'branch_id' => $invoice->branch_id,
            'user_id' => $this->owner->id,
            'amount' => $amount,
            'refund_method' => $method,
            'refunded_at' => $refundedAt,
            'reason' => $reason,
        ]);
    }

    private function expense(
        Branch $branch,
        CarbonInterface $incurredAt,
        int $amount,
        string $method,
        string $category,
        string $description,
        ?CarbonInterface $voidedAt = null
    ): Expense {
        return Expense::create([
            'branch_id' => $branch->id,
            'incurred_at' => $incurredAt->toDateTimeString(),
            'amount' => $amount,
            'description' => $description,
            'cashier_name' => $this->cashier->name,
            'category' => $category,
            'payment_method' => $method,
            'voided_at' => $voidedAt,
            'voided_by' => $voidedAt !== null ? $this->owner->id : null,
            'void_reason' => $voidedAt !== null ? 'Salah input' : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function purchase(Branch $branch, array $overrides = []): Purchase
    {
        return Purchase::create(array_merge([
            'branch_id' => $branch->id,
            'user_id' => $this->manager->id,
            'purchased_at' => now(),
            'supplier' => 'Supplier Default',
            'supplier_id' => null,
            'invoice_number' => null,
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
            'paid_amount' => '0.00',
            'returned_amount' => '0.00',
            'due_date' => null,
            'voided_at' => null,
            'total_amount' => '10000.00',
            'notes' => null,
            'idempotency_key' => (string) Str::uuid(),
        ], $overrides));
    }

    private function supplierPayment(
        Purchase $purchase,
        int $amount,
        string $method,
        string $paidAt,
        string $reference
    ): PurchasePayment {
        return PurchasePayment::create([
            'purchase_id' => $purchase->id,
            'branch_id' => $purchase->branch_id,
            'user_id' => $this->manager->id,
            'amount' => $amount,
            'payment_method' => $method,
            'paid_at' => $paidAt,
            'reference_number' => $reference,
            'notes' => null,
        ]);
    }

    private function assertIsoAt(string $date, CarbonInterface $expected): void
    {
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',
            $date
        );
        $this->assertTrue(
            $expected->equalTo(Carbon::parse($date)),
            "Expected [{$date}] to equal [{$expected->toIso8601String()}]."
        );
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'cashflow_export_');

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
}
