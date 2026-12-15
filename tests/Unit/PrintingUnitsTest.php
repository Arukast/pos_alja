<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Product;
use App\Support\MaterialUnit;
use App\Support\PrintingUnits;
use App\Support\ProductSellingUnit;
use InvalidArgumentException;
use Tests\TestCase;

final class PrintingUnitsTest extends TestCase
{
    public function test_product_selling_units_include_meter_lari_without_changing_material_units(): void
    {
        $this->assertSame(
            ['m2', 'meter_lari', 'pcs', 'lembar', 'roll', 'kg', 'liter', 'batang'],
            ProductSellingUnit::VALUES
        );
        $this->assertNotContains('meter_lari', MaterialUnit::VALUES);
    }

    public function test_effective_sides_forces_single_for_unsupported_products(): void
    {
        $unsupported = $this->product(['supports_double_sided' => false]);
        $supported = $this->product(['supports_double_sided' => true]);

        $this->assertSame(1, PrintingUnits::effectiveSides($unsupported, 2));
        $this->assertSame(2, PrintingUnits::effectiveSides($supported, 2));
        $this->assertSame(1, PrintingUnits::effectiveSides($supported, 1));
        $this->assertSame(1, PrintingUnits::effectiveSides($supported, null));
        $this->assertSame(1, PrintingUnits::effectiveSides($supported, 3));
    }

    public function test_effective_page_count_forces_defaults_for_unsupported_products(): void
    {
        $unsupported = $this->product([
            'supports_pages' => false,
            'default_pages' => 20,
        ]);
        $supported = $this->product([
            'supports_pages' => true,
            'default_pages' => 12,
        ]);

        $this->assertSame(1, PrintingUnits::effectivePageCount($unsupported, 40));
        $this->assertSame(40, PrintingUnits::effectivePageCount($supported, 40));
        $this->assertSame(12, PrintingUnits::effectivePageCount($supported, null));
        $this->assertSame(1, PrintingUnits::effectivePageCount($supported, 0));
        $this->assertSame(1, PrintingUnits::effectivePageCount($this->product(['supports_pages' => true]), null));
    }

    public function test_sheets_per_unit_accounts_for_pages_per_sheet_and_sides(): void
    {
        $singlePagesPerSheet = $this->product([
            'supports_pages' => true,
            'pages_per_sheet' => 1,
        ]);
        $twoUp = $this->product([
            'supports_pages' => true,
            'pages_per_sheet' => 2,
        ]);
        $unsupported = $this->product(['supports_pages' => false]);

        $this->assertSame(40, PrintingUnits::sheetsPerUnit($singlePagesPerSheet, 1, 40));
        $this->assertSame(20, PrintingUnits::sheetsPerUnit($singlePagesPerSheet, 2, 40));
        $this->assertSame(10, PrintingUnits::sheetsPerUnit($twoUp, 2, 40));
        $this->assertSame(21, PrintingUnits::sheetsPerUnit($singlePagesPerSheet, 2, 41));
        $this->assertSame(1, PrintingUnits::sheetsPerUnit($unsupported, 2, 40));
    }

    public function test_min_charge_unit_legacy_and_explicit_values(): void
    {
        $legacyM2 = $this->product(['selling_unit' => 'm2']);
        $explicitZero = $this->product([
            'selling_unit' => 'm2',
            'min_charge_unit' => '0.0000',
        ]);
        $meterLari = $this->product(['selling_unit' => 'meter_lari']);
        $explicitHalf = $this->product([
            'selling_unit' => 'm2',
            'min_charge_unit' => '0.5000',
        ]);

        $this->assertSame(1.0, PrintingUnits::minChargeUnit($legacyM2));
        $this->assertSame(0.0, PrintingUnits::minChargeUnit($explicitZero));
        $this->assertSame(0.0, PrintingUnits::minChargeUnit($meterLari));
        $this->assertSame(0.5, PrintingUnits::minChargeUnit($explicitHalf));
    }

    public function test_charge_for_legacy_m2_uses_area_times_quantity_and_total_minimum(): void
    {
        $product = $this->product(['selling_unit' => 'm2']);

        $charge = PrintingUnits::charge($product, 2.0, 3.0, 2.0);

        $this->assertSame([
            'area' => 6.0,
            'raw_units' => 12.0,
            'charge_multiplier' => 12.0,
            'per_piece_unit' => 6.0,
        ], $charge);
    }

