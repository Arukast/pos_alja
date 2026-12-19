<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Attribute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateAttributeRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->has('material_id')
            && ! in_array($this->user()?->role, ['owner', 'manager'], true)) {
            return false;
        }

        $attribute = $this->route('attribute');

        return $attribute instanceof Attribute
            && $this->user()?->can('updateAttribute', $attribute) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'max:100', 'exists:attribute_types,slug'],
            'price' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
            'cost' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
            'material_id' => [
                'nullable',
                'uuid',
                Rule::exists('materials', 'id')->whereNull('deleted_at'),
            ],
            'pricing_unit' => ['sometimes', 'nullable', Rule::in(['per_pcs', 'per_m2', 'per_sheet', 'flat'])],
            'material_usage_per_unit' => ['nullable', 'numeric', 'required_with:material_id', 'gt:0', 'max:99999999.9999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $attribute = $this->route('attribute');

            if (! $attribute instanceof Attribute) {
                return;
            }

            $data = $this->all();
            $effectiveMaterialId = array_key_exists('material_id', $data)
                ? $data['material_id']
                : $attribute->material_id;
            $effectiveUsage = array_key_exists('material_usage_per_unit', $data)
                ? $data['material_usage_per_unit']
                : $attribute->material_usage_per_unit;

            if ($effectiveMaterialId === null || $effectiveMaterialId === '') {
                return;
            }

            if ($effectiveUsage === null
                || $effectiveUsage === ''
                || ! is_numeric($effectiveUsage)
                || (float) $effectiveUsage <= 0) {
                $validator->errors()->add(
                    'material_usage_per_unit',
                    'Pemakaian bahan per satuan wajib diisi dan lebih dari nol.'
                );
            }
        });
    }
}
