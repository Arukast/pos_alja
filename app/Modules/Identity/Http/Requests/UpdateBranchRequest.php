<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use App\Models\Branch;
use App\Modules\Identity\Http\Requests\Concerns\ValidatesPrioritySurcharges;
use App\Support\BranchReceiptSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateBranchRequest extends FormRequest
{
    use ValidatesPrioritySurcharges;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('branch')) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $branch = $this->route('branch');

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique(Branch::class, 'code')->ignore($branch instanceof Branch ? $branch->id : null),
            ],
            'address' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
            'reseller_discount_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'min_dp_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'settings' => ['nullable', 'array:reseller_discount_percent'],
            'settings.reseller_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            ...BranchReceiptSettings::rules(),
            ...$this->prioritySurchargeRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return BranchReceiptSettings::messages();
    }
}
