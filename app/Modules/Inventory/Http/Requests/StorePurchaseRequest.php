<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\Purchase;
use App\Support\PurchaseUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Purchase::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'branch_id' => ['bail', 'nullable', 'uuid', Rule::exists('branches', 'id')->whereNull('deleted_at')],
            'purchased_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'supplier_id' => [
                'bail',
                'nullable',
                'uuid',
                Rule::exists('suppliers', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
            'invoice_number' => ['nullable', 'string', 'max:100'],
            'payment_method' => ['sometimes', 'string', Rule::in(['Cash', 'Transfer', 'QRIS', 'Tempo'])],
            'due_date' => $this->filled('purchased_at')
                ? ['nullable', 'date', 'after_or_equal:purchased_at']
                : ['nullable', 'date', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.material_id' => [
                'bail',
                'required',
                'uuid',
                Rule::exists('materials', 'id')->whereNull('deleted_at')->where('is_active', true),
            ],
        ];

        $items = $this->input('items');

        if (! is_array($items)) {
            return $rules;
        }

        foreach ($items as $index => $item) {
            $item = is_array($item) ? $item : [];
            $prefix = "items.{$index}";

            if (self::usesPurchaseUnitMode($item)) {
                $rules["{$prefix}.purchase_unit"] = ['required', 'string', Rule::in(PurchaseUnit::VALUES)];
                $rules["{$prefix}.purchase_quantity"] = [
                    'required',
                    'decimal:0,2',
                    'regex:/^\d+(\.\d{1,2})?$/',
                    'min:0.01',
                    'max:999999.99',
                ];
                $rules["{$prefix}.purchase_unit_cost"] = [
                    'required',
                    'decimal:0,2',
                    'regex:/^\d+(\.\d{1,2})?$/',
                    'min:0',
                    'max:9999999.99',
                ];
                $rules["{$prefix}.conversion_factor"] = [
                    'sometimes',
                    'nullable',
                    'numeric',
                    'gt:0',
                    'max:99999999.9999',
                ];
            } else {
                $rules["{$prefix}.quantity"] = [
                    'required',
                    'decimal:0,2',
                    'regex:/^\d+(\.\d{1,2})?$/',
                    'min:0.01',
                    'max:999999.99',
                ];
                $rules["{$prefix}.unit_cost"] = [
                    'required',
                    'decimal:0,2',
                    'regex:/^\d+(\.\d{1,2})?$/',
                    'min:0',
                    'max:9999999.99',
                ];
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function usesPurchaseUnitMode(array $item): bool
    {
        foreach (['purchase_unit', 'purchase_quantity', 'purchase_unit_cost'] as $field) {
            if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                return true;
            }
        }

        return false;
    }
}
