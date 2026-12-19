<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\Branch;
use App\Models\Purchase;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ListPurchasesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof User
            && Gate::forUser($actor)->allows('viewAny', Purchase::class);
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

                    if (! $actor instanceof User || ! is_string($value) || $value === '') {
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
            'supplier_id' => ['bail', 'nullable', 'uuid'],
            'material_id' => ['bail', 'nullable', 'uuid'],
            'payment_method' => ['nullable', 'string', Rule::in(['Cash', 'Transfer', 'QRIS', 'Tempo'])],
            'payment_status' => ['nullable', 'string', Rule::in(['paid', 'partial', 'unpaid', 'overdue'])],
            'status' => ['nullable', 'string', Rule::in(['active', 'voided'])],
            'from' => ['nullable', 'date'],
            'to' => $this->filled('from')
                ? ['nullable', 'date', 'after_or_equal:from']
                : ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', 'string', 'max:50'],
            'direction' => ['nullable', 'in:asc,desc'],
        ];
    }
}
