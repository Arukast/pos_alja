<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class ToggleSupplierStatus
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Supplier $supplier, User $actor): Supplier
    {
        $updated = DB::transaction(function () use ($supplier, $actor): Supplier {
            $locked = Supplier::query()
                ->whereKey($supplier->id)
                ->lockForUpdate()
                ->firstOrFail();

            $before = ['is_active' => (bool) $locked->is_active];
            $locked->update(['is_active' => ! $locked->is_active]);

            $this->audit->record(
                $actor,
                'UPDATE',
                "Memperbarui status pemasok: {$locked->name}",
                $locked,
                [
                    'before' => $before,
                    'after' => ['is_active' => (bool) $locked->is_active],
                ],
                $this->auditBranchId($actor),
            );

            return $locked;
        });

        return $updated->fresh() ?? $updated;
    }

    private function auditBranchId(User $actor): ?string
    {
        return $actor->role === 'owner' ? null : $actor->branch_id;
    }
}
