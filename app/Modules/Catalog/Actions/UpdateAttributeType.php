<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\AttributeType;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class UpdateAttributeType
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{name: string, sort_order?: int|null, is_active?: bool, allow_multiple?: bool}  $data
     */
    public function execute(AttributeType $type, array $data, User $actor): AttributeType
    {
        try {
            $updated = DB::transaction(function () use ($type, $data, $actor): AttributeType {
                $before = $type->toArray();
                $attributes = ['name' => $data['name']];

                if (($data['sort_order'] ?? null) !== null) {
                    $attributes['sort_order'] = (int) $data['sort_order'];
                }

                if (array_key_exists('is_active', $data)) {
                    $attributes['is_active'] = (bool) $data['is_active'];
                }

                if (array_key_exists('allow_multiple', $data)) {
                    $attributes['allow_multiple'] = (bool) $data['allow_multiple'];
                }

                $type->update($attributes);

                $after = ($type->fresh() ?? $type)->toArray();

                $this->audit->record(
                    $actor,
                    AuditLogger::UPDATE,
                    "Memperbarui jenis atribut: {$type->name}",
                    $type,
                    [
                        'before' => $before,
                        'after' => $after,
                    ],
                    null,
                );

                return $type;
            });
        } catch (Throwable $exception) {
            Log::error('Attribute type update failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'attribute_type_id' => $type->id,
                'exception' => $exception->getMessage(),
            ]);
            throw $exception;
        }

        return $updated->fresh() ?? $updated;
    }
}
