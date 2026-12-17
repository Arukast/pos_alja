<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Requests;

use App\Models\User;
use App\Rules\BranchFilter;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class LeaderboardRequest extends ReportFilterRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        if (! $actor instanceof User || ! Gate::forUser($actor)->allows('viewLeaderboard')) {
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
        $datesRequired = $this->query('period') === 'custom'
            || $this->filled('start_date')
            || $this->filled('end_date');

        return [
            'period' => ['sometimes', 'string', Rule::in(['daily', 'weekly', 'monthly', 'custom'])],
            'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($this->user())],
            'start_date' => [$datesRequired ? 'required' : 'nullable', 'date'],
            'end_date' => [$datesRequired ? 'required' : 'nullable', 'date', 'after_or_equal:start_date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array{page: int, per_page: int}
     */
    public function pagination(): array
    {
        $page = $this->validated('page');
        $perPage = $this->validated('per_page');

        return [
            'page' => is_numeric($page) ? max(1, (int) $page) : 1,
            'per_page' => is_numeric($perPage) ? min(100, max(1, (int) $perPage)) : 20,
        ];
    }

    public function period(): string
    {
        $period = $this->validated('period');

        return is_string($period) ? $period : 'monthly';
    }
}
