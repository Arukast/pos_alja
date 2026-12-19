<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\CatalogNameConflict;
use App\Support\SafeBroadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CopyAttributeMulti
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data
     * @return list<Attribute>
     */
    public function execute(Attribute $source, array $data, User $actor): array
    {
        $branchIds = array_values(array_map(
            static fn (mixed $id): string => is_string($id) ? strtolower(trim($id)) : '',
            (array) ($data['branch_ids'] ?? [])
        ));

        try {
            $attributes = DB::transaction(function () use ($source, $branchIds, $actor): array {
                $branches = $this->loadBranches($branchIds);
                $conflictingNames = [];

                foreach ($branchIds as $branchId) {
                    if (Attribute::query()
                        ->where('branch_id', $branchId)
                        ->where('name', $source->name)
                        ->exists()
                    ) {
                        $conflictingNames[] = $branches[$branchId]->name;
                    }
                }

                if ($conflictingNames !== []) {
                    throw ValidationException::withMessages([
                        'branch_ids' => 'Atribut dengan nama ini sudah ada di cabang tujuan: '.implode(', ', $conflictingNames).'.',
                    ]);
                }

                $copied = [];
                foreach ($branchIds as $branchId) {
                    $copied[] = $this->copyIntoBranch($source, $branchId, $actor);
                }

                return $copied;
            });
        } catch (Throwable $exception) {
            Log::error('Multi-branch attribute copy failed.', [
                'user_id' => $actor->id,
                'branch_ids' => $branchIds,
                'exception' => $exception->getMessage(),
            ]);

            if ($exception instanceof ValidationException) {
                throw $exception;
            }

            CatalogNameConflict::rethrow(
                $exception,
                'branch_ids',
                'Nama atribut sudah digunakan di cabang tujuan.'
            );
        }

        foreach ($branchIds as $branchId) {
            SafeBroadcast::orderUpdated($branchId, $actor);
        }

        return $attributes;
    }

    /**
     * Clone the attribute into one target branch. Must be called inside an active transaction.
     */
    public function copyIntoBranch(Attribute $source, string $targetBranchId, User $actor): Attribute
    {
        $before = $source->toArray();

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
            AuditLogger::CREATE,
            "Menyalin atribut: {$attribute->name}",
            $attribute,
            [
                'source_id' => $source->id,
                'before' => $before,
                'after' => $attribute->toArray(),
            ],
            $targetBranchId,
        );

        return $attribute->load(['branch', 'typeInfo']);
    }

    /**
     * @param  list<string>  $branchIds
     * @return array<string, Branch>
     */
    private function loadBranches(array $branchIds): array
    {
        $branches = Branch::query()->whereIn('id', $branchIds)->get()->keyBy('id');
        $resolved = [];

        foreach ($branchIds as $branchId) {
            $branch = $branches->get($branchId);

            if (! $branch instanceof Branch || ! (bool) $branch->is_active) {
                throw ValidationException::withMessages([
                    'branch_ids' => 'Cabang tujuan tidak ditemukan atau tidak aktif.',
                ]);
            }

            $resolved[$branchId] = $branch;
        }

        return $resolved;
    }
}
