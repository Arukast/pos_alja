<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Payment;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Support\ExcelReportExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\TestCase;

class ReportExportHardeningApiTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->today = now()->toDateString();

        $this->branch = Branch::create([
            'name' => 'Branch One',
            'code' => 'B1',
        ]);

        $this->owner = User::factory()->create([
            'name' => 'Owner Tester',
            'role' => 'owner',
            'branch_id' => null,
        ]);
        $designer = User::factory()->create([
            'name' => 'Designer Tester',
            'role' => 'designer',
            'branch_id' => $this->branch->id,
        ]);
        $cashier = User::factory()->create([
            'name' => 'Kasir Hardening',
            'role' => 'cashier',
            'branch_id' => $this->branch->id,
        ]);
        $production = User::factory()->create([
            'name' => 'Operator Tester',
            'role' => 'production',
            'branch_id' => $this->branch->id,
        ]);

        $customer = Customer::create([
            'name' => '=SUM(A1)',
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
            'invoice_number' => 'INV-HARD-0001',
            'branch_id' => $this->branch->id,
            'created_date' => $this->today,
            'customer_id' => $customer->id,
            'designer_id' => $designer->id,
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
            'branch_id' => $this->branch->id,
            'invoice_id' => $invoice->id,
            'user_id' => $cashier->id,
            'amount' => 40000,
            'payment_method' => 'Cash',
            'type' => 'settlement',
            'cashier_name' => $cashier->name,
        ]);

        WastedMaterial::create([
            'branch_id' => $this->branch->id,
            'logged_at' => now(),
            'material_id' => $material->id,
            'designer_id' => $designer->id,
            'operator_id' => $production->id,
            'quantity' => 1.5,
            'notes' => 'Salah potong',
        ]);

        foreach ([
            ['+cmd', 1000, 'Supplies', 'Cash', 'Kasir Hardening'],
            ['-1+1', 2000, 'Marketing', 'Transfer', 'Kasir Hardening'],
            ['@foo', 3000, 'Rent', 'QRIS', 'Kasir Hardening'],
            [null, 4000, 'Utilities', 'Cash', null],
        ] as [$description, $amount, $expenseCategory, $paymentMethod, $cashierName]) {
            Expense::create([
                'branch_id' => $this->branch->id,
                'incurred_at' => $this->today,
                'amount' => $amount,
                'description' => $description,
                'cashier_name' => $cashierName,
                'category' => $expenseCategory,
                'payment_method' => $paymentMethod,
            ]);
        }
    }

    public function test_gross_revenue_xlsx_export_uses_numeric_cells_neutralized_strings_and_cash_title(): void
    {
        $rows = $this->exportXlsx('gross-revenue');

        $this->assertSame(['Laporan', 'Laporan Kas Diterima'], $rows[0]);

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(40000, $summary['Total Diterima'] ?? null);
        $this->assertNumericEquals(40000, $summary['Tunai'] ?? null);
        $this->assertNumericEquals(0, $summary['Transfer'] ?? null);
        $this->assertNumericEquals(0, $summary['Pengembalian Dana'] ?? null);

        $section = $this->sectionRows($rows, 'Catatan Pembayaran');
        $this->assertSame(
            ['Tanggal', 'Invoice', 'Pelanggan', 'Cabang', 'Metode', 'Jumlah'],
            $section['headers']
        );
        $this->assertCount(1, $section['rows']);

        $paymentRow = $section['rows'][0];
        $this->assertSame('INV-HARD-0001', $paymentRow[1]);
        $this->assertSame("'=SUM(A1)", $paymentRow[2]);
        $this->assertSame('Branch One', $paymentRow[3]);
        $this->assertSame('Cash', $paymentRow[4]);
        $this->assertNumericEquals(40000, $paymentRow[5]);
    }

    public function test_base_cost_xlsx_export_uses_numeric_cells_and_neutralizes_customer_names(): void
    {
        $rows = $this->exportXlsx('base-cost');

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(75000, $summary['Total HPP'] ?? null);
        $this->assertNumericEquals(60000, $summary['Invoice HPP'] ?? null);
        $this->assertNumericEquals(15000, $summary['HPP Bahan Terbuang'] ?? null);

        $invoiceSection = $this->sectionRows($rows, 'Invoice HPP');
        $invoiceRow = $invoiceSection['rows'][0];
        $this->assertSame("'=SUM(A1)", $invoiceRow[2]);
        $this->assertNumericEquals(60000, $invoiceRow[4]);

        $wasteSection = $this->sectionRows($rows, 'Bahan Terbuang');
        $wasteRow = $wasteSection['rows'][0];
        $this->assertSame('Flexy 280gr', $wasteRow[1]);
        $this->assertSame('m2', $wasteRow[2]);
        $this->assertNumericEquals(1.5, $wasteRow[3]);
        $this->assertNumericEquals(15000, $wasteRow[5]);
    }

    public function test_net_profit_xlsx_export_uses_numeric_cells_and_neutralizes_expense_descriptions(): void
    {
        $rows = $this->exportXlsx('net-profit');

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(15000, $summary['Laba Bersih'] ?? null);
        $this->assertNumericEquals(100000, $summary['Pendapatan Akrual'] ?? null);
        $this->assertNumericEquals(40000, $summary['Kas Diterima'] ?? null);
        $this->assertNumericEquals(75000, $summary['Total HPP'] ?? null);
        $this->assertNumericEquals(10000, $summary['Pengeluaran'] ?? null);

        $invoiceSection = $this->sectionRows($rows, 'Catatan Invoice');
        $invoiceRow = $invoiceSection['rows'][0];
        $this->assertSame("'=SUM(A1)", $invoiceRow[2]);
        $this->assertNumericEquals(100000, $invoiceRow[3]);
        $this->assertNumericEquals(60000, $invoiceRow[4]);
        $this->assertNumericEquals(40000, $invoiceRow[5]);

        $expenseSection = $this->sectionRows($rows, 'Biaya Operasional');
        $this->assertSame(
            ['Tanggal', 'Kasir', 'Kategori', 'Metode', 'Deskripsi', 'Jumlah'],
            $expenseSection['headers']
        );
        $this->assertSame("'+cmd", $this->findRow($expenseSection['rows'], [4 => "'+cmd"])[4]);
        $this->assertSame("'-1+1", $this->findRow($expenseSection['rows'], [4 => "'-1+1"])[4]);
        $this->assertSame("'@foo", $this->findRow($expenseSection['rows'], [4 => "'@foo"])[4]);
        $this->assertNumericEquals(1000, $this->findRow($expenseSection['rows'], [4 => "'+cmd"])[5]);

        $missingRow = $this->findRow($expenseSection['rows'], [4 => '']);
        $this->assertSame('', $missingRow[1]);
        $this->assertSame('', $missingRow[4]);
        $this->assertNotContains('-', $missingRow);
        $this->assertNumericEquals(4000, $missingRow[5]);

        $wasteSection = $this->sectionRows($rows, 'Bahan Terbuang');
        $wasteRow = $wasteSection['rows'][0];
        $this->assertNumericEquals(1.5, $wasteRow[2]);
        $this->assertNumericEquals(15000, $wasteRow[4]);
    }

    public function test_expenses_xlsx_export_uses_numeric_cells_neutralizes_descriptions_and_keeps_empty_placeholders(): void
    {
        $rows = $this->exportXlsx('expenses');

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(10000, $summary['Total Pengeluaran'] ?? null);
        $this->assertNumericEquals(1000, $summary['Kategori: Supplies'] ?? null);
        $this->assertNumericEquals(5000, $summary['Metode: Cash'] ?? null);

        $section = $this->sectionRows($rows, 'Catatan Biaya Operasional');
        $this->assertSame(
            ['Tanggal', 'Kasir', 'Cabang', 'Kategori', 'Metode', 'Deskripsi', 'Jumlah'],
            $section['headers']
        );
        $this->assertCount(4, $section['rows']);

        $plusRow = $this->findRow($section['rows'], [5 => "'+cmd"]);
        $this->assertNumericEquals(1000, $plusRow[6]);
        $this->assertSame("'-1+1", $this->findRow($section['rows'], [5 => "'-1+1"])[5]);
        $this->assertSame("'@foo", $this->findRow($section['rows'], [5 => "'@foo"])[5]);

        $missingRow = $this->findRow($section['rows'], [5 => '']);
        $this->assertSame('', $missingRow[1]);
        $this->assertSame('', $missingRow[5]);
        $this->assertNotContains('-', $missingRow);
        $this->assertNumericEquals(4000, $missingRow[6]);
    }

    public function test_cashflow_xlsx_export_uses_numeric_cells_and_neutralizes_entry_descriptions(): void
    {
        $rows = $this->exportXlsx('cashflow');

        $this->assertSame(['Laporan', 'Laporan Arus Kas'], $rows[0]);

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(40000, $summary['Total Kas Masuk'] ?? null);
        $this->assertNumericEquals(10000, $summary['Total Kas Keluar'] ?? null);
        $this->assertNumericEquals(30000, $summary['Arus Kas Bersih'] ?? null);
        $this->assertNumericEquals(0, $summary['Pengembalian Dana'] ?? null);
        $this->assertNumericEquals(10000, $summary['Pengeluaran'] ?? null);
        $this->assertNumericEquals(0, $summary['Pembelian Langsung'] ?? null);
        $this->assertNumericEquals(0, $summary['Pembayaran Pemasok'] ?? null);

        $methodSection = $this->sectionRows($rows, 'Arus Kas per Metode');
        $this->assertSame(
            ['Metode', 'Masuk', 'Keluar', 'Bersih', 'Pengembalian Dana', 'Pengeluaran', 'Pembelian & Pemasok'],
            $methodSection['headers']
        );
        $cashRow = $this->findRow($methodSection['rows'], [0 => 'Cash']);
        $this->assertNumericEquals(40000, $cashRow[1]);
        $this->assertNumericEquals(5000, $cashRow[2]);
        $this->assertNumericEquals(35000, $cashRow[3]);
        $this->assertNumericEquals(0, $cashRow[4]);
        $this->assertNumericEquals(5000, $cashRow[5]);
        $this->assertNumericEquals(0, $cashRow[6]);

        $section = $this->sectionRows($rows, 'Catatan Arus Kas');
        $this->assertSame(
            ['Tanggal', 'Cabang', 'Arah', 'Kategori', 'Referensi', 'Deskripsi', 'Metode', 'Jumlah'],
            $section['headers']
        );
        $this->assertCount(5, $section['rows']);

        $paymentRow = $this->findRow($section['rows'], [3 => 'payment']);
        $this->assertSame("'=SUM(A1)", $paymentRow[5]);
        $this->assertSame('INV-HARD-0001', $paymentRow[4]);
        $this->assertSame('in', $paymentRow[2]);
        $this->assertNumericEquals(40000, $paymentRow[7]);

        $plusRow = $this->findRow($section['rows'], [5 => "'+cmd"]);
        $this->assertSame('Supplies', $plusRow[4]);
        $this->assertSame('out', $plusRow[2]);
        $this->assertNumericEquals(1000, $plusRow[7]);
        $this->assertSame("'-1+1", $this->findRow($section['rows'], [5 => "'-1+1"])[5]);
        $this->assertSame("'@foo", $this->findRow($section['rows'], [5 => "'@foo"])[5]);

        $missingDescription = $this->findRow($section['rows'], [4 => 'Utilities']);
        $this->assertSame('Utilities', $missingDescription[5]);
        $this->assertNumericEquals(4000, $missingDescription[7]);
    }

    public function test_receivables_aging_xlsx_export_neutralizes_customer_names_and_keeps_receivables_numeric(): void
    {
        $customer = Customer::query()->where('name', '=SUM(A1)')->firstOrFail();
        $designer = User::query()->where('role', 'designer')->firstOrFail();

        Invoice::create([
            'invoice_number' => 'INV-HARD-AGING-0001',
            'branch_id' => $this->branch->id,
            'created_date' => $this->today,
            'customer_id' => $customer->id,
            'designer_id' => $designer->id,
            'status' => 0,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 50000,
            'grand_total' => 50000,
            'total_cost' => 0,
            'total_profit' => 0,
            'deadline' => now()->subDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);

        $response = $this->actingAs($this->owner)
            ->get("/api/v1/reports/receivables-aging/export?format=xlsx&branch_id={$this->branch->id}")
            ->assertOk();

        $rows = $this->readXlsx((string) $response->streamedContent());

        $this->assertSame(['Laporan', 'Aging Piutang Pelanggan'], $rows[0]);

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(50000, $summary['Total Piutang'] ?? null);
        $this->assertNumericEquals(1, $summary['Jumlah Invoice'] ?? null);
        $this->assertNumericEquals(1, $summary['Lewat Tenggat'] ?? null);
        $this->assertNumericEquals(50000, $summary['Total Lewat Tenggat'] ?? null);

        $debtorSection = $this->sectionRows($rows, 'Pelanggan Teratas');
        $this->assertCount(1, $debtorSection['rows']);
        $debtorRow = $debtorSection['rows'][0];
        $this->assertSame("'=SUM(A1)", $debtorRow[0]);
        $this->assertNumericEquals(50000, $debtorRow[5]);

        $invoiceSection = $this->sectionRows($rows, 'Daftar Invoice Belum Lunas');
        $this->assertCount(1, $invoiceSection['rows']);
        $invoiceRow = $this->findRow($invoiceSection['rows'], [1 => 'INV-HARD-AGING-0001']);
        $this->assertSame("'=SUM(A1)", $invoiceRow[3]);
        $this->assertNumericEquals(50000, $invoiceRow[8]);
        $this->assertNumericEquals(50000, $invoiceRow[10]);
    }

    public function test_waste_xlsx_export_uses_numeric_cells_and_neutralizes_material_text(): void
    {
        $category = ProductCategory::query()->firstOrFail();
        $malevolentMaterial = Material::create([
            'name' => '=SUM(A1)',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 20000,
            'price' => 30000,
        ]);

        WastedMaterial::create([
            'branch_id' => $this->branch->id,
            'logged_at' => now(),
            'material_id' => $malevolentMaterial->id,
            'quantity' => 2,
            'unit_cost' => '100.00',
            'dimensions' => '-1+1',
            'notes' => '+cmd',
        ]);

        $rows = $this->exportXlsx('waste');

        $this->assertSame(['Laporan', 'Riwayat Bahan Terbuang'], $rows[0]);

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(15200, $summary['Total Biaya Sisa Bahan'] ?? null);
        $this->assertNumericEquals(2, $summary['Total Catatan'] ?? null);

        $materialSection = $this->sectionRows($rows, 'Ringkasan per Bahan');
        $this->assertSame(['Bahan', 'Satuan', 'Total Jumlah', 'Total Biaya'], $materialSection['headers']);
        $this->assertCount(2, $materialSection['rows']);
        $malevolentMaterialRow = $this->findRow($materialSection['rows'], [0 => "'=SUM(A1)"]);
        $this->assertNumericEquals(2, $malevolentMaterialRow[2]);
        $this->assertNumericEquals(200, $malevolentMaterialRow[3]);

        $itemSection = $this->sectionRows($rows, 'Catatan Bahan Terbuang');
        $this->assertCount(2, $itemSection['rows']);
        $malevolentRow = $this->findRow($itemSection['rows'], [1 => "'=SUM(A1)"]);
        $this->assertSame("'+cmd", $malevolentRow[10]);
        $this->assertSame("'-1+1", $malevolentRow[9]);
        $this->assertNumericEquals(2, $malevolentRow[4]);
        $this->assertNumericEquals(100, $malevolentRow[5]);
        $this->assertNumericEquals(200, $malevolentRow[6]);
    }

    public function test_excel_exporter_neutralizes_all_string_slots_and_keeps_numbers(): void
    {
        $report = [
            'title' => '=SUM(A1)',
            'branch' => '+cmd',
            'period' => '-1+1',
            'generated_at' => '@foo',
            'summary' => [
                ['=SUM(A1)', '+cmd'],
                ['Total', 1234.5],
            ],
            'sections' => [[
                'title' => '@title',
                'headers' => ['=SUM(A1)', 'Jumlah'],
                'rows' => [[
                    '-1+1',
                    42,
                ]],
            ]],
        ];

        $response = app(ExcelReportExporter::class)->stream($report, 'hardening.xlsx');
        ob_start();
        $response->sendContent();
        $content = (string) ob_get_clean();
        $rows = $this->readXlsx($content);

        $this->assertSame(['Laporan', "'=SUM(A1)"], $rows[0]);
        $this->assertSame(['Cabang', "'+cmd"], $rows[1]);
        $this->assertSame(['Periode', "'-1+1"], $rows[2]);
        $this->assertSame(['Dicetak', "'@foo"], $rows[3]);
        $this->assertSame(['Ringkasan', 'Nilai'], $rows[4]);
        $this->assertSame(["'=SUM(A1)", "'+cmd"], $rows[5]);
        $this->assertSame('Total', $rows[6][0]);
        $this->assertNumericEquals(1234.5, $rows[6][1]);
        $this->assertSame(["'@title"], $rows[7]);
        $this->assertSame(["'=SUM(A1)", 'Jumlah'], $rows[8]);
        $this->assertSame("'-1+1", $rows[9][0]);
        $this->assertNumericEquals(42, $rows[9][1]);
    }

    /**
     * @return list<list<mixed>>
     */
    private function exportXlsx(string $type): array
    {
        $response = $this->actingAs($this->owner)
            ->get("/api/v1/reports/{$type}/export?format=xlsx&branch_id={$this->branch->id}&start_date={$this->today}&end_date={$this->today}")
            ->assertOk();

        $content = $response->streamedContent();
        $this->assertIsString($content);

        return $this->readXlsx($content);
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'report_hardening_');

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

    /**
     * @param  list<list<mixed>>  $rows
     * @param  array<int, mixed>  $expected
     * @return list<mixed>
     */
    private function findRow(array $rows, array $expected): array
    {
        foreach ($rows as $row) {
            $matches = true;

            foreach ($expected as $index => $value) {
                if (($row[$index] ?? null) !== $value) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return $row;
            }
        }

        $this->fail('Expected row not found: '.json_encode($expected));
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
