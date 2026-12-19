<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Invoice;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceDateNormalizationTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function dateAccessors(): array
    {
        return [
            'created_date' => ['created_date'],
            'payment_date' => ['payment_date'],
            'dp_date' => ['dp_date'],
            'deadline' => ['deadline'],
        ];
    }

    #[DataProvider('dateAccessors')]
    public function test_date_accessor_normalizes_utc_carbon_to_app_timezone(string $attribute): void
    {
        $invoice = new Invoice;
        $invoice->forceFill([
            $attribute => Carbon::create(2026, 1, 1, 20, 0, 0, 'UTC'),
        ]);

        // 2026-01-01 20:00 UTC is 2026-01-02 03:00 in Asia/Jakarta (+07).
        $this->assertSame('2026-01-02', $invoice->{$attribute});
    }

    #[DataProvider('dateAccessors')]
    public function test_date_accessor_normalizes_offset_string_to_app_timezone(string $attribute): void
    {
        $invoice = new Invoice;
        $invoice->forceFill([
            $attribute => '2026-01-01T20:00:00+00:00',
        ]);

        $this->assertSame('2026-01-02', $invoice->{$attribute});
    }

    public function test_deadline_setter_normalizes_to_app_timezone(): void
    {
        $invoice = new Invoice;
        $invoice->deadline = Carbon::create(2026, 1, 1, 20, 0, 0, 'UTC');

        $this->assertSame('2026-01-02', $invoice->deadline);
    }

    #[DataProvider('dateAccessors')]
    public function test_date_accessor_normalizes_utc_datetime_immutable_to_app_timezone(string $attribute): void
    {
        $invoice = new Invoice;
        $invoice->forceFill([
            $attribute => new DateTimeImmutable('2026-01-01 20:00:00', new DateTimeZone('UTC')),
        ]);

        $this->assertSame('2026-01-02', $invoice->{$attribute});
    }

    #[DataProvider('dateAccessors')]
    public function test_date_accessor_normalizes_utc_carbon_immutable_to_app_timezone(string $attribute): void
    {
        $invoice = new Invoice;
        $invoice->forceFill([
            $attribute => CarbonImmutable::create(2026, 1, 1, 20, 0, 0, 'UTC'),
        ]);

        $this->assertSame('2026-01-02', $invoice->{$attribute});
    }

    public function test_deadline_setter_normalizes_datetime_immutable_to_app_timezone(): void
    {
        $invoice = new Invoice;
        $invoice->deadline = new DateTimeImmutable('2026-01-01 20:00:00', new DateTimeZone('UTC'));

        $this->assertSame('2026-01-02', $invoice->deadline);
    }

    public function test_deadline_setter_normalizes_carbon_immutable_to_app_timezone(): void
    {
        $invoice = new Invoice;
        $invoice->deadline = CarbonImmutable::create(2026, 1, 1, 20, 0, 0, 'UTC');

        $this->assertSame('2026-01-02', $invoice->deadline);
    }

    public function test_null_and_empty_dates_stay_null(): void
    {
        $invoice = new Invoice;
        $invoice->forceFill(['created_date' => null, 'deadline' => '']);

        $this->assertNull($invoice->created_date);
        $this->assertNull($invoice->deadline);
    }

    #[DataProvider('dateAccessors')]
    public function test_date_accessor_does_not_mutate_caller_supplied_mutable_carbon(string $attribute): void
    {
        $carbon = Carbon::create(2026, 1, 1, 20, 0, 0, 'UTC');
        $invoice = new Invoice;
        $invoice->forceFill([$attribute => $carbon]);

        $this->assertSame('2026-01-02', $invoice->{$attribute});
        $this->assertSame('UTC', $carbon->tzName);
        $this->assertSame('2026-01-01 20:00:00', $carbon->toDateTimeString());
    }

    public function test_deadline_setter_does_not_mutate_caller_supplied_mutable_carbon(): void
    {
        $carbon = Carbon::create(2026, 1, 1, 20, 0, 0, 'UTC');
        $invoice = new Invoice;
        $invoice->deadline = $carbon;

        $this->assertSame('2026-01-02', $invoice->deadline);
        $this->assertSame('UTC', $carbon->tzName);
        $this->assertSame('2026-01-01 20:00:00', $carbon->toDateTimeString());
    }
}
