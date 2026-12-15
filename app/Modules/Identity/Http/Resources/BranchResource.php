<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Resources;

use App\Models\Branch;
use App\Models\User;
use App\Support\BranchReceiptSettings;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Branch */
final class BranchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'address' => $this->address,
            'phone' => $this->phone,
            'is_active' => $this->is_active,
        ];

        $actor = $request->user();

        if ($actor instanceof User && $actor->role === 'production') {
            return $data;
        }

        $data['settings'] = $this->settings;
        $data['receipt_settings'] = BranchReceiptSettings::present($this->settings);
        $data['reseller_discount_percent'] = Decimal::money($this->reseller_discount_percent);
        $data['min_dp_percent'] = Decimal::money($this->min_dp_percent);
        $data['priority_high_fee_type'] = $this->priority_high_fee_type;
        $data['priority_high_fee_value'] = Decimal::money($this->priority_high_fee_value);
        $data['priority_urgent_fee_type'] = $this->priority_urgent_fee_type;
        $data['priority_urgent_fee_value'] = Decimal::money($this->priority_urgent_fee_value);

        return $data;
    }
}
