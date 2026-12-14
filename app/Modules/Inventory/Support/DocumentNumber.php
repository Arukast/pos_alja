<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Support;

use Illuminate\Support\Facades\DB;

final class DocumentNumber
{
    /**
     * Generate the next zero-padded document number for today's prefix.
     */
    public static function next(string $table, string $column, string $prefix): string
    {
        $base = sprintf('%s-%s-', $prefix, now()->format('Ymd'));

        $latest = DB::table($table)
            ->whereLike($column, $base.'%', false)
            ->orderByDesc($column)
            ->value($column);

        $sequence = 1;

        if (is_string($latest) && preg_match('/^'.preg_quote($base, '/').'(\d+)$/', $latest, $matches) === 1) {
            $sequence = ((int) $matches[1]) + 1;
        }

        $candidate = $base.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);

        while (DB::table($table)->where($column, $candidate)->exists()) {
            $sequence++;
            $candidate = $base.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
