<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ProductSimulatorApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $branchTwoManager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchOne->update(['reseller_discount_percent' => 10]);
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->branchTwoManager = $this->user('manager', $this->branchTwo);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Printing',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);
    }

    public function test_guest_cannot_simulate_product(): void
    {
        $product = $this->makeProduct();

        $this->postJson("/api/v1/products/{$product->id}/simulate", [])
            ->assertUnauthorized();
    }

    public function test_cashier_designer_and_production_cannot_simulate_product(): void
    {
        $product = $this->makeProduct();

        foreach ([$this->cashier, $this->designer] as $actor) {
            $this->actingAs($actor)
                ->postJson("/api/v1/products/{$product->id}/simulate", [])
                ->assertForbidden();
        }

        $response = $this->actingAs($this->production)
            ->postJson("/api/v1/products/{$product->id}/simulate", []);

        $response->assertForbidden();
        $this->assertNull($response->json('rows'));
        $this->assertStringNotContainsString('"cost"', $response->getContent());
        $this->assertStringNotContainsString('"subtotal"', $response->getContent());
        $this->assertStringNotContainsString('"profit"', $response->getContent());
        $this->assertStringNotContainsString('margin_percent', $response->getContent());
    }

    public function test_branchless_manager_cannot_simulate_product(): void
    {
        $product = $this->makeProduct();

        $this->actingAs($this->branchlessManager)
            ->postJson("/api/v1/products/{$product->id}/simulate", [])
            ->assertForbidden();
    }

    public function test_manager_cannot_simulate_other_branch_product(): void
    {
        $product = $this->makeProduct(['branch_id' => $this->branchTwo->id]);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/products/{$product->id}/simulate", [])
            ->assertForbidden();
    }

    public function test_owner_can_simulate_any_branch_product_and_unknown_product_returns_404(): void
    {
        $product = $this->makeProduct(['branch_id' => $this->branchTwo->id]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [])
            ->assertOk()
            ->assertJsonPath('rows.0.quantity', 1);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products/'.Str::uuid()->toString().'/simulate', [])
            ->assertNotFound();

        $this->actingAs($this->branchTwoManager)
            ->postJson("/api/v1/products/{$product->id}/simulate", [])
            ->assertOk();
    }

    public function test_validation_rejects_inactive_and_other_product_variants(): void
    {
        $product = $this->makeProduct();
        $inactiveVariant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Inactive Variant',
            'price_delta' => 0,
            'cost_delta' => 0,
            'is_active' => false,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'variant_id' => $inactiveVariant->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'variant_id' => 'Varian tidak aktif atau tidak ditemukan.',
            ]);

        $otherProduct = $this->makeProduct(['name' => 'Other Product']);
        $otherVariant = ProductVariant::create([
            'product_id' => $otherProduct->id,
            'name' => 'Other Variant',
            'price_delta' => 1000,
            'cost_delta' => 500,
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'variant_id' => $otherVariant->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'variant_id' => 'Varian tidak aktif atau tidak ditemukan.',
            ]);
    }

    public function test_validation_rejects_invalid_sample_and_attribute_quantities(): void
    {
        $product = $this->makeProduct(['uses_attributes' => true]);
        $attribute = $this->makeAttribute('Finishing A');
        $otherAttribute = $this->makeAttribute('Finishing B');
        $product->compatibleAttributes()->attach($attribute->id, [
            'pricing_unit' => null,
            'material_usage_per_unit' => null,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'sample_quantities' => [0],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sample_quantities.0']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'sample_quantities' => [100001],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sample_quantities.0']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'selected_attributes' => [$attribute->id],
                'attribute_quantities' => ['not-a-uuid' => 1],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['attribute_quantities']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'selected_attributes' => [$attribute->id],
                'attribute_quantities' => [$otherAttribute->id => 2],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['attribute_quantities']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'selected_attributes' => [$attribute->id],
                'attribute_quantities' => [$attribute->id => 0],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(["attribute_quantities.{$attribute->id}"]);
    }

    public function test_validation_rejects_invalid_draft_fields(): void
    {
        $product = $this->makeProduct();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'draft' => [
                    'price' => -1,
                    'min_charge_mode' => 'bogus',
                    'double_sided_price_multiplier' => 100,
                    'pages_per_sheet' => 0,
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'draft.price',
                'draft.min_charge_mode',
                'draft.double_sided_price_multiplier',
                'draft.pages_per_sheet',
            ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'draft' => [
                    'tiers' => [[
                        'min_qty' => 0,
                        'tier_basis' => 'quantity',
                        'pricing_mode' => 'percent_discount',
                        'discount_percent' => 10,
                    ]],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['draft.tiers.0.min_qty']);
    }

    public function test_validation_rejects_inconsistent_draft_tiers_and_missing_tier_fields(): void
    {
        $product = $this->makeProduct();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'draft' => [
                    'tiers' => [
                        [
                            'min_qty' => 1,
                            'tier_basis' => 'quantity',
                            'pricing_mode' => 'percent_discount',
                            'discount_percent' => 10,
                        ],
                        [
                            'min_qty' => 10,
                            'tier_basis' => 'charge_units',
                            'pricing_mode' => 'percent_discount',
                            'discount_percent' => 20,
                        ],
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['draft.tiers']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'draft' => [
                    'tiers' => [[
                        'min_qty' => 1,
                        'tier_basis' => 'quantity',
                        'pricing_mode' => 'fixed_unit_price',
                    ]],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['draft.tiers.0.unit_price']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'draft' => [
                    'tiers' => [[
                        'min_qty' => 1,
                        'tier_basis' => 'quantity',
                        'pricing_mode' => 'percent_discount',
                    ]],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['draft.tiers.0.discount_percent']);
    }

    public function test_validation_rejects_meter_lari_per_m2_attribute_without_roll_width(): void
    {
        $product = $this->makeProduct([
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => null,
            'uses_attributes' => true,
        ]);
        $attribute = $this->makeAttribute('Per M2 Finish', ['pricing_unit' => 'per_m2']);
        $product->compatibleAttributes()->attach($attribute->id, [
            'pricing_unit' => null,
            'material_usage_per_unit' => null,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'length' => 2,
                'selected_attributes' => [$attribute->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_attributes']);
    }

    public function test_happy_path_returns_exact_rows_with_material_variant_attributes_sides_and_pages(): void
    {
        $product = $this->makeProduct([
            'selling_unit' => 'm2',
            'price' => 50000,
            'cost' => 20000,
            'requires_material' => true,
            'uses_attributes' => true,
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => 1.5,
            'supports_pages' => true,
            'default_pages' => 4,
            'pages_per_sheet' => 2,
            'setup_fee' => 5000,
            'setup_cost' => 3000,
        ]);

        $material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'dimensions' => '1.2m',
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 15000,
        ]);
        $product->materials()->attach($material->id, ['yield_quantity' => 1]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'price_delta' => 10000,
            'cost_delta' => 5000,
            'is_active' => true,
        ]);

        $attribute = $this->makeAttribute('Laminating', [
            'price' => 12000,
            'cost' => 5000,
            'pricing_unit' => 'per_pcs',
        ]);
        $product->compatibleAttributes()->attach($attribute->id, [
            'pricing_unit' => null,
            'material_usage_per_unit' => null,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'material_id' => $material->id,
                'variant_id' => $variant->id,
                'width' => 2,
                'length' => 3,
                'sides' => 2,
                'page_count' => 40,
                'selected_attributes' => [$attribute->id],
                'attribute_quantities' => [$attribute->id => 2],
                'sample_quantities' => [10],
            ]);

        $response->assertOk();

        $this->assertSame([
            'rows' => [
                [
                    'quantity' => 10,
                    'reguler' => [
                        'subtotal' => '54845000.00',
                        'cost' => '24403000.00',
                        'profit' => '30442000.00',
                        'margin_percent' => '55.51',
                        'unit_price' => '914000.00',
                        'negative_margin' => false,
                    ],
                    'reseller' => [
                        'subtotal' => '49361000.00',
                        'cost' => '24403000.00',
                        'profit' => '24958000.00',
                        'margin_percent' => '50.56',
                        'unit_price' => '822600.00',
                        'negative_margin' => false,
                    ],
                ],
            ],
            'has_negative_margin' => false,
        ], $response->json());
    }

    public function test_default_sample_quantities_are_sorted_unique_and_explicit_order_is_preserved(): void
    {
        $product = $this->makeProduct();

        foreach ([50, 1, 10] as $minQty) {
            ProductQuantityDiscount::create([
                'product_id' => $product->id,
                'min_qty' => $minQty,
                'discount_percent' => 5,
                'tier_basis' => 'quantity',
                'pricing_mode' => 'percent_discount',
            ]);
        }

        $defaultRows = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [])
            ->assertOk()
            ->json('rows');

        $this->assertSame([1, 10, 50], array_column($defaultRows, 'quantity'));

        $explicitRows = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'sample_quantities' => [50, 5, 1, 10],
            ])
            ->assertOk()
            ->json('rows');

        $this->assertSame([50, 5, 1, 10], array_column($explicitRows, 'quantity'));
    }

    public function test_inactive_product_simulates_draft_overrides_and_draft_tiers_without_db_writes(): void
    {
        $product = $this->makeProduct([
            'price' => 100000,
            'cost' => 40000,
            'is_active' => false,
            'min_charge_unit' => null,
            'min_charge_mode' => 'total',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => 1,
            'supports_pages' => true,
            'default_pages' => 4,
            'pages_per_sheet' => 1,
        ]);

        $tier = ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 10,
            'discount_percent' => 10,
            'tier_basis' => 'quantity',
            'pricing_mode' => 'percent_discount',
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'sides' => 2,
                'draft' => [
                    'price' => 200000,
                    'cost' => 80000,
                    'setup_fee' => 1000,
                    'setup_cost' => 500,
                    'min_charge_amount' => 100000,
                    'min_charge_unit' => 5,
                    'min_charge_mode' => 'per_piece',
                    'double_sided_price_multiplier' => 1.5,
                    'pages_per_sheet' => 2,
                    'tiers' => [[
                        'min_qty' => 5,
                        'tier_basis' => 'quantity',
                        'pricing_mode' => 'percent_discount',
                        'discount_percent' => 20,
                    ]],
                ],
            ]);

        $response->assertOk();
        $rows = $response->json('rows');
        $this->assertSame([1, 5], array_column($rows, 'quantity'));

        $this->assertSame('1501000.00', $rows[0]['reguler']['subtotal']);
        $this->assertSame('600500.00', $rows[0]['reguler']['cost']);
        $this->assertSame('900500.00', $rows[0]['reguler']['profit']);
        $this->assertSame('59.99', $rows[0]['reguler']['margin_percent']);
        $this->assertSame('300000.00', $rows[0]['reguler']['unit_price']);
        $this->assertSame('1351000.00', $rows[0]['reseller']['subtotal']);
        $this->assertSame('750500.00', $rows[0]['reseller']['profit']);
        $this->assertSame('270000.00', $rows[0]['reseller']['unit_price']);

        $this->assertSame('6001000.00', $rows[1]['reguler']['subtotal']);
        $this->assertSame('3000500.00', $rows[1]['reguler']['cost']);
        $this->assertSame('3000500.00', $rows[1]['reguler']['profit']);
        $this->assertSame('50.00', $rows[1]['reguler']['margin_percent']);
        $this->assertSame('240000.00', $rows[1]['reguler']['unit_price']);
        $this->assertSame('5401000.00', $rows[1]['reseller']['subtotal']);
        $this->assertSame('2400500.00', $rows[1]['reseller']['profit']);
        $this->assertSame('216000.00', $rows[1]['reseller']['unit_price']);
        $this->assertFalse($response->json('has_negative_margin'));

        $fresh = $product->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('100000.00', number_format((float) $fresh->price, 2, '.', ''));
        $this->assertSame('40000.00', number_format((float) $fresh->cost, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $fresh->setup_fee, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $fresh->setup_cost, 2, '.', ''));
        $this->assertNull($fresh->min_charge_unit);
        $this->assertSame('total', $fresh->min_charge_mode);
        $this->assertSame('1.0000', number_format((float) $fresh->double_sided_price_multiplier, 4, '.', ''));
        $this->assertSame(1, $fresh->pages_per_sheet);
        $this->assertFalse((bool) $fresh->is_active);

        $tier->refresh();
        $this->assertSame(10, $tier->min_qty);
        $this->assertSame('10.00', number_format((float) $tier->discount_percent, 2, '.', ''));
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('product_quantity_discounts', 1);
    }

    public function test_draft_empty_tiers_removes_tiers_from_simulation_without_deleting_rows(): void
    {
        $product = $this->makeProduct([
            'price' => 100000,
            'cost' => 40000,
        ]);

        $tier = ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 10,
            'discount_percent' => 30,
            'tier_basis' => 'quantity',
            'pricing_mode' => 'percent_discount',
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'draft' => ['tiers' => []],
            ]);

        $response->assertOk();
        $rows = $response->json('rows');
        $this->assertSame([1], array_column($rows, 'quantity'));
        $this->assertSame([
            'subtotal' => '100000.00',
            'cost' => '40000.00',
            'profit' => '60000.00',
            'margin_percent' => '60.00',
            'unit_price' => '100000.00',
            'negative_margin' => false,
        ], $rows[0]['reguler']);
        $this->assertSame([
            'subtotal' => '90000.00',
            'cost' => '40000.00',
            'profit' => '50000.00',
            'margin_percent' => '55.56',
            'unit_price' => '90000.00',
            'negative_margin' => false,
        ], $rows[0]['reseller']);

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $tier->id,
            'product_id' => $product->id,
            'min_qty' => 10,
        ]);
        $this->assertDatabaseCount('product_quantity_discounts', 1);
    }

    public function test_draft_null_min_charge_unit_overrides_product_floor(): void
    {
        $product = $this->makeProduct([
            'selling_unit' => 'm2',
            'price' => 100000,
            'cost' => 40000,
            'min_charge_unit' => 10,
            'min_charge_mode' => 'total',
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'width' => 1,
                'length' => 0.5,
                'draft' => ['min_charge_unit' => null],
            ]);

        $response->assertOk();
        $response->assertJsonPath('rows.0.reguler.subtotal', '100000.00');

        $fresh = $product->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('10.0000', number_format((float) $fresh->min_charge_unit, 4, '.', ''));
    }

    public function test_draft_fixed_unit_price_tier_replaces_base_price_for_simulation(): void
    {
        $product = $this->makeProduct([
            'price' => 100000,
            'cost' => 40000,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'sample_quantities' => [10],
                'draft' => [
                    'tiers' => [[
                        'min_qty' => 10,
                        'tier_basis' => 'quantity',
                        'pricing_mode' => 'fixed_unit_price',
                        'unit_price' => 50000,
                    ]],
                ],
            ]);

        $response->assertOk();
        $response->assertJsonPath('rows.0.reguler.subtotal', '500000.00');
        $response->assertJsonPath('rows.0.reguler.cost', '400000.00');
        $response->assertJsonPath('rows.0.reguler.profit', '100000.00');
        $response->assertJsonPath('rows.0.reguler.unit_price', '50000.00');
    }

    public function test_negative_margin_is_flagged_when_reseller_and_tier_drop_below_cogs(): void
    {
        $this->branchOne->update(['reseller_discount_percent' => 20]);

        $product = $this->makeProduct([
            'price' => 100000,
            'cost' => 75000,
        ]);

        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 1,
            'discount_percent' => 20,
            'tier_basis' => 'quantity',
            'pricing_mode' => 'percent_discount',
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'sample_quantities' => [1],
            ]);

        $response->assertOk();
        $this->assertSame([
            'subtotal' => '80000.00',
            'cost' => '75000.00',
            'profit' => '5000.00',
            'margin_percent' => '6.25',
            'unit_price' => '80000.00',
            'negative_margin' => false,
        ], $response->json('rows.0.reguler'));
        $this->assertSame([
            'subtotal' => '64000.00',
            'cost' => '75000.00',
            'profit' => '-11000.00',
            'margin_percent' => '-17.19',
            'unit_price' => '64000.00',
            'negative_margin' => true,
        ], $response->json('rows.0.reseller'));
        $this->assertTrue($response->json('has_negative_margin'));
    }

    public function test_zero_subtotal_reports_zero_margin_percent(): void
    {
        $product = $this->makeProduct([
            'price' => 0,
            'cost' => 0,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'sample_quantities' => [1],
            ]);

        $response->assertOk();
        $this->assertSame([
            'subtotal' => '0.00',
            'cost' => '0.00',
            'profit' => '0.00',
            'margin_percent' => '0.00',
            'unit_price' => '0.00',
            'negative_margin' => false,
        ], $response->json('rows.0.reguler'));
        $this->assertFalse($response->json('has_negative_margin'));
    }

    public function test_simulation_tolerates_soft_deleted_bom_and_variant_materials(): void
    {
        $product = $this->makeProduct(['price' => 5000, 'cost' => 1000]);
        $variantMaterial = Material::create([
            'name' => 'Retired Variant Material',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 2000,
            'price' => 9000,
        ]);
        $bomMaterial = Material::create([
            'name' => 'Retired BOM Material',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 100,
            'price' => 300,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'price_delta' => 0,
            'cost_delta' => 0,
            'material_id' => $variantMaterial->id,
            'is_active' => true,
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);
        $variantMaterial->delete();
        $bomMaterial->delete();

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/simulate", [
                'variant_id' => $variant->id,
                'sample_quantities' => [2],
            ])
            ->assertOk();

        $this->assertSame('10600.00', $response->json('rows.0.reguler.subtotal'));
        $this->assertSame('6200.00', $response->json('rows.0.reguler.cost'));
        $this->assertSame('4400.00', $response->json('rows.0.reguler.profit'));
        $this->assertFalse($response->json('has_negative_margin'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProduct(array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'branch_id' => $this->branchOne->id,
            'name' => 'Test Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
            'price' => 100000,
            'cost' => 40000,
            'is_active' => true,
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
            'min_charge_mode' => 'total',
            'min_charge_amount' => 0,
            'setup_fee' => 0,
            'setup_cost' => 0,
            'supports_double_sided' => false,
            'double_sided_price_multiplier' => 1,
            'supports_pages' => false,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeAttribute(string $name, array $overrides = []): Attribute
    {
        return Attribute::create(array_merge([
            'branch_id' => $this->branchOne->id,
            'name' => $name,
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
            'pricing_unit' => 'per_pcs',
            'is_active' => true,
        ], $overrides));
    }
}
