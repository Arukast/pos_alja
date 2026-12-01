<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Expense;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class VoidExpense
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function execute(Expense $expense, string $reason, User $actor): Expense
    {
        $voided = DB::transaction(function () use ($expense, $reason, $actor): Expense {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($locked->voided_at !== null) {
                throw ValidationException::withMessages([
                    'expense' => 'Pengeluaran sudah dibatalkan.',
                ]);
            }

            $incurredAt = Carbon::parse($locked->incurred_at)->toDateString();
            $before = [
                'voided_at' => null,
                'amount' => Decimal::money($locked->amount),
                'category' => $locked->category,
                'payment_method' => $locked->payment_method,
                'incurred_at' => $incurredAt,
            ];

            $voidedAt = now();
            $locked->voided_at = $voidedAt;
            $locked->voided_by = $actor->id;
            $locked->void_reason = $reason;
            $locked->save();

            $this->audit->record(
                $actor,
                'VOID_EXPENSE',
                'Membatalkan pengeluaran',
                $locked,
                [
                    'before' => $before,
                    'after' => [
                        'voided_at' => $voidedAt->toIso8601String(),
                        'amount' => Decimal::money($locked->amount),
                        'category' => $locked->category,
                        'payment_method' => $locked->payment_method,
                        'incurred_at' => $incurredAt,
                        'void_reason' => $locked->void_reason,
                    ],
                ],
                $locked->branch_id,
            );

            return $locked->load('branch');
        });

        SafeBroadcast::orderUpdated($voided->branch_id, $actor);

        return $voided;
    }
}
