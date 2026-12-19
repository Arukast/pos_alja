<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Support;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

final class DocumentNumber
{
    /**
     * Generate the next zero-padded document number for today's prefix.
     */
    public static function next(string $table, string $column, string $prefix): string
    {
        $base = sprintf('%s-%s-', $prefix, now()->format('Ymd'));

        $query = DB::table($table)
            ->whereLike($column, $base.'%', false)
            ->orderByDesc($column);

        // The lock serializes readers of the latest row inside a transaction;
        // when no row exists yet there is nothing to lock, which is exactly
        // what the retry helper covers.
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $latest = $query->value($column);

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

    /**
     * Run $callback inside a transaction, re-running the whole callback
     * after a document-number unique collision, bounded to $attempts
     * total tries. Non-collision failures and exhaustion rethrow the
     * original exception untouched.
     */
    public static function transactionWithRetry(Closure $callback, int $attempts = 3): mixed
    {
        $maxAttempts = max(1, $attempts);
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return DB::transaction($callback);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= $maxAttempts || ! self::isDocumentNumberCollision($exception)) {
                    throw $exception;
                }
            }
        }
    }

    private static function isDocumentNumberCollision(UniqueConstraintViolationException $exception): bool
    {
        $needles = [
            'transfer_number',
            'opname_number',
        ];

        // Inspect only the underlying driver PDOExceptions: the wrapper's own
        // message embeds the full SQL (which always names the number column
        // on a real insert), so matching it would retry unrelated uniques.
        for ($current = $exception->getPrevious(); $current instanceof Throwable; $current = $current->getPrevious()) {
            if (! $current instanceof PDOException) {
                continue;
            }

            $code = (string) $current->getCode();

            if (! in_array($code, ['23000', '23505'], true)) {
                continue;
            }

            $message = $current->getMessage();

            foreach ($needles as $needle) {
                if (str_contains($message, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }
}
