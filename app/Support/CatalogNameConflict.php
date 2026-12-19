<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\ValidationException;
use PDOException;
use Throwable;

final class CatalogNameConflict
{
    /**
     * Turn a duplicate (branch_id, name) index violation into a validation error.
     * Unrelated database failures are rethrown untouched.
     */
    public static function rethrow(
        Throwable $exception,
        string $field = 'name',
        ?string $message = null
    ): never {
        if (! self::isNameConflict($exception)) {
            throw $exception;
        }

        throw ValidationException::withMessages([
            $field => [$message ?? 'Nama sudah digunakan di cabang ini.'],
        ]);
    }

    /**
     * Turn a duplicate (branch_id, sku) partial unique index violation into a validation error.
     * Unrelated database failures are rethrown untouched.
     */
    public static function rethrowSku(Throwable $exception): never
    {
        if (! self::isSkuConflict($exception)) {
            throw $exception;
        }

        throw ValidationException::withMessages([
            'sku' => ['SKU sudah digunakan di cabang ini.'],
        ]);
    }

    private static function isNameConflict(Throwable $exception): bool
    {
        return self::matchesConflict($exception, [
            'UNIQUE constraint failed: attributes.branch_id, attributes.name',
            'UNIQUE constraint failed: products.branch_id, products.name',
            'UNIQUE constraint failed: product_categories.name',
            'attributes_branch_id_name_unique',
            'products_branch_id_name_unique',
            'product_categories_name_unique',
        ]);
    }

    private static function isSkuConflict(Throwable $exception): bool
    {
        return self::matchesConflict($exception, [
            'UNIQUE constraint failed: products.branch_id, products.sku',
            'UNIQUE constraint failed: products.sku',
            'products_branch_id_sku_unique',
        ]);
    }

    /**
     * @param  list<string>  $needles
     */
    private static function matchesConflict(Throwable $exception, array $needles): bool
    {
        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            if (! $current instanceof PDOException) {
                continue;
            }

            $code = (string) $current->getCode();

            if (! in_array($code, ['23000', '23505'], true)) {
                continue;
            }

            $message = $current->getMessage().' '.$exception->getMessage();

            foreach ($needles as $needle) {
                if (str_contains($message, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }
}
