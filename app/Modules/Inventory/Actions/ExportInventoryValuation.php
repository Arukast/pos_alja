<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Branch;
use App\Models\User;
use App\Modules\Inventory\Queries\InventoryValuationQuery;
use App\Services\AuditLogger;
use App\Support\SpreadsheetExporter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportInventoryValuation
{
    private const MAX_ROWS = 50000;

    /** @var list<string> */
    private const HEADERS = [
        'Bahan',
        'Kategori',
        'Cabang',
        'Satuan',
        'Stok',
        'Stok Minimum',
        'Aktif',
        'Biaya Efektif',
        'Nilai Stok',
    ];

    public function __construct(
        private readonly InventoryValuationQuery $queries,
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
                : ($branch !== null ? (string) $branch->name : 'cabang');
            $scopeSlug = Str::slug($rawSlug) ?: 'cabang';
            $auditBranchId = $branchId;
        }

        $valuationRows = $this->queries->rows($actor, $filters, self::MAX_ROWS);

        $this->audit->record(
            $actor,
            'EXPORT',
            'Mengekspor Valuasi Stok',
            null,
            [
                'report_type' => 'inventory-valuation',
                'format' => $format,
                'branch_id' => $branchId,
                'filters' => $filters,
            ],
            $auditBranchId,
        );

        $rows = array_map(static fn (array $row): array => [
            $row['material_name'],
            $row['category_name'],
            $row['branch_name'],
            $row['unit'],
            $row['current_stock'],
            $row['min_stock'],
            $row['is_active'] ? 'Ya' : 'Tidak',
            $row['effective_cost'],
            $row['total_value'],
        ], $valuationRows);

        $filename = sprintf('valuasi-stok-%s.%s', $scopeSlug, $format);

        return SpreadsheetExporter::stream($format, self::HEADERS, $rows, $filename);
    }
}
