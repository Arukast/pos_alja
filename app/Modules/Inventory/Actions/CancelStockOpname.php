<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\StockOpname;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CancelStockOpname
{
    /** @var list<string> */
    private const RELATIONS = [
        'branch',
        'createdBy',
        'finalizedBy',
        'items.material',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(StockOpname $opname, User $actor): StockOpname
    {
        /** @var StockOpname $result */
        $result = DB::transaction(function () use ($opname, $actor): StockOpname {
            $locked = StockOpname::query()->whereKey($opname->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Stok opname hanya dapat dibatalkan selama berstatus draf.',
                ]);
            }

            $statusBefore = (string) $locked->status;
            $branchId = (string) $locked->branch_id;
            $locked->status = 'cancelled';
            $locked->save();

            $this->audit->record(
                $actor,
                'STOCK_OPNAME_CANCEL',
                "Membatalkan sesi stok opname: {$locked->opname_number}",
                $locked,
                [
                    'opname_number' => $locked->opname_number,
                    'status_before' => $statusBefore,
                    'status_after' => 'cancelled',
                ],
                $branchId,
            );

            return $locked;
        });

        return StockOpname::query()
            ->with(self::RELATIONS)
            ->withCount('items')
            ->whereKey($result->id)
            ->firstOrFail();
    }
}
