<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

final class ReceiveOutsourceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && $this->user()?->can('manageOutsource', $order) === true;
    }

    protected function prepareForValidation(): void
    {
        $notes = $this->input('notes');

        if (is_string($notes)) {
            $this->merge(['notes' => trim($notes)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'actual_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
