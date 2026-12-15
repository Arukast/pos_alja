<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Product;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CopyProductMultiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('copy', Product::class) === true;
    }

    protected function prepareForValidation(): void
    {
        $branchIds = $this->input('branch_ids');

        if (is_array($branchIds)) {
            $this->merge([
                'branch_ids' => array_map(
                    static fn (mixed $id): mixed => is_string($id) ? strtolower(trim($id)) : $id,
                    $branchIds
                ),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_ids' => ['required', 'array', 'min:1', 'max:50'],
            'branch_ids.*' => [
                'bail',
                'uuid',
                'distinct',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $source = $this->route('product');

                    if (! $source instanceof Product) {
                        return;
                    }

                    if (is_string($value) && strtolower($value) === strtolower((string) $source->branch_id)) {
                        $fail('Cabang sumber tidak dapat menjadi cabang tujuan.');
                    }
                },
            ],
            'auto_copy_attributes' => ['sometimes', 'boolean'],
            'on_duplicate' => ['sometimes', 'string', Rule::in(['fail', 'skip'])],
        ];
    }
}
