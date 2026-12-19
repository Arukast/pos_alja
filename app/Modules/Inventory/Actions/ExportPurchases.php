<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Branch;
use App\Models\Purchase;
use App\Models\User;
use App\Modules\Inventory\Queries\PurchaseList;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SpreadsheetExporter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportPurchases
{
    private const MAX_ROWS = 50000;

    /** @var list<string> */
    private const HEADERS = [
        'Tanggal',
        'Cabang',
        'Pemasok',
        'No. Invoice',
        'Metode',
        'Status Bayar',
        'Jatuh Tempo',
        'Total',
        'Retur',
        'Dibayar',
        'Sisa',
        'Status',
        'Catatan',
    ];

    public function __construct(
        private readonly PurchaseList $purchases,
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

        $rows = $this->purchases->exportRows($actor, $branchId, $filters, self::MAX_ROWS);

        $this->audit->record(
            $actor,
            'EXPORT',
            'Mengekspor Pembelian',
            null,
            [
                'report_type' => 'purchases',
                'format' => $format,
                'branch_id' => $branchId,
                'filters' => $filters,
            ],
            $auditBranchId,
        );

        $data = $rows->map(function (Purchase $purchase): array {
            $total = Decimal::money($purchase->total_amount);
            $returned = Decimal::money($purchase->returned_amount);
            $paid = Decimal::money($purchase->paid_amount);
            $remaining = Decimal::max('0.00', Decimal::subtract(Decimal::subtract($total, $returned), $paid));

            return [
                $purchase->purchased_at->toDateString(),
                $purchase->branch?->name,
                $purchase->supplier,
                $purchase->invoice_number,
                $purchase->payment_method,
                $purchase->payment_status,
                $purchase->due_date?->toDateString(),
                $total,
                $returned,
                $paid,
                $remaining,
                $purchase->voided_at !== null ? 'Dibatalkan' : 'Aktif',
                $purchase->notes,
            ];
        })->all();

        $filename = sprintf('pembelian-%s.%s', $scopeSlug, $format);

        return SpreadsheetExporter::stream($format, self::HEADERS, $data, $filename);
    }
}
