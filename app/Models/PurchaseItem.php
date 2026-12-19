<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseItem extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'purchase_id',
        'material_id',
        'quantity',
        'unit_cost',
        'subtotal',
        'purchase_unit',
        'purchase_quantity',
        'purchase_unit_cost',
        'conversion_factor',
        'previous_branch_cost',
        'returned_quantity',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'purchase_quantity' => 'decimal:2',
        'purchase_unit_cost' => 'decimal:2',
        'conversion_factor' => 'decimal:4',
        'previous_branch_cost' => 'decimal:2',
        'returned_quantity' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<Purchase, $this>
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class)->withTrashed();
    }
}
