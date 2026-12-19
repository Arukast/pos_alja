<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\StockOpname;
use App\Models\User;
use App\Rules\BranchFilter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ListStockOpnamesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor instanceof User
            && Gate::forUser($actor)->allows('viewAny', StockOpname::class)
            && BranchFilter::allowsRequest($actor, $this->query('branch_id'));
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
        $actor = $this->user();

        return [
            'branch_id' => [
                'bail',
                'nullable',
                'string',
                new BranchFilter($actor instanceof User ? $actor : null),
            ],
            'status' => ['nullable', 'string', 'in:draft,finalized,cancelled'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', 'string', 'max:50'],
            'direction' => ['nullable', 'in:asc,desc'],
        ];
    }
}
