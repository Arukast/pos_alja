<?php

declare(strict_types=1);

namespace Database\Seeders\Builders;

use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Expense;
use App\Models\User;
use App\Modules\Sales\Support\CashierShiftSummary;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\ExpenseCategory;
use App\Support\PaymentMethod;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Seeds backdated expenses and cashier shifts following the real Sales
 * actions (RecordExpense, OpenCashierShift, CloseCashierShift).
 *
 * CashierShiftSummary reads expenses.created_at (not incurred_at) and
 * excludes voided rows, so seeded expenses are backdated to the incurred
 * date plus the spec time-of-day. Closed shifts must be seeded after all
 * payments, expenses, and refunds for the day exist: their stored totals
 * come from CashierShiftSummary::summarize() with an 08:00-21:00 window,
 * counted_cash = expected_cash + variance, and variance = counted_cash -
 * expected_cash, exactly as CloseCashierShift computes them.
 *
 * Idempotent by natural key: expenses by (branch_id, incurred_at,
 * description), shifts by (branch_id, opened_at, status).
 */
final class CashierShiftBuilder
{
    public function __construct(
        private readonly ?AuditRecorder $auditRecorder = null,
        private readonly ?AuditLogger $auditLogger = null,
        private readonly ?CashierShiftSummary $summary = null,
    ) {}

    /**
     * Seed one expense following RecordExpense semantics.
     *
     * Spec: {branch (Branch|string id or code), incurred_at (Carbon|string
     * date or datetime), created_at? (Carbon|string datetime),
     * created_at_time? (string time-of-day or Carbon), category?,
     * description?, amount, payment_method?, cashier_name?|cashier?|actor?,
     * voided_at?, voided_by? (User|string), void_reason?}. The expenses
     * table has no notes column, so a spec `notes` key is not persisted.
     * created_at/updated_at are backdated to created_at when given, else
     * to the incurred date at created_at_time, else to 10:00:00 that day.
     *
     * @param  array<string, mixed>  $spec
     */
    public function seedExpense(array $spec): Expense
    {
        $branch = $this->resolveBranch($spec['branch'] ?? $spec['branch_id'] ?? null);
        $incurredAt = $this->specCarbon($spec['incurred_at'] ?? null, 'incurred_at');
        $incurredDate = $incurredAt->toDateString();
        $createdAt = $this->specCreatedAt($spec, $incurredAt);
        $description = isset($spec['description']) && is_string($spec['description']) ? $spec['description'] : null;
        $cashierName = $this->specCashierName($spec);

        /** @var Expense $expense */
        $expense = Expense::query()->firstOrCreate(
            [
                'branch_id' => $branch->id,
                'incurred_at' => $incurredDate,
                'description' => $description,
            ],
            [
                'amount' => Decimal::money($spec['amount'] ?? '0.00'),
                'cashier_name' => $cashierName,
                'category' => isset($spec['category']) && is_string($spec['category']) && $spec['category'] !== ''
                    ? $spec['category']
                    : ExpenseCategory::DEFAULT,
                'payment_method' => isset($spec['payment_method']) && is_string($spec['payment_method']) && $spec['payment_method'] !== ''
                    ? $spec['payment_method']
                    : PaymentMethod::CASH,
                'voided_at' => isset($spec['voided_at']) ? $this->specCarbon($spec['voided_at'], 'voided_at')->toDateTimeString() : null,
                'voided_by' => $this->specUserId($spec['voided_by'] ?? null),
                'void_reason' => isset($spec['void_reason']) && is_string($spec['void_reason']) ? $spec['void_reason'] : null,
            ],
        );

        if ($expense->wasRecentlyCreated) {
            $expense->forceFill([
                'created_at' => $createdAt->toDateTimeString(),
                'updated_at' => $createdAt->toDateTimeString(),
            ])->saveQuietly();
        }

        return $expense;
    }

