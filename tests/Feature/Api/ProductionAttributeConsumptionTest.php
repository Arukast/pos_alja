<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockLedger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ProductionAttributeConsumptionTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $production;

    private User $otherProduction;

    private Material $mainMaterial;

    private Material $attributeMaterial;

    private Attribute $attribute;

    private Invoice $invoice;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Consumption Branch');
        $this->otherBranch = $this->branch('Other Branch');

        $this->production = $this->user('production', $this->branch);
        $this->otherProduction = $this->user('production', $this->otherBranch);

        $customer = Customer::create([
            'name' => 'Consumption Customer',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create([
            'name' => 'Consumption Category',
        ]);

        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Consumption Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $category->id,
        ]);

        $this->mainMaterial = $this->material('Main Roll', $category, 'm2');
        $this->attributeMaterial = $this->material('Laminate Roll', $category, 'pcs');

        $this->attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Laminating',
            'type' => 'finishing',
            'price' => 1500,
            'cost' => 700,
            'material_id' => $this->attributeMaterial->id,
            'is_active' => true,
        ]);

        $this->invoice = $this->invoice($this->branch, $customer, 'INV-CON-001');
        $this->order = $this->order();
    }

    public function test_start_deducts_main_and_attribute_material(): void
    {
        $this->start($this->order)
            ->assertOk()
            ->assertJsonPath('order.status', 1);

        // Main: area 3 x quantity 2 = 6 of 10; attribute: count 3 x quantity 2 = 6 of 20.
        $this->assertSame(4.0, $this->stock($this->mainMaterial));
        $this->assertSame(14.0, $this->stock($this->attributeMaterial));

        $this->assertDatabaseHas('stock_ledgers', [
            'branch_id' => $this->branch->id,
            'material_id' => $this->mainMaterial->id,
            'type' => 'usage',
            'reference_type' => 'order',
            'reference_id' => $this->order->id,
            'used_stock' => 6,
            'remaining_stock' => 4,
        ]);
        $this->assertDatabaseHas('stock_ledgers', [
            'branch_id' => $this->branch->id,
            'material_id' => $this->attributeMaterial->id,
            'type' => 'usage',
            'reference_type' => 'order',
            'reference_id' => $this->order->id,
            'used_stock' => 6,
            'remaining_stock' => 14,
        ]);

        $log = ActivityLog::query()
            ->where('action', 'ORDER_START')
            ->where('model_id', $this->order->id)
            ->firstOrFail();

        $usage = $log->payload['material_usage'];
        $this->assertCount(2, $usage);

        $expectedIds = [$this->mainMaterial->id, $this->attributeMaterial->id];
        sort($expectedIds);

        $this->assertSame($expectedIds, array_column($usage, 'material_id'));
        $this->assertSame(
            [$this->mainMaterial->id => 6.0, $this->attributeMaterial->id => 6.0],
            array_map('floatval', array_column($usage, 'quantity', 'material_id'))
        );
    }

    public function test_same_material_is_deduplicated(): void
    {
        $secondAttribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Foiling',
            'type' => 'finishing',
            'price' => 500,
            'cost' => 250,
            'material_id' => $this->mainMaterial->id,
            'is_active' => true,
        ]);
        $this->attribute->update(['material_id' => $this->mainMaterial->id]);

        $order = $this->order([
            'selected_attributes' => [$this->attribute->id, $secondAttribute->id],
            'attribute_quantities' => [$this->attribute->id => 3, $secondAttribute->id => 2],
        ]);

        // 20 initial - (6 main + 3x2 first attribute + 2x2 second attribute) = 4.
        $this->mainMaterial->stocks()->first()?->update(['current_stock' => 20]);

        $this->start($order)->assertOk();

        $this->assertSame(4.0, $this->stock($this->mainMaterial));
        $this->assertSame(20.0, $this->stock($this->attributeMaterial));
        $this->assertSame(1, $this->ledgerCount($this->mainMaterial, $order, 'usage'));

        $ledger = StockLedger::query()
            ->where('material_id', $this->mainMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->firstOrFail();

        $this->assertEquals(16, $ledger->used_stock);

        $log = ActivityLog::query()
            ->where('action', 'ORDER_START')
            ->where('model_id', $order->id)
            ->firstOrFail();

        $this->assertCount(1, $log->payload['material_usage']);
        $this->assertSame($this->mainMaterial->id, $log->payload['material_usage'][0]['material_id']);
        $this->assertSame(16.0, (float) $log->payload['material_usage'][0]['quantity']);
        $this->assertSame($ledger->id, $log->payload['material_usage'][0]['ledger_id']);
    }

    public function test_duplicate_selected_attribute_id_deducts_count_once(): void
    {
        $order = $this->order([
            'selected_attributes' => [$this->attribute->id, $this->attribute->id],
            'attribute_quantities' => [$this->attribute->id => 3],
        ]);

        $this->start($order)->assertOk();

        // Main 6 of 10; the repeated attribute contributes count 3 x quantity 2 = 6 once, not twice.
        $this->assertSame(4.0, $this->stock($this->mainMaterial));
        $this->assertSame(14.0, $this->stock($this->attributeMaterial));
        $this->assertSame(1, $this->ledgerCount($this->attributeMaterial, $order, 'usage'));
        $this->assertEquals(6, StockLedger::query()
            ->where('material_id', $this->attributeMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'));
    }

    public function test_mid_loop_deduction_failure_rolls_back_earlier_lines(): void
    {
        // Usage lines deduct in material_id order; put the later material near the
        // lower stock bound so its deduction fails after the earlier line succeeded.
        $laterMaterial = strcmp($this->mainMaterial->id, $this->attributeMaterial->id) < 0
            ? $this->attributeMaterial
            : $this->mainMaterial;
        $bound = -99999999.00;

        $laterMaterial->stocks()
            ->where('branch_id', $this->branch->id)
            ->update(['current_stock' => $bound]);

        $this->start($this->order)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertSame(
            $laterMaterial === $this->mainMaterial ? $bound : 10.0,
            $this->stock($this->mainMaterial)
        );
        $this->assertSame(
            $laterMaterial === $this->attributeMaterial ? $bound : 20.0,
            $this->stock($this->attributeMaterial)
        );
        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseHas('orders', [
            'id' => $this->order->id,
            'status' => 0,
            'operator_id' => null,
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_failure_reverses_every_material_once(): void
    {
        $this->start($this->order)->assertOk();

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$this->order->id}/fail", ['note' => 'Bahan rusak'])
            ->assertOk()
            ->assertJsonPath('order.status', 3);

        $this->assertSame(10.0, $this->stock($this->mainMaterial));
        $this->assertSame(20.0, $this->stock($this->attributeMaterial));
        $this->assertSame(1, $this->ledgerCount($this->mainMaterial, $this->order, 'usage_reversal'));
        $this->assertSame(1, $this->ledgerCount($this->attributeMaterial, $this->order, 'usage_reversal'));

        $this->assertDatabaseHas('stock_ledgers', [
            'material_id' => $this->mainMaterial->id,
            'type' => 'usage_reversal',
            'reference_id' => $this->order->id,
            'added_stock' => 6,
            'remaining_stock' => 10,
        ]);
        $this->assertDatabaseHas('stock_ledgers', [
            'material_id' => $this->attributeMaterial->id,
            'type' => 'usage_reversal',
            'reference_id' => $this->order->id,
            'added_stock' => 6,
            'remaining_stock' => 20,
        ]);

        $log = ActivityLog::query()
            ->where('action', 'ORDER_FAIL')
            ->where('model_id', $this->order->id)
            ->firstOrFail();

        $reversals = $log->payload['material_usage'];
        $this->assertCount(2, $reversals);
        $this->assertSame(
            [$this->mainMaterial->id => 6.0, $this->attributeMaterial->id => 6.0],
            array_map('floatval', array_column($reversals, 'quantity', 'material_id'))
        );
        $this->assertSame(['reversal', 'reversal'], array_column($reversals, 'direction'));
    }

    public function test_soft_deleted_linked_material_returns_422_with_no_stock_change(): void
    {
        $this->attributeMaterial->delete();

        $response = $this->start($this->order)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attributes');

        $this->assertMatchesRegularExpression('/bahan/i', (string) $response->json('errors.attributes.0'));

        $this->assertNoStockMovement();
    }

    public function test_inactive_or_missing_linked_material_returns_422(): void
    {
        $scenarios = [
            fn () => $this->attributeMaterial->update(['is_active' => false]),
            fn () => $this->attributeMaterial->stocks()->first()?->update(['is_active' => false]),
            fn () => $this->attributeMaterial->stocks()->first()?->delete(),
            fn () => $this->attribute->update(['material_id' => (string) Str::uuid()]),
        ];

        foreach ($scenarios as $scenario) {
            $this->attributeMaterial->update(['is_active' => true]);
            MaterialBranchStock::updateOrCreate([
                'material_id' => $this->attributeMaterial->id,
                'branch_id' => $this->branch->id,
            ], [
                'current_stock' => 20,
                'min_stock' => 1,
                'is_active' => true,
            ]);
            $this->attribute->update(['material_id' => $this->attributeMaterial->id]);

            $scenario();

            $this->start($this->order)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('attributes');

            $this->assertSame(10.0, $this->stock($this->mainMaterial));
            $this->assertDatabaseCount('stock_ledgers', 0);
            $this->assertDatabaseHas('orders', [
                'id' => $this->order->id,
                'status' => 0,
                'operator_id' => null,
            ]);
        }
    }

    public function test_soft_deleted_and_inactive_attributes_are_honored(): void
    {
        $scenarios = [
            fn (Attribute $attribute): bool => $attribute->delete(),
            fn (Attribute $attribute): bool => $attribute->update(['is_active' => false]),
        ];

        foreach ($scenarios as $index => $scenario) {
            $attribute = Attribute::create([
                'branch_id' => $this->branch->id,
                'name' => 'Grandfathered Finishing',
                'type' => 'finishing',
                'price' => 1500,
                'cost' => 700,
                'material_id' => $this->attributeMaterial->id,
                'is_active' => true,
            ]);

            $order = $this->order([
                'selected_attributes' => [$attribute->id],
                'attribute_quantities' => [$attribute->id => 3],
            ]);

            $scenario($attribute);

            $this->start($order)
                ->assertOk()
                ->assertJsonPath('order.status', 1);

            $this->assertSame(14.0 - (6.0 * $index), $this->stock($this->attributeMaterial));
        }
    }

    public function test_production_response_has_no_money_keys(): void
    {
        $response = $this->start($this->order)
            ->assertOk()
            ->assertJsonPath('order.status', 1);

        $this->assertMoneyFree($response->json('order'));
    }

    public function test_guest_and_wrong_role_and_cross_branch_are_denied(): void
    {
        $this->postJson("/api/v1/orders/{$this->order->id}/start")->assertUnauthorized();

        $users = [
            $this->user('owner', null),
            $this->user('manager', $this->branch),
            $this->user('cashier', $this->branch),
            $this->user('designer', $this->branch),
        ];

        foreach ($users as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/orders/{$this->order->id}/start")
                ->assertForbidden();
        }

        $this->actingAs($this->otherProduction)
            ->postJson("/api/v1/orders/{$this->order->id}/start")
            ->assertForbidden();

        $this->assertNoStockMovement();
    }

    public function test_attribute_count_is_per_banner_stock_scales_by_quantity_and_price_uses_pcs_unit(): void
    {
        $product = Product::query()->value('id');
        Product::query()->findOrFail($product)->materials()->sync([$this->mainMaterial->id]);
        $this->mainMaterial->stocks()
            ->where('branch_id', $this->branch->id)
            ->update(['current_stock' => 100]);

        $created = $this->actingAs($this->user('designer', $this->branch))
            ->postJson('/api/v1/invoices', [
                'customer_id' => Customer::query()->value('id'),
                'items' => [[
                    'product_id' => $product,
                    'material_id' => $this->mainMaterial->id,
                    'quantity' => 2,
                    'width' => 2,
                    'length' => 3,
                    'selected_attributes' => [$this->attribute->id],
                    'attribute_quantities' => [$this->attribute->id => 4],
                    'is_manual_price' => false,
                ]],
            ])
            ->assertCreated()
            // Main material 2000 x (area 6 x qty 2) + eyelets 1500 x count 4 x qty 2 = 36000.
            ->assertJsonPath('invoice.orders.0.unit_price', '3000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '36000.00');

        $order = Order::query()->findOrFail($created->json('invoice.orders.0.id'));

        // The catalog product requires design; approve it so the start gate lets production run.
        $order->update(['design_status' => 2, 'design_approved_at' => now()]);

        Invoice::query()->whereKey($created->json('invoice.id'))->update(['status' => 2]);

        $this->start($order)->assertOk()->assertJsonPath('order.status', 1);

        // Main m2: area 6 x quantity 2 = 12; attribute eyelets: count 4 x quantity 2 = 8, no area factor.
        $this->assertSame(88.0, $this->stock($this->mainMaterial));
        $this->assertSame(12.0, $this->stock($this->attributeMaterial));
        $this->assertEquals(8, StockLedger::query()
            ->where('material_id', $this->attributeMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'));
    }

    public function test_per_m2_usage_deducts_usage_times_raw_area(): void
    {
        $this->attribute->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
        ]);

        $order = $this->order([
            'attribute_quantities' => [$this->attribute->id => 1],
        ]);

        $this->start($order)->assertOk();

        $this->assertEqualsWithDelta(19.88, $this->stock($this->attributeMaterial), 0.0001);
        $this->assertEqualsWithDelta(0.12, (float) StockLedger::query()
            ->where('material_id', $this->attributeMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'), 0.0001);
    }

    public function test_per_m2_usage_on_half_a_square_meter_deducts_raw_area_not_the_charge_floor(): void
    {
        $this->attribute->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
        ]);

        $order = $this->order([
            'area' => 0.5,
            'quantity' => 1,
            'attribute_quantities' => [$this->attribute->id => 1],
        ]);

        $this->start($order)->assertOk();

        $this->assertEqualsWithDelta(9.5, $this->stock($this->mainMaterial), 0.0001);
        $this->assertEqualsWithDelta(19.99, $this->stock($this->attributeMaterial), 0.0001);
        $this->assertEqualsWithDelta(0.01, (float) StockLedger::query()
            ->where('material_id', $this->attributeMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'), 0.0001);
    }

    public function test_per_pcs_usage_deducts_usage_times_count_times_quantity(): void
    {
        $this->attribute->update([
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
        ]);
        $this->mainMaterial->stocks()
            ->where('branch_id', $this->branch->id)
            ->update(['current_stock' => 100]);

        $order = $this->order([
            'quantity' => 10,
            'attribute_quantities' => [$this->attribute->id => 2],
        ]);

        $this->start($order)->assertOk();

        $this->assertEqualsWithDelta(19.99, $this->stock($this->attributeMaterial), 0.0001);
        $this->assertEqualsWithDelta(0.01, (float) StockLedger::query()
            ->where('material_id', $this->attributeMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'), 0.0001);
    }

    public function test_fractional_quantity_scales_linked_material_stock(): void
    {
        $this->attribute->update([
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0200',
        ]);

        $order = $this->order([
            'area' => 0.5,
            'quantity' => 1.5,
            'attribute_quantities' => [$this->attribute->id => 1],
        ]);

        $this->start($order)->assertOk();

        // Linked material: 0.02 x count 1 x quantity 1.5 = 0.03; main material: 0.5 x 1.5 / yield 1.
        $this->assertEqualsWithDelta(19.97, $this->stock($this->attributeMaterial), 0.0001);
        $this->assertEqualsWithDelta(9.25, $this->stock($this->mainMaterial), 0.0001);
        $this->assertEqualsWithDelta(0.03, (float) StockLedger::query()
            ->where('material_id', $this->attributeMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'), 0.0001);
    }

    public function test_null_usage_falls_back_to_unit_one_with_area_scaling(): void
    {
        $this->attribute->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => null,
        ]);

        $this->start($this->order())->assertOk();

        // Legacy fallback: 1.0 x count 3 x raw area (3) x quantity 2 = 18.
        $this->assertSame(2.0, $this->stock($this->attributeMaterial));
    }

    public function test_legacy_null_usage_uses_the_same_multiplier_for_every_unit(): void
    {
        $cases = [
            'per_pcs' => 6.0,
            'per_m2' => 18.0,
            'per_sheet' => 6.0,
            'flat' => 1.0,
        ];

        foreach ($cases as $unit => $expected) {
            $this->attribute->update(['pricing_unit' => $unit]);
            $this->mainMaterial->stocks()
                ->where('branch_id', $this->branch->id)
                ->update(['current_stock' => 10]);
            $this->attributeMaterial->stocks()
                ->where('branch_id', $this->branch->id)
                ->update(['current_stock' => 20]);

            $order = $this->order();

            $this->start($order)->assertOk();

            $used = (float) StockLedger::query()
                ->where('material_id', $this->attributeMaterial->id)
                ->where('reference_id', $order->id)
                ->where('type', 'usage')
                ->value('used_stock');

            $this->assertEqualsWithDelta($expected, $used, 0.0001, $unit);
            $this->assertEqualsWithDelta(20.0 - $expected, $this->stock($this->attributeMaterial), 0.0001, $unit);
        }
    }

    public function test_zero_usage_skips_availability_check_and_deduction(): void
    {
        $this->attribute->update(['material_usage_per_unit' => '0']);
        $this->attributeMaterial->update(['is_active' => false]);

        $this->start($this->order())->assertOk();

        $this->assertSame(20.0, $this->stock($this->attributeMaterial));
        $this->assertSame(0, $this->ledgerCount($this->attributeMaterial, $this->order, 'usage'));
        $this->assertSame(4.0, $this->stock($this->mainMaterial));
    }

    public function test_zero_override_skips_availability_check_for_inactive_material(): void
    {
        $this->attribute->update(['material_usage_per_unit' => '0.0200']);
        $this->attributeMaterial->update(['is_active' => false]);
        Product::query()->firstOrFail()->compatibleAttributes()->sync([
            $this->attribute->id => [
                'pricing_unit' => 'per_pcs',
                'material_usage_per_unit' => '0',
            ],
        ]);

        $this->start($this->order())->assertOk();

        $this->assertSame(20.0, $this->stock($this->attributeMaterial));
        $this->assertSame(0, $this->ledgerCount($this->attributeMaterial, $this->order, 'usage'));
        $this->assertSame(4.0, $this->stock($this->mainMaterial));
    }

    public function test_cross_branch_linked_material_returns_422_without_stock_movement(): void
    {
        $foreign = Material::create([
            'name' => 'Foreign Laminate',
            'product_category_id' => $this->attributeMaterial->product_category_id,
            'type' => 'roll',
            'unit' => 'pcs',
            'cost' => 1000,
            'price' => 2000,
        ]);
        MaterialBranchStock::create([
            'material_id' => $foreign->id,
            'branch_id' => $this->otherBranch->id,
            'current_stock' => 20,
            'min_stock' => 1,
        ]);

        $this->attribute->update([
            'material_id' => $foreign->id,
            'material_usage_per_unit' => '0.0200',
        ]);

        $this->start($this->order())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attributes');

        $this->assertNoStockMovement();
    }

    public function test_product_pivot_overrides_are_used_for_stock_usage(): void
    {
        $this->attribute->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
        ]);
        Product::query()->firstOrFail()->compatibleAttributes()->sync([
            $this->attribute->id => [
                'pricing_unit' => 'per_pcs',
                'material_usage_per_unit' => '0.0005',
            ],
        ]);

        $order = $this->order([
            'quantity' => 10,
            'attribute_quantities' => [$this->attribute->id => 2],
        ]);

        $this->start($order)->assertOk();

        $this->assertEqualsWithDelta(19.99, $this->stock($this->attributeMaterial), 0.0001);
    }

    public function test_attribute_cost_uses_charge_floor_while_stock_uses_raw_area(): void
    {
        $product = Product::query()->firstOrFail();
        $product->update(['price' => 0, 'cost' => 0]);
        $product->materials()->sync([$this->mainMaterial->id]);
        $product->compatibleAttributes()->sync([$this->attribute->id]);
        $this->mainMaterial->update(['price' => 0, 'cost' => 0]);
        $this->attributeMaterial->update(['cost' => 1000]);
        $this->attribute->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
            'price' => 3000,
            'cost' => 1500,
        ]);

        $created = $this->actingAs($this->user('designer', $this->branch))
            ->postJson('/api/v1/invoices', [
                'customer_id' => Customer::query()->value('id'),
                'items' => [[
                    'product_id' => $product->id,
                    'material_id' => $this->mainMaterial->id,
                    'quantity' => 1,
                    'width' => 0.5,
                    'length' => 1,
                    'selected_attributes' => [$this->attribute->id],
                    'attribute_quantities' => [$this->attribute->id => 1],
                    'is_manual_price' => false,
                ]],
            ])
            ->assertCreated();

        // Cost floors the 0.5 m2 charge at 1: 1500 + 1000 * 0.02 = 1520.
        $this->assertEquals(1520.0, (float) Order::query()->whereKey($created->json('invoice.orders.0.id'))->value('cost'));

        $order = Order::query()->findOrFail($created->json('invoice.orders.0.id'));
        $order->update(['design_status' => 2, 'design_approved_at' => now()]);
        Invoice::query()->whereKey($created->json('invoice.id'))->update(['status' => 2]);

        $this->start($order)->assertOk();

        $this->assertEqualsWithDelta(0.01, (float) StockLedger::query()
            ->where('material_id', $this->attributeMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'), 0.0001);
        $this->assertEqualsWithDelta(0.5, (float) StockLedger::query()
            ->where('material_id', $this->mainMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'), 0.0001);
    }

    public function test_per_sheet_attribute_usage_scales_by_quantity_and_sheets_per_unit(): void
    {
        $product = Product::query()->firstOrFail();
        $product->update([
            'supports_pages' => true,
            'pages_per_sheet' => 1,
            'default_pages' => 1,
        ]);
        $this->mainMaterial->stocks()
            ->where('branch_id', $this->branch->id)
            ->update(['current_stock' => 100]);
        $this->attribute->update([
            'pricing_unit' => 'per_sheet',
            'material_usage_per_unit' => '1.0000',
        ]);
        $order = $this->order([
            'quantity' => 3,
            'sides' => 1,
            'page_count' => 2,
            'attribute_quantities' => [$this->attribute->id => 2],
        ]);

        $this->start($order)
            ->assertOk()
            ->assertJsonPath('order.status', 1);

        // Main m2: area 3 x quantity 3 x sheets 2 = 18; attribute: usage 1 x count 2 x (quantity 3 x sheets 2) = 12.
        $this->assertSame(82.0, $this->stock($this->mainMaterial));
        $this->assertSame(8.0, $this->stock($this->attributeMaterial));
        $this->assertEquals(12, (float) StockLedger::query()
            ->where('material_id', $this->attributeMaterial->id)
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->value('used_stock'));
    }

    private function assertNoStockMovement(): void
    {
        $this->assertSame(10.0, $this->stock($this->mainMaterial));
        $this->assertSame(20.0, $this->stock($this->attributeMaterial));
        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseHas('orders', [
            'id' => $this->order->id,
            'status' => 0,
            'operator_id' => null,
        ]);
        $this->assertDatabaseCount('order_status_logs', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    private function assertMoneyFree(mixed $payload): void
    {
        if (! is_array($payload)) {
            return;
        }

        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertDoesNotMatchRegularExpression(
                    '/price|cost|profit|discount|receivable|payment|total|subtotal|dp_amount|grand_total/i',
                    $key
                );
            }

            $this->assertMoneyFree($value);
        }
    }

    private function start(Order $order): TestResponse
    {
        return $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$order->id}/start");
    }

    private function stock(Material $material): float
    {
        return (float) $material->stocks()
            ->where('branch_id', $this->branch->id)
            ->value('current_stock');
    }

    private function ledgerCount(Material $material, Order $order, string $type): int
    {
        return StockLedger::query()
            ->where('material_id', $material->id)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->where('type', $type)
            ->count();
    }

    private function material(string $name, ProductCategory $category, string $unit): Material
    {
        $material = Material::create([
            'name' => $name,
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => $unit,
            'cost' => 1000,
            'price' => 2000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $this->branch->id,
            'current_stock' => $unit === 'm2' ? 10 : 20,
            'min_stock' => 1,
        ]);

        return $material;
    }

    private function invoice(Branch $branch, Customer $customer, string $number): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'designer_id' => $this->user('designer', $branch)->id,
            'status' => 2,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 100000,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = []): Order
    {
        return Order::create(array_merge([
            'invoice_id' => $this->invoice->id,
            'product_id' => Product::value('id'),
            'material_id' => $this->mainMaterial->id,
            'file_name' => 'job.pdf',
            'notes' => 'Production job',
            'area' => 3,
            'quantity' => 2,
            'selected_attributes' => [$this->attribute->id],
            'attribute_quantities' => [$this->attribute->id => 3],
            'unit_price' => 50000,
            'subtotal' => 100000,
            'cost' => 60000,
            'profit' => 40000,
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => false,
            'design_status' => 2,
        ], $overrides));
    }
}
