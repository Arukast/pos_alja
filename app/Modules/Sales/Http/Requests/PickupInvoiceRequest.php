<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;

final class PickupInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice
            && $this->user()?->can('pickup', $invoice) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'pickup_date' => ['nullable', 'date', 'before_or_equal:now'],
            'order_ids' => ['sometimes', 'array', 'min:1'],
            'order_ids.*' => ['bail', 'required', 'uuid', 'distinct'],
        ];
    }
}
