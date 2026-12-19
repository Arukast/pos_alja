<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Resources;

use App\Models\Expense;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin Expense */
final class ExpenseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null,
            'incurred_at' => Carbon::parse($this->incurred_at)->toDateString(),
            'amount' => Decimal::money($this->amount),
            'description' => $this->description,
            'cashier_name' => $this->cashier_name,
            'category' => $this->category,
            'payment_method' => $this->payment_method,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'voided_by' => $this->voidedByUser ? [
                'id' => $this->voidedByUser->id,
                'name' => $this->voidedByUser->name,
            ] : null,
            'void_reason' => $this->void_reason,
        ];
    }
}
