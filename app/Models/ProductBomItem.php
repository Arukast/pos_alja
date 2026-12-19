<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductBomItem extends Model
{
    use HasUuids;

    protected $table = 'product_bom_items';

    protected $fillable = [
        'product_id',
        'material_id',
        'usage_per_unit',
        'usage_basis',
        'include_price',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'usage_per_unit' => 'decimal:4',
        'include_price' => 'boolean',
    ];

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }
}
