<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Actions;

use App\Models\Branch;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Payment;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Queries\BaseCostQuery;
use App\Modules\Reporting\Queries\CashflowQuery;
use App\Modules\Reporting\Queries\ExpensesQuery;
use App\Modules\Reporting\Queries\GrossRevenueQuery;
use App\Modules\Reporting\Queries\NetProfitQuery;
use App\Modules\Reporting\Queries\ReceivablesAgingQuery;
use App\Modules\Reporting\Queries\WasteReportQuery;
use App\Modules\Reporting\Support\ExcelReportExporter;
use App\Modules\Reporting\Support\PdfReportExporter;
use App\Modules\Reporting\Support\WasteCost;
use App\Services\AuditLogger;
use App\Support\Decimal;
use DateTimeInterface;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportReport
{
    public function __construct(
        private readonly GrossRevenueQuery $grossRevenue,
        private readonly BaseCostQuery $baseCost,
        private readonly NetProfitQuery $netProfit,
        private readonly ExpensesQuery $expenses,
        private readonly CashflowQuery $cashflow,
        private readonly ReceivablesAgingQuery $receivablesAging,
        private readonly WasteReportQuery $wasteReport,
        private readonly ExcelReportExporter $excelExporter,
        private readonly PdfReportExporter $pdfExporter,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function execute(
        User $actor,
        string $type,
        string $format,
        string $period,
        string $branchId,
        string $startDate,
        string $endDate,
        array $filters = [],
    ): StreamedResponse|Response {
        if ($actor->role !== 'owner') {
            $branchId = (string) $actor->branch_id;

            if ($branchId === '') {
                abort(403);
            }
        }

        $branch = $branchId === 'all' ? null : Branch::query()->find($branchId);
        $branchLabel = $branchId === 'all' ? 'Semua Cabang' : ($branch->name ?? 'Cabang');
        $rawSlug = $branch !== null && is_string($branch->code) && $branch->code !== ''
            ? $branch->code
            : ($branch->name ?? 'all');
        $scopeSlug = $branchId === 'all' ? 'all' : (Str::slug($rawSlug) ?: 'cabang');
        $auditBranchId = $branchId === 'all' ? null : $branchId;

        $isReceivablesAging = $type === 'receivables-aging';
        $asOf = $isReceivablesAging ? today()->toDateString() : '';
        $report = $this->buildReport($type, $branchId, $branchLabel, $startDate, $endDate, $filters);

        if ($isReceivablesAging) {
            $filename = sprintf('laporan-receivables-aging-%s-%s.%s', $scopeSlug, $asOf, $format);
            $description = sprintf(
                'Mengekspor %s (%s) untuk %s per tanggal %s',
                $report['title'],
                strtoupper($format),
                $branchLabel,
                $asOf,
            );
        } else {
            $filename = sprintf('laporan-%s-%s-%s_%s.%s', $type, $scopeSlug, $startDate, $endDate, $format);
            $description = sprintf(
                'Mengekspor %s (%s) untuk %s periode %s s.d. %s',
                $report['title'],
                strtoupper($format),
                $branchLabel,
                $startDate,
                $endDate,
            );
        }

        $filterParts = [];

        if ($isReceivablesAging) {
            if (is_string($filters['bucket'] ?? null) && $filters['bucket'] !== '') {
                $filterParts[] = 'bucket '.$filters['bucket'];
            }

            if (filter_var(
                $filters['overdue_only'] ?? false,
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            ) === true) {
                $filterParts[] = 'lewat tenggat';
            }

            if (is_string($filters['customer_id'] ?? null) && $filters['customer_id'] !== '') {
                $filterParts[] = 'pelanggan '.$filters['customer_id'];
            }

            if (is_string($filters['search'] ?? null) && $filters['search'] !== '') {
                $filterParts[] = 'pencarian '.$filters['search'];
            }
        } elseif ($type === 'waste') {
            if (is_string($filters['material_id'] ?? null) && $filters['material_id'] !== '') {
                $filterParts[] = 'bahan '.$filters['material_id'];
            }

            if (is_string($filters['designer_id'] ?? null) && $filters['designer_id'] !== '') {
                $filterParts[] = 'desainer '.$filters['designer_id'];
            }

            if (is_string($filters['search'] ?? null) && $filters['search'] !== '') {
                $filterParts[] = 'pencarian '.$filters['search'];
            }
        } else {
            if (is_string($filters['category'] ?? null) && $filters['category'] !== '') {
                $filterParts[] = 'kategori '.$filters['category'];
            }

            if (is_string($filters['payment_method'] ?? null) && $filters['payment_method'] !== '') {
                $filterParts[] = 'metode '.$filters['payment_method'];
            }
        }

        if ($filterParts !== []) {
            $description .= ' filter '.implode(', ', $filterParts);
        }

        $payload = [
            'report_type' => $type,
            'format' => $format,
        ];

        if ($isReceivablesAging) {
            $payload['as_of'] = $asOf;
            $payload['branch_id'] = $branchId;
            $payload['filters'] = $filters;
        } else {
            $payload['period'] = $period;
            $payload['branch_id'] = $branchId;
            $payload['start_date'] = $startDate;
            $payload['end_date'] = $endDate;
            $payload['filters'] = $filters;
        }

        $this->audit->record(
            $actor,
            'EXPORT',
            $description.'.',
            null,
            $payload,
            $auditBranchId,
        );

        return $format === 'pdf'
            ? $this->pdfExporter->render($report, $filename)
            : $this->excelExporter->stream($report, $filename);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     title: string,
     *     branch: string,
     *     period: string,
     *     generated_at: string,
     *     summary: list<array{0: string, 1: string|int|float}>,
     *     sections: list<array{title: string, headers: list<string>, rows: list<list<string|int|float>>}>
     * }
     */
    private function buildReport(
        string $type,
        string $branchId,
        string $branchLabel,
        string $startDate,
        string $endDate,
        array $filters = [],
    ): array {
        $meta = [
            'branch' => $branchLabel,
            'period' => $type === 'receivables-aging'
                ? 'Per tanggal '.today()->toDateString()
                : $startDate.' s.d. '.$endDate,
            'generated_at' => now()->format('Y-m-d H:i:s'),
        ];

        return match ($type) {
            'gross-revenue' => [
                'title' => 'Laporan Kas Diterima',
                ...$meta,
                ...$this->grossRevenueData($branchId, $startDate, $endDate),
            ],
            'base-cost' => [
                'title' => 'Laporan Biaya Dasar',
                ...$meta,
                ...$this->baseCostData($branchId, $startDate, $endDate),
            ],
            'net-profit' => [
                'title' => 'Laporan Laba Bersih',
                ...$meta,
                ...$this->netProfitData($branchId, $startDate, $endDate),
            ],
            'cashflow' => [
                'title' => 'Laporan Arus Kas',
                ...$meta,
                ...$this->cashflowData($branchId, $startDate, $endDate, $filters),
            ],
            'receivables-aging' => [
                'title' => 'Aging Piutang Pelanggan',
                ...$meta,
                ...$this->receivablesAgingData($branchId, $filters),
            ],
            'waste' => [
                'title' => 'Riwayat Bahan Terbuang',
                ...$meta,
                ...$this->wasteData($branchId, $startDate, $endDate, $filters),
            ],
            default => [
                'title' => 'Laporan Pengeluaran',
                ...$meta,
                ...$this->expensesData($branchId, $startDate, $endDate, $filters),
            ],
        };
    }

    /**
     * @return array{
     *     summary: list<array{0: string, 1: string|int|float}>,
     *     sections: list<array{title: string, headers: list<string>, rows: list<list<string|int|float>>}>
     * }
     */
    private function grossRevenueData(string $branchId, string $startDate, string $endDate): array
    {
        $data = $this->grossRevenue->get($branchId, $startDate, $endDate);

        $rows = $data['payments']->map(fn (Payment $payment): array => [
            $this->formatDate($payment->created_at),
            $payment->invoice->invoice_number ?? '',
            $payment->invoice?->customer->name ?? '',
            $payment->branch->name ?? '',
            (string) $payment->payment_method,
            $this->money($payment->amount),
        ])->values()->all();

        $refundRows = $data['refunds']->map(fn (InvoiceRefund $refund): array => [
            $this->formatDate($refund->refunded_at),
            optional($refund->invoice)->invoice_number ?? '',
            optional(optional($refund->invoice)->customer)->name ?? '',
            $refund->branch->name ?? '',
            (string) $refund->refund_method,
            $this->money($refund->amount),
            (string) ($refund->reason ?? ''),
        ])->values()->all();

        return [
            'summary' => [
                ['Total Diterima', $this->money($data['grand_total'])],
                ['Tunai', $this->money($data['cash_total'])],
                ['Transfer', $this->money($data['transfer_total'])],
                ['QRIS', $this->money($data['qris_total'])],
                ['Pengembalian Dana', $this->money($data['refunds_total'])],
            ],
            'sections' => [
                [
                    'title' => 'Catatan Pembayaran',
                    'headers' => ['Tanggal', 'Invoice', 'Pelanggan', 'Cabang', 'Metode', 'Jumlah'],
                    'rows' => $rows,
                ],
                [
                    'title' => 'Catatan Pengembalian Dana',
                    'headers' => ['Tanggal', 'Invoice', 'Pelanggan', 'Cabang', 'Metode', 'Jumlah', 'Alasan'],
                    'rows' => $refundRows,
                ],
            ],
        ];
    }

    /**
     * @return array{
     *     summary: list<array{0: string, 1: string|int|float}>,
     *     sections: list<array{title: string, headers: list<string>, rows: list<list<string|int|float>>}>
     * }
     */
    private function baseCostData(string $branchId, string $startDate, string $endDate): array
    {
        $data = $this->baseCost->get($branchId, $startDate, $endDate);

        $invoiceRows = $data['invoices']->map(fn (Invoice $invoice): array => [
            $this->formatDate($invoice->created_date),
            (string) $invoice->invoice_number,
            $invoice->customer->name ?? '',
            $invoice->branch->name ?? '',
            $this->money($invoice->total_cost),
        ])->values()->all();

        $wasteRows = $data['wasted_materials']->map(fn (WastedMaterial $waste): array => [
            $this->formatDate($waste->logged_at),
            $waste->material->name ?? '',
            $waste->material->unit ?? '',
            (float) $waste->quantity,
            $waste->operator->name ?? '',
            $this->money(WasteCost::for($waste)),
        ])->values()->all();

        return [
            'summary' => [
                ['Total HPP', $this->money($data['total_hpp'])],
                ['Invoice HPP', $this->money($data['invoice_cost_total'])],
                ['HPP Bahan Terbuang', $this->money($data['wasted_cost_total'])],
                ['Biaya Produksi Internal', $this->money($data['inhouse_cost_total'])],
                ['Biaya Makloon / Vendor', $this->money($data['outsource_cost_total'])],
            ],
            'sections' => [
                [
                    'title' => 'Invoice HPP',
                    'headers' => ['Tanggal', 'Invoice', 'Pelanggan', 'Cabang', 'HPP'],
                    'rows' => $invoiceRows,
                ],
                [
                    'title' => 'Bahan Terbuang',
                    'headers' => ['Tanggal', 'Bahan', 'Satuan', 'Jumlah', 'Operator', 'Biaya'],
                    'rows' => $wasteRows,
                ],
            ],
        ];
    }

    /**
     * @return array{
     *     summary: list<array{0: string, 1: string|int|float}>,
     *     sections: list<array{title: string, headers: list<string>, rows: list<list<string|int|float>>}>
     * }
     */
    private function netProfitData(string $branchId, string $startDate, string $endDate): array
    {
        $data = $this->netProfit->get($branchId, $startDate, $endDate);

        $invoiceRows = $data['invoices']->map(fn (Invoice $invoice): array => [
            $this->formatDate($invoice->created_date),
            (string) $invoice->invoice_number,
            $invoice->customer->name ?? '',
            $this->money($invoice->grand_total),
            $this->money($invoice->total_cost),
            $this->money($invoice->total_profit),
        ])->values()->all();

        $expenseRows = $data['expenses']->map(fn (Expense $expense): array => [
            $this->formatDate($expense->incurred_at),
            (string) ($expense->cashier_name ?? ''),
            (string) $expense->category,
            (string) $expense->payment_method,
            (string) ($expense->description ?? ''),
            $this->money($expense->amount),
        ])->values()->all();

        $wasteRows = $data['wasted_materials']->map(fn (WastedMaterial $waste): array => [
            $this->formatDate($waste->logged_at),
            $waste->material->name ?? '',
            (float) $waste->quantity,
            $waste->operator->name ?? '',
            $this->money(WasteCost::for($waste)),
        ])->values()->all();

        return [
            'summary' => [
                ['Laba Bersih', $this->money($data['net_profit'])],
                ['Margin Laba', number_format($data['margin_rate'], 2, '.', '').'%'],
                ['Pendapatan Akrual', $this->money($data['revenue'])],
                ['Kas Diterima', $this->money($data['cash_collected'])],
                ['Pengembalian Dana', $this->money($data['refunds_total'])],
                ['Total HPP', $this->money($data['total_hpp'])],
                ['Invoice HPP', $this->money($data['invoice_cost_total'])],
                ['Biaya Produksi Internal', $this->money($data['inhouse_cost_total'])],
                ['Biaya Makloon / Vendor', $this->money($data['outsource_cost_total'])],
                ['Biaya Bahan Terbuang', $this->money($data['wasted_cost_total'])],
                ['Pengeluaran', $this->money($data['expenses_total'])],
            ],
            'sections' => [
                [
                    'title' => 'Catatan Invoice',
                    'headers' => ['Tanggal', 'Invoice', 'Pelanggan', 'Total', 'HPP', 'Laba'],
                    'rows' => $invoiceRows,
                ],
                [
                    'title' => 'Biaya Operasional',
                    'headers' => ['Tanggal', 'Kasir', 'Kategori', 'Metode', 'Deskripsi', 'Jumlah'],
                    'rows' => $expenseRows,
                ],
                [
                    'title' => 'Bahan Terbuang',
                    'headers' => ['Tanggal', 'Bahan', 'Jumlah', 'Operator', 'Biaya'],
                    'rows' => $wasteRows,
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     summary: list<array{0: string, 1: string|int|float}>,
     *     sections: list<array{title: string, headers: list<string>, rows: list<list<string|int|float>>}>
     * }
     */
    private function cashflowData(string $branchId, string $startDate, string $endDate, array $filters = []): array
    {
        $data = $this->cashflow->get($branchId, $startDate, $endDate, 50000);

        $methodRows = collect($data['by_method'])
            ->map(fn (array $method, string $name): array => [
                $name,
                $this->money($method['in']),
                $this->money($method['out']),
                $this->money($method['net']),
                $this->money($method['refunds']),
                $this->money($method['expenses']),
                $this->money($method['purchases']),
            ])
            ->values()
            ->all();

        $entryRows = collect($data['entries'])
            ->map(fn (array $entry): array => [
                $this->formatDate($entry['date']),
                (string) $entry['branch_name'],
                (string) $entry['direction'],
                (string) $entry['category'],
                (string) $entry['reference'],
                (string) $entry['description'],
                (string) $entry['payment_method'],
                $this->money($entry['amount']),
            ])
            ->values()
            ->all();

        return [
            'summary' => [
                ['Total Kas Masuk', $this->money($data['total_in'])],
                ['Total Kas Keluar', $this->money($data['total_out'])],
                ['Arus Kas Bersih', $this->money($data['net_cashflow'])],
                ['Pengembalian Dana', $this->money($data['refunds_total'])],
                ['Pengeluaran', $this->money($data['expenses_total'])],
                ['Pembelian Langsung', $this->money($data['direct_purchases_total'])],
                ['Pembayaran Pemasok', $this->money($data['supplier_payments_total'])],
            ],
            'sections' => [
                [
                    'title' => 'Arus Kas per Metode',
                    'headers' => ['Metode', 'Masuk', 'Keluar', 'Bersih', 'Pengembalian Dana', 'Pengeluaran', 'Pembelian & Pemasok'],
                    'rows' => $methodRows,
                ],
                [
                    'title' => 'Catatan Arus Kas',
                    'headers' => ['Tanggal', 'Cabang', 'Arah', 'Kategori', 'Referensi', 'Deskripsi', 'Metode', 'Jumlah'],
                    'rows' => $entryRows,
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     summary: list<array{0: string, 1: string|int|float}>,
     *     sections: list<array{title: string, headers: list<string>, rows: list<list<string|int|float>>}>
     * }
     */
    private function receivablesAgingData(string $branchId, array $filters = []): array
    {
        $data = $this->receivablesAging->export($branchId, $filters);
        $summary = $data['summary'];
        $bucketLabels = [
            '0_7' => '0-7 Hari',
            '8_30' => '8-30 Hari',
            '31_60' => '31-60 Hari',
            'over_60' => '> 60 Hari',
        ];

        $bucketRows = [];

        foreach ($bucketLabels as $key => $label) {
            $stats = $summary['buckets'][$key] ?? ['count' => 0, 'total' => 0.0];
            $bucketRows[] = [
                $label,
                (int) $stats['count'],
                (float) $stats['total'],
            ];
        }

        $customerRows = array_map(
            static fn (array $row): array => [
                (string) $row['customer_name'],
                (string) ($row['customer_phone'] ?? ''),
                (string) ($row['customer_type'] ?? ''),
                (int) $row['invoice_count'],
                (int) $row['overdue_count'],
                (float) $row['total_receivable'],
                (string) $row['oldest_invoice_date'],
            ],
            $data['by_customer']
        );

        $invoiceRows = array_map(
            function (array $row) use ($bucketLabels): array {
                $bucket = (string) $row['bucket'];
                $status = (int) $row['status'];

                return [
                    (string) $row['created_date'],
                    (string) $row['invoice_number'],
                    (string) $row['branch_name'],
                    (string) $row['customer_name'],
                    $row['deadline'] !== null ? (string) $row['deadline'] : '',
                    (int) $row['age_days'],
                    $bucketLabels[$bucket] ?? $bucket,
                    $status === 1 ? 'DP' : 'Belum Lunas',
                    (float) $row['grand_total'],
                    (float) $row['dp_amount'],
                    (float) $row['accounts_receivable'],
                ];
            },
            $data['invoices']
        );

        return [
            'summary' => [
                ['Total Piutang', (float) $summary['total_receivable']],
                ['Jumlah Invoice', (int) $summary['invoice_count']],
                ['Lewat Tenggat', (int) $summary['overdue_count']],
                ['Total Lewat Tenggat', (float) $summary['overdue_total']],
            ],
            'sections' => [
                [
                    'title' => 'Ringkasan Umur Piutang',
                    'headers' => ['Kelompok Umur', 'Jumlah Invoice', 'Total Piutang'],
                    'rows' => $bucketRows,
                ],
                [
                    'title' => 'Pelanggan Teratas',
                    'headers' => [
                        'Pelanggan',
                        'Telepon',
                        'Tipe',
                        'Jumlah Invoice',
                        'Lewat Tenggat',
                        'Total Piutang',
                        'Invoice Tertua',
                    ],
                    'rows' => $customerRows,
                ],
                [
                    'title' => 'Daftar Invoice Belum Lunas',
                    'headers' => [
                        'Tanggal',
                        'Invoice',
                        'Cabang',
                        'Pelanggan',
                        'Jatuh Tempo',
                        'Umur (Hari)',
                        'Kelompok Umur',
                        'Status',
                        'Total',
                        'DP',
                        'Sisa Piutang',
                    ],
                    'rows' => $invoiceRows,
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     summary: list<array{0: string, 1: string|int|float}>,
     *     sections: list<array{title: string, headers: list<string>, rows: list<list<string|int|float>>}>
     * }
     */
    private function wasteData(string $branchId, string $startDate, string $endDate, array $filters = []): array
    {
        $data = $this->wasteReport->export($branchId, $startDate, $endDate, $filters);
        $summary = $data['summary'];

        $summaryRows = [
            ['Total Biaya Sisa Bahan', (float) $summary['total_waste_cost']],
            ['Total Catatan', (int) $summary['total_records']],
        ];

        foreach ($summary['total_quantity_by_unit'] as $unitRow) {
            $summaryRows[] = [
                'Jumlah: '.$unitRow['unit'],
                (float) $unitRow['quantity'],
            ];
        }

        $materialRows = array_map(
            static fn (array $row): array => [
                (string) $row['material_name'],
                (string) $row['unit'],
                (float) $row['total_quantity'],
                (float) $row['total_cost'],
            ],
            $data['by_material']
        );

        $itemRows = array_map(
            function (WastedMaterial $waste): array {
                $material = $waste->material;

                return [
                    $this->formatDate($waste->logged_at),
                    $material->name ?? '',
                    $material->unit ?? '',
                    (string) ($waste->order->invoice->invoice_number ?? ''),
                    (float) $waste->quantity,
                    $this->money(WasteCost::unitCost($waste)),
                    $this->money(WasteCost::for($waste)),
                    $waste->operator->name ?? '',
                    $waste->designer->name ?? '',
                    (string) ($waste->dimensions ?? ''),
                    (string) ($waste->notes ?? ''),
                ];
            },
            $data['items']
        );

        return [
            'summary' => $summaryRows,
            'sections' => [
                [
                    'title' => 'Ringkasan per Bahan',
                    'headers' => ['Bahan', 'Satuan', 'Total Jumlah', 'Total Biaya'],
                    'rows' => $materialRows,
                ],
                [
                    'title' => 'Catatan Bahan Terbuang',
                    'headers' => [
                        'Tanggal',
                        'Bahan',
                        'Satuan',
                        'Invoice',
                        'Jumlah',
                        'Biaya Satuan',
                        'Total Biaya',
                        'Operator',
                        'Desainer',
                        'Dimensi',
                        'Catatan',
                    ],
                    'rows' => $itemRows,
                ],
            ],
        ];
    }

    private function expensesData(string $branchId, string $startDate, string $endDate, array $filters = []): array
    {
        $data = $this->expenses->get($branchId, $startDate, $endDate, $filters);

        $summary = [
            ['Total Pengeluaran', $this->money($data['expenses_total'])],
        ];

        foreach ($data['by_category'] as $category => $total) {
            $summary[] = ['Kategori: '.$category, $this->money($total)];
        }

        foreach ($data['by_payment_method'] as $method => $total) {
            $summary[] = ['Metode: '.$method, $this->money($total)];
        }

        $rows = $data['expenses']
            ->filter(fn (Expense $expense): bool => $expense->voided_at === null)
            ->map(fn (Expense $expense): array => [
                $this->formatDate($expense->incurred_at),
                (string) ($expense->cashier_name ?? ''),
                $expense->branch->name ?? '',
                (string) $expense->category,
                (string) $expense->payment_method,
                (string) ($expense->description ?? ''),
                $this->money($expense->amount),
            ])->values()->all();

        return [
            'summary' => $summary,
            'sections' => [[
                'title' => 'Catatan Biaya Operasional',
                'headers' => ['Tanggal', 'Kasir', 'Cabang', 'Kategori', 'Metode', 'Deskripsi', 'Jumlah'],
                'rows' => $rows,
            ]],
        ];
    }

    private function formatDate(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i');
        }

        return is_string($value) && $value !== '' ? $value : '';
    }

    private function money(mixed $value): float
    {
        return (float) Decimal::money($value);
    }
}
