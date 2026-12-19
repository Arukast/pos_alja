<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\CashierShift;
use Illuminate\Foundation\Http\FormRequest;

final class CloseCashierShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        $shift = $this->route('shift');

        return $shift instanceof CashierShift
            && $this->user()?->can('close', $shift) === true;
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
            'counted_cash' => ['required', 'numeric', 'min:0', 'max:999999999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
