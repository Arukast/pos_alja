<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Resources;

use App\Models\Material;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Support\WasteCost;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WastedMaterial */
final class WasteReportItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WastedMaterial $waste */
        $waste = $this->resource;
        $material = $waste->material;

        return [
            'id' => $waste->id,
            'logged_at' => Carbon::parse((string) $waste->logged_at)->toIso8601String(),
            'branch_name' => $waste->branch?->name,
            'material' => $material instanceof Material ? [
                'id' => $material->id,
                'name' => $material->name,
                'unit' => $material->unit,
            ] : null,
            'order_id' => $waste->order_id,
            'invoice_number' => $waste->order?->invoice?->invoice_number,
            'quantity' => (string) $waste->quantity,
            'unit_cost' => Decimal::money(WasteCost::unitCost($waste)),
            'wasted_cost' => Decimal::money(WasteCost::for($waste)),
            'operator_name' => $waste->operator?->name,
            'designer_name' => $waste->designer?->name,
            'dimensions' => $waste->dimensions,
            'notes' => $waste->notes,
        ];
    }
}