    /**
     * Seed closed shifts for each given day, computing totals via
     * CashierShiftSummary after the day's payments/expenses/refunds exist.
     *
     * @param  list<Carbon|CarbonInterface|string>  $closedDays
     * @param  array<string, mixed>  $variances  Map of 'Y-m-d' => variance decimal string
     *                                           or ['amount' => string, 'note' => ?string];
     *                                           missing days default to '0.00' with no note.
     */
    public function seedClosedShifts(Branch $branch, User $cashier, User $closer, array $closedDays, string $openingCash, array $variances = []): void
    {
        $summary = $this->summary ?? new CashierShiftSummary;
        $opening = Decimal::money($openingCash);

        foreach ($closedDays as $day) {
            $date = Carbon::parse($day instanceof CarbonInterface ? $day->toDateTimeString() : (string) $day);
            $openedAt = $date->copy()->setTime(8, 0, 0);
            $closedAt = $date->copy()->setTime(21, 0, 0);
            $openedString = $openedAt->toDateTimeString();

            $existing = CashierShift::query()
                ->where('branch_id', $branch->id)
                ->where('opened_at', $openedString)
                ->where('status', 'closed')
                ->first();

            if ($existing !== null) {
                continue;
            }

            $totals = $summary->summarize($branch->id, $openedString, $closedAt, $opening);
            $varianceEntry = $variances[$date->toDateString()] ?? '0.00';
            $varianceAmount = is_array($varianceEntry) ? ($varianceEntry['amount'] ?? '0.00') : $varianceEntry;
            $notes = is_array($varianceEntry) && is_string($varianceEntry['note'] ?? null) && $varianceEntry['note'] !== ''
                ? $varianceEntry['note']
                : null;
            $variance = Decimal::money($varianceAmount);
            $countedCash = Decimal::add($totals['expected_cash'], $variance);

            DB::transaction(function () use ($branch, $cashier, $closer, $openedAt, $closedAt, $opening, $totals, $countedCash, $variance, $notes): CashierShift {
                $shift = CashierShift::query()->create([
                    'branch_id' => $branch->id,
                    'cashier_id' => $cashier->id,
                    'closed_by' => $closer->id,
                    'status' => 'closed',
                    'opened_at' => $openedAt->toDateTimeString(),
                    'closed_at' => $closedAt->toDateTimeString(),
                    'opening_cash' => $opening,
                    'cash_payments_total' => $totals['cash_payments_total'],
                    'transfer_payments_total' => $totals['transfer_payments_total'],
                    'qris_payments_total' => $totals['qris_payments_total'],
                    'cash_expenses_total' => $totals['cash_expenses_total'],
                    'cash_refunds_total' => $totals['cash_refunds_total'],
                    'expected_cash' => $totals['expected_cash'],
                    'counted_cash' => $countedCash,
                    'variance' => $variance,
                    'notes' => $notes,
                ]);

                $shift->forceFill([
                    'created_at' => $closedAt->toDateTimeString(),
                    'updated_at' => $closedAt->toDateTimeString(),
                ])->saveQuietly();

                $this->recordAudit($closer, 'CASHIER_SHIFT_CLOSE', 'Menutup shift kasir', $shift, $closedAt, $branch->id);

                return $shift;
            });
        }
    }

    /**
     * Seed the open shift on the anchor day following OpenCashierShift
     * convention: every total and expected_cash stored as '0.00', and
     * counted_cash/variance/closed_at/closed_by left null.
     */
    public function seedOpenShift(Branch $branch, User $cashier, Carbon $openedAt, string $openingCash): CashierShift
    {
        $openedString = $openedAt->toDateTimeString();

        $existing = CashierShift::query()
            ->where('branch_id', $branch->id)
            ->where('opened_at', $openedString)
            ->where('status', 'open')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        /** @var CashierShift $shift */
        $shift = DB::transaction(function () use ($branch, $cashier, $openedAt, $openedString, $openingCash): CashierShift {
            $shift = CashierShift::query()->create([
                'branch_id' => $branch->id,
                'cashier_id' => $cashier->id,
                'status' => 'open',
                'opened_at' => $openedString,
                'opening_cash' => Decimal::money($openingCash),
                'cash_payments_total' => '0.00',
                'transfer_payments_total' => '0.00',
                'qris_payments_total' => '0.00',
                'cash_expenses_total' => '0.00',
                'cash_refunds_total' => '0.00',
                'expected_cash' => '0.00',
            ]);

            $shift->forceFill([
                'created_at' => $openedAt->toDateTimeString(),
                'updated_at' => $openedAt->toDateTimeString(),
            ])->saveQuietly();

            $this->recordAudit($cashier, 'CASHIER_SHIFT_OPEN', 'Membuka shift kasir', $shift, $openedAt, $branch->id);

            return $shift;
        });

        return $shift;
    }

    private function recordAudit(?User $actor, string $action, string $description, Model $subject, Carbon $timestamp, ?string $branchId): void
    {
        ($this->auditRecorder ?? new AuditRecorder)->recordIfMissing(
            $this->auditLogger ?? new AuditLogger,
            $actor,
            $action,
            $description,
            $subject,
            $timestamp,
            $branchId,
        );
    }

    private function resolveBranch(mixed $branch): Branch
    {
        if ($branch instanceof Branch) {
            return $branch;
        }

        if (is_string($branch) && $branch !== '') {
            $resolved = Branch::query()->whereKey($branch)->orWhere('code', $branch)->first();

            if ($resolved instanceof Branch) {
                return $resolved;
            }
        }

        throw new InvalidArgumentException('seedExpense requires a branch (Branch instance, id, or code).');
    }

    private function specCarbon(mixed $value, string $key): Carbon
    {
        if ($value instanceof CarbonInterface) {
            return Carbon::instance($value->toDateTime());
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value);
        }

        throw new InvalidArgumentException("Spec key [{$key}] must be a Carbon instance or date string.");
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function specCreatedAt(array $spec, Carbon $incurredAt): Carbon
    {
        if (isset($spec['created_at'])) {
            return $this->specCarbon($spec['created_at'], 'created_at');
        }

        $time = $spec['created_at_time'] ?? null;

        if ($time instanceof CarbonInterface) {
            return $incurredAt->copy()->setTime($time->hour, $time->minute, $time->second);
        }

        if (is_string($time) && $time !== '') {
            if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time) === 1) {
                return Carbon::parse($incurredAt->toDateString().' '.$time);
            }

            return Carbon::parse($time);
        }

        return $incurredAt->copy()->setTime(10, 0, 0);
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function specCashierName(array $spec): ?string
    {
        if (isset($spec['cashier_name']) && is_string($spec['cashier_name']) && $spec['cashier_name'] !== '') {
            return $spec['cashier_name'];
        }

        $actor = $spec['cashier'] ?? $spec['actor'] ?? null;

        return $actor instanceof User ? $actor->name : null;
    }

    private function specUserId(mixed $value): ?string
    {
        if ($value instanceof User) {
            return $value->id;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
