<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Expense;
use App\Models\User;
use App\Rules\BranchFilter;
use App\Support\ExpenseCategory;
use App\Support\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListExpensesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            return false;
        }

        return $actor->can('viewAny', Expense::class) === true
            && BranchFilter::allowsRequest($actor, $this->input('branch_id'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date'],
            'to' => $this->filled('from')
                ? ['nullable', 'date', 'after_or_equal:from']
                : ['nullable', 'date'],
            'branch_id' => ['nullable', new BranchFilter($this->user())],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', 'string', 'max:50'],
            'direction' => ['nullable', 'in:asc,desc'],
            'category' => ['nullable', 'string', Rule::in(ExpenseCategory::VALUES)],
            'payment_method' => ['nullable', 'string', Rule::in(PaymentMethod::VALUES)],
        ];
    }
}
