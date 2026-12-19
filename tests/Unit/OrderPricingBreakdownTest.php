<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Modules\Sales\Queries\OrderPricingBreakdown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrderPricingBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'Pricing Branch',
            'code' => Str::upper(Str::random(6)),
        ]);
        $this->category = ProductCategory::create([
            'name' => 'Pricing Category',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function product(string $sellingUnit = 'pcs', float $price = 0.0, array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'branch_id' => $this->branch->id,
            'name' => 'Pricing Product',
            'selling_unit' => $sellingUnit,
            'product_category_id' => $this->category->id,
            'price' => $price,
            'cost' => 0,
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
        ], $overrides));
    }

    private function material(float $price = 0.0, ?float $branchPrice = null, float $cost = 0.0): Material
    {
        $material = Material::create([
            'name' => 'Pricing Material',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'price' => $price,
            'cost' => $cost,
        ]);

        if ($branchPrice !== null) {
            MaterialBranchStock::create([
                'material_id' => $material->id,
                'branch_id' => $this->branch->id,
                'current_stock' => 100,
                'min_stock' => 1,
                'price' => $branchPrice,
                'cost' => 0,
            ]);
        }

        return $material;
    }

    private function attribute(string $name, float $price, ?string $materialId = null): Attribute
    {
        return Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => $name,
            'type' => 'finishing',
            'price' => $price,
            'cost' => 0,
            'is_active' => true,
            'material_id' => $materialId,
        ]);
    }

    /**
     * @param  list<string>  $selectedIds
     * @param  array<string, int>  $quantities
     * @param  array<string, float>  $snapshot
     */
    private function order(
        Product $product,
        float $subtotal,
        array $selectedIds = [],
        array $quantities = [],
        array $snapshot = []
    ): Order {
        $customer = Customer::create(['name' => 'Pricing Customer']);
        $invoice = Invoice::create([
            'invoice_number' => 'INV-PRICE-'.Str::upper(Str::random(8)),
            'branch_id' => $this->branch->id,
            'created_date' => now(),
            'customer_id' => $customer->id,
        ]);

        $order = Order::create([
            'invoice_id' => $invoice->id,
            'ordered_at' => now(),
            'product_id' => $product->id,
            'subtotal' => $subtotal,
            'area' => $snapshot['area'] ?? 0,
            'quantity' => $snapshot['quantity'] ?? 1,
            'reseller_discount_percent' => $snapshot['reseller'] ?? 0,
            'quantity_discount_percent' => $snapshot['tier'] ?? 0,
            'discount_amount' => $snapshot['discount_amount'] ?? 0,
            'selected_attributes' => $selectedIds,
            'attribute_quantities' => $quantities,
            'design_mode' => 'design_service',
            'design_fee' => $snapshot['design_fee'] ?? 0,
            'variant_id' => $snapshot['variant_id'] ?? null,
            'variant_name' => $snapshot['variant_name'] ?? null,
            'sides' => $snapshot['sides'] ?? 1,
            'page_count' => $snapshot['page_count'] ?? 1,
            'setup_fee' => $snapshot['setup_fee'] ?? 0,
        ]);
        $order->setRelation('product', $product);

        return $order;
    }

    /** @param iterable<Order> $orders */
    private function resolve(iterable $orders): array
    {
        return (new OrderPricingBreakdown)->resolveMany($orders, $this->branch->id);
    }

    public function test_area_line_uses_area_times_quantity_and_floor(): void
    {
        $product = $this->product('m2', 40);
        $attribute = $this->attribute('Laminating Glossy', 93);
        $attribute->update(['pricing_unit' => 'per_m2']);
        $order = $this->order($product, 1130, [$attribute->id], [$attribute->id => 2], [
            'area' => 5,
            'quantity' => 1,
        ]);

        $result = $this->resolve([$order]);

        $this->assertSame([
            'base_amount' => '200.00',
            'design_fee' => '0.00',
            'attributes' => [[
                'id' => $attribute->id,
                'name' => 'Laminating Glossy',
                'quantity' => 2,
                'pricing_unit' => 'per_m2',
                'multiplier' => 5.0,
                'billed_units' => 10.0,
                'unit_price' => '93.00',
                'amount' => '930.00',
            ]],
            'line_total' => '1130.00',
            'product_base_amount' => '200.00',
            'base_unit_price' => '40.00',
            'charge_multiplier' => 5.0,
            'raw_units' => 5.0,
            'charge_unit' => 'm2',
        ], $result[$order->id]);
    }

    public function test_unit_line_uses_quantity(): void
    {
        $product = $this->product('pcs', 1000);
        $attribute = $this->attribute('Finishing', 500);
        $order = $this->order($product, 5000, [$attribute->id], [$attribute->id => 3], ['quantity' => 2]);

        $result = $this->resolve([$order]);

        $this->assertSame('3000.00', $result[$order->id]['attributes'][0]['amount']);
        $this->assertSame('2000.00', $result[$order->id]['base_amount']);
        $this->assertSame('5000.00', $result[$order->id]['line_total']);
    }

    public function test_reseller_discount_is_applied_to_attribute_and_base(): void
    {
        $product = $this->product('pcs', 1000);
        $attribute = $this->attribute('Finishing', 500);
        $order = $this->order($product, 2700, [$attribute->id], [], [
            'quantity' => 2,
            'reseller' => 10,
            'discount_amount' => 300,
        ]);

        $result = $this->resolve([$order]);
        $row = $result[$order->id];

        // Gross attribute: 500 x 1 billed x 2 pcs. Legacy base_amount keeps the
        // net meaning (2700 - 900 net attribute = 1800); product_base_amount is
        // the pre-discount product sell (1000 x 2).
        $this->assertSame('1000.00', $row['attributes'][0]['amount']);
        $this->assertSame('500.00', $row['attributes'][0]['unit_price']);
        $this->assertSame(2.0, $row['attributes'][0]['billed_units']);
        $this->assertSame([[
            'type' => 'reseller',
            'label' => 'Diskon Reseller',
            'percent' => '10.00',
            'amount' => '300.00',
        ]], $row['discounts']);
        $this->assertSame('1800.00', $row['base_amount']);
        $this->assertSame('2000.00', $row['product_base_amount']);
        $this->assertSame('1000.00', $row['base_unit_price']);
        $this->assertSame(2.0, $row['charge_multiplier']);
        $this->assertSame(2.0, $row['raw_units']);
        $this->assertSame('pcs', $row['charge_unit']);
        $this->assertSame('2700.00', $row['line_total']);
        $this->assertSame(
            (float) $row['line_total'],
            (float) $row['product_base_amount']
                + (float) $row['attributes'][0]['amount']
                - (float) $row['discounts'][0]['amount']
                + (float) $row['design_fee']
        );
    }

    public function test_quantity_tier_is_applied_after_reseller(): void
    {
        $product = $this->product('pcs', 1000);
        $attribute = $this->attribute('Finishing', 500);
        $order = $this->order($product, 2565, [$attribute->id], [], [
            'quantity' => 2,
            'reseller' => 10,
            'tier' => 5,
            'discount_amount' => 435,
        ]);

        $result = $this->resolve([$order]);
        $row = $result[$order->id];

        // Gross 3000 (2000 product + 1000 attribute); reseller 10% = 300, then
        // tier 5% of 2700 = 135. Legacy base_amount: 2565 - 855 net attribute.
        $this->assertSame('1000.00', $row['attributes'][0]['amount']);
        $this->assertSame('500.00', $row['attributes'][0]['unit_price']);
        $this->assertSame(2.0, $row['attributes'][0]['billed_units']);
        $this->assertSame([
            [
                'type' => 'reseller',
                'label' => 'Diskon Reseller',
                'percent' => '10.00',
                'amount' => '300.00',
            ],
            [
                'type' => 'quantity_tier',
                'label' => 'Diskon Grosir',
                'percent' => '5.00',
                'amount' => '135.00',
            ],
        ], $row['discounts']);
        $this->assertSame('1710.00', $row['base_amount']);
        $this->assertSame('2000.00', $row['product_base_amount']);
        $this->assertSame('1000.00', $row['base_unit_price']);
        $this->assertSame(2.0, $row['charge_multiplier']);
        $this->assertSame(2.0, $row['raw_units']);
        $this->assertSame('pcs', $row['charge_unit']);
        $this->assertSame('2565.00', $row['line_total']);
        $this->assertSame(
            (float) $row['line_total'],
            (float) $row['product_base_amount']
                + (float) $row['attributes'][0]['amount']
                - (float) $row['discounts'][0]['amount']
                - (float) $row['discounts'][1]['amount']
                + (float) $row['design_fee']
        );
    }

    public function test_linked_material_does_not_add_its_sell_price(): void
    {
        $material = $this->material(50, 80);
        $attribute = $this->attribute('With Material', 100, $material->id);
        $order = $this->order($this->product('pcs', 0), 200, [$attribute->id], [$attribute->id => 2]);

        $result = $this->resolve([$order]);

        $this->assertSame('200.00', $result[$order->id]['attributes'][0]['amount']);
        $this->assertSame('0.00', $result[$order->id]['base_amount']);
    }

    public function test_order_without_attributes_has_empty_rows(): void
    {
        $order = $this->order($this->product('pcs', 0), 1234.56);

        $result = $this->resolve([$order]);

        $this->assertSame([], $result[$order->id]['attributes']);
        $this->assertSame('1234.56', $result[$order->id]['base_amount']);
        $this->assertSame('1234.56', $result[$order->id]['line_total']);
    }

    public function test_missing_count_defaults_to_one(): void
    {
        $attribute = $this->attribute('Finishing', 100);
        $order = $this->order($this->product('pcs', 0), 100, [$attribute->id]);

        $result = $this->resolve([$order]);

        $this->assertSame(1, $result[$order->id]['attributes'][0]['quantity']);
        $this->assertSame('100.00', $result[$order->id]['attributes'][0]['amount']);
    }

    public function test_base_plus_rounded_attributes_equals_line_total(): void
    {
        $first = $this->attribute('First', 33.33);
        $second = $this->attribute('Second', 66.67);
        $order = $this->order($this->product('pcs', 0), 190, [$first->id, $second->id], [], ['reseller' => 10]);

        $result = $this->resolve([$order]);
        $row = $result[$order->id];

        $this->assertSame('30.00', $row['attributes'][0]['amount']);
        $this->assertSame('60.00', $row['attributes'][1]['amount']);
        $this->assertSame('100.00', $row['base_amount']);
        $this->assertSame('190.00', $row['line_total']);
        $this->assertSame(
            (float) $row['line_total'],
            (float) $row['base_amount'] + (float) $row['attributes'][0]['amount'] + (float) $row['attributes'][1]['amount']
        );
    }

    public function test_negative_legacy_base_is_clamped_to_zero(): void
    {
        $attribute = $this->attribute('Finishing', 150);
        $order = $this->order($this->product('pcs', 0), 100, [$attribute->id]);

        $result = $this->resolve([$order]);

        $this->assertSame('0.00', $result[$order->id]['base_amount']);
        $this->assertSame('150.00', $result[$order->id]['attributes'][0]['amount']);
        $this->assertSame('100.00', $result[$order->id]['line_total']);
    }

    public function test_soft_deleted_attribute_is_still_priced(): void
    {
        $attribute = $this->attribute('Grandfathered', 75);
        $order = $this->order($this->product('pcs', 0), 75, [$attribute->id]);
        $attribute->delete();

        $result = $this->resolve([$order]);

        $this->assertSame('Grandfathered', $result[$order->id]['attributes'][0]['name']);
        $this->assertSame('75.00', $result[$order->id]['attributes'][0]['amount']);
    }

    public function test_soft_deleted_linked_material_does_not_add_its_sell_price(): void
    {
        $material = $this->material(999);
        $material->delete();
        $attribute = $this->attribute('Deleted Material', 40, $material->id);
        $order = $this->order($this->product('pcs', 0), 40, [$attribute->id]);

        $result = $this->resolve([$order]);

        $this->assertSame('40.00', $result[$order->id]['attributes'][0]['amount']);
        $this->assertSame('0.00', $result[$order->id]['base_amount']);
    }

    public function test_dangling_linked_material_is_logged_and_contributes_zero(): void
    {
        Log::spy();
        $missingId = (string) Str::uuid();
        $attribute = $this->attribute('Missing Material', 60, $missingId);
        $order = $this->order($this->product('pcs', 0), 60, [$attribute->id]);

        $result = $this->resolve([$order]);

        $this->assertSame('60.00', $result[$order->id]['attributes'][0]['amount']);
        $this->assertSame('0.00', $result[$order->id]['base_amount']);
        Log::shouldHaveReceived('error')->once()->with(
            'Pricing breakdown could not resolve a linked material.',
            $this->callback(static function (array $context) use ($missingId, $attribute): bool {
                return ($context['branch_id'] ?? null) !== null
                    && ($context['material_id'] ?? null) === $missingId
                    && ($context['attribute_id'] ?? null) === $attribute->id
                    && array_key_exists('user_id', $context);
            })
        );
    }

    public function test_base_uses_rounded_attribute_rows_when_shares_have_fractional_cents(): void
    {
        // 33.33 after a 10% reseller discount is 29.997; each row rounds to 30.00.
        // A base computed from the unrounded shares would be 40.01, not 40.00.
        $first = $this->attribute('First', 33.33);
        $second = $this->attribute('Second', 33.33);
        $order = $this->order($this->product('pcs', 0), 100, [$first->id, $second->id], [], ['reseller' => 10]);

        $result = $this->resolve([$order]);
        $row = $result[$order->id];

        $this->assertSame('30.00', $row['attributes'][0]['amount']);
        $this->assertSame('30.00', $row['attributes'][1]['amount']);
        $this->assertSame('40.00', $row['base_amount']);
        $this->assertSame('100.00', $row['line_total']);
    }

    public function test_area_line_uses_area_times_quantity_without_a_floor(): void
    {
        $attribute = $this->attribute('Finishing', 10);
        $attribute->update(['pricing_unit' => 'per_m2']);
        $order = $this->order($this->product('m2', 0), 100, [$attribute->id], [], [
            'area' => 5,
            'quantity' => 2,
        ]);

        $result = $this->resolve([$order]);

        $this->assertSame('100.00', $result[$order->id]['attributes'][0]['amount']);
        $this->assertSame('0.00', $result[$order->id]['base_amount']);
    }

    public function test_area_line_applies_the_one_square_meter_floor(): void
    {
        $attribute = $this->attribute('Finishing', 10);
        $attribute->update(['pricing_unit' => 'per_m2']);
        $order = $this->order($this->product('m2', 0), 10, [$attribute->id], [], [
            'area' => 0.01,
            'quantity' => 1,
        ]);

        $result = $this->resolve([$order]);

        $this->assertSame('10.00', $result[$order->id]['attributes'][0]['amount']);
        $this->assertSame('0.00', $result[$order->id]['base_amount']);
    }

    public function test_new_breakdown_uses_units_multipliers_and_subtracts_the_design_fee(): void
    {
        $product = $this->product('m2', 400);
        $perPcs = $this->attribute('Eyelets', 100);
        $perPcs->update(['pricing_unit' => 'per_pcs']);
        $perM2 = $this->attribute('Laminating', 50);
        $perM2->update(['pricing_unit' => 'per_m2']);
        $flat = $this->attribute('Admin Fee', 25);
        $flat->update(['pricing_unit' => 'flat']);
        $order = $this->order($product, 1000, [$perPcs->id, $perM2->id, $flat->id], [
            $perPcs->id => 3,
            $perM2->id => 1,
            $flat->id => 5,
        ], [
            'area' => 3,
            'quantity' => 2,
            'design_fee' => 40,
        ]);

        $result = $this->resolve([$order]);
        $row = $result[$order->id];

        $this->assertSame('40.00', $row['design_fee']);
        $this->assertSame([
            'id' => $perPcs->id,
            'name' => 'Eyelets',
            'quantity' => 3,
            'pricing_unit' => 'per_pcs',
            'multiplier' => 2.0,
            'billed_units' => 6.0,
            'unit_price' => '100.00',
            'amount' => '600.00',
        ], $row['attributes'][0]);
        $this->assertSame('per_m2', $row['attributes'][1]['pricing_unit']);
        $this->assertSame(6.0, $row['attributes'][1]['multiplier']);
        $this->assertSame(6.0, $row['attributes'][1]['billed_units']);
        $this->assertSame('50.00', $row['attributes'][1]['unit_price']);
        $this->assertSame('300.00', $row['attributes'][1]['amount']);
        $this->assertSame('flat', $row['attributes'][2]['pricing_unit']);
        $this->assertSame(1.0, $row['attributes'][2]['multiplier']);
        $this->assertSame(1.0, $row['attributes'][2]['billed_units']);
        $this->assertSame('25.00', $row['attributes'][2]['unit_price']);
        $this->assertSame('25.00', $row['attributes'][2]['amount']);
        // Catalog gross (2400 product + 925 attributes + 40 design = 3365)
        // does not reconcile with the stored 1000 subtotal, so Mode C keeps
        // the clamped legacy base (1000 - 925 - 40) and flags the drift.
        $this->assertSame('35.00', $row['base_amount']);
        $this->assertSame('1000.00', $row['line_total']);
        $this->assertTrue($row['historical_drift']);
        $this->assertArrayNotHasKey('product_base_amount', $row);
        $this->assertArrayNotHasKey('discounts', $row);
        $this->assertArrayNotHasKey('bom_items', $row);
    }

    public function test_flat_fee_is_charged_once_after_discounts(): void
    {
        $product = $this->product('pcs', 0);
        $flat = $this->attribute('Admin Fee', 100);
        $flat->update(['pricing_unit' => 'flat']);
        $order = $this->order($product, 90, [$flat->id], [$flat->id => 5], [
            'quantity' => 3,
            'reseller' => 10,
            'discount_amount' => 10,
        ]);

        $result = $this->resolve([$order]);
        $row = $result[$order->id];

        $this->assertSame('100.00', $row['attributes'][0]['amount']);
        $this->assertSame('100.00', $row['attributes'][0]['unit_price']);
        $this->assertSame(1.0, $row['attributes'][0]['billed_units']);
        $this->assertSame([[
            'type' => 'reseller',
            'label' => 'Diskon Reseller',
            'percent' => '10.00',
            'amount' => '10.00',
        ]], $row['discounts']);
        $this->assertSame('0.00', $row['base_amount']);
        $this->assertSame('0.00', $row['product_base_amount']);
        $this->assertSame('0.00', $row['base_unit_price']);
        $this->assertSame(3.0, $row['charge_multiplier']);
        $this->assertSame(3.0, $row['raw_units']);
        $this->assertSame('pcs', $row['charge_unit']);
        $this->assertSame('90.00', $row['line_total']);
        $this->assertSame(
            (float) $row['line_total'],
            (float) $row['product_base_amount']
                + (float) $row['attributes'][0]['amount']
                - (float) $row['discounts'][0]['amount']
                + (float) $row['design_fee']
        );
    }

    public function test_old_per_m2_breakdown_without_area_falls_back_to_the_legacy_amount(): void
    {
        $product = $this->product('pcs', 40);
        $attribute = $this->attribute('Legacy Laminate', 10);
        $attribute->update(['pricing_unit' => 'per_m2']);
        $order = $this->order($product, 100, [$attribute->id], [$attribute->id => 2], ['quantity' => 3]);

        $result = $this->resolve([$order]);

        $this->assertSame('60.00', $result[$order->id]['attributes'][0]['amount']);
        $this->assertSame('40.00', $result[$order->id]['base_amount']);
    }

    public function test_batch_resolves_multiple_orders(): void
    {
        $first = $this->attribute('First', 10);
        $second = $this->attribute('Second', 20);
        $product = $this->product('pcs', 0);
        $orders = [
            $this->order($product, 30, [$first->id, $second->id]),
            $this->order($product, 10, [$first->id]),
            $this->order($product, 20, [$second->id]),
        ];

        $result = $this->resolve($orders);

        $this->assertSame(
            array_map(static fn (Order $order): string => $order->id, $orders),
            array_keys($result)
        );
        $this->assertSame('30.00', $result[$orders[0]->id]['line_total']);
        $this->assertSame('0.00', $result[$orders[0]->id]['base_amount']);
        $this->assertSame('0.00', $result[$orders[1]->id]['base_amount']);
        $this->assertSame('0.00', $result[$orders[2]->id]['base_amount']);
    }

    public function test_default_order_emits_base_plus_transparency_keys_in_exact_order(): void
    {
        // A zero-price pcs order with a zero subtotal reconciles as Mode B, so
        // the legacy keys are followed by the transparency keys in spec order.
        // (An arbitrary subtotal against a zero catalog price is Mode C drift
        // and omits them; see test_new_breakdown_..._design_fee.)
        $order = $this->order($this->product('pcs', 0), 0);

        $result = $this->resolve([$order]);

        $this->assertSame([
            'base_amount' => '0.00',
            'design_fee' => '0.00',
            'attributes' => [],
            'line_total' => '0.00',
            'product_base_amount' => '0.00',
            'base_unit_price' => '0.00',
            'charge_multiplier' => 1.0,
            'raw_units' => 1.0,
            'charge_unit' => 'pcs',
        ], $result[$order->id]);
    }

    public function test_v2_snapshot_keys_are_conditional_and_setup_and_design_fee_reduce_base_amount(): void
    {
        $product = $this->product('pcs', 1000, [
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'price_delta' => '200.00',
            'cost_delta' => '0.00',
            'is_active' => true,
        ]);
        $order = $this->order($product, 6800, [], [], [
            'quantity' => 2,
            'variant_id' => $variant->id,
            'variant_name' => 'XL',
            'sides' => 2,
            'page_count' => 4,
            'setup_fee' => 300,
            'design_fee' => 100,
        ]);

        $result = $this->resolve([$order]);
        $row = $result[$order->id];

        $this->assertSame('6400.00', $row['base_amount']);
        $this->assertSame('100.00', $row['design_fee']);
        $this->assertSame([], $row['attributes']);
        $this->assertSame('6800.00', $row['line_total']);
        $this->assertSame($variant->id, $row['variant_id']);
        $this->assertSame('XL', $row['variant_name']);
        $this->assertSame(2, $row['sides']);
        $this->assertSame(4, $row['page_count']);
        $this->assertSame('300.00', $row['setup_fee']);
        $this->assertArrayNotHasKey('bom_sell', $row);
        $this->assertArrayNotHasKey('bom_cost', $row);
        $this->assertArrayNotHasKey('tier_pricing_mode', $row);
        $this->assertArrayNotHasKey('min_charge_applied', $row);
        $this->assertArrayNotHasKey('applied_unit_price', $row);
    }

    public function test_bom_sell_and_cost_keys_are_emitted_only_when_positive(): void
    {
        $material = $this->material(300, null, 100);
        $withPrice = $this->product('pcs', 1000);
        ProductBomItem::create([
            'product_id' => $withPrice->id,
            'material_id' => $material->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);
        $order = $this->order($withPrice, 2600, [], [], ['quantity' => 2]);

        $result = $this->resolve([$order]);
        $row = $result[$order->id];

        $this->assertSame('600.00', $row['bom_sell']);
        $this->assertSame('200.00', $row['bom_cost']);
        $this->assertSame('2600.00', $row['base_amount']);
        $this->assertSame('2600.00', $row['line_total']);

        $withoutPrice = $this->product('pcs', 1000, ['name' => 'Pricing Product Without Bom Price']);
        ProductBomItem::create([
            'product_id' => $withoutPrice->id,
            'material_id' => $material->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => false,
        ]);
        $orderWithoutSell = $this->order($withoutPrice, 2000, [], [], ['quantity' => 2]);

        $rowWithoutSell = $this->resolve([$orderWithoutSell])[$orderWithoutSell->id];

        $this->assertArrayNotHasKey('bom_sell', $rowWithoutSell);
        $this->assertSame('200.00', $rowWithoutSell['bom_cost']);
    }

    public function test_soft_deleted_bom_and_variant_materials_keep_breakdown_finite(): void
    {
        $product = $this->product('pcs', 1000, ['cost' => 500]);
        $bomMaterial = $this->material(300, null, 100);
        $variantMaterial = $this->material(900, null, 200);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'price_delta' => '0.00',
            'cost_delta' => '0.00',
            'material_id' => $variantMaterial->id,
            'is_active' => true,
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);
        $order = $this->order($product, 2600, [], [], [
            'quantity' => 2,
            'variant_id' => $variant->id,
            'variant_name' => 'XL',
        ]);
        $bomMaterial->delete();
        $variantMaterial->delete();

        $row = $this->resolve([$order])[$order->id];

        $this->assertTrue(is_finite((float) $row['bom_cost']));
        $this->assertSame('600.00', $row['bom_sell']);
        $this->assertSame('200.00', $row['bom_cost']);
        $this->assertSame('2600.00', $row['base_amount']);
        $this->assertSame('2600.00', $row['line_total']);
    }

    public function test_fixed_unit_price_tier_emits_tier_pricing_mode(): void
    {
        $product = $this->product('pcs', 1000);
        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 5,
            'discount_percent' => '0.00',
            'tier_basis' => 'quantity',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '700.00',
        ]);
        $order = $this->order($product, 3500, [], [], ['quantity' => 5]);

        $row = $this->resolve([$order])[$order->id];

        $this->assertSame('fixed_unit_price', $row['tier_pricing_mode']);
        $this->assertSame('3500.00', $row['base_amount']);
        $this->assertSame('3500.00', $row['line_total']);
        $this->assertArrayNotHasKey('applied_unit_price', $row);
        $this->assertArrayNotHasKey('min_charge_applied', $row);
    }

    public function test_min_charge_amount_floor_emits_applied_unit_price_and_flag(): void
    {
        $product = $this->product('pcs', 1000, [
            'min_charge_amount' => '5000.00',
        ]);
        $order = $this->order($product, 5000, [], [], ['quantity' => 2]);

        $row = $this->resolve([$order])[$order->id];

        $this->assertTrue($row['min_charge_applied']);
        $this->assertSame('2500.00', $row['applied_unit_price']);
        $this->assertSame('5000.00', $row['base_amount']);
        $this->assertSame('5000.00', $row['line_total']);
        $this->assertArrayNotHasKey('tier_pricing_mode', $row);
    }

    public function test_legacy_fallback_still_renders_and_subtracts_setup_fee(): void
    {
        $product = $this->product('pcs', 40);
        $attribute = $this->attribute('Legacy Laminate', 10);
        $attribute->update(['pricing_unit' => 'per_m2']);
        $order = $this->order($product, 160, [$attribute->id], [$attribute->id => 2], [
            'quantity' => 3,
            'setup_fee' => 50,
        ]);

        $row = $this->resolve([$order])[$order->id];

        $this->assertSame('60.00', $row['attributes'][0]['amount']);
        $this->assertSame(3.0, $row['attributes'][0]['multiplier']);
        $this->assertSame('50.00', $row['base_amount']);
        $this->assertSame('50.00', $row['setup_fee']);
        $this->assertSame('160.00', $row['line_total']);
    }
}
