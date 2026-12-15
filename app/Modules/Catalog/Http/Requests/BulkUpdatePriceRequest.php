<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class BulkUpdatePriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user instanceof User) {
            return false;
        }

        if (! $user->can('bulkUpdatePrices', Product::class)) {
            return false;
        }

        if ($user->role === 'manager') {
            $requested = $this->input('branch_id');

            if (is_string($requested)
                && trim($requested) !== ''
                && strtolower(trim($requested)) !== strtolower((string) $user->branch_id)
            ) {
                return false;
            }
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $ids = $this->input('ids');

        if (is_array($ids)) {
            $this->merge([
                'ids' => array_map(
                    static fn (mixed $id): mixed => is_string($id) ? strtolower(trim($id)) : $id,
                    $ids
                ),
            ]);
        }

        $branchId = $this->input('branch_id');

        if (is_string($branchId)) {
            $trimmed = trim($branchId);
            $this->merge(['branch_id' => $trimmed === '' ? null : strtolower($trimmed)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $mode = $this->input('mode');
        $valueRange = $mode === 'percent'
            ? ['between:-100,1000']
            : ['between:-999999999,999999999'];

        return [
            'target_type' => ['required', 'string', Rule::in(['products', 'attributes', 'materials'])],
            'branch_id' => $this->branchIdRules(),
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['bail', 'uuid', 'distinct'],
            'field' => ['required', 'string', Rule::in(['price', 'cost', 'both'])],
            'mode' => ['required', 'string', Rule::in(['percent', 'flat'])],
            'value' => ['required', 'numeric', ...$valueRange],
            'round_to' => ['nullable', Rule::in([1, 100, 500, 1000])],
            'dry_run' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<mixed>
     */
    private function branchIdRules(): array
    {
        $user = $this->user();

        if (! $user instanceof User || $user->role !== 'owner') {
            return ['nullable', 'uuid'];
        }

        $requiresBranch = in_array($this->input('target_type'), ['products', 'attributes'], true);

        return [
            'bail',
            $requiresBranch ? 'required' : 'nullable',
            'uuid',
            Rule::exists('branches', 'id')->whereNull('deleted_at'),
        ];
    }
}
