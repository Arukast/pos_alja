<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AssignOutsourceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && $this->user()?->can('manageOutsource', $order) === true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['vendor_name', 'notes'] as $key) {
            $value = $this->input($key);

            if (is_string($value)) {
                $this->merge([$key => trim($value)]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => [
                'bail',
                'nullable',
                'uuid',
                Rule::exists('suppliers', 'id')
                    ->where('deleted_at', null)
                    ->where('is_active', true),
            ],
            'vendor_name' => ['required_without:supplier_id', 'nullable', 'string', 'max:255'],
            'outsource_cost' => ['bail', 'required', 'numeric', 'min:0', 'max:9999999999.99'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
