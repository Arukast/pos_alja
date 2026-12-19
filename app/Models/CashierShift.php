<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashierShift extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'branch_id',
        'cashier_id',
        'closed_by',
        'status',
        'opened_at',
        'closed_at',
        'opening_cash',
        'cash_payments_total',
        'transfer_payments_total',
        'qris_payments_total',
        'cash_expenses_total',
        'cash_refunds_total',
        'expected_cash',
        'counted_cash',
        'variance',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'status' => 'string',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'opening_cash' => 'decimal:2',
        'cash_payments_total' => 'decimal:2',
        'transfer_payments_total' => 'decimal:2',
        'qris_payments_total' => 'decimal:2',
        'cash_expenses_total' => 'decimal:2',
        'cash_refunds_total' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'counted_cash' => 'decimal:2',
        'variance' => 'decimal:2',
    ];

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
