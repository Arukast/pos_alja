<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\BranchScope;
use App\Support\CatalogNameConflict;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CreateAttribute
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{
     *     name: string,
     *     type: string,
     *     branch_id?: string|null,
     *     price: int|float|string,
     *     cost: int|float|string,
     *     material_id?: string|null,
     *     pricing_unit?: string|null,
     *     material_usage_per_unit?: numeric-string|null,
     *     is_active?: bool
     * }  $data
     */
    public function execute(array $data, User $actor): Attribute
    {
        if ($actor->role !== 'owner') {
            if ($actor->branch_id === null) {
                abort(403);
            }

            if (array_key_exists('branch_id', $data)
                && $data['branch_id'] !== null
                && $data['branch_id'] !== $actor->branch_id) {
                abort(403);
            }
        }

        $branchId = $actor->role === 'owner'
            ? ($data['branch_id'] ?? null)
            : BranchScope::writeBranchId($actor, $data['branch_id'] ?? null);

        if (Attribute::query()->where('branch_id', $branchId)->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages([
                'name' => 'Atribut dengan nama ini sudah ada di cabang.',
            ]);
        }

        $type = AttributeType::where('slug', $data['type'])->first();

        if ($type === null || ! $type->is_active) {
            throw ValidationException::withMessages([
                'type' => 'Tipe atribut tidak aktif.',
            ]);
        }

        try {
            $attribute = DB::transaction(function () use ($branchId, $data, $actor): Attribute {
                $attribute = Attribute::create([
                    'name' => $data['name'],
                    'type' => $data['type'],
                    'branch_id' => $branchId,
                    'price' => $data['price'],
                    'cost' => $data['cost'],
                    'material_id' => $data['material_id'] ?? null,
                    'pricing_unit' => ($data['pricing_unit'] ?? null) ?: 'per_pcs',
                    'material_usage_per_unit' => $data['material_usage_per_unit'] ?? null,
                    'is_active' => (bool) ($data['is_active'] ?? true),
                ]);

                $this->audit->record(
                    $actor,
                    AuditLogger::CREATE,
                    "Membuat atribut: {$attribute->name}",
                    $attribute,
                    $attribute->toArray(),
                    $attribute->branch_id,
                );

                return $attribute;
            });
        } catch (Throwable $exception) {
            Log::error('Attribute creation failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'exception' => $exception->getMessage(),
            ]);
            CatalogNameConflict::rethrow(
                $exception,
                'name',
                'Nama atribut sudah digunakan di cabang ini.'
            );
        }

        SafeBroadcast::orderUpdated($attribute->branch_id, $actor);

        return $attribute->load(['branch', 'typeInfo']);
    }
}
