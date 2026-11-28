<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\AttributeQuantities;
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
}
