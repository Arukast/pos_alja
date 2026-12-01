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

final class RecordExpense
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{amount: numeric, type: string, incurred_at: string, description?: string|null, category?: string|null, branch_id?: string|null}  $data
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
            $expense = Expense::create([
                'branch_id' => $branchId,
                'incurred_at' => $data['incurred_at'],
                'amount' => round((float) $data['amount'], 2),
                'description' => $data['description'] ?? null,
                'cashier_name' => $actor->name,
                'type' => $data['type'],
                'category' => $data['category'] ?? 'Office',
            ]);

            $this->audit->record(
                $actor,
                'CREATE',
                'Mencatat pengeluaran',
                $expense,
                [
                    'amount' => Decimal::money($expense->amount),
                    'type' => $expense->type,
                    'category' => $expense->category,
                    'incurred_at' => Carbon::parse($data['incurred_at'])->toDateString(),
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
