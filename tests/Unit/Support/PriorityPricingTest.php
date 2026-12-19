<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Branch;
use App\Support\PriorityPricing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PriorityPricingTest extends TestCase
{
    /**
     * @return array<string, array{int, string, float, float, ?string, string, string}>
     */
    public static function invoiceCases(): array
    {
        return [
            'normal priority has no fee' => [1, 'percent', 10.0, 150000.0, null, '0.00', '0.00'],
            'unknown priority has no fee' => [9, 'percent', 10.0, 150000.0, null, '0.00', '0.00'],
            'zero value has no fee' => [2, 'percent', 0.0, 150000.0, null, '0.00', '0.00'],
            'percent fee on the items subtotal' => [2, 'percent', 10.0, 150000.0, 'percent', '10.00', '15000.00'],
            'flat fee' => [3, 'flat', 25000.0, 150000.0, 'flat', '25000.00', '25000.00'],
            'percent fee rounds to cents' => [2, 'percent', 10.0, 99.99, 'percent', '10.00', '10.00'],
        ];
    }

    #[DataProvider('invoiceCases')]
    public function test_for_invoice_applies_the_branch_rate(
        int $priority,
        string $type,
        float $value,
        float $itemsSubtotal,
        ?string $expectedType,
        string $expectedValue,
        string $expectedFee,
    ): void {
        $branch = new Branch([
            'priority_high_fee_type' => $type,
            'priority_high_fee_value' => $value,
            'priority_urgent_fee_type' => $type,
            'priority_urgent_fee_value' => $value,
        ]);

        $this->assertSame([
            'priority_fee_type' => $expectedType,
            'priority_fee_value' => $expectedValue,
            'priority_fee' => $expectedFee,
        ], PriorityPricing::forInvoice($branch, $priority, $itemsSubtotal));
    }

    public function test_pinned_percent_recomputes_on_the_subtotal_after_a_rate_change(): void
    {
        $this->assertSame([
            'priority_fee_type' => 'percent',
            'priority_fee_value' => '10.00',
            'priority_fee' => '15000.00',
        ], PriorityPricing::pinned('percent', '10.00', 150000.0));
    }

    public function test_pinned_flat_keeps_the_stored_amount(): void
    {
        $this->assertSame([
            'priority_fee_type' => 'flat',
            'priority_fee_value' => '25000.00',
            'priority_fee' => '25000.00',
        ], PriorityPricing::pinned('flat', '25000.00', 150000.0));
    }
}
