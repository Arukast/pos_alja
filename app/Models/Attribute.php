<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 * @property string|null $branch_id
 * @property string $name
 * @property string $type
 * @property string|float $price
 * @property string|float $cost
 * @property string|null $material_id
 * @property string $pricing_unit
 * @property string|null $material_usage_per_unit
 * @property bool $is_active
 * @property-read Pivot $pivot
 * @property-read Branch|null $branch
 * @property-read AttributeType|null $typeInfo
 * @property-read Material|null $material
 */
class Attribute extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'name',
        'type', // attribute_types.slug
        'price',
        'cost',
        'material_id',
        'pricing_unit',
        'material_usage_per_unit',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'price' => 'decimal:2',
        'cost' => 'decimal:2',
        'pricing_unit' => 'string',
        'material_usage_per_unit' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<AttributeType, $this>
     */
    public function typeInfo(): BelongsTo
    {
        return $this->belongsTo(AttributeType::class, 'type', 'slug');
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
