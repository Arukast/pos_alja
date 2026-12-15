<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Resources;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
final class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $materials = $this->relationLoaded('materials') ? $this->materials : collect();
        $attributeTypes = $this->relationLoaded('attributeTypes')
            ? $this->attributeTypes
            : collect();
        $compatibleAttributes = $this->relationLoaded('compatibleAttributes')
            ? $this->compatibleAttributes
            : collect();
        $bomItems = $this->relationLoaded('bomItems') ? $this->bomItems : collect();
        $variants = $this->relationLoaded('variants') ? $this->variants : collect();
        $user = $request->user();
        $role = $user instanceof User ? $user->role : null;
        $showComposedFields = in_array($role, ['owner', 'manager'], true);
        $showDesignerFields = in_array($role, ['owner', 'manager', 'designer'], true);

        $data = [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch?->name,
            'name' => $this->name,
            'sku' => $this->sku,
            'selling_unit' => $this->selling_unit,
            'is_active' => (bool) $this->is_active,
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'category' => $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'is_active' => (bool) $this->category->is_active,
            ] : null,
            'requires_material' => (bool) $this->requires_material,
            'requires_design' => (bool) $this->requires_design,
            'uses_attributes' => (bool) $this->uses_attributes,
            'estimated_lead_hours' => $this->estimated_lead_hours === null
                ? null
                : (int) $this->estimated_lead_hours,
            'fixed_roll_width' => self::formatFour($this->fixed_roll_width),
            'min_charge_unit' => self::formatFour($this->min_charge_unit),
            'min_charge_mode' => (string) ($this->min_charge_mode ?? 'total'),
            'supports_double_sided' => (bool) $this->supports_double_sided,
            'double_sided_price_multiplier' => self::formatFour($this->double_sided_price_multiplier ?? '1.0000')
                ?? '1.0000',
            'supports_pages' => (bool) $this->supports_pages,
            'default_pages' => (int) ($this->default_pages ?? 1),
            'pages_per_sheet' => (int) ($this->pages_per_sheet ?? 1),
            'attribute_type_ids' => $attributeTypes->pluck('id')->values()->all(),
            'attribute_types' => $attributeTypes->map(static fn (AttributeType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'slug' => $type->slug,
                'allow_multiple' => (bool) $type->allow_multiple,
                'is_required' => self::isRequiredType($type),
            ])->values()->all(),
            'attribute_ids' => $compatibleAttributes->pluck('id')->values()->all(),
            'compatible_attributes' => $compatibleAttributes->map(
                function (Attribute $attribute) use ($showComposedFields): array {
                    $unitOverride = $attribute->pivot->getAttribute('pricing_unit');
                    $usageOverride = $attribute->pivot->getAttribute('material_usage_per_unit');

                    $row = [
                        'id' => $attribute->id,
                        'name' => $attribute->name,
                        'type' => $attribute->type,
                        'type_name' => $attribute->typeInfo->name ?? $attribute->type,
                        'pricing_unit' => AttributeQuantities::effectiveUnit(
                            is_string($unitOverride) ? $unitOverride : null,
                            (string) $attribute->pricing_unit
                        ),
                    ];

                    if ($showComposedFields) {
                        $row['pricing_unit_override'] = is_string($unitOverride) ? $unitOverride : null;
                        $row['material_usage_per_unit_override'] = $usageOverride === null
                            ? null
                            : number_format((float) $usageOverride, 4, '.', '');
                    }

                    return $row;
                }
            )->values()->all(),
            'materials' => $materials->map(static fn (Material $material): array => [
                'id' => $material->id,
                'name' => $material->name,
                'yield_quantity' => number_format(
                    (float) ($material->pivot->getAttribute('yield_quantity') ?? 1),
                    4,
                    '.',
                    ''
                ),
            ])->values()->all(),
            'material_ids' => $materials->pluck('id')->values()->all(),
        ];

        if ($showComposedFields) {
            $data['material_yields'] = $this->materialYields;
            $data['attribute_overrides'] = $this->attributeOverrides;
            $data['required_attribute_type_ids'] = $attributeTypes
                ->filter(static fn (AttributeType $type): bool => self::isRequiredType($type))
                ->pluck('id')
                ->values()
                ->all();
            $data['bom_items'] = $bomItems->map(static fn (ProductBomItem $item): array => [
                'id' => $item->id,
                'material_id' => $item->material_id,
                'usage_per_unit' => number_format((float) $item->usage_per_unit, 4, '.', ''),
                'usage_basis' => $item->usage_basis,
                'include_price' => (bool) $item->include_price,
            ])->values()->all();
            $data['variants'] = $variants->map(static fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'name' => $variant->name,
                'sku' => $variant->sku,
                'price_delta' => Decimal::money($variant->price_delta),
                'cost_delta' => Decimal::money($variant->cost_delta),
                'material_id' => $variant->material_id,
                'sort_order' => (int) $variant->sort_order,
                'is_active' => (bool) $variant->is_active,
            ])->values()->all();
        }

        if ($role === 'designer') {
            $data['variants'] = $variants
                ->filter(static fn (ProductVariant $variant): bool => (bool) $variant->is_active)
                ->map(static fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'sku' => $variant->sku,
                    'price_delta' => Decimal::money($variant->price_delta),
                ])
                ->values()
                ->all();
        }

        if (in_array($role, ['owner', 'manager', 'cashier', 'designer'], true)) {
            $data['price'] = Decimal::money($this->price);
        }
        if (in_array($role, ['owner', 'manager'], true)) {
            $data['cost'] = Decimal::money($this->cost);
            $data['setup_cost'] = Decimal::money($this->setup_cost);
        }
        if ($showDesignerFields) {
            $data['min_charge_amount'] = Decimal::money($this->min_charge_amount);
            $data['setup_fee'] = Decimal::money($this->setup_fee);
            $tiers = $this->relationLoaded('quantityDiscounts') ? $this->quantityDiscounts : collect();
            $data['tiers'] = $tiers->map(static fn (ProductQuantityDiscount $tier): array => [
                'id' => $tier->id,
                'min_qty' => (int) $tier->min_qty,
                'discount_percent' => Decimal::money($tier->discount_percent),
                'tier_basis' => (string) ($tier->tier_basis ?? 'quantity'),
                'pricing_mode' => (string) ($tier->pricing_mode ?? 'percent_discount'),
                'unit_price' => $tier->unit_price === null ? null : Decimal::money($tier->unit_price),
            ])->values()->all();
        }

        return $data;
    }

    private static function isRequiredType(AttributeType $type): bool
    {
        $pivot = $type->getRelation('pivot');

        return $pivot instanceof Pivot && (bool) $pivot->getAttribute('is_required');
    }

    private static function formatFour(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return number_format((float) $value, 4, '.', '');
    }
}
