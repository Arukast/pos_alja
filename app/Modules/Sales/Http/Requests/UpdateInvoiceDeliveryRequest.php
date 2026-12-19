<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateInvoiceDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice
            && $this->user()?->can('updateDelivery', $invoice) === true;
    }

    protected function prepareForValidation(): void
    {
        $input = $this->all();
        $normalized = [];

        foreach (['delivery_address', 'delivery_courier', 'delivery_tracking_number'] as $field) {
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $value = $input[$field];

            if ($value === null) {
                $normalized[$field] = null;

                continue;
            }

            if (is_string($value)) {
                $trimmed = trim($value);
                $normalized[$field] = $trimmed === '' ? null : $trimmed;
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'delivery_method' => ['sometimes', 'string', Rule::in(['pickup', 'delivery'])],
            'delivery_address' => ['nullable', 'string', 'max:500'],
            'delivery_courier' => ['nullable', 'string', 'max:100'],
            'delivery_tracking_number' => ['nullable', 'string', 'max:100'],
        ];
    }
}
