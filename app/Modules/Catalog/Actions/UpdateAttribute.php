<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\CatalogNameConflict;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class UpdateAttribute
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{
     *     name: string,
     *     type: string,
     *     price: int|float|string,
     *     cost: int|float|string,
     *     material_id?: string|null,
     *     pricing_unit?: string|null,
     *     material_usage_per_unit?: numeric-string|null,
     *     is_active?: bool
     * }  $data
     */
    public function execute(Attribute $attribute, array $data, User $actor): Attribute
    {
        if (Attribute::query()
            ->where('branch_id', $attribute->branch_id)
            ->where('name', $data['name'])
            ->whereKeyNot($attribute->id)
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'name' => 'Atribut dengan nama ini sudah ada di cabang.',
            ]);
        }

        if ($data['type'] !== $attribute->type) {
            $type = AttributeType::where('slug', $data['type'])->first();

            if ($type === null || ! $type->is_active) {
                throw ValidationException::withMessages([
                    'type' => 'Tipe atribut tidak aktif.',
                ]);
            }
        }

        try {
            $updated = DB::transaction(function () use ($attribute, $data, $actor): Attribute {
                $before = $attribute->toArray();
                $clearingMaterial = array_key_exists('material_id', $data)
                    && $data['material_id'] === null;

                $attribute->update([
                    'name' => $data['name'],
                    'type' => $data['type'],
                    'price' => $data['price'],
                    'cost' => $data['cost'],
                    'material_id' => array_key_exists('material_id', $data)
                        ? $data['material_id']
                        : $attribute->material_id,
                    'pricing_unit' => ($data['pricing_unit'] ?? null) ?: $attribute->pricing_unit,
                    'material_usage_per_unit' => $clearingMaterial
                        ? null
                        : (array_key_exists('material_usage_per_unit', $data)
                            ? $data['material_usage_per_unit']
                            : $attribute->material_usage_per_unit),
                    'is_active' => array_key_exists('is_active', $data)
                        ? (bool) $data['is_active']
                        : (bool) $attribute->is_active,
                ]);

                $after = ($attribute->fresh() ?? $attribute)->toArray();

                $this->audit->record(
                    $actor,
                    AuditLogger::UPDATE,
                    "Memperbarui atribut: {$attribute->name}",
                    $attribute,
                    [
                        'before' => $before,
                        'after' => $after,
                    ],
                    $attribute->branch_id,
                );

                return $attribute;
            });
        } catch (Throwable $exception) {
            Log::error('Attribute update failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'attribute_id' => $attribute->id,
                'exception' => $exception->getMessage(),
            ]);
            CatalogNameConflict::rethrow(
                $exception,
                'name',
                'Nama atribut sudah digunakan di cabang ini.'
            );
        }

        SafeBroadcast::orderUpdated($attribute->branch_id, $actor);

        return $updated->fresh(['branch', 'typeInfo']) ?? $updated->load(['branch', 'typeInfo']);
    }
}
