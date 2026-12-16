<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use App\Models\Expense;
use Illuminate\Database\Eloquent\Collection;

final class ExpensesQuery
{
    /**
     * @param  array{category?: string, payment_method?: string}  $filters
     * @return array{expenses_total: float, by_category: array<string, float>, by_payment_method: array<string, float>, expenses: Collection<int, Expense>}
     */
    public function get(?string $branchId, string $startDate, string $endDate, array $filters = []): array
    {
        $query = Expense::query()
            ->with(['branch', 'voidedByUser'])
            ->whereDate('incurred_at', '>=', $startDate)
            ->whereDate('incurred_at', '<=', $endDate);

        if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }

        $category = $filters['category'] ?? null;

        if (is_string($category) && $category !== '') {
            $query->where('category', $category);
        }

        $paymentMethod = $filters['payment_method'] ?? null;

        if (is_string($paymentMethod) && $paymentMethod !== '') {
            $query->where('payment_method', $paymentMethod);
        }

        $active = (clone $query)->notVoided()->get();
        $expenses = (clone $query)->orderByDesc('incurred_at')->get();

        $total = (float) $active->sum('amount');

        $byCategory = $active
            ->groupBy('category')
            ->map(fn (Collection $rows): float => (float) $rows->sum('amount'))
            ->toArray();

        $byPaymentMethod = $active
            ->groupBy('payment_method')
            ->map(fn (Collection $rows): float => (float) $rows->sum('amount'))
            ->toArray();

        return [
            'expenses_total' => $total,
            'by_category' => $byCategory,
            'by_payment_method' => $byPaymentMethod,
            'expenses' => $expenses,
        ];
    }
}
