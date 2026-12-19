<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class StoreStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        if (! $actor instanceof User
            || ! Gate::forUser($actor)->allows('create', StockTransfer::class)) {
            return false;
        }

        if ($actor->role === 'manager') {
            $sourceBranchId = $this->input('source_branch_id');

            if ($sourceBranchId !== null
                && $sourceBranchId !== ''
                && $sourceBranchId !== $actor->branch_id) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source_branch_id' => [
                'bail',
                'required',
                'uuid',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'destination_branch_id' => [
                'bail',
                'required',
                'uuid',
                'different:source_branch_id',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.material_id' => [
                'bail',
                'required',
                'uuid',
                'distinct',
                Rule::exists('materials', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999.99'],
        ];
    }
}
