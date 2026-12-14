<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Support\MaterialUnit;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageProducts', $this->route('product') ?? Product::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $effectiveMaterialIds = is_array($this->input('material_ids'))
            ? $this->input('material_ids')
            : [];
        $effectiveAttributeIds = is_array($this->input('attribute_ids'))
            ? $this->input('attribute_ids')
            : [];

        return [
            'name' => ['required', 'string', 'max:255'],
            'branch_id' => ['sometimes', 'uuid', Rule::exists('branches', 'id')->whereNull('deleted_at')],
            'product_category_id' => [
                'bail',
                'required',
                'uuid',
                'exists:product_categories,id',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! Str::isUuid($value)) {
                        return;
                    }

                    $category = ProductCategory::query()->find($value);

                    if ($category !== null && ! (bool) $category->is_active) {
                        $fail('Kategori produk tidak aktif.');
                    }
                },
            ],
            'selling_unit' => ['required', 'string', Rule::in(MaterialUnit::VALUES)],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'cost' => ['sometimes', 'numeric', 'min:0', 'max:9999999999.99'],
            'is_active' => ['sometimes', 'boolean'],
            'requires_material' => ['sometimes', 'boolean'],
            'requires_design' => ['sometimes', 'boolean'],
            'uses_attributes' => ['sometimes', 'boolean'],
            'material_ids' => ['sometimes', 'array'],
            'material_ids.*' => ['uuid', 'distinct', Rule::exists('materials', 'id')->whereNull('deleted_at')],
            'attribute_type_ids' => ['sometimes', 'array'],
            'attribute_type_ids.*' => ['uuid', 'distinct', 'exists:attribute_types,id'],
            'attribute_ids' => ['sometimes', 'array'],
            'attribute_ids.*' => ['uuid', 'distinct', Rule::exists('attributes', 'id')->whereNull('deleted_at')],
            'material_yields' => ['sometimes', 'array'],
            'material_yields.*' => ['array'],
            'material_yields.*.material_id' => [
                'required',
                'uuid',
                'distinct',
                Rule::in($effectiveMaterialIds),
            ],
            'material_yields.*.yield_quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'attribute_overrides' => [
                'sometimes',
                'array',
                function (string $attribute, mixed $value, Closure $fail) use ($effectiveAttributeIds): void {
                    if (is_array($value) && $value !== [] && $effectiveAttributeIds === []) {
                        $fail('Override atribut memerlukan daftar atribut yang dipilih secara eksplisit.');
                    }
                },
            ],
            'attribute_overrides.*' => ['array'],
            'attribute_overrides.*.attribute_id' => [
                'required',
                'uuid',
                'distinct',
                Rule::in($effectiveAttributeIds),
            ],
            'attribute_overrides.*.pricing_unit' => [
                'nullable',
                Rule::in(['per_pcs', 'per_m2', 'per_sheet', 'flat']),
            ],
            'attribute_overrides.*.material_usage_per_unit' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            'tiers' => ['sometimes', 'array'],
            'tiers.*' => ['array'],
            'tiers.*.min_qty' => ['required', 'integer', 'min:1', 'max:100000', 'distinct'],
            'tiers.*.discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ];
    }
}
