<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use App\Models\Branch;
use App\Models\User;
use App\Modules\Identity\Http\Requests\Concerns\ValidatesPrioritySurcharges;
use App\Support\BranchReceiptSettings;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateOwnBranchSettingsRequest extends FormRequest
{
    use ValidatesPrioritySurcharges;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->role === 'manager' && $user->branch_id !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'address' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:50'],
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

    /**
     * No branch route parameter here; the manager's own branch seeds the stored pair.
     */
    protected function prioritySurchargeBranch(): ?Branch
    {
        $user = $this->user();

        return $user instanceof User && $user->branch_id !== null
            ? Branch::query()->find($user->branch_id)
            : null;
    }
}
