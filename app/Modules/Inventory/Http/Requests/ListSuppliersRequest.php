<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\Branch;
use App\Models\Supplier;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class ListSuppliersRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof User
            && Gate::forUser($actor)->allows('viewAny', Supplier::class);
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('per_page')) {
            $this->merge(['per_page' => 20]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => [
                'bail',
                'nullable',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $actor = $this->user();

                    if (! $actor instanceof User
                        || $actor->role !== 'owner'
                        || ! is_string($value)
                        || $value === '') {
                        return;
                    }

                    if ($value === 'all') {
                        return;
                    }

                    if (! Str::isUuid($value)
                        || ! Branch::query()->whereNull('deleted_at')->whereKey($value)->exists()) {
                        $fail('Cabang tidak valid.');
                    }
                },
            ],
            'search' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', 'string', 'max:50'],
            'direction' => ['nullable', 'in:asc,desc'],
        ];
    }
}
