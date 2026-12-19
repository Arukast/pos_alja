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

final class CreateSupplier
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, User $actor): Supplier
    {
        try {
            return DB::transaction(function () use ($data, $actor): Supplier {
                $supplier = Supplier::create([
                    'name' => (string) $data['name'],
                    'code' => $this->nullableString($data['code'] ?? null),
                    'phone' => $this->nullableString($data['phone'] ?? null),
                    'email' => $this->nullableString($data['email'] ?? null),
                    'address' => $this->nullableString($data['address'] ?? null),
                    'payment_terms_days' => (int) ($data['payment_terms_days'] ?? 0),
                    'notes' => $this->nullableString($data['notes'] ?? null),
                    'is_active' => true,
                ]);

                $this->audit->record(
                    $actor,
                    'CREATE',
                    "Membuat pemasok: {$supplier->name}",
                    $supplier,
                    ['after' => $this->snapshot($supplier)],
                    $this->auditBranchId($actor),
                );

                return $supplier;
            });
        } catch (UniqueConstraintViolationException $exception) {
            Log::error('Supplier creation failed due to duplicate code.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'exception' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'code' => ['Kode pemasok sudah digunakan.'],
            ]);
        }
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
