<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 * @property string $name
 * @property string|null $code
 * @property string|null $address
 * @property string|null $phone
 * @property bool $is_active
 * @property string|float $reseller_discount_percent
 * @property string|float $min_dp_percent
 * @property string $priority_high_fee_type
 * @property string|float $priority_high_fee_value
 * @property string $priority_urgent_fee_type
 * @property string|float $priority_urgent_fee_value
 * @property array<string, mixed>|null $settings
 */
class Branch extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'name',
        'code',
        'address',
        'phone',
        'is_active',
        'reseller_discount_percent',
        'min_dp_percent',
        'priority_high_fee_type',
        'priority_high_fee_value',
        'priority_urgent_fee_type',
        'priority_urgent_fee_value',
        'settings',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'reseller_discount_percent' => 'decimal:2',
        'min_dp_percent' => 'decimal:2',
        'priority_high_fee_value' => 'decimal:2',
        'priority_urgent_fee_value' => 'decimal:2',
        'settings' => 'array',
    ];

    /**
     * Get the reseller discount percentage for this branch.
     */
    public function getResellerDiscountPercent(): float
    {
        $columnValue = (float) $this->reseller_discount_percent;

        if ($columnValue > 0.0) {
            return $columnValue;
        }

        return (float) ($this->settings['reseller_discount_percent'] ?? 0.0);
    }

    /**
     * The surcharge configured for a priority level, flat and free for normal priority.
     *
     * @return array{type: string, value: float}
     */
    public function getPrioritySurcharge(int $priority): array
    {
        [$type, $value] = match ($priority) {
            2 => [$this->priority_high_fee_type, $this->priority_high_fee_value],
            3 => [$this->priority_urgent_fee_type, $this->priority_urgent_fee_value],
            default => [null, null],
        };

        if ($type === null) {
            return ['type' => 'flat', 'value' => 0.0];
        }

        return ['type' => (string) $type, 'value' => (float) $value];
    }
}
