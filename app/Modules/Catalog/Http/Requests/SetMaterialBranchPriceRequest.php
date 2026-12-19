<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Material;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SetMaterialBranchPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('updateBranchPrice', Material::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => [
                Rule::requiredIf(fn (): bool => $this->user()?->role === 'owner'),
                'nullable',
                'uuid',
                Rule::exists('branches', 'id')->whereNull('deleted_at'),
            ],
            'price' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
        ];
    }
}
