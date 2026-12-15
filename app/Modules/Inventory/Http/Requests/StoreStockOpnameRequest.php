<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\StockOpname;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class StoreStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        if (! $actor instanceof User
            || ! Gate::forUser($actor)->allows('create', StockOpname::class)) {
            return false;
        }

        if ($actor->role === 'manager') {
            $branchId = $this->input('branch_id');

            if ($branchId !== null
                && $branchId !== ''
                && $branchId !== $actor->branch_id) {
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
        $actor = $this->user();
        $owner = $actor instanceof User && $actor->role === 'owner';

        return [
            'branch_id' => [
                'bail',
                $owner ? 'required' : 'nullable',
                'uuid',
                Rule::exists('branches', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'category_id' => [
                'bail',
                'nullable',
                'uuid',
                Rule::exists('product_categories', 'id'),
            ],
            'material_ids' => ['nullable', 'array', 'min:1'],
            'material_ids.*' => [
                'bail',
                'required',
                'uuid',
                'distinct',
                Rule::exists('materials', 'id')->whereNull('deleted_at'),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
