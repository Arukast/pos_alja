<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Resources;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Attribute */
final class AttributeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'type_name' => $this->typeInfo instanceof AttributeType
                ? $this->typeInfo->name
                : $this->type,
            'material_id' => $this->material_id,
            'pricing_unit' => $this->pricing_unit,
            'is_active' => (bool) $this->is_active,
            'branch_id' => $this->branch_id,
            'branch' => $this->branch ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null,
        ];

        $actor = $request->user();

        if (! ($actor instanceof User && $actor->role === 'production')) {
            $data['price'] = Decimal::money($this->price);
        }

        if ($actor instanceof User && in_array($actor->role, ['owner', 'manager'], true)) {
            $data['cost'] = Decimal::money($this->cost);
            $data['material_usage_per_unit'] = $this->material_usage_per_unit === null
                ? null
                : (string) $this->material_usage_per_unit;
        }

        return $data;
    }
}
