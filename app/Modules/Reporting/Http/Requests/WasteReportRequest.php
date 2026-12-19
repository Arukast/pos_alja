<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Requests;

use Illuminate\Validation\Rule;

final class WasteReportRequest extends ReportFilterRequest
{
    public const SORT_COLUMNS = ['logged_at', 'quantity'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'material_id' => ['bail', 'nullable', 'uuid'],
            'designer_id' => ['bail', 'nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', 'string', Rule::in(self::SORT_COLUMNS)],
            'direction' => ['nullable', 'in:asc,desc'],
        ]);
    }

    /**
     * @return array{material_id?: string, designer_id?: string, search?: string}
     */
    public function wasteFilters(): array
    {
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
            : 'logged_at';
    }

    public function sortDirection(): string
    {
        $direction = $this->validated('direction');

        return is_string($direction) && in_array($direction, ['asc', 'desc'], true)
            ? $direction
            : 'desc';
    }
}
