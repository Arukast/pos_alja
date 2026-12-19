<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Support;

final class ReportValue
{
    public static function pdf(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return number_format($value, 2, ',', '.');
        }

        return '';
    }
}
