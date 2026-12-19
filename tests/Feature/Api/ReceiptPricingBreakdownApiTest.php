<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReceiptPricingBreakdownApiTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private User $otherManager;

    private Customer $customer;

    private Product $product;

    private Material $material;

    private Attribute $attribute;

    private string $invoiceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'Breakdown Branch',
            'code' => Str::upper(Str::random(6)),
        ]);
        $otherBranch = Branch::create([
            'name' => 'Other Breakdown Branch',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->owner = User::factory()->create(['role' => 'owner', 'branch_id' => null]);
        $this->manager = User::factory()->create(['role' => 'manager', 'branch_id' => $this->branch->id]);
        $this->cashier = User::factory()->create(['role' => 'cashier', 'branch_id' => $this->branch->id]);
        $this->designer = User::factory()->create(['role' => 'designer', 'branch_id' => $this->branch->id]);
        $this->production = User::factory()->create(['role' => 'production', 'branch_id' => $this->branch->id]);
        $this->otherManager = User::factory()->create(['role' => 'manager', 'branch_id' => $otherBranch->id]);

        $this->customer = Customer::create([
            'name' => 'Breakdown Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create(['name' => 'Breakdown Category']);
        $this->product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Breakdown Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
            'price' => '1000.00',
            'cost' => '500.00',
        ]);
        $this->material = Material::create([
            'name' => 'Breakdown Material',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'price' => 2000,
            'cost' => 1000,
        ]);
        $this->product->materials()->sync([$this->material->id]);
        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Laminating',
            'type' => 'finishing',
            'price' => 1500,
            'cost' => 700,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'attribute_quantities' => [$this->attribute->id => 3],
                ])],
            ]))
            ->assertCreated();

        $this->invoiceId = $response->json('invoice.id');
    }

    public function test_receipt_includes_breakdown_for_owner_manager_and_cashier(): void
    {
        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '3000.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.design_fee', '0.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.name', 'Laminating')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.quantity', 3)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.pricing_unit', 'per_pcs')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.multiplier', 1)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.amount', '4500.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.unit_price', '1500.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.billed_units', 3)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '3000.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_unit_price', '3000.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_multiplier', 1)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.raw_units', 1)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_unit', 'pcs')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '7500.00');
        }

        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertForbidden();
    }

    public function test_receipt_yield_query_binds_material_uuids_and_applies_yield_quantity(): void
    {
        $this->product->materials()->sync([
            $this->material->id => ['yield_quantity' => '4.0000'],
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'attribute_quantities' => [$this->attribute->id => 3],
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '6000.00');

        $invoiceId = (string) $created->json('invoice.id');

        $yieldQueries = [];
        DB::listen(static function ($query) use (&$yieldQueries): void {
            if (str_contains($query->sql, 'material_product')) {
                $yieldQueries[] = $query;
            }
        });

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '1500.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '1500.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_unit_price', '1500.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '6000.00');

        $this->assertCount(1, $yieldQueries);

        $bindings = $yieldQueries[0]->bindings;
        foreach ($bindings as $binding) {
            $this->assertIsString($binding);
            $this->assertNotTrue($binding);
        }
        $this->assertContains(strtolower($this->material->id), $bindings);
    }

    public function test_owner_manager_and_designer_detail_include_breakdown(): void
    {
        foreach ([$this->owner, $this->manager, $this->designer] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceId}")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '3000.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.name', 'Laminating')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.quantity', 3)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.amount', '4500.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '7500.00');
        }
    }

    public function test_cashier_detail_hides_breakdown(): void
    {
        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.invoice_number', fn (string $value): bool => $value !== '')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown');
    }

    public function test_invoice_detail_and_receipt_expose_priority_pricing(): void
    {
        $this->branch->update([
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $invoiceId = (string) $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'items' => [$this->item()],
            ]))
            ->assertCreated()
            ->json('invoice.id');

        foreach ([$this->owner, $this->manager, $this->cashier, $this->designer] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$invoiceId}")
                ->assertOk()
                ->assertJsonPath('invoice.priority', 3)
                ->assertJsonPath('invoice.priority_fee_type', 'flat')
                ->assertJsonPath('invoice.priority_fee_value', '25000.00')
                ->assertJsonPath('invoice.priority_fee', '25000.00');
        }

        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.priority', 3)
                ->assertJsonPath('invoice.priority_fee_type', 'flat')
                ->assertJsonPath('invoice.priority_fee_value', '25000.00')
                ->assertJsonPath('invoice.priority_fee', '25000.00');
        }
    }

    public function test_production_detail_and_ticket_have_no_money_or_breakdown(): void
    {
        foreach ([
            "/api/v1/invoices/{$this->invoiceId}",
            "/api/v1/invoices/{$this->invoiceId}/ticket",
        ] as $endpoint) {
            $this->actingAs($this->production)
                ->getJson($endpoint)
                ->assertOk()
                ->assertJsonPath('invoice.priority', 1)
                ->assertJsonPath('invoice.orders.0.priority', 1)
                ->assertJsonMissingPath('invoice.priority_fee')
                ->assertJsonMissingPath('invoice.priority_fee_type')
                ->assertJsonMissingPath('invoice.priority_fee_value')
                ->assertJsonMissingPath('invoice.orders.0.priority_fee')
                ->assertJsonMissingPath('invoice.orders.0.priority_fee_type')
                ->assertJsonMissingPath('invoice.orders.0.priority_fee_value')
                ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown')
                ->assertJsonMissingPath('invoice.orders.0.unit_price')
                ->assertJsonMissingPath('invoice.orders.0.unit_cost')
                ->assertJsonMissingPath('invoice.orders.0.subtotal')
                ->assertJsonMissingPath('invoice.orders.0.cost')
                ->assertJsonMissingPath('invoice.orders.0.profit')
                ->assertJsonMissingPath('invoice.orders.0.design_fee')
                ->assertJsonMissingPath('invoice.orders.0.setup_fee')
                ->assertJsonMissingPath('invoice.orders.0.bom_sell')
                ->assertJsonMissingPath('invoice.orders.0.bom_cost')
                ->assertJsonMissingPath('invoice.orders.0.applied_unit_price')
                ->assertJsonMissingPath('invoice.orders.0.tier_pricing_mode')
                ->assertJsonMissingPath('invoice.orders.0.min_charge_applied')
                ->assertJsonMissingPath('invoice.grand_total')
                ->assertJsonMissingPath('invoice.accounts_receivable');
        }
    }

    public function test_production_invoice_list_exposes_priority_without_money(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonPath('data.0.priority', 1)
            ->assertJsonMissingPath('data.0.priority_fee')
            ->assertJsonMissingPath('data.0.priority_fee_type')
            ->assertJsonMissingPath('data.0.priority_fee_value')
            ->assertJsonMissingPath('data.0.grand_total');
    }

    public function test_production_receipt_is_still_forbidden(): void
    {
        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertForbidden();
    }

    public function test_invoice_list_has_no_breakdown(): void
    {
        foreach ([$this->owner, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/invoices')
                ->assertOk()
                ->assertJsonMissingPath('data.0.orders.0.pricing_breakdown');
        }
    }

    public function test_cross_branch_receipt_and_detail_are_forbidden(): void
    {
        $this->actingAs($this->otherManager)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertForbidden();

        $this->actingAs($this->otherManager)
            ->getJson("/api/v1/invoices/{$this->invoiceId}")
            ->assertForbidden();
    }

    public function test_receipt_without_attributes_has_no_breakdown_rows(): void
    {
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [
                    $this->item(['attribute_quantities' => [$this->attribute->id => 3]]),
                    $this->item(['selected_attributes' => [], 'attribute_quantities' => []]),
                ],
            ]))
            ->assertCreated();

        $invoiceId = $response->json('invoice.id');

        $response = $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.1.pricing_breakdown.attributes', []);

        $breakdown = $response->json('invoice.orders.1.pricing_breakdown');
        $this->assertSame($breakdown['line_total'], $breakdown['base_amount']);
    }

    public function test_receipt_breakdown_includes_design_fee_and_subtracts_it_from_base_amount(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'attribute_quantities' => [$this->attribute->id => 3],
                    'design_fee' => 2000,
                ])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_fee', '2000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.design_fee', '2000.00')
            // 9500 line total - 4500 attributes - 2000 fee.
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '3000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '9500.00');
    }

    public function test_default_receipt_breakdown_emits_base_plus_transparency_keys(): void
    {
        $breakdown = $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertOk()
            ->json('invoice.orders.0.pricing_breakdown');

        $this->assertSame(
            [
                'base_amount',
                'design_fee',
                'attributes',
                'line_total',
                'product_base_amount',
                'base_unit_price',
                'charge_multiplier',
                'raw_units',
                'charge_unit',
            ],
            array_keys($breakdown)
        );
    }

    public function test_receipt_breakdown_reconciles_gross_components_with_reseller_and_tier_discounts(): void
    {
        $this->branch->update(['reseller_discount_percent' => 10]);
        $this->customer->update(['type' => 'Reseller']);
        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 1,
            'discount_percent' => '10.00',
            'tier_basis' => 'quantity',
            'pricing_mode' => 'percent_discount',
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'attribute_quantities' => [$this->attribute->id => 3],
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '6075.00');

        $invoiceId = (string) $created->json('invoice.id');

        $response = $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.discounts.0.type', 'reseller')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.discounts.0.label', 'Diskon Reseller')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.discounts.0.percent', '10.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.discounts.0.amount', '750.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.discounts.1.type', 'quantity_tier')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.discounts.1.label', 'Diskon Grosir')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.discounts.1.percent', '10.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.discounts.1.amount', '675.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.amount', '4500.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '3000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '6075.00');

        $breakdown = $response->json('invoice.orders.0.pricing_breakdown');
        $attributeSum = array_sum(array_map(
            static fn (array $row): float => (float) $row['amount'],
            $breakdown['attributes'] ?? []
        ));
        $discountSum = array_sum(array_map(
            static fn (array $row): float => (float) $row['amount'],
            $breakdown['discounts'] ?? []
        ));
        $reconciled = (float) $breakdown['product_base_amount']
            + $attributeSum
            - $discountSum
            + (float) $breakdown['design_fee'];

        $this->assertEqualsWithDelta((float) $breakdown['line_total'], $reconciled, 0.001);
    }

    public function test_receipt_breakdown_emits_bom_items_without_cost_and_redacts_bom_cost_for_cashier(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Receipt BOM Items Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->product->product_category_id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
        ]);
        $bomMaterial = Material::create([
            'name' => 'Receipt BOM',
            'product_category_id' => $this->product->product_category_id,
            'type' => 'roll',
            'price' => 300,
            'cost' => 100,
            'unit' => 'pcs',
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $product->id,
                    'material_id' => null,
                    'quantity' => 2,
                    'selected_attributes' => [],
                    'attribute_quantities' => [],
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '2600.00');

        $invoiceId = (string) $created->json('invoice.id');

        $cashierResponse = $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.name', 'Receipt BOM')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.quantity', 2)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.unit', $bomMaterial->unit)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.unit_price', '300.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.amount', '600.00')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.bom_cost')
            ->assertJsonMissingPath('invoice.orders.0.quantity_discount_percent')
            ->assertJsonMissingPath('invoice.orders.0.discount_amount');

        $bomItems = $cashierResponse->json('invoice.orders.0.pricing_breakdown.bom_items');
        $this->assertArrayNotHasKey('cost', $bomItems[0]);

        $ownerResponse = $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_cost', '200.00');

        $ownerBomItems = $ownerResponse->json('invoice.orders.0.pricing_breakdown.bom_items');
        $this->assertArrayNotHasKey('cost', $ownerBomItems[0]);
    }

    public function test_receipt_v2_breakdown_emits_snapshot_keys_and_redacts_bom_cost_for_cashier(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Receipt V2 Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->product->product_category_id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
            'setup_fee' => '300.00',
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'price_delta' => '200.00',
            'cost_delta' => '0.00',
            'is_active' => true,
        ]);
        $bomMaterial = Material::create([
            'name' => 'Receipt BOM',
            'product_category_id' => $this->product->product_category_id,
            'type' => 'roll',
            'price' => 300,
            'cost' => 100,
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $product->id,
                    'material_id' => null,
                    'variant_id' => $variant->id,
                    'sides' => 2,
                    'page_count' => 2,
                    'quantity' => 2,
                    'selected_attributes' => [],
                    'attribute_quantities' => [],
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '4300.00');

        $invoiceId = (string) $created->json('invoice.id');

        $cashierBreakdown = $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.variant_id', $variant->id)
            ->assertJsonPath('invoice.orders.0.variant_name', 'XL')
            ->assertJsonPath('invoice.orders.0.sides', 2)
            ->assertJsonPath('invoice.orders.0.page_count', 2)
            ->assertJsonPath('invoice.orders.0.setup_fee', '300.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.variant_id', $variant->id)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.variant_name', 'XL')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.sides', 2)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.page_count', 2)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.setup_fee', '300.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_sell', '600.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '3400.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_unit_price', '1700.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.quantity', 2)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.unit_price', '300.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.amount', '600.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '4000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '4300.00')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.bom_cost')
            ->json('invoice.orders.0.pricing_breakdown');

        $this->assertArrayNotHasKey('bom_cost', $cashierBreakdown);

        foreach ([$this->owner, $this->manager] as $actor) {
            $this->actingAs($actor)
                ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_sell', '600.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_cost', '200.00');
        }
    }

    public function test_receipt_renders_after_bom_and_variant_materials_are_soft_deleted(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Receipt Retired Materials Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->product->product_category_id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
        ]);
        $variantMaterial = Material::create([
            'name' => 'Receipt Variant Material',
            'product_category_id' => $this->product->product_category_id,
            'type' => 'roll',
            'price' => 900,
            'cost' => 200,
        ]);
        $bomMaterial = Material::create([
            'name' => 'Receipt Retired BOM',
            'product_category_id' => $this->product->product_category_id,
            'type' => 'roll',
            'price' => 300,
            'cost' => 100,
        ]);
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

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $product->id,
                    'material_id' => null,
                    'variant_id' => $variant->id,
                    'quantity' => 2,
                    'selected_attributes' => [],
                    'attribute_quantities' => [],
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '2600.00');

        $invoiceId = (string) $created->json('invoice.id');
        $bomMaterial->delete();
        $variantMaterial->delete();

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_sell', '600.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_items.0.name', 'Receipt Retired BOM')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '2000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '2600.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '2600.00')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.bom_cost');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_cost', '200.00');
    }

    public function test_receipt_breakdown_emits_fixed_tier_and_min_charge_v2_keys(): void
    {
        $fixedProduct = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Receipt Fixed Tier',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->product->product_category_id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
        ]);
        ProductQuantityDiscount::create([
            'product_id' => $fixedProduct->id,
            'min_qty' => 5,
            'discount_percent' => '0.00',
            'tier_basis' => 'quantity',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '700.00',
        ]);
        $fixedInvoice = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $fixedProduct->id,
                    'material_id' => null,
                    'quantity' => 5,
                    'selected_attributes' => [],
                    'attribute_quantities' => [],
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '3500.00');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices/'.$fixedInvoice->json('invoice.id').'/receipt')
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.tier_pricing_mode', 'fixed_unit_price')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '3500.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_unit_price', '700.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_multiplier', 5)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '3500.00')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.applied_unit_price');

        $minChargeProduct = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Receipt Min Charge',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->product->product_category_id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
            'min_charge_amount' => '5000.00',
        ]);
        $minChargeInvoice = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $minChargeProduct->id,
                    'material_id' => null,
                    'quantity' => 2,
                    'selected_attributes' => [],
                    'attribute_quantities' => [],
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '5000.00');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices/'.$minChargeInvoice->json('invoice.id').'/receipt')
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.min_charge_applied', true)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.applied_unit_price', '2500.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '2000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_unit_price', '1000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.min_charge_adjustment', '3000.00')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.discounts')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '5000.00');
    }

    public function test_receipt_breakdown_manual_price_emits_no_priced_attributes_or_bom(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'is_manual_price' => true,
                    'unit_price' => '50000.00',
                    'cost' => '20000.00',
                    'quantity' => 2,
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '100000.00');

        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.is_manual_price', true)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes', [])
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '100000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '100000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_unit_price', '50000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_multiplier', 2)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.raw_units', 2)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_unit', 'pcs')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.bom_sell')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.bom_items')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.discounts');
    }

    public function test_receipt_breakdown_manual_meter_lari_bills_by_quantity_not_length(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Receipt Manual Meter Lari',
            'selling_unit' => 'meter_lari',
            'product_category_id' => $this->product->product_category_id,
            'price' => '10000.00',
            'cost' => '4000.00',
            'fixed_roll_width' => '0.6000',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $product->id,
                    'material_id' => null,
                    'selected_attributes' => [],
                    'attribute_quantities' => [],
                    'is_manual_price' => true,
                    'unit_price' => '25000.00',
                    'cost' => '10000.00',
                    'quantity' => 2,
                    'length' => 3,
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '50000.00');

        $invoiceId = (string) $created->json('invoice.id');

        $response = $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.is_manual_price', true)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_multiplier', 2)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.raw_units', 2)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_unit_price', '25000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_unit', 'meter_lari')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.design_fee', '0.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '50000.00');

        $breakdown = $response->json('invoice.orders.0.pricing_breakdown');
        $this->assertEqualsWithDelta(
            (float) $breakdown['line_total'],
            (float) $breakdown['charge_multiplier'] * (float) $breakdown['base_unit_price']
                + (float) $breakdown['design_fee'],
            0.001
        );
    }

    public function test_receipt_breakdown_manual_m2_uses_area_times_quantity(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Receipt Manual M2',
            'selling_unit' => 'm2',
            'product_category_id' => $this->product->product_category_id,
            'price' => '10000.00',
            'cost' => '4000.00',
            'requires_material' => false,
            'requires_design' => true,
            'uses_attributes' => false,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $product->id,
                    'material_id' => null,
                    'selected_attributes' => [],
                    'attribute_quantities' => [],
                    'is_manual_price' => true,
                    'unit_price' => '20000.00',
                    'cost' => '10000.00',
                    'quantity' => 3,
                    'width' => 2.5,
                    'length' => 2,
                    'design_mode' => 'design_service',
                    'design_fee' => 5000,
                ])],
            ]))
            ->assertCreated()
            // 20000.00 x 3 x (2.5 x 2) m² = 300000.00, plus 5000.00 design fee.
            ->assertJsonPath('invoice.orders.0.subtotal', '305000.00');

        $invoiceId = (string) $created->json('invoice.id');

        $response = $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.is_manual_price', true)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_unit', 'm2')
            // Area 5 m² x quantity 3 = 15, above the 1 m² floor, so raw = charge.
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.charge_multiplier', 15)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.raw_units', 15)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_unit_price', '20000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.product_base_amount', '300000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '300000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.design_fee', '5000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '305000.00');

        $breakdown = $response->json('invoice.orders.0.pricing_breakdown');
        $this->assertEqualsWithDelta(
            15.0,
            (float) $breakdown['charge_multiplier'],
            0.001
        );
        $this->assertEqualsWithDelta(
            (float) $breakdown['charge_multiplier'],
            (float) $breakdown['raw_units'],
            0.001
        );
        // product_base_amount (charge x unit price) + design fee reconciles to line_total.
        $this->assertEqualsWithDelta(
            (float) $breakdown['charge_multiplier'] * (float) $breakdown['base_unit_price'],
            (float) $breakdown['product_base_amount'],
            0.001
        );
        $this->assertEqualsWithDelta(
            (float) $breakdown['line_total'],
            (float) $breakdown['product_base_amount']
                + (float) ($breakdown['setup_fee'] ?? 0)
                + (float) $breakdown['design_fee'],
            0.001
        );
    }

    public function test_receipt_breakdown_marks_historical_drift_after_catalog_price_change(): void
    {
        $this->attribute->update(['price' => 6000]);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.historical_drift', true)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '7500.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '0.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.amount', '18000.00')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.product_base_amount')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.base_unit_price')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.charge_multiplier')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.raw_units')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.charge_unit')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.bom_items')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.discounts')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.min_charge_adjustment');
    }

    public function test_receipt_rejects_guest_and_cashier_receipt_has_no_cost_keys(): void
    {
        auth()->forgetGuards();

        $this->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertUnauthorized();

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertOk()
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.bom_cost')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit');
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'items' => [$this->item()],
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private function item(array $overrides = []): array
    {
        return array_merge([
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'selected_attributes' => [$this->attribute->id],
            'quantity' => 1,
            'is_manual_price' => false,
        ], $overrides);
    }
}
