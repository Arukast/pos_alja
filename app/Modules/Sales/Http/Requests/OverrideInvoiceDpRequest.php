<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class OverrideInvoiceDpRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice
            && $this->user()?->can('overrideDp', $invoice) === true;
    }

    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');

        if (is_string($reason)) {
            $this->merge(['reason' => trim($reason)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'min_dp_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'reason' => [
                'nullable',
                'string',
                'min:3',
                'max:255',
                Rule::requiredIf(fn (): bool => $this->input('min_dp_percent') !== null),
            ],
        ];
    }
}
