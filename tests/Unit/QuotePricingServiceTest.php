<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Services\QuotePricingService;
use App\Support\AttributeQuantities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class QuotePricingServiceTest extends TestCase
{
    use RefreshDatabase;

    private QuotePricingService $service;

    private Product $product;

    private Material $material;

    private Attribute $attributeA;

    private Attribute $attributeB;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new QuotePricingService;

        $this->branch = Branch::create([
            'name' => 'Reseller Branch',
            'reseller_discount_percent' => 10,
        ]);

        $category = ProductCategory::create(['name' => 'Pricing Fixture']);

        $this->product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Pricing Fixture',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
            'is_active' => true,
        ]);

        $this->material = Material::create([
            'name' => 'Pricing Fixture Material',
            'product_category_id' => $category->id,
            'price' => 100000,
            'cost' => 60000,
            'is_active' => true,
        ]);

        $this->attributeA = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Finishing A',
            'type' => 'finishing',
            'price' => 20000,
            'cost' => 10000,
            'is_active' => true,
        ]);

        $this->attributeB = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Cut B',
            'type' => 'cut',
            'price' => 5000,
            'cost' => 2000,
            'is_active' => true,
        ]);

        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 10,
            'discount_percent' => 5,
        ]);

        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 50,
            'discount_percent' => 12,
        ]);
    }

    public function test_base_price_is_material_plus_every_selected_active_attribute(): void
    {
        $this->product->update(['selling_unit' => 'm2']);

        $result = $this->quote(['width' => 2, 'length' => 3]);

        $this->assertSame('104166.67', $result['unit_price']);
        $this->assertSame(6.0, $result['charge_multiplier']);
        $this->assertSame('62000.00', $result['unit_cost']);
    }

    public function test_reseller_discount_applies_to_base_before_area(): void
    {
        $result = $this->quote(['customer_type' => 'Reseller']);

        $this->assertSame('112500.00', $result['unit_price']);
        $this->assertSame('10.00', $result['reseller_discount_percent']);
    }

    public function test_reseller_without_a_branch_gets_no_discount(): void
    {
        $result = $this->quote(['customer_type' => 'Reseller', 'branch_id' => null]);

        $this->assertSame('0.00', $result['reseller_discount_percent']);
        $this->assertSame('125000.00', $result['unit_price']);
    }

    public function test_highest_eligible_tier_wins_with_inclusive_boundary(): void
    {
        $this->assertSame('5.00', $this->quote(['quantity' => 10])['quantity_discount_percent']);
        $this->assertSame('12.00', $this->quote(['quantity' => 50])['quantity_discount_percent']);
        $this->assertSame('0.00', $this->quote(['quantity' => 9])['quantity_discount_percent']);
    }

    public function test_reseller_discount_applies_before_tier_discount(): void
    {
        $result = $this->quote(['customer_type' => 'Reseller', 'quantity' => 10]);

        $this->assertSame('1068750.00', $result['subtotal']);
        $this->assertSame('181250.00', $result['discount_amount']);
    }

    public function test_area_factor_applies_only_when_selling_unit_is_m2(): void
    {
        $pcsProduct = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Piece Fixture',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'is_active' => true,
        ]);

        $this->product->update(['selling_unit' => 'm2']);

        $result = $this->quote(['width' => 2, 'length' => 3]);

        $this->assertSame(6.0, $result['area']);
        $this->assertSame('625000.00', $result['subtotal']);
        $this->assertSame(0.0, $this->quote(['product_id' => $pcsProduct->id])['area']);
    }

    public function test_cost_and_profit_follow_the_chain_without_discounts(): void
    {
        $result = $this->quote(['customer_type' => 'Reseller', 'quantity' => 10]);

        $this->assertSame('720000.00', $result['cost']);
        $this->assertSame('348750.00', $result['profit']);
    }

    public function test_discount_amount_is_undiscounted_minus_final_subtotal(): void
    {
        $this->product->update(['selling_unit' => 'm2']);

        $result = $this->quote([
            'customer_type' => 'Reseller',
            'quantity' => 50,
            'width' => 2,
            'length' => 3,
        ]);

        $this->assertSame('24750000.00', $result['subtotal']);
        $this->assertSame('6500000.00', $result['discount_amount']);
    }

    public function test_m2_order_below_one_square_meter_is_charged_one_square_meter(): void
    {
        $this->product->update(['selling_unit' => 'm2']);

        $result = $this->quote(['width' => 0.5, 'length' => 0.5, 'quantity' => 1]);

        $this->assertSame(0.25, $result['area']);
        $this->assertSame('125000.00', $result['subtotal']);
        $this->assertSame('72000.00', $result['cost']);
        $this->assertSame('53000.00', $result['profit']);
    }

    public function test_m2_charge_stays_at_one_square_meter_when_raw_area_times_quantity_equals_the_floor(): void
    {
        $this->product->update(['selling_unit' => 'm2']);

        $result = $this->quote(['width' => 0.5, 'length' => 0.5, 'quantity' => 4]);

        $this->assertSame(0.25, $result['area']);
        $this->assertSame('200000.00', $result['subtotal']);
    }

    public function test_m2_order_above_one_square_meter_keeps_the_geometric_charge(): void
    {
        $this->product->update(['selling_unit' => 'm2']);

        $result = $this->quote(['width' => 2, 'length' => 3, 'quantity' => 2]);

        $this->assertSame(6.0, $result['area']);
        $this->assertSame('1250000.00', $result['subtotal']);
        $this->assertSame('744000.00', $result['cost']);
    }

    public function test_pcs_order_is_unaffected_by_the_area_floor(): void
    {
        $result = $this->quote(['quantity' => 3]);

        $this->assertSame(0.0, $result['area']);
        $this->assertSame('375000.00', $result['subtotal']);
        $this->assertSame('216000.00', $result['cost']);
    }

    public function test_reseller_chain_uses_the_charged_area_floor(): void
    {
        $this->product->update(['selling_unit' => 'm2']);

        $result = $this->quote([
            'customer_type' => 'Reseller',
            'width' => 0.5,
            'length' => 0.5,
            'quantity' => 1,
        ]);

        $this->assertSame('112500.00', $result['unit_price']);
        $this->assertSame('112500.00', $result['subtotal']);
        $this->assertSame('12500.00', $result['discount_amount']);
        $this->assertSame('72000.00', $result['cost']);
    }

    public function test_result_has_no_legacy_identity_keys(): void
    {
        $result = $this->quote();

        $this->assertArrayNotHasKey('pricing_id', $result);
        $this->assertArrayNotHasKey('finishing_id', $result);
        $this->assertArrayNotHasKey('cut_id', $result);
        $this->assertArrayNotHasKey('display_id', $result);
        $this->assertArrayNotHasKey('gross_subtotal', $result);
    }

    public function test_zero_or_negative_quantity_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->quote(['quantity' => 0]);
    }

    public function test_tier_percent_above_one_hundred_is_rejected(): void
    {
        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 100,
            'discount_percent' => 101,
        ]);

        $this->expectException(InvalidArgumentException::class);

        $this->quote(['quantity' => 100]);
    }

    public function test_missing_dimensions_for_m2_are_rejected(): void
    {
        $this->product->update(['selling_unit' => 'm2']);

        $this->expectException(InvalidArgumentException::class);

        $this->quote();
    }

    public function test_effective_unit_and_usage_prefer_pivot_overrides(): void
    {
        $this->assertSame('per_pcs', AttributeQuantities::effectiveUnit('per_pcs', 'per_m2'));
        $this->assertSame('per_m2', AttributeQuantities::effectiveUnit(null, 'per_m2'));
        $this->assertSame('0.0005', AttributeQuantities::effectiveUsage('0.0005', '0.0200'));
        $this->assertSame('0.0200', AttributeQuantities::effectiveUsage(null, '0.0200'));
        $this->assertNull(AttributeQuantities::effectiveUsage(null, null));
    }

    public function test_charge_and_stock_multipliers_use_different_m2_floors(): void
    {
        $this->assertSame(1.0, AttributeQuantities::multiplier('per_m2', 0.5, 1));
        $this->assertSame(0.5, AttributeQuantities::stockMultiplier('per_m2', 0.5, 1));
        $this->assertSame(3.0, AttributeQuantities::multiplier('per_m2', 0.5, 6));
        $this->assertSame(3.0, AttributeQuantities::stockMultiplier('per_m2', 0.5, 6));
    }

    public function test_pcs_sheet_and_flat_units_scale_by_quantity_or_not_at_all(): void
    {
        foreach (['per_pcs', 'per_sheet'] as $unit) {
            $this->assertSame(4.0, AttributeQuantities::multiplier($unit, 6.0, 4));
            $this->assertSame(4.0, AttributeQuantities::stockMultiplier($unit, 0.0, 4));
            $this->assertSame(3, AttributeQuantities::countFactor($unit, 3));
        }

        $this->assertSame(1.0, AttributeQuantities::multiplier('flat', 6.0, 5));
        $this->assertSame(1.0, AttributeQuantities::stockMultiplier('flat', 6.0, 5));
        $this->assertSame(1, AttributeQuantities::countFactor('flat', 5));
    }

    public function test_multipliers_keep_fractional_quantity_while_counts_stay_integer(): void
    {
        $this->assertSame(1.5, AttributeQuantities::multiplier('per_pcs', 0.0, 1.5));
        $this->assertSame(1.5, AttributeQuantities::stockMultiplier('per_pcs', 0.0, 1.5));
        $this->assertSame(3.0, AttributeQuantities::multiplier('per_m2', 2.0, 1.5));
        $this->assertSame(3.0, AttributeQuantities::stockMultiplier('per_m2', 2.0, 1.5));
        $this->assertSame(1.0, AttributeQuantities::multiplier('per_m2', 0.5, 1.5));
        $this->assertSame(0.75, AttributeQuantities::stockMultiplier('per_m2', 0.5, 1.5));
        $this->assertSame(2, AttributeQuantities::countFactor('per_pcs', 2));
    }

    public function test_unknown_pricing_unit_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AttributeQuantities::multiplier('unknown', 1.0, 1);
    }

    public function test_stands_are_per_pcs_not_flat(): void
    {
        $stand = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'X-Banner Stand',
            'type' => 'display',
            'price' => 85000,
            'cost' => 55000,
            'is_active' => true,
        ]);

        $unit = AttributeQuantities::effectiveUnit(null, (string) $stand->fresh()->pricing_unit);

        $this->assertSame('per_pcs', $unit);
        $this->assertSame(2.0, AttributeQuantities::multiplier($unit, 0.0, 2));
    }

    public function test_safe_yield_and_area_fall_back_without_flooring_area(): void
    {
        $this->assertSame(1.0, AttributeQuantities::safeYield(null));
        $this->assertSame(1.0, AttributeQuantities::safeYield('0'));
        $this->assertSame(1.0, AttributeQuantities::safeYield('-2'));
        $this->assertSame(2.0, AttributeQuantities::safeYield('2.0000'));
        $this->assertSame(0.5, AttributeQuantities::area(0.5, 1.0));
        $this->assertSame(6.0, AttributeQuantities::area(2.0, 3.0));
    }

    public function test_baliho_line_uses_each_units_multiplier_and_fractional_material_cost(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Baliho Vinyl',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'price' => '50000.00',
            'cost' => '28000.00',
            'is_active' => true,
        ]);
        $vinyl = $this->lineMaterial('Vinyl 440g', '32000.00', '18000.00');
        $product->materials()->sync([$vinyl->id => ['yield_quantity' => '1.0000']]);
        $liquid = $this->lineMaterial('Laminating Cair', '90000.00', '45000.00');
        $glossy = $this->lineAttribute('Laminating Glossy', 'per_m2', 3000, 1500, $liquid->id, '0.0200');
        $eyelets = $this->lineAttribute('Mata Ayam', 'per_pcs', 2000, 900);
        $pocket = $this->lineAttribute('Selongsong', 'per_pcs', 5000, 2000);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => $vinyl->id,
            'selected_attributes' => [$glossy->id, $eyelets->id, $pocket->id],
            'attribute_quantities' => [$glossy->id => 1, $eyelets->id => 4, $pocket->id => 1],
            'quantity' => 1,
            'width' => 3,
            'length' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(6.0, $result['charge_multiplier']);
        $this->assertSame('523000.00', $result['gross_sell']);
        $this->assertSame('523000.00', $result['subtotal']);
        $this->assertSame('87166.67', $result['unit_price']);
        $this->assertSame('296000.00', $result['cost']);
        $this->assertSame('227000.00', $result['profit']);
        $this->assertSame('18000.00', $result['attribute_charges'][0]['sell']);
        $this->assertSame('14400.00', $result['attribute_charges'][0]['cost']);
        $this->assertSame('8000.00', $result['attribute_charges'][1]['sell']);
        $this->assertSame('5000.00', $result['attribute_charges'][2]['sell']);
    }

    public function test_id_card_uses_per_pcs_override_and_usage_for_both_sides(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'ID Card PVC',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '3500.00',
            'is_active' => true,
        ]);
        $pvc = $this->lineMaterial('PVC ID Card', '5000.00', '2000.00');
        $product->materials()->sync([$pvc->id => ['yield_quantity' => '1.0000']]);
        $liquid = $this->lineMaterial('Laminating Cair', '90000.00', '45000.00');
        $glossy = $this->lineAttribute('Laminating Glossy', 'per_m2', 3000, 1500, $liquid->id, '0.0200');
        $cut = $this->lineAttribute('Potong Custom', 'per_pcs', 4000, 1600);
        $product->compatibleAttributes()->sync([
            $glossy->id => ['pricing_unit' => 'per_pcs', 'material_usage_per_unit' => '0.0005'],
            $cut->id => ['pricing_unit' => 'per_pcs'],
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => $pvc->id,
            'selected_attributes' => [$glossy->id, $cut->id],
            'attribute_quantities' => [$glossy->id => 2, $cut->id => 1],
            'quantity' => 10,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('250000.00', $result['subtotal']);
        $this->assertSame('25000.00', $result['unit_price']);
        $this->assertSame('101450.00', $result['cost']);
        $this->assertSame('30450.00', $result['attribute_charges'][0]['cost']);
    }

    public function test_brochure_applies_yield_and_tier_after_gross(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Brosur A5 Full Colour',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '3500.00',
            'cost' => '1200.00',
            'is_active' => true,
        ]);
        $paper = $this->lineMaterial('Art Paper 150g A4', '1800.00', '600.00');
        $product->materials()->sync([$paper->id => ['yield_quantity' => '2.0000']]);
        $cut = $this->lineAttribute('Potong Custom', 'per_pcs', 1000, 400);
        $fold = $this->lineAttribute('Lipat', 'per_pcs', 500, 200);
        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 100,
            'discount_percent' => 5,
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => $paper->id,
            'selected_attributes' => [$cut->id, $fold->id],
            'quantity' => 100,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('590000.00', $result['gross_sell']);
        $this->assertSame('560500.00', $result['subtotal']);
        // unit_price is the pre-tier blended price per charge unit.
        $this->assertSame('5900.00', $result['unit_price']);
        $this->assertSame('210000.00', $result['cost']);
    }

    public function test_x_banner_stand_is_per_pcs_and_scales_with_quantity(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'X-Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '175000.00',
            'cost' => '110000.00',
            'is_active' => true,
        ]);
        $flexi = $this->lineMaterial('Flexi China 280g', '15000.00', '8000.00');
        $product->materials()->sync([$flexi->id => ['yield_quantity' => '1.0000']]);
        $stand = $this->lineAttribute('X-Banner Stand', 'per_pcs', 85000, 55000);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => $flexi->id,
            'selected_attributes' => [$stand->id],
            'quantity' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('550000.00', $result['gross_sell']);
        $this->assertSame('550000.00', $result['subtotal']);
        $this->assertSame('346000.00', $result['cost']);
        $this->assertSame('204000.00', $result['profit']);
        $this->assertSame('170000.00', $result['attribute_charges'][0]['sell']);
    }

    public function test_flat_fee_is_charged_once_and_ignores_count(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Order Level Fee',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '0.00',
            'cost' => '0.00',
            'is_active' => true,
        ]);
        $fee = $this->lineAttribute('Admin Fee', 'flat', 10000, 4000);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$fee->id],
            'attribute_quantities' => [$fee->id => 5],
            'quantity' => 3,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(5, $result['attribute_charges'][0]['quantity']);
        $this->assertSame('flat', $result['attribute_charges'][0]['pricing_unit']);
        $this->assertSame(1.0, $result['attribute_charges'][0]['multiplier']);
        $this->assertSame('10000.00', $result['attribute_charges'][0]['sell']);
        $this->assertSame('10000.00', $result['subtotal']);
        $this->assertSame('4000.00', $result['cost']);
    }

    public function test_reseller_then_tier_and_blended_unit_price(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Discounted Fixture',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '5000.00',
            'is_active' => true,
        ]);
        $attribute = $this->lineAttribute('Finishing', 'per_pcs', 5000, 2000);
        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 10,
            'discount_percent' => 5,
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'attribute_quantities' => [$attribute->id => 2],
            'quantity' => 10,
            'customer_type' => 'Reseller',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('200000.00', $result['gross_sell']);
        $this->assertSame('18000.00', $result['unit_price']);
        $this->assertSame('171000.00', $result['subtotal']);
        $this->assertSame('29000.00', $result['discount_amount']);
        $this->assertSame('9000.00', $result['unit_cost']);
    }

    public function test_one_square_meter_floor_applies_to_charge_and_cost_but_not_reported_area(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Small Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '5000.00',
            'is_active' => true,
        ]);
        $attribute = $this->lineAttribute('Laminating', 'per_m2', 1000, 500);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'quantity' => 1,
            'width' => 0.5,
            'length' => 0.5,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(0.25, $result['area']);
        $this->assertSame(1.0, $result['charge_multiplier']);
        $this->assertSame(1.0, $result['attribute_charges'][0]['multiplier']);
        $this->assertSame('11000.00', $result['gross_sell']);
        $this->assertSame('5500.00', $result['cost']);
    }

    public function test_fractional_quantity_is_not_truncated(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Fractional Quantity',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '5000.00',
            'is_active' => true,
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1.5,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(1.5, $result['charge_multiplier']);
        $this->assertSame('10000.00', $result['unit_price']);
        $this->assertSame('15000.00', $result['subtotal']);
    }

    public function test_legacy_linked_attribute_with_null_usage_uses_unit_one_for_cost(): void
    {
        $linkedMaterial = $this->lineMaterial('Legacy Laminating', '90000.00', '45000.00');
        $attribute = $this->lineAttribute('Legacy Finishing', 'per_pcs', 0, 0, $linkedMaterial->id, null);
        $this->product->update([
            'selling_unit' => 'm2',
            'price' => '0.00',
            'cost' => '0.00',
        ]);

        $cases = [
            'per_pcs' => '180000.00',
            'per_m2' => '1080000.00',
            'per_sheet' => '180000.00',
            'flat' => '45000.00',
        ];

        foreach ($cases as $unit => $expectedCost) {
            $attribute->update(['pricing_unit' => $unit]);

            $result = $this->quote([
                'material_id' => null,
                'selected_attributes' => [$attribute->id],
                'attribute_quantities' => [$attribute->id => 2],
                'quantity' => 2,
                'width' => 3,
                'length' => 2,
            ]);

            $this->assertSame($expectedCost, $result['cost'], $unit);
            $this->assertSame($expectedCost, $result['attribute_charges'][0]['cost'], $unit);
        }
    }

    public function test_per_m2_attribute_on_a_non_m2_product_is_rejected(): void
    {
        $attribute = $this->lineAttribute('Laminating', 'per_m2', 1000, 500);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Atribut per m2 memerlukan lebar dan panjang.');

        $this->service->calculate([
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'selected_attributes' => [$attribute->id],
            'quantity' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);
    }

    private function lineMaterial(string $name, string $price, string $cost): Material
    {
        return Material::create([
            'name' => $name,
            'product_category_id' => $this->material->product_category_id,
            'price' => $price,
            'cost' => $cost,
            'is_active' => true,
        ]);
    }

    private function lineAttribute(
        string $name,
        string $unit,
        float $price,
        float $cost,
        ?string $materialId = null,
        ?string $usage = null
    ): Attribute {
        return Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => $name,
            'type' => 'finishing',
            'price' => $price,
            'cost' => $cost,
            'material_id' => $materialId,
            'pricing_unit' => $unit,
            'material_usage_per_unit' => $usage,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function quote(array $overrides = []): array
    {
        return $this->service->calculate(array_merge([
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'selected_attributes' => [$this->attributeA->id, $this->attributeB->id],
            'quantity' => 1,
            'width' => 0,
            'length' => 0,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ], $overrides));
    }
}
