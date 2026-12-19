<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Resources;

use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Supplier */
final class SupplierResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $outstandingPayable = $this->resource->getAttribute('outstanding_payable');
        $purchaseCount = $this->resource->getAttribute('purchase_count');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'payment_terms_days' => (int) $this->payment_terms_days,
            'notes' => $this->notes,
            'is_active' => (bool) $this->is_active,
            'outstanding_payable' => is_string($outstandingPayable) ? $outstandingPayable : '0.00',
            'purchase_count' => is_numeric($purchaseCount) ? (int) $purchaseCount : 0,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
