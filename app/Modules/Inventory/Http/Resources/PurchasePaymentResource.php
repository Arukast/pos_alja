<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Resources;

use App\Models\PurchasePayment;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PurchasePayment */
final class PurchasePaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'purchase_id' => $this->purchase_id,
            'amount' => Decimal::money($this->amount),
            'payment_method' => $this->payment_method,
            'paid_at' => $this->paid_at->toDateString(),
            'reference_number' => $this->reference_number,
            'notes' => $this->notes,
            'user' => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ] : null,
            'created_at' => $this->created_at,
        ];
    }
}
