<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;

final class CancelInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice
            && $this->user()?->can('cancel', $invoice) === true;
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
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'fault' => ['nullable', 'string', 'in:customer_fault,shop_fault'],
            'refund_method' => ['nullable', 'string', 'in:Cash,Transfer,QRIS'],
            'refund_amount' => ['nullable', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'refund_notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'refund_amount.gt' => 'Jumlah pengembalian tidak boleh melebihi total pembayaran.',
        ];
    }
}
