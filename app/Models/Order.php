<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Order extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'invoice_id',
        'product_id',
        'material_id',
        'variant_id',
        'variant_name',
        'customer_type',
        'reseller_discount_percent',
        'quantity_discount_percent',
        'discount_amount',
        'operator_id',
        'designer_id',
        'file_name',
        'file_path',
        'preview_path',
        'notes',
        'area',
        'width',
        'length',
        'quantity',
        'sides',
        'page_count',
        'selected_attributes',
        'attribute_quantities',
        'unit_price',
        'subtotal',
        'cost',
        'profit',
        'ordered_at',
        'status',
        'pickup_status',
        'pickup_date',
        'is_manual_price',
        'requires_design',
        'design_mode',
        'design_fee',
        'setup_fee',
        'design_status',
        'design_approved_at',
        'priority',
        'deadline',
        'is_outsourced',
        'outsource_status',
        'outsource_supplier_id',
        'outsource_vendor_name',
        'outsource_cost',
        'outsource_original_cost',
        'outsource_sent_at',
        'outsource_received_at',
        'outsource_notes',
    ];

    protected $casts = [
        'selected_attributes' => 'array',
        'attribute_quantities' => 'array',
        'reseller_discount_percent' => 'decimal:2',
        'quantity_discount_percent' => 'decimal:2',
        'customer_type' => 'string',
        'requires_design' => 'boolean',
        'design_mode' => 'string',
        'design_fee' => 'decimal:2',
        'sides' => 'integer',
        'page_count' => 'integer',
        'setup_fee' => 'decimal:2',
        'design_status' => 'integer',
        'design_approved_at' => 'datetime',
        'priority' => 'integer',
        'is_outsourced' => 'boolean',
        'outsource_status' => 'string',
        'outsource_vendor_name' => 'string',
        'outsource_cost' => 'decimal:2',
        'outsource_original_cost' => 'decimal:2',
        'outsource_sent_at' => 'datetime',
        'outsource_received_at' => 'datetime',
        'outsource_notes' => 'string',
    ];

    /**
     * Expose the per-item deadline as a nullable YYYY-MM-DD string on every driver.
     */
    protected function deadline(): Attribute
    {
        return Attribute::make(
            get: static function (mixed $value): ?string {
                if ($value === null || $value === '') {
                    return null;
                }

                return Carbon::parse((string) $value)->toDateString();
            },
            set: static function (mixed $value): ?string {
                if ($value === null || $value === '') {
                    return null;
                }

                if ($value instanceof \DateTimeInterface) {
                    return $value->format('Y-m-d');
                }

                return Carbon::parse((string) $value)->toDateString();
            },
        );
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    /**
     * @return HasMany<OrderStatusLog, $this>
     */
    public function statusLogs(): HasMany
    {
        return $this->hasMany(OrderStatusLog::class);
    }

    /**
     * @return HasMany<WastedMaterial, $this>
     */
    public function wastedMaterials(): HasMany
    {
        return $this->hasMany(WastedMaterial::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function outsourceSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'outsource_supplier_id');
    }
}
