<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Requests;

use App\Models\Purchase;
use Illuminate\Foundation\Http\FormRequest;

final class StorePurchaseReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        $purchase = $this->route('purchase');

        return $purchase instanceof Purchase
            && $this->user()?->can('returnItems', $purchase) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'returned_at' => ['nullable', 'date', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_item_id' => ['bail', 'required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
        ];
    }
}
