<?php

declare(strict_types=1);

namespace App\Modules\Audit\Support;

use App\Models\ActivityLog;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\AbstractWriter;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AuditLogExporter
{
    private const HEADERS = ['Waktu', 'Cabang', 'Pengguna', 'Peran', 'Aksi', 'Entitas', 'Deskripsi', 'IP'];

    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    private const ROWS_PER_CHUNK = 500;

    private const MAX_ROWS = 50000;

    /**
     * @param  Builder<ActivityLog>  $query
     */
    public function stream(Builder $query, string $format, string $filename): StreamedResponse
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'pos_audit_');

        if ($tempPath === false) {
            abort(500, 'Gagal menyiapkan berkas ekspor jejak audit.');
        }

        $writer = $this->writerFor($format);

        try {
            $writer->openToFile($tempPath);
            $writer->addRow(Row::fromValues($this->neutralizeAll(self::HEADERS)));

            $timezone = (string) config('app.timezone');
            $written = 0;

            $query->chunk(self::ROWS_PER_CHUNK, function (Collection $logs) use ($writer, $timezone, &$written): bool {
                foreach ($logs as $log) {
                    if ($written >= self::MAX_ROWS) {
                        return false;
                    }

                    $writer->addRow(Row::fromValues($this->rowValues($log, $timezone)));
                    $written++;
                }

                return $written < self::MAX_ROWS;
            });

            $writer->close();
        } catch (Throwable $exception) {
            $writer->close();

            if (is_file($tempPath)) {
                @unlink($tempPath);
            }

            throw $exception;
        }

        return response()->stream(function () use ($tempPath): void {
            try {
                readfile($tempPath);
            } finally {
                if (is_file($tempPath)) {
                    @unlink($tempPath);
                }
            }
        }, 200, [
            'Content-Type' => $format === 'csv'
                ? 'text/csv; charset=UTF-8'
                : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function writerFor(string $format): AbstractWriter
    {
        if ($format === 'csv') {
            return new CsvWriter(new CsvOptions(SHOULD_ADD_BOM: true));
        }

        return new XlsxWriter;
    }

    /**
     * @return list<string>
     */
    private function rowValues(ActivityLog $log, string $timezone): array
    {
        $values = [
            $this->formatTimestamp($log->created_at, $timezone),
            $log->branch !== null ? (string) $log->branch->name : 'Global',
            $log->username === 'system' ? 'Sistem' : (string) ($log->username ?? '-'),
            (string) ($log->role ?? ''),
            (string) ($log->action ?? ''),
            $this->entityLabel($log),
            (string) ($log->description ?? ''),
            is_string($log->ip_address) && $log->ip_address !== '' ? $log->ip_address : '-',
        ];

        return $this->neutralizeAll($values);
    }

    private function formatTimestamp(mixed $value, string $timezone): string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)
                ->setTimezone($timezone)
                ->format('Y-m-d H:i:s');
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value, $timezone)
                ->setTimezone($timezone)
                ->format('Y-m-d H:i:s');
        }

        return '-';
    }

    private function entityLabel(ActivityLog $log): string
    {
        $modelType = $log->model_type;

        if (! is_string($modelType) || $modelType === '') {
            return '-';
        }

        $label = class_basename($modelType);
        $modelId = $log->model_id;

        if (is_string($modelId) && $modelId !== '') {
            $label .= ' ('.$modelId.')';
        }

        return $label;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function neutralizeAll(array $values): array
    {
        return array_map(
            fn (string $value): string => $this->neutralize($value),
            $values,
        );
    }

    private function neutralize(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        if (in_array($value[0], self::FORMULA_PREFIXES, true)) {
            return "'".$value;
        }

        return $value;
    }
}
