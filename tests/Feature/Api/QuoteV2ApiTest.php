<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class QuoteV2ApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $designer;

    private User $cashier;

    private User $owner;

    private User $manager;

    private User $production;

    private User $otherDesigner;

    private User $branchlessDesigner;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->designer = $this->user('designer', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
        $this->otherDesigner = $this->user('designer', $this->branchTwo);
        $this->branchlessDesigner = $this->user('designer', null);

        $this->category = ProductCategory::create(['name' => 'Pricing V2 Category']);
    }

    public function test_guest_quote_and_options_require_authentication(): void
    {
        $this->postJson('/api/v1/quotes', [])->assertUnauthorized();
        $this->getJson('/api/v1/quotes/options')->assertUnauthorized();
    }

    public function test_non_designer_and_branchless_designer_are_forbidden(): void
    {
        $product = $this->product();
        $payload = ['product_id' => $product->id, 'quantity' => 1];

        foreach ([$this->cashier, $this->owner, $this->manager, $this->production] as $actor) {
            $this->actingAs($actor)->postJson('/api/v1/quotes', $payload)->assertForbidden();
            $this->actingAs($actor)->getJson('/api/v1/quotes/options')->assertForbidden();
        }

        $this->actingAs($this->branchlessDesigner)
            ->postJson('/api/v1/quotes', $payload)
            ->assertForbidden();
        $this->actingAs($this->branchlessDesigner)
            ->getJson('/api/v1/quotes/options')
            ->assertForbidden();
    }

    public function test_cross_branch_product_quote_is_rejected(): void
    {
        $product = $this->product(['branch_id' => $this->branchTwo->id]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'quantity' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quote');
    }

    public function test_invalid_sides_page_count_and_variant_id_are_validation_errors(): void
    {
        $product = $this->product();

        $cases = [
            [['sides' => 3], 'sides'],
            [['page_count' => 0], 'page_count'],
            [['page_count' => 'abc'], 'page_count'],
            [['variant_id' => 'not-a-uuid'], 'variant_id'],
            [['variant_id' => (string) Str::uuid()], 'variant_id'],
        ];

        foreach ($cases as [$override, $field]) {
            $this->actingAs($this->designer)
                ->postJson('/api/v1/quotes', array_merge([
                    'product_id' => $product->id,
                    'quantity' => 1,
                ], $override))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_product_with_active_variant_requires_variant_id(): void
    {
        $product = $this->product();
        $variant = $this->variant($product, ['name' => 'XL']);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'quantity' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'variant_id' => 'Varian wajib dipilih untuk produk ini.',
            ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'quantity' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('quote.variant_id', $variant->id);
    }

    public function test_variant_must_belong_to_product_and_be_active(): void
    {
        $product = $this->product();
        $this->variant($product, ['name' => 'Active']);
        $inactive = $this->variant($product, ['name' => 'Inactive', 'is_active' => false]);

        $otherProduct = $this->product();
        $foreignVariant = $this->variant($otherProduct, ['name' => 'Foreign']);

        foreach ([$foreignVariant->id, $inactive->id] as $variantId) {
            $this->actingAs($this->designer)
                ->postJson('/api/v1/quotes', [
                    'product_id' => $product->id,
                    'variant_id' => $variantId,
                    'quantity' => 1,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors([
                    'variant_id' => 'Varian tidak aktif atau tidak ditemukan.',
                ]);
        }
    }

    public function test_product_without_active_variants_rejects_variant_id(): void
    {
        $product = $this->product();
        $otherProduct = $this->product();
        $variant = $this->variant($otherProduct, ['name' => 'Other']);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'quantity' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'variant_id' => 'Produk ini tidak memiliki varian aktif.',
            ]);
    }

    public function test_happy_variant_quote_applies_price_delta_and_returns_variant_id(): void
    {
        $product = $this->product(['price' => '10000.00', 'cost' => '4000.00']);
        $variant = $this->variant($product, [
            'name' => 'XL',
            'price_delta' => '2500.00',
            'cost_delta' => '500.00',
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'quantity' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('quote.variant_id', $variant->id)
            ->assertJsonPath('quote.unit_price', '12500.00')
            ->assertJsonPath('quote.subtotal', '25000.00')
            ->assertJsonPath('quote.sides', 1)
            ->assertJsonPath('quote.page_count', 1);
    }

    public function test_allow_multiple_accepts_multiple_attributes_of_the_same_type(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $product = $this->product(['uses_attributes' => true]);
        $first = $this->attribute('Glossy', ['type' => $type->slug, 'price' => '100.00']);
        $second = $this->attribute('Matte', ['type' => $type->slug, 'price' => '200.00']);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'selected_attributes' => [$first->id, $second->id],
                'quantity' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'quote' => 'Setiap item hanya dapat memilih satu opsi per jenis atribut.',
            ]);

        $type->update(['allow_multiple' => true]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'selected_attributes' => [$first->id, $second->id],
                'quantity' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('quote.unit_price', '1300.00')
            ->assertJsonPath('quote.subtotal', '1300.00');
    }

    public function test_required_attribute_type_must_be_selected(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $product = $this->product(['uses_attributes' => true]);
        $product->attributeTypes()->sync([$type->id => ['is_required' => true]]);
        $attribute = $this->attribute('Glossy', ['type' => $type->slug]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'quantity' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'selected_attributes' => "Tipe atribut {$type->name} wajib dipilih untuk produk ini.",
            ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'selected_attributes' => [$attribute->id],
                'quantity' => 1,
            ])
            ->assertOk();
    }

    public function test_meter_lari_quotes_by_length_and_validates_geometry(): void
    {
        $product = $this->product([
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => '0.6000',
            'price' => '10000.00',
            'cost' => '5000.00',
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'length' => 5,
                'quantity' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('quote.charge_multiplier', 10)
            ->assertJsonPath('quote.unit_price', '10000.00')
            ->assertJsonPath('quote.subtotal', '100000.00');

        $this->assertEquals(3.0, (float) $response->json('quote.area'));

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'quantity' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quote');

        $withoutRollWidth = $this->product([
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => null,
            'uses_attributes' => true,
        ]);
        $perM2 = $this->attribute('Laminating M2', ['pricing_unit' => 'per_m2']);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $withoutRollWidth->id,
                'selected_attributes' => [$perM2->id],
                'length' => 5,
                'quantity' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'selected_attributes' => 'Atribut per m2 memerlukan lebar dan panjang.',
            ]);
    }

    public function test_meter_lari_length_only_quote_supports_per_m2_attribute_with_fixed_roll_width(): void
    {
        $product = $this->product([
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => '0.6000',
            'uses_attributes' => true,
            'price' => '10000.00',
        ]);
        $attribute = $this->attribute('Laminating M2', [
            'pricing_unit' => 'per_m2',
            'price' => '100.00',
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'selected_attributes' => [$attribute->id],
                'length' => 5,
                'quantity' => 1,
            ])
            ->assertOk()
            // 10000 x 5 length + 100 x area (5 x 0.6).
            ->assertJsonPath('quote.subtotal', '50300.00')
            ->assertJsonPath('quote.unit_price', '10060.00');
    }

    public function test_happy_v2_quote_exposes_sell_side_keys_and_redacts_costs(): void
    {
        $product = $this->product([
            'selling_unit' => 'pcs',
            'price' => '1000.00',
            'cost' => '500.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 4,
            'pages_per_sheet' => 1,
            'setup_fee' => '5000.00',
            'setup_cost' => '2000.00',
            'min_charge_unit' => '0',
        ]);
        $material = Material::create([
            'name' => 'BOM Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'price' => 200,
            'cost' => 100,
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $material->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        $quote = $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $product->id,
                'quantity' => 2,
                'sides' => 2,
                'page_count' => 4,
            ])
            ->assertOk()
            ->json('quote');

        foreach ([
            'unit_price',
            'area',
            'quantity',
            'quantity_discount_percent',
            'discount_amount',
            'subtotal',
            'charge_multiplier',
            'applied_unit_price',
            'setup_fee',
            'bom_sell',
            'tier_pricing_mode',
            'min_charge_applied',
            'sides',
            'page_count',
            'variant_id',
        ] as $key) {
            $this->assertArrayHasKey($key, $quote);
        }

        foreach (['cost', 'setup_cost', 'bom_cost', 'cost_delta', 'price_delta'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $quote);
        }

        $this->assertSame('5000.00', $quote['setup_fee']);
        $this->assertSame('400.00', $quote['bom_sell']);
        $this->assertSame('percent_discount', $quote['tier_pricing_mode']);
        $this->assertFalse($quote['min_charge_applied']);
        $this->assertSame(2, $quote['sides']);
        $this->assertSame(4, $quote['page_count']);
        $this->assertNull($quote['variant_id']);
        $this->assertSame('11400.00', $quote['subtotal']);
        $this->assertSame('3200.00', $quote['unit_price']);
        $this->assertSame('3200.00', $quote['applied_unit_price']);
    }

    public function test_quote_options_expose_v2_designer_fields_without_costs_and_deny_production(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $type->update(['allow_multiple' => true]);

        $product = $this->product([
            'name' => 'Designer Options V2',
            'sku' => 'OPT-V2',
            'estimated_lead_hours' => 36,
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => '0.6000',
            'min_charge_unit' => '0.5000',
            'min_charge_mode' => 'per_piece',
            'min_charge_amount' => '25000.00',
            'setup_fee' => '10000.00',
            'setup_cost' => '4000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 24,
            'pages_per_sheet' => 2,
            'cost' => '400.00',
            'price' => '1000.00',
            'uses_attributes' => true,
        ]);
        $product->attributeTypes()->sync([$type->id => ['is_required' => true]]);

        $active = $this->variant($product, [
            'name' => 'Active Variant',
            'sku' => 'ACTIVE',
            'price_delta' => '1500.00',
            'cost_delta' => '700.00',
            'is_active' => true,
        ]);
        $this->variant($product, [
            'name' => 'Inactive Variant',
            'sku' => 'INACTIVE',
            'price_delta' => '2000.00',
            'cost_delta' => '900.00',
            'is_active' => false,
        ]);
        $bomMaterial = Material::create([
            'name' => 'Options BOM',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'price' => 500,
            'cost' => 250,
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        $response = $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk();

        $row = collect($response->json('products'))->firstWhere('id', $product->id);
        $this->assertNotNull($row);

        foreach ([
            'selling_unit',
            'fixed_roll_width',
            'min_charge_unit',
            'min_charge_mode',
            'min_charge_amount',
            'setup_fee',
            'supports_double_sided',
            'double_sided_price_multiplier',
            'supports_pages',
            'default_pages',
            'pages_per_sheet',
            'sku',
            'estimated_lead_hours',
        ] as $key) {
            $this->assertArrayHasKey($key, $row);
        }

        $this->assertArrayNotHasKey('cost', $row);
        $this->assertArrayNotHasKey('setup_cost', $row);
        $this->assertArrayNotHasKey('bom_items', $row);
        $this->assertSame('25000.00', $row['min_charge_amount']);
        $this->assertSame('10000.00', $row['setup_fee']);
        $this->assertSame('0.6000', $row['fixed_roll_width']);
        $this->assertSame('1.5000', $row['double_sided_price_multiplier']);

        $this->assertCount(1, $row['variants']);
        $this->assertSame([
            'id' => $active->id,
            'name' => 'Active Variant',
            'sku' => 'ACTIVE',
            'price_delta' => '1500.00',
        ], $row['variants'][0]);
        $this->assertArrayNotHasKey('cost_delta', $row['variants'][0]);

        $productType = collect($row['attribute_types'])->firstWhere('slug', 'finishing');
        $this->assertNotNull($productType);
        $this->assertTrue($productType['allow_multiple']);
        $this->assertTrue($productType['is_required']);

        $topType = collect($response->json('attribute_types'))->firstWhere('slug', 'finishing');
        $this->assertNotNull($topType);
        $this->assertTrue($topType['allow_multiple']);

        $this->actingAs($this->production)
            ->getJson('/api/v1/quotes/options')
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function product(array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'branch_id' => $this->branchOne->id,
            'name' => 'V2 Product '.Str::random(4),
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function variant(Product $product, array $overrides = []): ProductVariant
    {
        return ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'name' => 'Variant '.Str::random(4),
            'sku' => null,
            'price_delta' => '0.00',
            'cost_delta' => '0.00',
            'material_id' => null,
            'sort_order' => 0,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function attribute(string $name, array $overrides = []): Attribute
    {
        return Attribute::create(array_merge([
            'branch_id' => $this->branchOne->id,
            'name' => $name,
            'type' => 'finishing',
            'price' => '100.00',
            'cost' => '50.00',
            'is_active' => true,
        ], $overrides));
    }
}
