<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

final class OrderDeadlineSort
{
    /**
     * A scalar subquery keeps the null ordering portable across SQLite and PostgreSQL.
     */
    public static function deadlineExpression(): string
    {
        return 'COALESCE(orders.deadline, (select deadline from invoices where invoices.id = orders.invoice_id))';
    }

    /**
     * @param  Builder<*>  $query
     */
    public static function applyDeadline(Builder $query, string $direction = 'asc'): void
    {
        $direction = $direction === 'desc' ? 'desc' : 'asc';
        $deadline = self::deadlineExpression();

        $query->orderByRaw("CASE WHEN {$deadline} IS NULL THEN 1 ELSE 0 END asc");
        $query->orderByRaw("{$deadline} {$direction}");
    }
}
