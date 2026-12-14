<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\ProductCategory;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manageCategories', ProductCategory::class) === true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge(['name' => trim($name)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $normalized = mb_strtolower(trim($value));
                    $category = $this->route('category');
                    $ignoreId = $category instanceof ProductCategory ? $category->id : $category;

                    $query = ProductCategory::query()->whereRaw('LOWER(name) = ?', [$normalized]);

                    if (is_string($ignoreId) && $ignoreId !== '') {
                        $query->whereKeyNot($ignoreId);
                    }

                    if ($query->exists()) {
                        $fail('Nama kategori sudah digunakan.');
                    }
                },
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
