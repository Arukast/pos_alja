<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Material;
use App\Support\MaterialUnit;
use App\Support\PurchaseUnit;
use PHPUnit\Framework\TestCase;

class PurchaseUnitTest extends TestCase
{
    public function test_values_extend_material_units_with_purchase_units(): void
    {
        $this->assertSame(
            ['m2', 'pcs', 'lembar', 'roll', 'kg', 'liter', 'batang', 'rim', 'box', 'pack'],
            PurchaseUnit::VALUES
        );

        foreach (MaterialUnit::VALUES as $unit) {
            $this->assertContains($unit, PurchaseUnit::VALUES);
        }

        $this->assertSame(
            ['rim', 'box', 'pack'],
            array_values(array_diff(PurchaseUnit::VALUES, MaterialUnit::VALUES))
        );
    }

    public function test_normalized_conversion_factor_returns_explicit_positive_factor_or_default(): void
    {
        $this->assertSame('1.0000', PurchaseUnit::normalizedConversionFactor('roll', 'm2', null));
        $this->assertSame('224.0000', PurchaseUnit::normalizedConversionFactor('roll', 'm2', '224'));
        $this->assertSame('1.0000', PurchaseUnit::normalizedConversionFactor(null, 'pcs', null));
        $this->assertSame('1.0000', PurchaseUnit::normalizedConversionFactor('roll', 'm2', '0'));
        $this->assertSame('1.0000', PurchaseUnit::normalizedConversionFactor('roll', 'm2', '-2'));
        $this->assertSame('1.0000', PurchaseUnit::normalizedConversionFactor('roll', 'm2', 'abc'));
    }

    public function test_resolve_line_factor_uses_material_factor_only_for_matching_purchase_unit(): void
    {
        $material = new Material([
            'purchase_unit' => 'roll',
            'conversion_factor' => '224',
        ]);

        $this->assertSame('224.0000', PurchaseUnit::resolveLineFactor('roll', $material, null));
        $this->assertSame('1.0000', PurchaseUnit::resolveLineFactor('m2', $material, null));
        $this->assertSame('10.5000', PurchaseUnit::resolveLineFactor('roll', $material, '10.5'));
        $this->assertSame('10.5000', PurchaseUnit::resolveLineFactor('m2', $material, '10.5'));
    }
}
