<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class UpdateSupplier
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Supplier $supplier, array $data, User $actor): Supplier
    {
        try {
            $updated = DB::transaction(function () use ($supplier, $data, $actor): Supplier {
                $before = $this->snapshot($supplier);

                $values = [];

                foreach (['name', 'code', 'phone', 'email', 'address', 'notes'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $values[$field] = $field === 'name'
                            ? trim((string) $data[$field])
                            : $this->nullableString($data[$field]);
                    }
                }

                if (array_key_exists('payment_terms_days', $data)) {
                    $values['payment_terms_days'] = (int) ($data['payment_terms_days'] ?? 0);
                }

                $supplier->update($values);

                $this->audit->record(
                    $actor,
                    'UPDATE',
                    "Memperbarui pemasok: {$supplier->name}",
                    $supplier,
                    [
                        'before' => $before,
                        'after' => $this->snapshot($supplier),
                    ],
                    $this->auditBranchId($actor),
                );

                return $supplier;
            });
        } catch (UniqueConstraintViolationException $exception) {
            Log::error('Supplier update failed due to duplicate code.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'supplier_id' => $supplier->id,
                'exception' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'code' => ['Kode pemasok sudah digunakan.'],
            ]);
        }

        return $updated->fresh() ?? $updated;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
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
