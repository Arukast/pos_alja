<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Expense;
use App\Support\ExpenseCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreExpenseRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        // UUIDs are case-insensitive; lowercase so the exists rule matches on SQLite too.
        if (is_string($this->input('branch_id'))) {
            $this->merge(['branch_id' => strtolower($this->input('branch_id'))]);
        }
    }

    public function authorize(): bool
    {
        $actor = $this->user();

        if ($actor?->can('create', Expense::class) !== true) {
            return false;
        }

        $branchId = $this->input('branch_id');

        if ($actor->role !== 'owner'
            && $branchId !== null
            && $branchId !== ''
            && strtolower((string) $branchId) !== strtolower((string) $actor->branch_id)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $actor = $this->user();
        $isOwner = $actor?->role === 'owner';
        $isManager = $actor?->role === 'manager';

        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'type' => ['required', 'string', 'in:laba,modal'],
            'incurred_at' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
            'category' => $isOwner || $isManager
                ? ['nullable', 'string', Rule::in(ExpenseCategory::VALUES)]
                : ['required', 'string', Rule::in([ExpenseCategory::PETTY_CASH])],
            'branch_id' => [
                $isOwner ? 'required' : 'nullable',
                'uuid',
                Rule::exists('branches', 'id')->whereNull('deleted_at'),
            ],
        ];
    }
}
