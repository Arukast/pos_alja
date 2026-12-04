<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Attribute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreAttributeRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->has('material_id')
            && ! in_array($this->user()?->role, ['owner', 'manager'], true)) {
            return false;
        }

        return $this->user()?->can('createAttribute', Attribute::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'max:100', 'exists:attribute_types,slug'],
            'branch_id' => $this->user()?->role === 'owner'
                ? ['required', 'uuid', 'exists:branches,id']
                : ['sometimes', 'nullable', 'uuid', 'exists:branches,id'],
            'price' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
            'cost' => ['required', 'numeric', 'min:0', 'max:999999999.99'],
            'material_id' => ['nullable', 'uuid', 'exists:materials,id'],
            'pricing_unit' => ['sometimes', 'nullable', Rule::in(['per_pcs', 'per_m2', 'per_sheet', 'flat'])],
            'material_usage_per_unit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999.9999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
