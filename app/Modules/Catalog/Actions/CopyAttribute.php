<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Attribute;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CopyAttribute
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Attribute $source, string $targetBranchId, User $actor): Attribute
    {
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
            throw $exception;
        }

        SafeBroadcast::orderUpdated($targetBranchId, $actor);

        return $attribute->load(['branch', 'typeInfo']);
    }
}
