<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $material_id
 * @property string $branch_id
 * @property string|float $current_stock
 * @property string|float $min_stock
 * @property string|null $price
 * @property string|null $cost
 * @property-read Material $material
 * @property-read Branch|null $branch
 */
class MaterialBranchStock extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'material_branch_stock';

    protected $fillable = [
        'material_id',
        'branch_id',
        'current_stock',
        'min_stock',
        'price',
        'cost',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_active' => 'boolean',
        'price' => 'decimal:2',
        'cost' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }
}
