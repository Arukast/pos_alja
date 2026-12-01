<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Models\Expense;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use App\Support\ExpenseCategory;
use App\Support\PaymentMethod;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class RecordExpense
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{amount: numeric, incurred_at: string, description?: string|null, category?: string|null, payment_method?: string|null, branch_id?: string|null}  $data
     */
    public function execute(array $data, User $actor): Expense
    {
        $branchId = $actor->role === 'owner'
            ? ($data['branch_id'] ?? null)
            : $actor->branch_id;

        if ($branchId === null) {
            abort(403);
        }

        $expense = DB::transaction(function () use ($data, $actor, $branchId): Expense {
            $incurredAt = Carbon::parse($data['incurred_at'])->toDateString();
            $expense = Expense::create([
                'branch_id' => $branchId,
                'incurred_at' => $incurredAt,
                'amount' => round((float) $data['amount'], 2),
                'description' => $data['description'] ?? null,
                'cashier_name' => $actor->name,
                'category' => $data['category'] ?? ExpenseCategory::DEFAULT,
                'payment_method' => $data['payment_method'] ?? PaymentMethod::CASH,
            ]);

            $this->audit->record(
                $actor,
                'CREATE',
                'Mencatat pengeluaran',
                $expense,
                [
                    'amount' => Decimal::money($expense->amount),
                    'category' => $expense->category,
                    'payment_method' => $expense->payment_method,
                    'incurred_at' => $incurredAt,
                    'description' => $expense->description,
                ],
                $branchId,
            );

            return $expense;
        });

        SafeBroadcast::orderUpdated($branchId, $actor);

        return $expense;
    }
}
