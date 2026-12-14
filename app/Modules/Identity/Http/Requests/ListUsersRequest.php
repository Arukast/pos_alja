<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use App\Models\User;
use App\Rules\BranchFilter;
use Illuminate\Foundation\Http\FormRequest;

final class ListUsersRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            return false;
        }

        return $actor->can('viewAny', User::class) === true
            && BranchFilter::allowsRequest($actor, $this->input('branch_id'));
    }

    protected function prepareForValidation(): void
    {
        $isActive = $this->input('is_active');

        if (! is_string($isActive)) {
            return;
        }

        $normalized = strtolower(trim($isActive));

        if ($normalized === 'true') {
            $this->merge(['is_active' => '1']);
        } elseif ($normalized === 'false') {
            $this->merge(['is_active' => '0']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $actor = $this->user();
        $branchFilterActor = $actor instanceof User ? $actor : null;

        return [
            'search' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'in:owner,manager,cashier,designer,production'],
            'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($branchFilterActor)],
            'is_active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'include_deleted' => ['nullable', 'boolean'],
        ];
    }
}
