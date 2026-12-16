<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Requests;

use App\Models\CashierShift;
use Illuminate\Foundation\Http\FormRequest;

final class OpenCashierShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('open', CashierShift::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'opening_cash' => ['required', 'numeric', 'min:0', 'max:999999999999.99'],
        ];
    }
}
