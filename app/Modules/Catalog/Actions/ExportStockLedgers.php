<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Branch;
use App\Models\StockLedger;
use App\Models\User;
use App\Modules\Catalog\Queries\CatalogQueries;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SpreadsheetExporter;
use DateTimeInterface;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportStockLedgers
{
    private const MAX_ROWS = 50000;

    /** @var list<string> */
    private const HEADERS = [
        'Tanggal',
        'Cabang',
        'Bahan',
        'Satuan',
        'Tipe',
        'Alasan',
        'Pengguna',
        'Stok Awal',
        'Masuk',
        'Keluar',
        'Terbuang',
        'Tersisa',
        'Catatan',
    ];

    public function __construct(
        private readonly CatalogQueries $queries,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function execute(User $actor, array $filters, string $format): StreamedResponse
    {
        if ($actor->role === 'owner') {
            $requested = $filters['branch_id'] ?? null;
            $branchId = is_string($requested) && $requested !== '' && $requested !== 'all'
                ? $requested
                : 'all';
        } else {
            $branchId = is_string($actor->branch_id) ? $actor->branch_id : '';

            if ($branchId === '') {
                abort(403);
            }
        }

        $filters['branch_id'] = $branchId;

        if ($branchId === 'all') {
            $scopeSlug = 'all';
            $auditBranchId = null;
        } else {
            $branch = Branch::query()->find($branchId);
            $rawSlug = $branch !== null && is_string($branch->code) && $branch->code !== ''
                ? $branch->code
                : ($branch->name ?? 'cabang');
            $scopeSlug = Str::slug($rawSlug) ?: 'cabang';
            $auditBranchId = $branchId;
        }

        $this->audit->record(
            $actor,
            'EXPORT',
            'Mengekspor Buku Stok',
            null,
            [
                'report_type' => 'stock-ledgers',
                'format' => $format,
                'branch_id' => $branchId,
                'filters' => $filters,
            ],
            $auditBranchId,
        );

        $ledgers = $this->queries->stockLedgerExportQuery($actor, $filters)
            ->limit(self::MAX_ROWS)
            ->get();

        $rows = $ledgers->map(fn (StockLedger $ledger): array => [
            $this->formatDate($ledger->logged_at),
            $ledger->branch->name ?? '-',
            $ledger->material->name ?? '-',
            $ledger->material->unit ?? '-',
            (string) ($ledger->type ?? '-'),
            $ledger->reason ?? '-',
            $ledger->user->name ?? '-',
            Decimal::money($ledger->initial_stock),
            Decimal::money($ledger->added_stock),
            Decimal::money($ledger->used_stock),
            Decimal::money($ledger->wasted_stock),
            Decimal::money($ledger->remaining_stock),
            $ledger->notes ?? '-',
        ]);

        $filename = sprintf('buku-stok-%s.%s', $scopeSlug, $format);

        return SpreadsheetExporter::stream($format, self::HEADERS, $rows, $filename);
    }

    private function formatDate(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i');
        }

        return is_string($value) && $value !== '' ? $value : '-';
    }
}
