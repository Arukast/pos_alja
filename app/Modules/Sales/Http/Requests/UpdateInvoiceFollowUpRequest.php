<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateInvoiceFollowUpRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice
            && $this->user()?->can('followUp', $invoice) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'follow_up' => ['required', 'boolean'],
            'follow_up_note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
