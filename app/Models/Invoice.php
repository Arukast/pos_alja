<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string|null $created_date
 * @property string|null $payment_date
 * @property string|null $dp_date
 * @property string|null $deadline
 */
class Invoice extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'invoice_number',
        'branch_id',
        'created_date',
        'payment_date',
        'dp_date',
        'customer_id',
        'designer_id',
        'status',
        'discount',
        'dp_amount',
        'accounts_receivable',
        'grand_total',
        'total_cost',
        'total_profit',
        'deadline',
        'pickup_status',
        'pickup_date',
        'source',
        'institution',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'cancel_fault',
        'forfeited_amount',
        'refunded_amount',
        'delivery_method',
        'delivery_fee',
        'delivery_address',
        'delivery_courier',
        'delivery_tracking_number',
        'follow_up',
        'follow_up_note',
        'min_dp_override_percent',
        'min_dp_override_reason',
        'min_dp_override_by',
        'priority',
        'priority_fee_type',
        'priority_fee_value',
        'priority_fee',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'cancelled_at' => 'datetime',
        'follow_up' => 'boolean',
        'min_dp_override_percent' => 'decimal:2',
        'priority' => 'integer',
        'priority_fee_value' => 'decimal:2',
        'priority_fee' => 'decimal:2',
        'cancel_fault' => 'string',
        'forfeited_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'delivery_method' => 'string',
        'delivery_fee' => 'decimal:2',
        'delivery_address' => 'string',
        'delivery_courier' => 'string',
        'delivery_tracking_number' => 'string',
    ];

    /**
     * Expose the invoice date as a nullable YYYY-MM-DD string on every driver.
     *
     * PostgreSQL returns timestamp-with-time-zone values for these columns,
     * while SQLite expectations are date-only strings.
     */
    protected function createdDate(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): ?string => self::normalizeDateOnly($value),
        );
    }

    /**
     * Expose the payment date as a nullable YYYY-MM-DD string on every driver.
     */
    protected function paymentDate(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): ?string => self::normalizeDateOnly($value),
        );
    }

    /**
     * Expose the down-payment date as a nullable YYYY-MM-DD string on every driver.
     */
    protected function dpDate(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): ?string => self::normalizeDateOnly($value),
        );
    }

    /**
     * Expose the deadline as a nullable YYYY-MM-DD string on every driver.
     */
    protected function deadline(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): ?string => self::normalizeDateOnly($value),
            set: static fn (mixed $value): ?string => self::normalizeDateOnly($value),
        )->withoutObjectCaching();
    }

    private static function normalizeDateOnly(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $carbon = $value instanceof \DateTimeInterface
            ? ($value instanceof \DateTimeImmutable
                ? Carbon::createFromImmutable($value)
                : Carbon::instance($value))
            : Carbon::parse((string) $value);

        return $carbon->copy()->setTimezone((string) config('app.timezone'))->toDateString();
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<InvoiceRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(InvoiceRefund::class);
    }

    /**
     * The minimum down payment rate that applies to this invoice, in percent.
     */
    public function effectiveMinDpPercent(): float
    {
        if ($this->min_dp_override_percent !== null) {
            return (float) $this->min_dp_override_percent;
        }

        return $this->defaultMinDpPercent();
    }

    /**
     * The branch rate used when no override applies, defaulting to 70 percent.
     */
    public function defaultMinDpPercent(): float
    {
        $branch = $this->branch;

        return $branch !== null ? (float) ($branch->min_dp_percent ?? 70.0) : 70.0;
    }

    /**
     * Production may write when the invoice is paid, or when its effective minimum DP is zero.
     */
    public function isPaymentClearedForProduction(): bool
    {
        $status = (int) $this->status;

        if (in_array($status, [1, 2], true)) {
            return true;
        }

        return $status === 0 && $this->effectiveMinDpPercent() === 0.0;
    }

    /**
     * @param  Builder<*>  $query
     * @return Builder<*>
     */
    public function scopePaymentClearedForProduction(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            $query->whereIn('status', [1, 2])
                ->orWhere(function (Builder $query): void {
                    $query->where('status', 0)
                        ->where(function (Builder $query): void {
                            $query->where('min_dp_override_percent', 0)
                                ->orWhere(function (Builder $query): void {
                                    $query->whereNull('min_dp_override_percent')
                                        ->whereHas('branch', fn (Builder $branch) => $branch->where('min_dp_percent', 0));
                                });
                        });
                });
        });
    }

    /**
     * Unpaid invoices whose effective minimum DP is above zero.
     *
     * @param  Builder<*>  $query
     * @return Builder<*>
     */
    public function scopeWaitingPaymentForProduction(Builder $query): Builder
    {
        return $query->where('status', 0)
            ->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->whereNull('min_dp_override_percent')
                        ->where(function (Builder $query): void {
                            $query->whereDoesntHave('branch')
                                ->orWhereHas('branch', fn (Builder $branch) => $branch->where('min_dp_percent', '!=', 0));
                        });
                })->orWhere('min_dp_override_percent', '!=', 0);
            });
    }

    /**
     * Recalculate accounts receivable and status based on payments.
     */
    public function recalculatePayments(): void
    {
        $totalPaid = (float) $this->payments()->sum('amount');
        $downPayments = (float) $this->payments()->where('type', 'down_payment')->sum('amount');

        $this->dp_amount = round($downPayments, 2);
        $this->accounts_receivable = round(max(0, (float) $this->grand_total - $totalPaid), 2);

        if ($this->accounts_receivable <= 0) {
            $this->status = 2; // Fully Paid
            $this->payment_date = $this->payment_date ?: now()->toDateString();
        } elseif ($totalPaid > 0) {
            $this->status = 1; // Down Payment Paid
            $this->dp_date = $this->dp_date ?: now()->toDateString();
        } else {
            $this->status = 0; // Unpaid
        }

        $this->save();
    }
}
