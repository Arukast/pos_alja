<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Expense;
use Illuminate\Foundation\Http\FormRequest;

final class VoidExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $expense = $this->route('expense');

        return $expense instanceof Expense
            && $this->user()?->can('void', $expense) === true;
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');

        if (is_string($reason)) {
            $this->merge(['reason' => trim($reason)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }
}
