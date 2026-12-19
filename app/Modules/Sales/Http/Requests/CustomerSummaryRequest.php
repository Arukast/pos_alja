<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Customer;
use App\Models\User;
use App\Rules\BranchFilter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class CustomerSummaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        if (! $actor instanceof User) {
            return false;
        }

        if (! Gate::allows('viewAny', Customer::class)) {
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
        return [
            'branch_id' => ['sometimes', 'nullable', 'string', new BranchFilter($this->user())],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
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

    public function page(): int
    {
        $page = $this->validated('page');

        return is_numeric($page) ? max(1, (int) $page) : 1;
    }
}
