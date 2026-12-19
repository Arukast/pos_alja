<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\WeightedAverageCost;
use PHPUnit\Framework\TestCase;

class WeightedAverageCostTest extends TestCase
{
    public function test_blend_weights_old_stock_and_incoming_cost(): void
    {
        $this->assertSame('1333.33', WeightedAverageCost::blend(10, 1000, 5, 2000));
        $this->assertSame('2000.00', WeightedAverageCost::blend(0, 1000, 2, 2000));
        $this->assertSame('2000.00', WeightedAverageCost::blend(5, 0, 2, 2000));
        $this->assertSame('2000.00', WeightedAverageCost::blend(-3, 1000, 2, 2000));
    }

    public function test_blend_returns_null_for_zero_incoming_or_zero_quantity(): void
    {
        $this->assertNull(WeightedAverageCost::blend(10, 1000, 5, 0));
        $this->assertNull(WeightedAverageCost::blend(10, 1000, 0, 2000));
    }

    public function test_blend_rounds_two_decimals(): void
    {
        $this->assertSame('1285.71', WeightedAverageCost::blend(5, 1000, 2, 2000));
    }
}
