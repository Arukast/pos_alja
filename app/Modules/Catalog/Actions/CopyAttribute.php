<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Attribute;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\CatalogNameConflict;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CopyAttribute
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Attribute $source, string $targetBranchId, User $actor): Attribute
    {
        if (Attribute::query()->where('branch_id', $targetBranchId)->where('name', $source->name)->exists()) {
            throw ValidationException::withMessages([
                'branch_id' => 'Atribut dengan nama ini sudah ada di cabang tujuan.',
            ]);
        }

        $before = $source->toArray();

        try {
            $attribute = DB::transaction(function () use ($source, $targetBranchId, $actor, $before): Attribute {
                $attribute = Attribute::create([
                    'name' => $source->name,
                    'type' => $source->type,
                    'branch_id' => $targetBranchId,
                    'price' => $source->price,
                    'cost' => $source->cost,
                    'material_id' => $source->material_id,
                    'pricing_unit' => $source->pricing_unit,
                    'material_usage_per_unit' => $source->material_usage_per_unit,
                    'is_active' => (bool) $source->is_active,
                ]);

                $this->audit->record(
                    $actor,
                    'CREATE',
                    "Menyalin atribut: {$attribute->name}",
                    $attribute,
                    [
                        'source_id' => $source->id,
                        'before' => $before,
                        'after' => $attribute->toArray(),
                    ],
                    $targetBranchId,
                );

                return $attribute;
            });
        } catch (Throwable $exception) {
            Log::error('Attribute copy failed.', [
                'user_id' => $actor->id,
                'branch_id' => $targetBranchId,
                'exception' => $exception->getMessage(),
            ]);
            CatalogNameConflict::rethrow(
                $exception,
                'branch_id',
                'Nama atribut sudah digunakan di cabang tujuan.'
            );
        }

        SafeBroadcast::orderUpdated($targetBranchId, $actor);

        return $attribute->load(['branch', 'typeInfo']);
    }
}
