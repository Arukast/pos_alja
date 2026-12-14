<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Material;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CopyMaterialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('copy', Material::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', 'uuid', Rule::exists('branches', 'id')->whereNull('deleted_at')],
            'source_branch_id' => ['required', 'uuid', Rule::exists('branches', 'id')->whereNull('deleted_at'), 'different:branch_id'],
        ];
    }
}
