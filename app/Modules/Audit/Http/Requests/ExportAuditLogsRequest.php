<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Requests;

use App\Models\ActivityLog;
use App\Rules\BranchFilter;
use Illuminate\Support\Facades\Gate;

final class ExportAuditLogsRequest extends ListAuditLogsRequest
{
    public function authorize(): bool
    {
        return Gate::allows('export', ActivityLog::class)
            && BranchFilter::allowsRequest($this->user(), $this->input('branch_id'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'format' => ['required', 'in:xlsx,csv'],
        ]);
    }
}
