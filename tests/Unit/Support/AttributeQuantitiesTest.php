<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\AttributeQuantities;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class AttributeQuantitiesTest extends TestCase
{
    private const ATTRIBUTE_A = '11111111-1111-4111-8111-111111111111';

    private const ATTRIBUTE_B = '22222222-2222-4222-8222-222222222222';

    public function test_missing_input_normalizes_to_an_empty_map(): void
    {
        $this->assertSame([], AttributeQuantities::normalize(null, [self::ATTRIBUTE_A]));
        $this->assertSame([], AttributeQuantities::normalize([], [self::ATTRIBUTE_A]));
        $this->assertSame([], AttributeQuantities::normalize('3', [self::ATTRIBUTE_A]));
    }

    public function test_count_for_an_absent_attribute_defaults_to_one(): void
    {
        $this->assertSame(1, AttributeQuantities::countFor('x', []));
        $this->assertSame(1, AttributeQuantities::countFor(self::ATTRIBUTE_A, [self::ATTRIBUTE_B => 4]));
    }

    public function test_mixed_case_keys_are_lowercased(): void
    {
        $normalized = AttributeQuantities::normalize(
            [strtoupper(self::ATTRIBUTE_A) => 3],
            [self::ATTRIBUTE_A]
        );

        $this->assertSame([self::ATTRIBUTE_A => 3], $normalized);
    }

    public function test_keys_outside_the_selected_attributes_are_dropped(): void
    {
        $normalized = AttributeQuantities::normalize(
            [self::ATTRIBUTE_A => 2, self::ATTRIBUTE_B => 5],
            [self::ATTRIBUTE_A]
        );

        $this->assertSame([self::ATTRIBUTE_A => 2], $normalized);
    }

    public function test_only_integer_counts_from_one_to_one_thousand_are_kept(): void
    {
        $normalized = AttributeQuantities::normalize([
            self::ATTRIBUTE_A => 0,
            self::ATTRIBUTE_B => 1000,
            '33333333-3333-4333-8333-333333333333' => -1,
            '44444444-4444-4444-8444-444444444444' => 1001,
            '55555555-5555-4555-8555-555555555555' => '5',
            '66666666-6666-4666-8666-666666666666' => 1.5,
        ], [
            self::ATTRIBUTE_A,
            self::ATTRIBUTE_B,
            '33333333-3333-4333-8333-333333333333',
            '44444444-4444-4444-8444-444444444444',
            '55555555-5555-4555-8555-555555555555',
            '66666666-6666-4666-8666-666666666666',
        ]);

        $this->assertSame([self::ATTRIBUTE_B => 1000], $normalized);
    }

    public function test_pricing_multiplier_supports_sheets_and_flat_units(): void
    {
        $this->assertSame(4.0, AttributeQuantities::pricingMultiplier('per_pcs', 6.0, 4));
        $this->assertSame(40.0, AttributeQuantities::pricingMultiplier('per_sheet', 6.0, 2, 20));
        $this->assertSame(1.0, AttributeQuantities::pricingMultiplier('flat', 6.0, 5, 20));
    }

    public function test_pricing_multiplier_applies_m2_minimum_modes(): void
    {
        $this->assertSame(1.0, AttributeQuantities::pricingMultiplier('per_m2', 0.5, 1));
        $this->assertSame(1.5, AttributeQuantities::pricingMultiplier('per_m2', 0.5, 3));
        $this->assertSame(3.0, AttributeQuantities::pricingMultiplier('per_m2', 2.0, 1.5));
        $this->assertSame(2.0, AttributeQuantities::pricingMultiplier('per_m2', 0.5, 2, 1, 1.0, 'per_piece'));
        $this->assertSame(1.0, AttributeQuantities::pricingMultiplier('per_m2', 0.5, 2, 1, 0.25, 'per_piece'));
        $this->assertSame(1.0, AttributeQuantities::pricingMultiplier('per_m2', 0.5, 2, 1, 0.0, 'total'));
        $this->assertSame(0.4, AttributeQuantities::pricingMultiplier('per_m2', 0.2, 2, 1, 0.05, 'total'));
        $this->assertSame(2.0, AttributeQuantities::pricingMultiplier('per_m2', 0.5, 3, 1, 2.0, 'total'));
    }

    public function test_stock_multiplier_scales_only_per_sheet_by_sheets_per_unit(): void
    {
        $this->assertSame(2.0, AttributeQuantities::stockMultiplier('per_pcs', 6.0, 2, 30));
        $this->assertSame(60.0, AttributeQuantities::stockMultiplier('per_sheet', 6.0, 2, 30));
        $this->assertSame(1.0, AttributeQuantities::stockMultiplier('per_m2', 0.5, 2, 30));
        $this->assertSame(1.0, AttributeQuantities::stockMultiplier('flat', 6.0, 5, 30));
    }

    public function test_pricing_multiplier_rejects_an_unknown_unit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AttributeQuantities::pricingMultiplier('unknown', 1.0, 1);
    }

    public function test_stock_multiplier_rejects_an_unknown_unit_with_sheets(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AttributeQuantities::stockMultiplier('unknown', 1.0, 1, 2);
    }
}
