<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Product;
use App\Models\User;
use App\Support\CatalogNameConflict;
use App\Support\SafeBroadcast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CopyProductMulti
{
    public function __construct(
        private readonly CopyProduct $productCopy,
        private readonly CopyAttributeMulti $attributeCopy,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{products: list<Product>, skipped: list<array{branch_id: string, branch_name: string}>}
     */
    public function execute(Product $source, array $data, User $actor): array
    {
        $branchIds = array_values(array_map(
            static fn (mixed $id): string => is_string($id) ? strtolower(trim($id)) : '',
            (array) ($data['branch_ids'] ?? [])
        ));
        $autoCopyAttributes = array_key_exists('auto_copy_attributes', $data)
            ? (bool) $data['auto_copy_attributes']
            : true;
        $onDuplicate = ($data['on_duplicate'] ?? 'fail') === 'skip' ? 'skip' : 'fail';

        try {
            $result = DB::transaction(function () use (
                $source,
                $branchIds,
                $actor,
                $autoCopyAttributes,
                $onDuplicate
            ): array {
                $branches = $this->loadBranches($branchIds);
                $skipped = [];
                $conflictingNames = [];
                $pending = [];

                foreach ($branchIds as $branchId) {
                    $branch = $branches[$branchId];

                    if (Product::query()
                        ->where('branch_id', $branchId)
                        ->where('name', $source->name)
                        ->exists()
                    ) {
                        if ($onDuplicate === 'skip') {
                            $skipped[] = [
                                'branch_id' => $branchId,
                                'branch_name' => $branch->name,
                            ];
                        } else {
                            $conflictingNames[] = $branch->name;
                        }

                        continue;
                    }

                    $pending[] = $branch;
                }

                if ($conflictingNames !== []) {
                    throw ValidationException::withMessages([
                        'branch_ids' => 'Produk dengan nama ini sudah ada di cabang tujuan: '.implode(', ', $conflictingNames).'.',
                    ]);
                }

                $sourceAttributes = $source->compatibleAttributes()->get();
                $products = [];

                foreach ($pending as $branch) {
                    $remappedIds = $this->resolveAttributeIds(
                        $sourceAttributes,
                        $branch,
                        $autoCopyAttributes,
                        $actor
                    );

                    $products[] = $this->productCopy->copyIntoBranch(
                        $source,
                        (string) $branch->id,
                        $actor,
                        $remappedIds
                    );
                }

                return [
                    'products' => $products,
                    'skipped' => $skipped,
                ];
            });
        } catch (Throwable $exception) {
            Log::error('Multi-branch product copy failed.', [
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
                'Nama produk sudah digunakan di cabang tujuan.'
            );
        }

        foreach ($result['products'] as $product) {
            SafeBroadcast::orderUpdated((string) $product->branch_id, $actor);
        }

        return $result;
    }

    /**
     * @param  Collection<int, Attribute>  $sourceAttributes
     * @return array<string, string>
     */
    private function resolveAttributeIds(
        Collection $sourceAttributes,
        Branch $branch,
        bool $autoCopyAttributes,
        User $actor
    ): array {
        $remappedIds = [];
        $missingNames = [];

        foreach ($sourceAttributes as $attribute) {
            $sourceAttributeId = (string) $attribute->id;

            if ($autoCopyAttributes) {
                $existing = Attribute::query()
                    ->where('branch_id', $branch->id)
                    ->where('name', $attribute->name)
                    ->first();

                if ($existing instanceof Attribute) {
                    if ((string) $existing->type !== (string) $attribute->type) {
                        throw ValidationException::withMessages([
                            'attribute_ids' => "Tipe atribut tidak cocok di cabang tujuan {$branch->name}: {$attribute->name} ({$attribute->type} vs {$existing->type}).",
                        ]);
                    }

                    if (! (bool) $existing->is_active) {
                        throw ValidationException::withMessages([
                            'attribute_ids' => "Atribut tidak aktif di cabang tujuan {$branch->name}: {$attribute->name}.",
                        ]);
                    }

                    $remappedIds[$sourceAttributeId] = (string) $existing->id;

                    continue;
                }

                $cloned = $this->attributeCopy->copyIntoBranch(
                    $attribute,
                    (string) $branch->id,
                    $actor
                );
                $remappedIds[$sourceAttributeId] = (string) $cloned->id;

                continue;
            }

            $target = Attribute::query()
                ->where('branch_id', $branch->id)
                ->where('name', $attribute->name)
                ->where('type', $attribute->type)
                ->where('is_active', true)
                ->first();

            if (! $target instanceof Attribute) {
                $missingNames[] = $attribute->name;

                continue;
            }

            $remappedIds[$sourceAttributeId] = (string) $target->id;
        }

        if ($missingNames !== []) {
            throw ValidationException::withMessages([
                'attribute_ids' => 'Atribut tidak ditemukan atau tidak aktif di cabang tujuan: '.implode(', ', array_unique($missingNames)).'.',
            ]);
        }

        return $remappedIds;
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
