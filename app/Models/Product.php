<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Decimal;
use Illuminate\Database\Eloquent\Casts\Attribute as EloquentAttribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @property-read list<array{attribute_id: string, pricing_unit: string|null, material_usage_per_unit: numeric-string|null}> $attributeOverrides
 * @property-read list<array{material_id: string, yield_quantity: numeric-string}> $materialYields
 */
class Product extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'name',
        'sku',
        'selling_unit',
        'product_category_id',
        'price',
        'cost',
        'is_active',
        'requires_material',
        'requires_design',
        'uses_attributes',
        'estimated_lead_hours',
        'fixed_roll_width',
        'min_charge_unit',
        'min_charge_mode',
        'min_charge_amount',
        'setup_fee',
        'setup_cost',
        'supports_double_sided',
        'double_sided_price_multiplier',
        'supports_pages',
        'default_pages',
        'pages_per_sheet',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_active' => 'boolean',
        'requires_material' => 'boolean',
        'requires_design' => 'boolean',
        'uses_attributes' => 'boolean',
        'estimated_lead_hours' => 'integer',
        'fixed_roll_width' => 'decimal:4',
        'min_charge_unit' => 'decimal:4',
        'min_charge_amount' => 'decimal:2',
        'setup_fee' => 'decimal:2',
        'setup_cost' => 'decimal:2',
        'supports_double_sided' => 'boolean',
        'double_sided_price_multiplier' => 'decimal:4',
        'supports_pages' => 'boolean',
        'default_pages' => 'integer',
        'pages_per_sheet' => 'integer',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<ProductCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    /**
     * @return BelongsToMany<Material, $this>
     */
    public function materials(): BelongsToMany
    {
        return $this->belongsToMany(Material::class, 'material_product', 'product_id', 'material_id')
            ->withPivot('yield_quantity')
            ->withTimestamps()
            ->orderBy('materials.name');
    }

    /**
     * @return BelongsToMany<AttributeType, $this>
     */
    public function attributeTypes(): BelongsToMany
    {
        return $this->belongsToMany(
            AttributeType::class,
            'attribute_type_product',
            'product_id',
            'attribute_type_id',
        )->withPivot('is_required')->withTimestamps()->orderBy('attribute_types.name');
    }

    /**
     * @return HasMany<ProductBomItem, $this>
     */
    public function bomItems(): HasMany
    {
        return $this->hasMany(ProductBomItem::class)->orderBy('material_id');
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    /**
     * @return BelongsToMany<Attribute, $this>
     */
    public function compatibleAttributes(): BelongsToMany
    {
        return $this->belongsToMany(
            Attribute::class,
            'attribute_product',
            'product_id',
            'attribute_id',
        )->withPivot(['pricing_unit', 'material_usage_per_unit'])
            ->whereExists(static function (QueryBuilder $query): void {
                $query->select('products.id')
                    ->from('products')
                    ->whereColumn('products.id', 'attribute_product.product_id')
                    ->whereColumn('products.branch_id', 'attributes.branch_id');
            })
            ->withTimestamps()
            ->orderBy('attributes.name');
    }

    /**
     * @return EloquentAttribute<list<array{attribute_id: string, pricing_unit: string|null, material_usage_per_unit: numeric-string|null}>, never>
     */
    public function attributeOverrides(): EloquentAttribute
    {
        return EloquentAttribute::get(function (): array {
            if (! $this->relationLoaded('compatibleAttributes')) {
                $this->load('compatibleAttributes');
            }

            $overrides = [];
            foreach ($this->compatibleAttributes as $attribute) {
                $unit = $attribute->pivot->getAttribute('pricing_unit');
                $usage = $attribute->pivot->getAttribute('material_usage_per_unit');

                if ($unit === null && $usage === null) {
                    continue;
                }

                $overrides[] = [
                    'attribute_id' => (string) $attribute->id,
                    'pricing_unit' => is_string($unit) ? $unit : null,
                    'material_usage_per_unit' => $usage === null
                        ? null
                        : number_format((float) $usage, 4, '.', ''),
                ];
            }

            return $overrides;
        });
    }

    /**
     * @return EloquentAttribute<list<array{material_id: string, yield_quantity: numeric-string}>, never>
     */
    public function materialYields(): EloquentAttribute
    {
        return EloquentAttribute::get(function (): array {
            if (! $this->relationLoaded('materials')) {
                $this->load('materials');
            }

            $yields = [];
            foreach ($this->materials as $material) {
                $yield = (float) $material->pivot->getAttribute('yield_quantity');

                if ($yield === 1.0) {
                    continue;
                }

                $yields[] = [
                    'material_id' => (string) $material->id,
                    'yield_quantity' => number_format($yield, 4, '.', ''),
                ];
            }

            return $yields;
        });
    }

    /**
     * @return HasMany<ProductQuantityDiscount, $this>
     */
    public function quantityDiscounts(): HasMany
    {
        return $this->hasMany(ProductQuantityDiscount::class)->orderBy('min_qty');
    }

    /**
     * @return array<string, mixed>
     */
    public function auditSnapshot(): array
    {
        $materialYields = [];
        foreach ($this->materialYields as $yield) {
            $materialYields[(string) $yield['material_id']] = $yield['yield_quantity'];
        }

        $attributeOverrides = [];
        foreach ($this->attributeOverrides as $override) {
            $attributeOverrides[(string) $override['attribute_id']] = [
                'pricing_unit' => $override['pricing_unit'],
                'material_usage_per_unit' => $override['material_usage_per_unit'],
            ];
        }

        return [
            'requires_material' => (bool) $this->requires_material,
            'requires_design' => (bool) $this->requires_design,
            'uses_attributes' => (bool) $this->uses_attributes,
            'material_ids' => $this->materials()->pluck('materials.id')->values()->all(),
            'attribute_type_ids' => $this->attributeTypes()->pluck('attribute_type_product.attribute_type_id')->values()->all(),
            'required_attribute_type_ids' => $this->attributeTypes()
                ->wherePivot('is_required', true)
                ->pluck('attribute_type_product.attribute_type_id')
                ->values()
                ->all(),
            'attribute_ids' => $this->compatibleAttributes()->pluck('attribute_product.attribute_id')->values()->all(),
            'material_yields' => $materialYields,
            'attribute_overrides' => $attributeOverrides,
            'bom_items' => $this->bomItems()->get()->map(
                static fn (ProductBomItem $item): array => [
                    'id' => $item->id,
                    'material_id' => $item->material_id,
                    'usage_per_unit' => number_format((float) $item->usage_per_unit, 4, '.', ''),
                    'usage_basis' => $item->usage_basis,
                    'include_price' => (bool) $item->include_price,
                ]
            )->values()->all(),
            'variants' => $this->variants()->get()->map(
                static fn (ProductVariant $variant): array => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'sku' => $variant->sku,
                    'price_delta' => Decimal::money($variant->price_delta),
                    'cost_delta' => Decimal::money($variant->cost_delta),
                    'material_id' => $variant->material_id,
                    'sort_order' => (int) $variant->sort_order,
                    'is_active' => (bool) $variant->is_active,
                ]
            )->values()->all(),
            'tiers' => $this->quantityDiscounts()->orderBy('min_qty')->get()->map(
                static fn (ProductQuantityDiscount $tier): array => [
                    'id' => $tier->id,
                    'min_qty' => (int) $tier->min_qty,
                    'discount_percent' => Decimal::money($tier->discount_percent),
                    'tier_basis' => $tier->tier_basis,
                    'pricing_mode' => $tier->pricing_mode,
                    'unit_price' => $tier->unit_price === null ? null : Decimal::money($tier->unit_price),
                ]
            )->values()->all(),
        ];
    }
}
