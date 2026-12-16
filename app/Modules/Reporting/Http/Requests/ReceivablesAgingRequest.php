<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Requests;

use App\Rules\BranchFilter;
use Illuminate\Validation\Rule;

final class ReceivablesAgingRequest extends ReportFilterRequest
{
    public const BUCKETS = ['0_7', '8_30', '31_60', 'over_60'];

    public const SORT_COLUMNS = ['created_date', 'deadline', 'accounts_receivable', 'grand_total'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($this->user())],
            'bucket' => ['sometimes', 'nullable', 'string', Rule::in(self::BUCKETS)],
            'overdue_only' => ['sometimes', 'nullable', 'boolean'],
            'customer_id' => ['bail', 'nullable', 'uuid'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['sometimes', 'nullable', 'string', Rule::in(self::SORT_COLUMNS)],
            'direction' => ['sometimes', 'nullable', 'in:asc,desc'],
        ];
    }

    public function bucket(): ?string
    {
        $bucket = $this->validated('bucket');

        return is_string($bucket) && $bucket !== '' ? $bucket : null;
    }

    public function overdueOnly(): bool
    {
        return $this->boolean('overdue_only');
    }

    public function customerId(): ?string
    {
        $customerId = $this->validated('customer_id');

        return is_string($customerId) && $customerId !== '' ? $customerId : null;
    }

    public function searchTerm(): ?string
    {
        $search = $this->validated('search');

        if (! is_string($search)) {
            return null;
        }

        $trimmed = trim($search);

        return $trimmed === '' ? null : $trimmed;
    }

    public function perPage(): int
    {
        $perPage = $this->validated('per_page');

        if (! is_numeric($perPage)) {
            return 20;
        }

        return max(1, min(100, (int) $perPage));
    }

    public function sortColumn(): string
    {
        $sort = $this->validated('sort');

        return is_string($sort) && in_array($sort, self::SORT_COLUMNS, true)
            ? $sort
            : 'created_date';
    }

    public function sortDirection(): string
    {
        $direction = $this->validated('direction');

        return $direction === 'desc' ? 'desc' : 'asc';
    }

    /**
     * @return array{bucket?: string, overdue_only?: bool, customer_id?: string, search?: string}
     */
    public function filters(): array
    {
        $filters = [];
        $bucket = $this->bucket();

        if ($bucket !== null) {
            $filters['bucket'] = $bucket;
        }

        if ($this->overdueOnly()) {
            $filters['overdue_only'] = true;
        }

        $customerId = $this->customerId();

        if ($customerId !== null) {
            $filters['customer_id'] = $customerId;
        }

        $search = $this->searchTerm();

        if ($search !== null) {
            $filters['search'] = $search;
        }

        return $filters;
    }
}
