<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Requests;

use App\Rules\BranchFilter;
use Illuminate\Validation\Rule;

final class ExportReportRequest extends ReportFilterRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'type' => $this->route('type'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $typeRules = [
            'type' => [
                'required',
                'string',
                Rule::in(['gross-revenue', 'base-cost', 'net-profit', 'expenses', 'cashflow', 'receivables-aging', 'waste']),
            ],
            'format' => ['required', 'string', Rule::in(['xlsx', 'pdf'])],
        ];

        if ($this->input('type') === 'receivables-aging') {
            return array_merge($typeRules, [
                'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($this->user())],
                'bucket' => ['sometimes', 'nullable', 'string', Rule::in(ReceivablesAgingRequest::BUCKETS)],
                'overdue_only' => ['sometimes', 'nullable', 'boolean'],
                'customer_id' => ['bail', 'nullable', 'uuid'],
                'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            ]);
        }

        if ($this->input('type') === 'waste') {
            return array_merge(parent::rules(), $typeRules, [
                'material_id' => ['bail', 'nullable', 'uuid'],
                'designer_id' => ['bail', 'nullable', 'uuid'],
                'search' => ['nullable', 'string', 'max:255'],
            ]);
        }

        return array_merge(parent::rules(), $typeRules);
    }

    public function reportType(): string
    {
        $type = $this->validated('type');

        return is_string($type) ? $type : 'gross-revenue';
    }

    public function exportFormat(): string
    {
        $format = $this->validated('format');

        return is_string($format) ? $format : 'xlsx';
    }

    /**
     * @return array{category?: string, payment_method?: string}|array{bucket?: string, overdue_only?: bool, customer_id?: string, search?: string}|array{material_id?: string, designer_id?: string, search?: string}
     */
    public function reportFilters(): array
    {
        $type = $this->reportType();

        if ($type === 'expenses') {
            return $this->expenseFilters();
        }

        if ($type === 'waste') {
            $filters = [];
            $materialId = $this->validated('material_id');
            $designerId = $this->validated('designer_id');
            $search = $this->validated('search');

            if (is_string($materialId) && $materialId !== '') {
                $filters['material_id'] = $materialId;
            }

            if (is_string($designerId) && $designerId !== '') {
                $filters['designer_id'] = $designerId;
            }

            if (is_string($search)) {
                $trimmed = trim($search);

                if ($trimmed !== '') {
                    $filters['search'] = $trimmed;
                }
            }

            return $filters;
        }

        if ($type === 'receivables-aging') {
            $filters = [];
            $bucket = $this->validated('bucket');

            if (is_string($bucket) && $bucket !== '') {
                $filters['bucket'] = $bucket;
            }

            if ($this->boolean('overdue_only')) {
                $filters['overdue_only'] = true;
            }

            $customerId = $this->validated('customer_id');

            if (is_string($customerId) && $customerId !== '') {
                $filters['customer_id'] = $customerId;
            }

            $search = $this->validated('search');

            if (is_string($search)) {
                $trimmed = trim($search);

                if ($trimmed !== '') {
                    $filters['search'] = $trimmed;
                }
            }

            return $filters;
        }

        return [];
    }
}
