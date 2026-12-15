<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\InvalidVariantSelectionException;
use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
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

    public function test_legacy_baseline_exposes_v2_neutral_fields(): void
    {
        $result = $this->quote();

        $this->assertSame('125000.00', $result['subtotal']);
        $this->assertSame('72000.00', $result['cost']);
        $this->assertSame('125000.00', $result['applied_unit_price']);
        $this->assertSame('0.00', $result['setup_fee']);
        $this->assertSame('0.00', $result['setup_cost']);
        $this->assertSame('0.00', $result['bom_sell']);
        $this->assertSame('0.00', $result['bom_cost']);
        $this->assertSame('percent_discount', $result['tier_pricing_mode']);
        $this->assertFalse($result['min_charge_applied']);
        $this->assertSame(1, $result['sides']);
        $this->assertSame(1, $result['page_count']);
        $this->assertNull($result['variant_id']);
        $this->assertNull($result['variant_name']);
        $this->assertSame('0.00', $result['quantity_discount_percent']);
        $this->assertSame('0.00', $result['discount_amount']);
    }

    public function test_meter_lari_prices_by_length_with_and_without_fixed_roll_width(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'DTF Meter Lari',
            'selling_unit' => 'meter_lari',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '4000.00',
            'fixed_roll_width' => '0.6000',
            'is_active' => true,
        ]);

        $withRoll = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 3,
            'width' => 99,
            'length' => 2.5,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(7.5, $withRoll['charge_multiplier']);
        $this->assertSame(1.5, $withRoll['area']);
        $this->assertSame('75000.00', $withRoll['product_sell']);
        $this->assertSame('30000.00', $withRoll['cost']);
        $this->assertSame('10000.00', $withRoll['unit_price']);
        $this->assertSame('10000.00', $withRoll['applied_unit_price']);

        $attribute = $this->lineAttribute('Laminating Meter', 'per_m2', 1000, 400);
        $withAttribute = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'quantity' => 3,
            'length' => 2.5,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(4.5, $withAttribute['attribute_charges'][0]['multiplier']);
        $this->assertSame('79500.00', $withAttribute['subtotal']);
        $this->assertSame('31800.00', $withAttribute['cost']);

        $product->update(['fixed_roll_width' => null]);

        $withoutRoll = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 2,
            'length' => 2.5,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(5.0, $withoutRoll['charge_multiplier']);
        $this->assertSame(0.0, $withoutRoll['area']);
        $this->assertSame('50000.00', $withoutRoll['subtotal']);
        $this->assertSame('20000.00', $withoutRoll['cost']);

        try {
            $this->service->calculate([
                'product_id' => $product->id,
                'material_id' => null,
                'selected_attributes' => [$attribute->id],
                'quantity' => 1,
                'length' => 2.5,
                'customer_type' => 'Reguler',
                'branch_id' => $this->branch->id,
            ]);
            $this->fail('A meter_lari per_m2 attribute without area must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Atribut per m2 memerlukan lebar dan panjang.', $exception->getMessage());
        }
    }

    public function test_meter_lari_requires_positive_length(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Meter Lari No Length',
            'selling_unit' => 'meter_lari',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '4000.00',
            'fixed_roll_width' => '0.6000',
            'is_active' => true,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Panjang harus lebih besar dari nol untuk perhitungan meter lari.');

        $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'length' => 0,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);
    }

    public function test_min_charge_unit_zero_disables_m2_floor(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'No Floor Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '5000.00',
            'min_charge_unit' => '0.0000',
            'is_active' => true,
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'width' => 0.5,
            'length' => 0.5,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(0.25, $result['area']);
        $this->assertSame(0.25, $result['charge_multiplier']);
        $this->assertSame('2500.00', $result['subtotal']);
        $this->assertSame('1250.00', $result['cost']);
        $this->assertSame('10000.00', $result['unit_price']);
    }

    public function test_min_charge_mode_per_piece_applies_floor_per_piece(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Per Piece Floor Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '5000.00',
            'min_charge_unit' => '1.0000',
            'min_charge_mode' => 'per_piece',
            'is_active' => true,
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 2,
            'width' => 0.5,
            'length' => 0.5,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(0.25, $result['area']);
        $this->assertSame(2.0, $result['charge_multiplier']);
        $this->assertSame('20000.00', $result['subtotal']);
        $this->assertSame('10000.00', $result['cost']);
        $this->assertSame('10000.00', $result['unit_price']);
    }

    public function test_min_charge_amount_floor_flags_and_discount_amount_stay_non_negative(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Minimum Rp Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '4000.00',
            'min_charge_amount' => '50000.00',
            'is_active' => true,
        ]);

        $floored = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'customer_type' => 'Reseller',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertTrue($floored['min_charge_applied']);
        $this->assertSame('1000.00', $floored['discount_amount']);
        $this->assertSame('9000.00', $floored['unit_price']);
        $this->assertSame('50000.00', $floored['applied_unit_price']);
        $this->assertSame('50000.00', $floored['subtotal']);
        $this->assertSame('4000.00', $floored['cost']);
        $this->assertSame('46000.00', $floored['profit']);

        $product->update(['min_charge_amount' => '5000.00']);

        $unfloored = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'customer_type' => 'Reseller',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertFalse($unfloored['min_charge_applied']);
        $this->assertSame('1000.00', $unfloored['discount_amount']);
        $this->assertSame('9000.00', $unfloored['subtotal']);
        $this->assertSame('9000.00', $unfloored['applied_unit_price']);

        $product->update(['min_charge_amount' => '9000.00']);

        $equal = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'customer_type' => 'Reseller',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertFalse($equal['min_charge_applied']);
    }

    public function test_setup_fee_is_added_once_undiscounted_and_setup_cost_is_in_cogs(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Plate Fee Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '5000.00',
            'setup_fee' => '25000.00',
            'setup_cost' => '7000.00',
            'is_active' => true,
        ]);
        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 3,
            'discount_percent' => 10,
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 3,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('30000.00', $result['gross_sell']);
        $this->assertSame('3000.00', $result['discount_amount']);
        $this->assertSame('52000.00', $result['subtotal']);
        $this->assertSame('22000.00', $result['cost']);
        $this->assertSame('30000.00', $result['profit']);
        $this->assertSame('10000.00', $result['unit_price']);
        $this->assertSame('9000.00', $result['applied_unit_price']);
        $this->assertSame('25000.00', $result['setup_fee']);
        $this->assertSame('7000.00', $result['setup_cost']);
        $this->assertFalse($result['min_charge_applied']);
    }

    public function test_double_sided_multiplies_print_price_and_cost_but_not_material(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Duplex Brochure',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '4000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.8000',
            'is_active' => true,
        ]);
        $paper = $this->lineMaterial('Duplex Paper', '2000.00', '1000.00');
        $product->materials()->sync([$paper->id => ['yield_quantity' => '2.0000']]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => $paper->id,
            'quantity' => 2,
            'sides' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(2, $result['sides']);
        $this->assertSame('38000.00', $result['product_sell']);
        $this->assertSame('15400.00', $result['cost']);
        $this->assertSame('19000.00', $result['unit_price']);
        $this->assertSame('7700.00', $result['unit_cost']);

        $product->update(['supports_double_sided' => false]);

        $singleSided = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => $paper->id,
            'quantity' => 2,
            'sides' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(1, $singleSided['sides']);
        $this->assertSame('22000.00', $singleSided['product_sell']);
        $this->assertSame('9000.00', $singleSided['cost']);
    }

    public function test_supports_pages_computes_sheets_per_unit_for_sides_and_pages_per_sheet(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Book Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '1000.00',
            'cost' => '400.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.0000',
            'supports_pages' => true,
            'default_pages' => 40,
            'pages_per_sheet' => 1,
            'is_active' => true,
        ]);

        $singleSided = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(40, $singleSided['page_count']);
        $this->assertSame(1, $singleSided['sides']);
        $this->assertSame('40000.00', $singleSided['subtotal']);
        $this->assertSame('16000.00', $singleSided['cost']);

        $doubleSided = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'page_count' => 40,
            'sides' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(40, $doubleSided['page_count']);
        $this->assertSame(2, $doubleSided['sides']);
        $this->assertSame('20000.00', $doubleSided['subtotal']);
        $this->assertSame('8000.00', $doubleSided['cost']);

        $product->update(['pages_per_sheet' => 2]);

        $twoUp = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'page_count' => 40,
            'sides' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('10000.00', $twoUp['subtotal']);
        $this->assertSame('4000.00', $twoUp['cost']);

        $unsupported = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Not A Book',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '1000.00',
            'cost' => '400.00',
            'supports_pages' => false,
            'is_active' => true,
        ]);

        $ignored = $this->service->calculate([
            'product_id' => $unsupported->id,
            'material_id' => null,
            'quantity' => 1,
            'page_count' => 40,
            'sides' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(1, $ignored['page_count']);
        $this->assertSame(1, $ignored['sides']);
        $this->assertSame('1000.00', $ignored['subtotal']);
    }

    public function test_fixed_tier_replaces_base_sell_and_preserves_sides_pages_variant_delta_and_reseller(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Fixed Tier Book',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '4000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
            'is_active' => true,
        ]);
        $paper = $this->lineMaterial('Fixed Tier Paper', '5000.00', '2000.00');
        $product->materials()->sync([$paper->id => ['yield_quantity' => '1.0000']]);
        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 2,
            'discount_percent' => 0,
            'tier_basis' => 'quantity',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '8000.00',
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Large',
            'price_delta' => '1000.00',
            'cost_delta' => '300.00',
            'is_active' => true,
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => $paper->id,
            'variant_id' => $variant->id,
            'quantity' => 2,
            'sides' => 2,
            'page_count' => 4,
            'customer_type' => 'Reseller',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('fixed_unit_price', $result['tier_pricing_mode']);
        $this->assertSame('0.00', $result['quantity_discount_percent']);
        $this->assertSame('50000.00', $result['gross_sell']);
        $this->assertSame('5000.00', $result['discount_amount']);
        $this->assertSame('45000.00', $result['subtotal']);
        $this->assertSame('32600.00', $result['cost']);
        $this->assertSame('12400.00', $result['profit']);
        $this->assertSame('22500.00', $result['unit_price']);
        $this->assertSame('22500.00', $result['applied_unit_price']);
        $this->assertSame(2, $result['sides']);
        $this->assertSame(4, $result['page_count']);
        $this->assertSame($variant->id, $result['variant_id']);
        $this->assertSame('Large', $result['variant_name']);
    }

    public function test_charge_units_tier_triggers_on_area_with_quantity_one(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Area Tier Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '5000.00',
            'is_active' => true,
        ]);
        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 50,
            'discount_percent' => 10,
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'percent_discount',
        ]);
        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 80,
            'discount_percent' => 20,
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'percent_discount',
        ]);

        $large = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'width' => 10,
            'length' => 10,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(100.0, $large['charge_multiplier']);
        $this->assertSame('20.00', $large['quantity_discount_percent']);
        $this->assertSame('200000.00', $large['discount_amount']);
        $this->assertSame('800000.00', $large['subtotal']);
        $this->assertSame('500000.00', $large['cost']);
        $this->assertSame('10000.00', $large['unit_price']);
        $this->assertSame('8000.00', $large['applied_unit_price']);

        $small = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'width' => 5,
            'length' => 5,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('0.00', $small['quantity_discount_percent']);
        $this->assertSame('0.00', $small['discount_amount']);
        $this->assertSame('250000.00', $small['subtotal']);
    }

    public function test_bom_cost_and_include_price_sell_for_all_usage_bases(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Composite Book',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '5000.00',
            'supports_pages' => true,
            'default_pages' => 4,
            'pages_per_sheet' => 1,
            'is_active' => true,
        ]);
        $bomMaterials = [
            'per_unit' => $this->lineMaterial('BOM Per Unit', '300.00', '100.00'),
            'per_page' => $this->lineMaterial('BOM Per Page', '80.00', '40.00'),
            'per_sheet' => $this->lineMaterial('BOM Per Sheet', '50.00', '20.00'),
            'flat' => $this->lineMaterial('BOM Flat', '30.00', '10.00'),
        ];
        $bomConfig = [
            'per_unit' => ['0.5', true],
            'per_page' => ['0.25', true],
            'per_sheet' => ['1.5', false],
            'flat' => ['3', true],
        ];

        foreach ($bomConfig as $basis => [$usage, $includePrice]) {
            ProductBomItem::create([
                'product_id' => $product->id,
                'material_id' => $bomMaterials[$basis]->id,
                'usage_per_unit' => $usage,
                'usage_basis' => $basis,
                'include_price' => $includePrice,
            ]);
        }

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 2,
            'width' => 1,
            'length' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('550.00', $result['bom_cost']);
        $this->assertSame('850.00', $result['bom_sell']);
        $this->assertSame('160850.00', $result['subtotal']);
        $this->assertSame('80550.00', $result['cost']);
        $this->assertSame('80300.00', $result['profit']);
        $this->assertSame('20137.50', $result['unit_cost']);
    }

    public function test_soft_deleted_bom_material_keeps_historical_bom_cost_and_sell(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Retired BOM Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '0.00',
            'cost' => '0.00',
            'is_active' => true,
        ]);
        $bomMaterial = $this->lineMaterial('Retired BOM Material', '300.00', '100.00');
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);
        $bomMaterial->delete();

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertTrue(is_finite((float) $result['cost']));
        $this->assertSame('600.00', $result['bom_sell']);
        $this->assertSame('200.00', $result['bom_cost']);
        $this->assertSame('600.00', $result['subtotal']);
        $this->assertSame('200.00', $result['cost']);
    }

    public function test_soft_deleted_variant_linked_material_keeps_historical_cost(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Retired Variant Material Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '3000.00',
            'is_active' => true,
        ]);
        $linked = $this->lineMaterial('Retired Variant Material', '9000.00', '2000.00');
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL Hitam',
            'price_delta' => '0.00',
            'cost_delta' => '1000.00',
            'material_id' => $linked->id,
            'is_active' => true,
        ]);
        $linked->delete();

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'variant_id' => $variant->id,
            'quantity' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertTrue(is_finite((float) $result['cost']));
        $this->assertSame($variant->id, $result['variant_id']);
        $this->assertSame('20000.00', $result['subtotal']);
        $this->assertSame('8000.00', $result['product_cost']);
        $this->assertSame('12000.00', $result['cost']);
    }

    public function test_meter_lari_bom_per_unit_uses_length_raw_units(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Meter Lari BOM',
            'selling_unit' => 'meter_lari',
            'product_category_id' => $this->material->product_category_id,
            'price' => '1000.00',
            'cost' => '500.00',
            'fixed_roll_width' => '0.5000',
            'is_active' => true,
        ]);
        $bomMaterial = $this->lineMaterial('Meter Lari Film', '300.00', '100.00');
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '2',
            'usage_basis' => 'per_unit',
            'include_price' => false,
        ]);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 2,
            'length' => 3,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('1200.00', $result['bom_cost']);
        $this->assertSame('0.00', $result['bom_sell']);
        $this->assertSame('6000.00', $result['subtotal']);
        $this->assertSame('4200.00', $result['cost']);
    }

    public function test_variant_deltas_clamp_at_zero_and_linked_material_adds_cost_only(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Variant Apparel',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '3000.00',
            'is_active' => true,
        ]);
        $linked = $this->lineMaterial('Blank Shirt', '9000.00', '2000.00');
        $positive = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL Hitam',
            'price_delta' => '5000.00',
            'cost_delta' => '1000.00',
            'material_id' => $linked->id,
            'is_active' => true,
        ]);
        $clamped = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Clearance',
            'price_delta' => '-50000.00',
            'cost_delta' => '-50000.00',
            'is_active' => true,
        ]);

        $positiveResult = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'variant_id' => $positive->id,
            'quantity' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame($positive->id, $positiveResult['variant_id']);
        $this->assertSame('XL Hitam', $positiveResult['variant_name']);
        $this->assertSame('30000.00', $positiveResult['product_sell']);
        $this->assertSame('8000.00', $positiveResult['product_cost']);
        $this->assertSame('12000.00', $positiveResult['cost']);
        $this->assertSame('30000.00', $positiveResult['subtotal']);
        $this->assertSame('18000.00', $positiveResult['profit']);
        $this->assertSame('0.00', $positiveResult['bom_sell']);
        $this->assertSame('15000.00', $positiveResult['unit_price']);
        $this->assertSame('6000.00', $positiveResult['unit_cost']);

        $clampedResult = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'variant_id' => $clamped->id,
            'quantity' => 2,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame('0.00', $clampedResult['product_sell']);
        $this->assertSame('0.00', $clampedResult['product_cost']);
        $this->assertSame('0.00', $clampedResult['subtotal']);
        $this->assertSame('0.00', $clampedResult['cost']);
        $this->assertSame('0.00', $clampedResult['profit']);
        $this->assertSame('0.00', $clampedResult['unit_price']);
        $this->assertSame('0.00', $clampedResult['unit_cost']);
    }

    public function test_per_sheet_attribute_multiplier_scales_with_sheets_per_unit(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Per Sheet Finishing',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '0.00',
            'cost' => '0.00',
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
            'is_active' => true,
        ]);
        $attribute = $this->lineAttribute('Laminating Per Sheet', 'per_sheet', 1000, 400);

        $result = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'quantity' => 2,
            'page_count' => 4,
            'sides' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(8.0, $result['attribute_charges'][0]['multiplier']);
        $this->assertSame('per_sheet', $result['attribute_charges'][0]['pricing_unit']);
        $this->assertSame('8000.00', $result['attribute_charges'][0]['sell']);
        $this->assertSame('3200.00', $result['attribute_charges'][0]['cost']);
        $this->assertSame('8000.00', $result['subtotal']);
        $this->assertSame('3200.00', $result['cost']);
    }

    public function test_per_m2_attribute_uses_product_min_charge_modes(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Attribute Floor Product',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'price' => '0.00',
            'cost' => '0.00',
            'min_charge_unit' => '2.0000',
            'min_charge_mode' => 'per_piece',
            'is_active' => true,
        ]);
        $attribute = $this->lineAttribute('Laminating Floor', 'per_m2', 1000, 400);

        $perPiece = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'quantity' => 3,
            'width' => 0.5,
            'length' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(6.0, $perPiece['charge_multiplier']);
        $this->assertSame(6.0, $perPiece['attribute_charges'][0]['multiplier']);
        $this->assertSame('6000.00', $perPiece['subtotal']);
        $this->assertSame('2400.00', $perPiece['cost']);

        $product->update(['min_charge_mode' => 'total']);

        $total = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'quantity' => 3,
            'width' => 0.5,
            'length' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(2.0, $total['charge_multiplier']);
        $this->assertSame(2.0, $total['attribute_charges'][0]['multiplier']);
        $this->assertSame('2000.00', $total['subtotal']);
        $this->assertSame('800.00', $total['cost']);

        $product->update([
            'min_charge_unit' => '0.0000',
            'min_charge_mode' => 'total',
        ]);

        $noFloor = $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'quantity' => 1,
            'width' => 0.2,
            'length' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);

        $this->assertSame(0.2, $noFloor['charge_multiplier']);
        $this->assertSame(0.2, $noFloor['attribute_charges'][0]['multiplier']);
        $this->assertSame('200.00', $noFloor['subtotal']);
        $this->assertSame('80.00', $noFloor['cost']);
    }

    public function test_calculate_requires_variant_when_active_variants_exist(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Variant Required Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '3000.00',
            'is_active' => true,
        ]);
        ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Standard',
            'is_active' => true,
        ]);

        $this->expectException(InvalidVariantSelectionException::class);
        $this->expectExceptionMessage('Varian wajib dipilih untuk produk ini.');

        $this->service->calculate([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ]);
    }

    public function test_calculate_rejects_inactive_and_foreign_variants_unless_allowlisted(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Variant Allowance Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '3000.00',
            'is_active' => true,
        ]);
        $active = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Active',
            'price_delta' => '1000.00',
            'is_active' => true,
        ]);
        $inactive = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Retired',
            'price_delta' => '2000.00',
            'is_active' => false,
        ]);
        $otherProduct = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Other Variant Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '3000.00',
            'is_active' => true,
        ]);
        $foreign = ProductVariant::create([
            'product_id' => $otherProduct->id,
            'name' => 'Foreign',
            'is_active' => true,
        ]);

        $base = [
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ];

        try {
            $this->service->calculate($base + ['variant_id' => $inactive->id]);
            $this->fail('An inactive variant must be rejected without allowance.');
        } catch (InvalidVariantSelectionException $exception) {
            $this->assertSame('Varian tidak aktif atau tidak ditemukan.', $exception->getMessage());
        }

        try {
            $this->service->calculate($base + ['variant_id' => $foreign->id]);
            $this->fail('A foreign variant must be rejected.');
        } catch (InvalidVariantSelectionException $exception) {
            $this->assertSame('Varian tidak aktif atau tidak ditemukan.', $exception->getMessage());
        }

        $allowed = $this->service->calculate($base + [
            'variant_id' => $inactive->id,
            'inactive_variant_allowance' => [$inactive->id],
        ]);
        $this->assertSame($inactive->id, $allowed['variant_id']);
        $this->assertSame('12000.00', $allowed['subtotal']);

        $activeResult = $this->service->calculate($base + ['variant_id' => $active->id]);
        $this->assertSame($active->id, $activeResult['variant_id']);
        $this->assertSame('11000.00', $activeResult['subtotal']);

        $resolved = $this->service->resolveVariant($product, $active->id);
        $this->assertSame($active->id, $resolved?->id);
    }

    public function test_calculate_handles_products_with_no_active_variants_and_inactive_allowance(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'No Active Variants Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '10000.00',
            'cost' => '3000.00',
            'is_active' => true,
        ]);
        $retired = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Retired',
            'price_delta' => '1500.00',
            'is_active' => false,
        ]);

        $base = [
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ];

        $plain = $this->service->calculate($base);
        $this->assertNull($plain['variant_id']);
        $this->assertSame('10000.00', $plain['subtotal']);

        try {
            $this->service->calculate($base + ['variant_id' => $retired->id]);
            $this->fail('A variant on a product without active variants must be rejected.');
        } catch (InvalidVariantSelectionException $exception) {
            $this->assertSame('Produk ini tidak memiliki varian aktif.', $exception->getMessage());
        }

        $allowed = $this->service->calculate($base + [
            'variant_id' => $retired->id,
            'inactive_variant_allowance' => [$retired->id],
        ]);
        $this->assertSame($retired->id, $allowed['variant_id']);
        $this->assertSame('11500.00', $allowed['subtotal']);
    }

    public function test_resolve_tier_normalizes_iterable_winners_and_validates_fields(): void
    {
        $tiers = [
            [
                'min_qty' => 10,
                'tier_basis' => 'quantity',
                'pricing_mode' => 'percent_discount',
                'discount_percent' => 5,
                'unit_price' => null,
            ],
            [
                'min_qty' => 50,
                'tier_basis' => 'charge_units',
                'pricing_mode' => 'fixed_unit_price',
                'discount_percent' => 0,
                'unit_price' => 4000,
            ],
        ];

        $winner = $this->service->resolveTier($this->product, 10, 100, $tiers);

        $this->assertSame([
            'min_qty' => 50,
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'fixed_unit_price',
            'discount_percent' => 0.0,
            'unit_price' => 4000.0,
        ], $winner);

        $this->assertNull($this->service->resolveTier($this->product, 5, 40, $tiers));

        try {
            $this->service->resolveTier($this->product, 10, 100, [[
                'min_qty' => 10,
                'tier_basis' => 'quantity',
                'pricing_mode' => 'percent_discount',
                'discount_percent' => 101,
            ]]);
            $this->fail('A tier percent above 100 must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Persentase diskon jumlah harus antara 0 dan 100.', $exception->getMessage());
        }

        try {
            $this->service->resolveTier($this->product, 10, 100, [[
                'min_qty' => 10,
                'tier_basis' => 'quantity',
                'pricing_mode' => 'fixed_unit_price',
                'discount_percent' => 0,
                'unit_price' => null,
            ]]);
            $this->fail('A fixed tier without unit_price must be rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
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
