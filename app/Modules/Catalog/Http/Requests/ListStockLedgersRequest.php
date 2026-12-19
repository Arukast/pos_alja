<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Models\Branch;
use App\Models\StockLedger;
use App\Models\User;
use App\Services\InventoryService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ListStockLedgersRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof User
            && Gate::forUser($actor)->allows('viewStockLedgers', StockLedger::class);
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

                    if ($actor->role === 'owner') {
                        if ($value === 'all') {
                            return;
                        }

                        if (! Str::isUuid($value)
                            || ! Branch::query()->whereNull('deleted_at')->whereKey($value)->exists()) {
                            $fail('Cabang tidak valid.');
                        }

                        return;
                    }

                    if ($value !== 'all' && ! Str::isUuid($value)) {
                        $fail('Cabang tidak valid.');
                    }
                },
            ],
            'material_id' => ['bail', 'nullable', 'uuid'],
            'type' => ['nullable', 'string', Rule::in(InventoryService::MOVEMENT_TYPES)],
            'from' => ['nullable', 'date'],
            'to' => $this->filled('from')
                ? ['nullable', 'date', 'after_or_equal:from']
                : ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', 'string', 'max:50'],
            'direction' => ['nullable', 'in:asc,desc'],
        ];
    }
}
