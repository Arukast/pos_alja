<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Reporting\Support\ReportValue;
use PHPUnit\Framework\TestCase;

class ReportValueTest extends TestCase
{
    public function test_pdf_formats_numeric_values_and_preserves_strings(): void
    {
        $this->assertSame('1.234,50', ReportValue::pdf(1234.5));
        $this->assertSame('2', ReportValue::pdf(2));
        $this->assertSame('Filter', ReportValue::pdf('Filter'));
        $this->assertSame('', ReportValue::pdf(null));
        $this->assertSame('', ReportValue::pdf(''));
    }
}
