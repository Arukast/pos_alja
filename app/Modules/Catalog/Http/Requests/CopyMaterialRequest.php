<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Material;
use Illuminate\Foundation\Http\FormRequest;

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
            'branch_id' => ['required', 'uuid', 'exists:branches,id'],
            'source_branch_id' => ['required', 'uuid', 'exists:branches,id', 'different:branch_id'],
        ];
    }
}
