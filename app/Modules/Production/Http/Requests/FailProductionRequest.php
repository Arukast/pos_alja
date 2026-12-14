<?php

declare(strict_types=1);

namespace App\Modules\Production\Http\Requests;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

final class FailProductionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && $this->user()?->can('fail', $order) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:3', 'max:255'],
            'waste_mode' => ['sometimes', 'string', 'in:none,full,partial'],
            'waste_items' => ['nullable', 'array', 'required_if:waste_mode,partial'],
            'waste_items.*.material_id' => ['required', 'uuid', 'distinct', 'exists:materials,id'],
            'waste_items.*.quantity' => ['required', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'designer_id' => ['nullable', 'uuid', 'exists:users,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'waste_items.required_if' => 'Daftar bahan rusak wajib diisi untuk mode sebagian.',
            'waste_items.*.material_id.distinct' => 'Bahan yang sama tidak boleh dipilih dua kali.',
        ];
    }
}
