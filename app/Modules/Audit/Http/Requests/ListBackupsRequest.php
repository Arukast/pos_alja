<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Requests;

use App\Models\Backup;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ListBackupsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', Backup::class);
    }

    protected function prepareForValidation(): void
    {
        $isPinned = $this->input('is_pinned');

        if (! is_string($isPinned)) {
            return;
        }

        $normalized = strtolower(trim($isPinned));

        if ($normalized === 'true') {
            $this->merge(['is_pinned' => '1']);
        } elseif ($normalized === 'false') {
            $this->merge(['is_pinned' => '0']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:queued,running,success,partial,failed'],
            'trigger' => ['nullable', 'in:manual,scheduled'],
            'is_pinned' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
