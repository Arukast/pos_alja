<?php

declare(strict_types=1);

namespace App\Support;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class SpreadsheetExporter
{
    public static function neutralizeCell(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^-?\d+(\.\d+)?$/', $value) === 1) {
            return $value;
        }

        $trimmedValue = ltrim($value, " \t\r\n\0\x0B");

        if ($value !== '' && (in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) || ($trimmedValue !== '' && in_array($trimmedValue[0], ['=', '+', '-', '@', "\t", "\r"], true)))) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param  array<int, mixed>  $headers
     * @param  iterable<mixed, iterable<mixed>>  $rows
     */
    public static function stream(string $format, array $headers, iterable $rows, string $filename): StreamedResponse
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'pos_export_');

        if ($tempPath === false) {
            abort(500, 'Gagal menyiapkan berkas ekspor.');
        }

        $isCsv = $format === 'csv';
        $writer = $isCsv ? new CsvWriter : new XlsxWriter;

        try {
            $writer->openToFile($tempPath);
            $writer->addRow(Row::fromValues(self::cells($headers)));

            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues(self::cells($row)));
            }

            $writer->close();
        } catch (Throwable $exception) {
            $writer->close();

            if (is_file($tempPath)) {
                @unlink($tempPath);
            }

            throw $exception;
        }

        $contentType = $isCsv
            ? 'text/csv; charset=UTF-8'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        return response()->stream(function () use ($tempPath): void {
            try {
                readfile($tempPath);
            } finally {
                if (is_file($tempPath)) {
                    @unlink($tempPath);
                }
            }
        }, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @param  iterable<mixed>  $values
     * @return list<string|int|float|bool|null>
     */
    private static function cells(iterable $values): array
    {
        $cells = [];

        foreach ($values as $value) {
            $neutralized = self::neutralizeCell($value);

            if ($neutralized === null || is_scalar($neutralized)) {
                $cells[] = $neutralized;
            } else {
                $cells[] = (string) $neutralized;
            }
        }

        return $cells;
    }
}
