<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Decimal;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DecimalTest extends TestCase
{
    public function test_multiply_rounds_cents_half_up(): void
    {
        $this->assertSame('833.33', Decimal::multiply('2.50', '333.33'));
        $this->assertSame('0.02', Decimal::multiply('0.10', '0.20'));
        $this->assertSame('1.02', Decimal::multiply('3', '0.34'));
        $this->assertSame('1.00', Decimal::multiply('1', '1'));
        $this->assertSame('-5.00', Decimal::multiply('-2.50', '2'));
    }

    public function test_add_sums_cents(): void
    {
        $this->assertSame('1666.66', Decimal::add('833.33', '833.33'));
        $this->assertSame('-3.50', Decimal::add('-5.50', '2.00'));
    }

    public function test_subtract_returns_difference_in_cents(): void
    {
        $this->assertSame('6.75', Decimal::subtract('10.00', '3.25'));
        $this->assertSame('-6.75', Decimal::subtract('3.25', '10.00'));
        $this->assertSame('0.00', Decimal::subtract('5.00', '5.00'));
    }

    public function test_max_returns_larger_amount(): void
    {
        $this->assertSame('12.00', Decimal::max('5.00', '12.00'));
        $this->assertSame('5.00', Decimal::max('5.00', '3.00'));
        $this->assertSame('5.00', Decimal::max('5.00', '5.00'));
    }

    public function test_compare_returns_signed_cents_ordering(): void
    {
        $this->assertSame(-1, Decimal::compare('5.00', '12.50'));
        $this->assertSame(0, Decimal::compare('5.00', '5.00'));
        $this->assertSame(1, Decimal::compare('12.50', '5.00'));
    }

    public function test_more_than_two_decimals_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Decimal::multiply('1.234', '1');
    }

    public function test_malformed_input_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Decimal::add('abc', '1.00');
    }
}
