<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Attribute;
use App\Rules\BranchFilter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListAttributesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAttributes', Attribute::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', 'string', 'max:100', Rule::exists('attribute_types', 'slug')],
            'is_active' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', new BranchFilter($this->user())],
            'sort' => ['nullable', 'string'],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'direction.in' => 'Invalid sort direction.',
        ];
    }
}
