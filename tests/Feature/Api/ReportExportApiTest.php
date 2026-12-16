<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Payment;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Actions\ExportReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use ReflectionMethod;
use Tests\TestCase;

class ReportExportApiTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    protected function setUp(): void
    {
        parent::setUp();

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
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $customer = Customer::create([
            'name' => 'Budi Pelanggan',
            'phone' => '081234567890',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);

        $material = Material::create([
            'name' => 'Flexy 280gr',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 20000,
        ]);

        $invoice = Invoice::create([
            'invoice_number' => 'INV-B1-20261127-0001',
            'branch_id' => $this->branchOne->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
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

        Payment::create([
            'branch_id' => $this->branchOne->id,
            'invoice_id' => $invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => 100000,
            'payment_method' => 'Cash',
            'type' => 'settlement',
            'cashier_name' => $this->cashier->name,
        ]);

        Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 15000,
            'description' => 'Tinta printer',
            'cashier_name' => $this->cashier->name,
            'category' => 'Supplies',
            'payment_method' => 'Cash',
        ]);

        WastedMaterial::create([
            'branch_id' => $this->branchOne->id,
            'logged_at' => now(),
            'material_id' => $material->id,
            'designer_id' => $this->designer->id,
            'operator_id' => $this->production->id,
            'quantity' => 1.5,
            'notes' => 'Salah potong',
        ]);
    }

    public function test_report_export_enforces_authentication_and_role_permissions(): void
    {
        $today = now()->toDateString();
        $url = "/api/v1/reports/gross-revenue/export?format=xlsx&start_date={$today}&end_date={$today}";

        $this->getJson($url)->assertUnauthorized();

        $branchlessManager = $this->user('manager', null);

        foreach ([$this->cashier, $this->designer, $this->production, $branchlessManager] as $actor) {
            $this->actingAs($actor)
                ->getJson($url)
                ->assertForbidden();
        }
    }

    public function test_report_export_enforces_branch_scope_for_manager(): void
    {
        $today = now()->toDateString();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/net-profit/export?format=pdf&branch_id=all&start_date={$today}&end_date={$today}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/net-profit/export?format=xlsx&branch_id={$this->branchTwo->id}&start_date={$today}&end_date={$today}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/reports/net-profit/export?format=xlsx&branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}")
            ->assertOk();
    }

    public function test_report_export_validates_type_format_period_and_date_range(): void
    {
        $today = now()->toDateString();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/unknown/export?format=xlsx&start_date={$today}&end_date={$today}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type']);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/gross-revenue/export?start_date={$today}&end_date={$today}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['format']);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/gross-revenue/export?format=csv&start_date={$today}&end_date={$today}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['format']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/gross-revenue/export?format=pdf&period=yearly')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['period']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/expenses/export?format=xlsx&start_date=2026-11-10&end_date=2026-11-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['end_date']);
    }

    public function test_owner_and_manager_can_export_all_reports_as_xlsx_and_pdf_with_audit_trail(): void
    {
        $today = now()->toDateString();
        $types = ['gross-revenue', 'base-cost', 'net-profit', 'expenses'];

        foreach ($types as $type) {
            $xlsxResponse = $this->actingAs($this->owner)
                ->get("/api/v1/reports/{$type}/export?format=xlsx&period=daily&branch_id=all&start_date={$today}&end_date={$today}")
                ->assertOk();

            $this->assertSame(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                $xlsxResponse->headers->get('Content-Type')
            );
            $this->assertSame(
                'attachment; filename="laporan-'.$type.'-all-'.$today.'_'.$today.'.xlsx"',
                $xlsxResponse->headers->get('Content-Disposition')
            );
            $this->assertStringStartsWith('PK', $xlsxResponse->streamedContent());

            $pdfResponse = $this->actingAs($this->owner)
                ->get("/api/v1/reports/{$type}/export?format=pdf&period=daily&branch_id=all&start_date={$today}&end_date={$today}")
                ->assertOk();

            $this->assertSame('application/pdf', $pdfResponse->headers->get('Content-Type'));
            $this->assertSame(
                'attachment; filename="laporan-'.$type.'-all-'.$today.'_'.$today.'.pdf"',
                $pdfResponse->headers->get('Content-Disposition')
            );
            $this->assertStringStartsWith('%PDF-', (string) $pdfResponse->getContent());
        }

        $ownerAudit = ActivityLog::query()
            ->where('action', 'EXPORT')
            ->where('user_id', $this->owner->id)
            ->latest('created_at')
            ->first();

        $this->assertNotNull($ownerAudit);
        $this->assertSame('owner', $ownerAudit->role);
        $this->assertNull($ownerAudit->branch_id);
        $this->assertSame('all', $ownerAudit->payload['branch_id'] ?? null);

        $managerPdf = $this->actingAs($this->manager)
            ->get("/api/v1/reports/expenses/export?format=pdf&period=monthly&start_date={$today}&end_date={$today}")
            ->assertOk();

        $this->assertSame(
            'attachment; filename="laporan-expenses-b1-'.$today.'_'.$today.'.pdf"',
            $managerPdf->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('%PDF-', (string) $managerPdf->getContent());

        $managerAudit = ActivityLog::query()
            ->where('action', 'EXPORT')
            ->where('user_id', $this->manager->id)
            ->first();

        $this->assertNotNull($managerAudit);
        $this->assertSame('manager', $managerAudit->role);
        $this->assertSame($this->branchOne->id, $managerAudit->branch_id);
        $this->assertSame('expenses', $managerAudit->payload['report_type'] ?? null);
        $this->assertSame('pdf', $managerAudit->payload['format'] ?? null);
        $this->assertSame($this->branchOne->id, $managerAudit->payload['branch_id'] ?? null);
    }

    public function test_export_summaries_include_inhouse_and_outsource_hpp_breakdown(): void
    {
        $today = now()->toDateString();
        $range = "format=xlsx&period=daily&branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}";

        $baseCostResponse = $this->actingAs($this->owner)
            ->get("/api/v1/reports/base-cost/export?{$range}")
            ->assertOk();
        $baseCostSummary = $this->summaryValues($this->readXlsx((string) $baseCostResponse->streamedContent()));

        $this->assertNumericEquals(75000, $baseCostSummary['Total HPP'] ?? null);
        $this->assertNumericEquals(60000, $baseCostSummary['Invoice HPP'] ?? null);
        $this->assertNumericEquals(15000, $baseCostSummary['HPP Bahan Terbuang'] ?? null);
        $this->assertNumericEquals(60000, $baseCostSummary['Biaya Produksi Internal'] ?? null);
        $this->assertNumericEquals(0, $baseCostSummary['Biaya Makloon / Vendor'] ?? null);

        $netProfitResponse = $this->actingAs($this->owner)
            ->get("/api/v1/reports/net-profit/export?{$range}")
            ->assertOk();
        $netProfitSummary = $this->summaryValues($this->readXlsx((string) $netProfitResponse->streamedContent()));

        $this->assertNumericEquals(75000, $netProfitSummary['Total HPP'] ?? null);
        $this->assertNumericEquals(60000, $netProfitSummary['Invoice HPP'] ?? null);
        $this->assertNumericEquals(15000, $netProfitSummary['Biaya Bahan Terbuang'] ?? null);
        $this->assertNumericEquals(60000, $netProfitSummary['Biaya Produksi Internal'] ?? null);
        $this->assertNumericEquals(0, $netProfitSummary['Biaya Makloon / Vendor'] ?? null);
    }

    public function test_export_expense_sections_include_payment_method_and_exclude_voided_rows(): void
    {
        $active = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 25000,
            'description' => 'Kertas transfer',
            'cashier_name' => $this->cashier->name,
            'category' => 'Marketing',
            'payment_method' => 'Transfer',
        ]);
        $voided = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => now()->toDateString(),
            'amount' => 40000,
            'description' => 'Salah input dibatalkan',
            'cashier_name' => $this->cashier->name,
            'category' => 'Rent',
        ]);
        $voided->voided_at = now();
        $voided->voided_by = $this->owner->id;
        $voided->void_reason = 'Salah input nominal';
        $voided->save();

        $export = app(ExportReport::class);
        $buildReport = new ReflectionMethod($export, 'buildReport');
        $buildReport->setAccessible(true);
        $today = now()->toDateString();

        foreach (['net-profit', 'expenses'] as $type) {
            $report = $buildReport->invoke($export, $type, $this->branchOne->id, 'Branch One', $today, $today);
            $section = collect($report['sections'])
                ->first(fn (array $item): bool => str_contains($item['title'], 'Biaya Operasional'));

            $this->assertNotNull($section);
            $this->assertContains('Metode', $section['headers']);
            $this->assertTrue(collect($section['rows'])->contains(fn (array $row): bool => in_array($active->description, $row, true)));
            $this->assertTrue(collect($section['rows'])->contains(fn (array $row): bool => in_array('Transfer', $row, true)));
            $this->assertFalse(collect($section['rows'])->contains(fn (array $row): bool => in_array('Salah input dibatalkan', $row, true)));
        }

        $expensesReport = $buildReport->invoke($export, 'expenses', $this->branchOne->id, 'Branch One', $today, $today);
        $this->assertTrue(collect($expensesReport['summary'])->contains(
            fn (array $row): bool => $row[0] === 'Metode: Cash'
                && (is_int($row[1]) || is_float($row[1]))
                && (float) $row[1] === 15000.0
        ));
        $this->assertTrue(collect($expensesReport['summary'])->contains(
            fn (array $row): bool => $row[0] === 'Metode: Transfer'
                && (is_int($row[1]) || is_float($row[1]))
                && (float) $row[1] === 25000.0
        ));

        // Exported rows must add up to the exported total, so no voided amount sneaks into the detail.
        $section = collect($expensesReport['sections'])
            ->first(fn (array $item): bool => str_contains($item['title'], 'Biaya Operasional'));

        $this->assertNotNull($section);

        $exportedRowsTotal = array_sum(array_map(
            fn (array $row): float => (float) $row[count($row) - 1],
            $section['rows']
        ));
        $summaryTotal = (float) collect($expensesReport['summary'])
            ->first(fn (array $row): bool => $row[0] === 'Total Pengeluaran')[1];

        $this->assertSame(40000.0, $exportedRowsTotal);
        $this->assertSame($summaryTotal, $exportedRowsTotal);
    }

    public function test_export_action_forces_a_manager_to_their_own_branch_when_called_directly(): void
    {
        $today = now()->toDateString();

        app(ExportReport::class)->execute(
            $this->manager,
            'expenses',
            'xlsx',
            'daily',
            $this->branchTwo->id,
            $today,
            $today,
        );

        $log = ActivityLog::query()
            ->where('user_id', $this->manager->id)
            ->where('action', 'EXPORT')
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $log->payload['branch_id']);
        $this->assertSame($this->branchOne->id, $log->branch_id);
    }

    public function test_expense_export_applies_category_and_payment_method_filters_and_audits_them(): void
    {
        $today = now()->toDateString();

        Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => $today,
            'amount' => 25000,
            'description' => 'Kertas transfer',
            'cashier_name' => $this->cashier->name,
            'category' => 'Supplies',
            'payment_method' => 'Transfer',
        ]);
        Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => $today,
            'amount' => 5000,
            'description' => 'Iklan tunai',
            'cashier_name' => $this->cashier->name,
            'category' => 'Marketing',
            'payment_method' => 'Cash',
        ]);
        $voidedMatching = Expense::create([
            'branch_id' => $this->branchOne->id,
            'incurred_at' => $today,
            'amount' => 40000,
            'description' => 'Void Supplies Cash',
            'cashier_name' => $this->cashier->name,
            'category' => 'Supplies',
            'payment_method' => 'Cash',
        ]);
        $voidedMatching->voided_at = now();
        $voidedMatching->voided_by = $this->owner->id;
        $voidedMatching->void_reason = 'Salah input nominal';
        $voidedMatching->save();

        $filteredResponse = $this->actingAs($this->owner)
            ->get("/api/v1/reports/expenses/export?format=xlsx&period=daily&branch_id=all&start_date={$today}&end_date={$today}&category=Supplies&payment_method=Cash")
            ->assertOk();
        $filteredContent = (string) $filteredResponse->streamedContent();
        $this->assertStringStartsWith('PK', $filteredContent);

        $filteredRows = $this->readXlsx($filteredContent);
        $filteredSummary = $this->summaryValues($filteredRows);

        $this->assertNumericEquals(15000, $filteredSummary['Total Pengeluaran'] ?? null);
        $this->assertNumericEquals(15000, $filteredSummary['Kategori: Supplies'] ?? null);
        $this->assertArrayNotHasKey('Kategori: Marketing', $filteredSummary);
        $this->assertNumericEquals(15000, $filteredSummary['Metode: Cash'] ?? null);
        $this->assertArrayNotHasKey('Metode: Transfer', $filteredSummary);

        $filteredSection = $this->sectionRows($filteredRows, 'Catatan Biaya Operasional');
        $this->assertCount(1, $filteredSection['rows']);
        $this->assertSame('Tinta printer', $filteredSection['rows'][0][5]);
        $this->assertSame('Supplies', $filteredSection['rows'][0][3]);
        $this->assertSame('Cash', $filteredSection['rows'][0][4]);
        $this->assertNumericEquals(15000, $filteredSection['rows'][0][6]);

        $filteredAudit = ActivityLog::query()
            ->where('action', 'EXPORT')
            ->where('user_id', $this->owner->id)
            ->get()
            ->first(fn (ActivityLog $log): bool => ($log->payload['filters'] ?? null) === [
                'category' => 'Supplies',
                'payment_method' => 'Cash',
            ]);

        $this->assertNotNull($filteredAudit);
        $this->assertStringContainsString('filter kategori Supplies, metode Cash', $filteredAudit->description);
        $this->assertSame(
            "Mengekspor Laporan Pengeluaran (XLSX) untuk Semua Cabang periode {$today} s.d. {$today} filter kategori Supplies, metode Cash.",
            $filteredAudit->description
        );

        $unfilteredResponse = $this->actingAs($this->owner)
            ->get("/api/v1/reports/expenses/export?format=xlsx&period=daily&branch_id=all&start_date={$today}&end_date={$today}")
            ->assertOk();
        $unfilteredRows = $this->readXlsx((string) $unfilteredResponse->streamedContent());
        $unfilteredSummary = $this->summaryValues($unfilteredRows);

        $this->assertNumericEquals(45000, $unfilteredSummary['Total Pengeluaran'] ?? null);
        $this->assertNumericEquals(40000, $unfilteredSummary['Kategori: Supplies'] ?? null);
        $this->assertNumericEquals(5000, $unfilteredSummary['Kategori: Marketing'] ?? null);
        $this->assertNumericEquals(20000, $unfilteredSummary['Metode: Cash'] ?? null);
        $this->assertNumericEquals(25000, $unfilteredSummary['Metode: Transfer'] ?? null);
        $this->assertCount(3, $this->sectionRows($unfilteredRows, 'Catatan Biaya Operasional')['rows']);

        $unfilteredAudit = ActivityLog::query()
            ->where('action', 'EXPORT')
            ->where('user_id', $this->owner->id)
            ->get()
            ->first(fn (ActivityLog $log): bool => ($log->payload['filters'] ?? null) === []);

        $this->assertNotNull($unfilteredAudit);
        $this->assertSame(
            "Mengekspor Laporan Pengeluaran (XLSX) untuk Semua Cabang periode {$today} s.d. {$today}.",
            $unfilteredAudit->description
        );
    }

    public function test_expense_export_rejects_invalid_category_and_payment_method_filters(): void
    {
        $today = now()->toDateString();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses/export?format=xlsx&start_date={$today}&end_date={$today}&category=Invalid")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['category']);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses/export?format=pdf&start_date={$today}&end_date={$today}&payment_method=Crypto")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_method']);
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'report_export_filters_');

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

    private function user(string $role, ?Branch $branch): User
    {
        return User::factory()->create([
            'name' => Str::title($role).' Tester',
            'role' => $role,
            'branch_id' => $branch?->id,
        ]);
    }
}
