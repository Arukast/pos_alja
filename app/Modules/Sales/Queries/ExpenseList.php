<?php

declare(strict_types=1);

namespace App\Modules\Sales\Queries;

use App\Models\Expense;
use App\Models\User;
use App\Support\BranchScope;
use App\Support\Sorting;
use Illuminate\Pagination\LengthAwarePaginator;

final class ExpenseList
{
    /**
     * @param  array{branch_id?: string|null, from?: string|null, to?: string|null, category?: string|null, payment_method?: string|null, sort?: string|null, direction?: string|null}  $filters
     */
    public function paginate(User $actor, array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = Expense::query()->with(['branch', 'voidedByUser']);

        if ($actor->role === 'owner') {
            $branchId = $filters['branch_id'] ?? null;

            if (is_string($branchId) && $branchId !== '' && $branchId !== 'all') {
                $query->where('branch_id', $branchId);
            }
        } else {
            BranchScope::apply($query, $actor);
        }

        if ($filters['from'] ?? null) {
            $query->whereDate('incurred_at', '>=', $filters['from']);
        }

        if ($filters['to'] ?? null) {
            $query->whereDate('incurred_at', '<=', $filters['to']);
        }

        $category = $filters['category'] ?? null;

        if (is_string($category) && $category !== '') {
            $query->where('category', $category);
        }

        $paymentMethod = $filters['payment_method'] ?? null;

        if (is_string($paymentMethod) && $paymentMethod !== '') {
            $query->where('payment_method', $paymentMethod);
        }

        $sort = Sorting::resolve(
            $filters,
            $actor->role,
            ['incurred_at', 'amount', 'description', 'cashier_name', 'payment_method', 'category', 'branch_id', 'created_at'],
            ['amount' => ['designer', 'production']]
        );

        if ($sort === null) {
            $query->orderByDesc('incurred_at');
        } else {
            Sorting::apply($query, $sort);
        }

        return $query->paginate($perPage)->withQueryString();
    }
}
