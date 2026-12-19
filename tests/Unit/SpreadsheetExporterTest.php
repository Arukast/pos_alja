<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SpreadsheetExporter;
use PHPUnit\Framework\TestCase;

class SpreadsheetExporterTest extends TestCase
{
    public function test_neutralize_cell_prefixes_formula_like_strings(): void
    {
        $this->assertSame("'=SUM(A1)", SpreadsheetExporter::neutralizeCell('=SUM(A1)'));
        $this->assertSame("'+cmd", SpreadsheetExporter::neutralizeCell('+cmd'));
        $this->assertSame("'-cmd", SpreadsheetExporter::neutralizeCell('-cmd'));
        $this->assertSame("'@x", SpreadsheetExporter::neutralizeCell('@x'));
        $this->assertSame("'\tfoo", SpreadsheetExporter::neutralizeCell("\tfoo"));
        $this->assertSame("'\rfoo", SpreadsheetExporter::neutralizeCell("\rfoo"));
    }

    public function test_neutralize_cell_preserves_numeric_strings_numbers_and_plain_text(): void
    {
        $this->assertSame('-3.00', SpreadsheetExporter::neutralizeCell('-3.00'));
        $this->assertSame('10.50', SpreadsheetExporter::neutralizeCell('10.50'));
        $this->assertSame(5, SpreadsheetExporter::neutralizeCell(5));
        $this->assertSame(5.25, SpreadsheetExporter::neutralizeCell(5.25));
        $this->assertNull(SpreadsheetExporter::neutralizeCell(null));
        $this->assertSame('Plain text', SpreadsheetExporter::neutralizeCell('Plain text'));
        $this->assertSame('', SpreadsheetExporter::neutralizeCell(''));
    }
}
