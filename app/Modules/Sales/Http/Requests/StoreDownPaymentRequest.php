<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreDownPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice
            && $this->user()?->can('pay', $invoice) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'string', 'in:Cash,Transfer,QRIS'],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('payment_method') !== 'Cash') {
                return;
            }

            $amount = $this->input('amount');
            $cashReceived = $this->input('cash_received');

            if (! is_numeric($amount) || ! is_numeric($cashReceived)) {
                return;
            }

            if (round((float) $cashReceived, 2) < round((float) $amount, 2)) {
                $validator->errors()->add('cash_received', 'Uang diterima kurang dari jumlah pembayaran.');
            }
        });
    }
}
