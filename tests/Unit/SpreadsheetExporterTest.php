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

    public function test_neutralize_cell_prefixes_formulas_after_leading_whitespace(): void
    {
        $this->assertSame("' =SUM(A1)", SpreadsheetExporter::neutralizeCell(' =SUM(A1)'));
        $this->assertSame("'  +cmd", SpreadsheetExporter::neutralizeCell('  +cmd'));
        $this->assertSame("'\n@SUM(1,2)", SpreadsheetExporter::neutralizeCell("\n@SUM(1,2)"));
        $this->assertSame("'\t=1+1", SpreadsheetExporter::neutralizeCell("\t=1+1"));
        $this->assertSame("' -cmd", SpreadsheetExporter::neutralizeCell(' -cmd'));
        // Intentional safe false-positive: leading whitespace + numeric-looking text is neutralized.
        $this->assertSame("' -125.50", SpreadsheetExporter::neutralizeCell(' -125.50'));
    }

    public function test_neutralize_cell_preserves_whitespace_only_and_raw_numeric_strings(): void
    {
        $this->assertSame('-125.50', SpreadsheetExporter::neutralizeCell('-125.50'));
        $this->assertSame('100', SpreadsheetExporter::neutralizeCell('100'));
        $this->assertSame('   ', SpreadsheetExporter::neutralizeCell('   '));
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
