<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\Purchase;
use App\Support\Decimal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePurchasePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $purchase = $this->route('purchase');

        return $purchase instanceof Purchase
            && $this->user()?->can('pay', $purchase) === true;
    }

    protected function prepareForValidation(): void
    {
        $amount = $this->input('amount');

        if (is_numeric($amount)) {
            $this->merge(['amount' => Decimal::money($amount)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999.99'],
            'payment_method' => ['required', 'string', Rule::in(['Cash', 'Transfer', 'QRIS'])],
            'paid_at' => ['nullable', 'date', 'before_or_equal:today'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
