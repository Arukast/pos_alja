<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Support;

use App\Support\SpreadsheetExporter;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ExcelReportExporter
{
    /**
     * @param  array{
     *     title: string,
     *     branch: string,
     *     period: string,
     *     generated_at: string,
     *     summary: list<array{0: string, 1: string|int|float}>,
     *     sections: list<array{title: string, headers: list<string>, rows: list<list<string|int|float>>}>
     * }  $report
     */
    public function stream(array $report, string $filename): StreamedResponse
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'pos_report_');

        if ($tempPath === false) {
            abort(500, 'Gagal menyiapkan berkas ekspor Excel.');
        }

        $writer = new Writer;

        try {
            $writer->openToFile($tempPath);

            $writer->addRow($this->row(['Laporan', $report['title']]));
            $writer->addRow($this->row(['Cabang', $report['branch']]));
            $writer->addRow($this->row(['Periode', $report['period']]));
            $writer->addRow($this->row(['Dicetak', $report['generated_at']]));
            $writer->addRow(Row::fromValues([]));

            $writer->addRow($this->row(['Ringkasan', 'Nilai']));

            foreach ($report['summary'] as [$label, $value]) {
                $writer->addRow($this->row([$label, $value]));
            }

            foreach ($report['sections'] as $section) {
                $writer->addRow(Row::fromValues([]));
                $writer->addRow($this->row([$section['title']]));
                $writer->addRow($this->row($section['headers']));

                foreach ($section['rows'] as $row) {
                    $writer->addRow($this->row($row));
                }
            }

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
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @param  array<int, string|int|float>  $values
     */
    private function row(array $values): Row
    {
        $cells = [];

        foreach ($values as $value) {
            if (is_string($value)) {
                $neutralized = SpreadsheetExporter::neutralizeCell($value);
                $cells[] = is_string($neutralized) ? $neutralized : $value;
            } else {
                $cells[] = $value;
            }
        }

        return Row::fromValues($cells);
    }
}
