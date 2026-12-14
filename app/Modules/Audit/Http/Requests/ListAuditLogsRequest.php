<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Requests;

use App\Models\ActivityLog;
use App\Rules\BranchFilter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ListAuditLogsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', ActivityLog::class)
            && BranchFilter::allowsRequest($this->user(), $this->input('branch_id'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($this->user())],
            'from' => ['nullable', 'date'],
            'to' => $this->filled('from')
                ? ['nullable', 'date', 'after_or_equal:from']
                : ['nullable', 'date'],
            'action' => ['nullable', 'string', 'max:64'],
            'role' => ['nullable', 'in:owner,manager,cashier,designer,production,system'],
            'user_id' => ['nullable', 'uuid'],
            'model_type' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
