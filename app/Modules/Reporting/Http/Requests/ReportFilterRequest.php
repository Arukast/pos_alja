<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Requests;

use App\Models\User;
use App\Rules\BranchFilter;
use App\Support\ExpenseCategory;
use App\Support\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ReportFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        if (! $actor instanceof User || ! Gate::forUser($actor)->allows('viewFinancialReports')) {
            return false;
        }

        if ($actor->role !== 'owner' && $actor->branch_id === null) {
            return false;
        }

        if ($this->filled('branch_id')) {
            return BranchFilter::allowsRequest($actor, $this->query('branch_id'));
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $period = $this->query('period');
        $usesPreset = is_string($period) && in_array($period, ['daily', 'weekly', 'monthly'], true);

        return [
            'period' => ['sometimes', 'string', Rule::in(['daily', 'weekly', 'monthly', 'custom'])],
            'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($this->user())],
            'start_date' => [$usesPreset ? 'nullable' : 'required', 'date'],
            'end_date' => [$usesPreset ? 'nullable' : 'required', 'date', 'after_or_equal:start_date'],
            'category' => ['sometimes', 'nullable', 'string', Rule::in(ExpenseCategory::VALUES)],
            'payment_method' => ['sometimes', 'nullable', 'string', Rule::in(PaymentMethod::VALUES)],
        ];
    }

    /**
     * Shared section pagination rules for one report endpoint. Only the
     * given sections' params are validated for that endpoint.
     *
     * @param  array<int, string>  $sections
     * @return array<string, array<int, string>>
     */
    protected function sectionRules(array $sections): array
    {
        $rules = [];

        foreach ($sections as $section) {
            $rules[$section.'_page'] = ['nullable', 'integer', 'min:1'];
            $rules[$section.'_per_page'] = ['nullable', 'integer', 'min:1', 'max:100'];
        }

        return $rules;
    }

    /**
     * @return array{page: int, per_page: int}
     */
    public function sectionPagination(string $section): array
    {
        $page = $this->validated($section.'_page');
        $perPage = $this->validated($section.'_per_page');

        return [
            'page' => is_numeric($page) ? max(1, (int) $page) : 1,
            'per_page' => is_numeric($perPage) ? min(100, max(1, (int) $perPage)) : 20,
        ];
    }

    /**
     * @return array{category?: string, payment_method?: string}
     */
    public function expenseFilters(): array
    {
        $filters = [];
        $category = $this->validated('category');
        $paymentMethod = $this->validated('payment_method');

        if (is_string($category) && $category !== '') {
            $filters['category'] = $category;
        }

        if (is_string($paymentMethod) && $paymentMethod !== '') {
            $filters['payment_method'] = $paymentMethod;
        }

        return $filters;
    }

    public function period(): string
    {
        $period = $this->validated('period');

        return is_string($period) ? $period : 'custom';
    }

    public function resolvedBranchId(): string
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            return 'all';
        }

        if ($actor->role !== 'owner') {
            return (string) $actor->branch_id;
        }

        $branchId = $this->validated('branch_id');

        return is_string($branchId) && $branchId !== '' ? $branchId : 'all';
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function dateRange(): array
    {
        $startDate = $this->validated('start_date');
        $endDate = $this->validated('end_date');

        if (is_string($startDate) && $startDate !== '' && is_string($endDate) && $endDate !== '') {
            return [$startDate, $endDate];
        }

        return match ($this->period()) {
            'weekly' => [
                now()->startOfWeek()->toDateString(),
                now()->endOfWeek()->toDateString(),
            ],
            'monthly' => [
                now()->startOfMonth()->toDateString(),
                now()->endOfMonth()->toDateString(),
            ],
            default => [
                now()->toDateString(),
                now()->toDateString(),
            ],
        };
    }
}
