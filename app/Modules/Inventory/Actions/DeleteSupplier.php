<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class DeleteSupplier
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Supplier $supplier, User $actor): void
    {
        DB::transaction(function () use ($supplier, $actor): void {
            $locked = Supplier::query()
                ->whereKey($supplier->id)
                ->lockForUpdate()
                ->firstOrFail();

            $before = $this->snapshot($locked);

            $locked->delete();

            $this->audit->record(
                $actor,
                'DELETE',
                "Menghapus pemasok: {$locked->name}",
                $locked,
                [
                    'before' => $before,
                    'after' => null,
                ],
                $this->auditBranchId($actor),
            );
        });
    }

    private function auditBranchId(User $actor): ?string
    {
        return $actor->role === 'owner' ? null : $actor->branch_id;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Supplier $supplier): array
    {
        return [
            'name' => $supplier->name,
            'code' => $supplier->code,
            'phone' => $supplier->phone,
            'email' => $supplier->email,
            'address' => $supplier->address,
            'payment_terms_days' => (int) $supplier->payment_terms_days,
            'notes' => $supplier->notes,
            'is_active' => (bool) $supplier->is_active,
        ];
    }
}
