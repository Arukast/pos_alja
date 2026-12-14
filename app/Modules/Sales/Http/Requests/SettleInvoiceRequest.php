<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Invoice;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class SettleInvoiceRequest extends FormRequest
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
            'discount' => ['sometimes', 'numeric', function (string $attribute, mixed $value, Closure $fail): void {
                if (round((float) $value, 2) !== 0.0) {
                    $fail('Diskon manual hanya dapat diberikan oleh pemilik atau manajer.');
                }
            }],
            'payment_method' => ['required', 'string', 'in:Cash,Transfer,QRIS'],
            'cash_received' => ['required', 'numeric', 'min:0'],
        ];
    }
}