    public function test_charge_for_small_legacy_m2_piece_applies_one_square_meter_floor(): void
    {
        $product = $this->product(['selling_unit' => 'm2']);

        $charge = PrintingUnits::charge($product, 0.5, 0.5, 1.0);

        $this->assertSame(0.25, $charge['area']);
        $this->assertSame(0.25, $charge['raw_units']);
        $this->assertSame(1.0, $charge['charge_multiplier']);
        $this->assertSame(0.25, $charge['per_piece_unit']);
    }

    public function test_charge_explicit_zero_min_charge_unit_disables_m2_floor(): void
    {
        $product = $this->product([
            'selling_unit' => 'm2',
            'min_charge_unit' => '0.0000',
        ]);

        $charge = PrintingUnits::charge($product, 0.5, 0.5, 1.0);

        $this->assertSame(0.25, $charge['area']);
        $this->assertSame(0.25, $charge['raw_units']);
        $this->assertSame(0.25, $charge['charge_multiplier']);
    }

    public function test_charge_per_piece_mode_applies_minimum_per_piece(): void
    {
        $product = $this->product([
            'selling_unit' => 'm2',
            'min_charge_unit' => '1.0000',
            'min_charge_mode' => 'per_piece',
        ]);

        $charge = PrintingUnits::charge($product, 0.5, 0.5, 2.0);

        $this->assertSame(0.25, $charge['area']);
        $this->assertSame(0.5, $charge['raw_units']);
        $this->assertSame(2.0, $charge['charge_multiplier']);
        $this->assertSame(0.25, $charge['per_piece_unit']);
    }

    public function test_charge_total_mode_takes_max_of_raw_units_and_minimum(): void
    {
        $product = $this->product([
            'selling_unit' => 'm2',
            'min_charge_unit' => '1.0000',
            'min_charge_mode' => 'total',
        ]);

        $charge = PrintingUnits::charge($product, 0.5, 0.5, 2.0);

        $this->assertSame(0.5, $charge['raw_units']);
        $this->assertSame(1.0, $charge['charge_multiplier']);
    }

    public function test_charge_honors_explicit_persisted_area_for_m2(): void
    {
        $product = $this->product(['selling_unit' => 'm2']);

        $charge = PrintingUnits::charge($product, 0.0, 0.0, 1.0, 4.5);

        $this->assertSame(4.5, $charge['area']);
        $this->assertSame(4.5, $charge['raw_units']);
        $this->assertSame(4.5, $charge['charge_multiplier']);
        $this->assertSame(4.5, $charge['per_piece_unit']);
    }

    public function test_charge_for_meter_lari_uses_length_and_fixed_roll_width_area(): void
    {
        $product = $this->product([
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => '0.6000',
        ]);

        $charge = PrintingUnits::charge($product, 0.0, 10.0, 1.0);

        $this->assertSame(6.0, $charge['area']);
        $this->assertSame(10.0, $charge['per_piece_unit']);
        $this->assertSame(10.0, $charge['raw_units']);
        $this->assertSame(10.0, $charge['charge_multiplier']);
    }

    public function test_charge_for_meter_lari_without_fixed_roll_width_reports_zero_area(): void
    {
        $product = $this->product([
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => null,
        ]);

        $charge = PrintingUnits::charge($product, 0.0, 10.0, 2.0);

        $this->assertSame(0.0, $charge['area']);
        $this->assertSame(10.0, $charge['per_piece_unit']);
        $this->assertSame(20.0, $charge['raw_units']);
        $this->assertSame(20.0, $charge['charge_multiplier']);
    }

    public function test_charge_for_non_area_units_is_per_piece(): void
    {
        $product = $this->product(['selling_unit' => 'pcs']);

        $charge = PrintingUnits::charge($product, 0.0, 0.0, 3.0);

        $this->assertSame(0.0, $charge['area']);
        $this->assertSame(1.0, $charge['per_piece_unit']);
        $this->assertSame(3.0, $charge['raw_units']);
        $this->assertSame(3.0, $charge['charge_multiplier']);
    }

    public function test_m2_requires_positive_dimensions_without_explicit_area(): void
    {
        $product = $this->product(['selling_unit' => 'm2']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Lebar dan panjang harus lebih besar dari nol untuk perhitungan luas.');

        PrintingUnits::charge($product, 0.0, 2.0, 1.0);
    }

    public function test_meter_lari_requires_positive_length(): void
    {
        $product = $this->product([
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => '0.6000',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Panjang harus lebih besar dari nol untuk perhitungan meter lari.');

        PrintingUnits::charge($product, 10.0, 0.0, 1.0);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = []): Product
    {
        $product = new Product;
        $product->setAttribute('name', 'Printing Units Fixture');

        foreach ($attributes as $key => $value) {
            $product->setAttribute($key, $value);
        }

        return $product;
    }
}
