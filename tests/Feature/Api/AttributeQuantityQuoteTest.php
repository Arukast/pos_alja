<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\QuotePricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttributeQuantityQuoteTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $designer;

    private Product $product;

    private Material $mainMaterial;

    private Attribute $attribute;

    private Material $linkedMaterial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'Attribute Quantity Branch',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->designer = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $this->branch->id,
        ]);

        $category = ProductCategory::create(['name' => 'Attribute Quantity Category']);

        $this->product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Quantity Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
            'price' => '1000.00',
            'cost' => '500.00',
        ]);

        $this->mainMaterial = Material::create([
            'name' => 'Main Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'price' => 2000,
            'cost' => 1000,
        ]);

        $this->product->materials()->sync([$this->mainMaterial->id]);

        MaterialBranchStock::create([
            'material_id' => $this->mainMaterial->id,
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

        $this->linkedMaterial = Material::create([
            'name' => 'Lamination Film',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'price' => 99000,
            'cost' => 88000,
        ]);
    }

    public function test_count_scales_price_and_cost_only(): void
    {
        $quantities = [$this->attribute->id => 3];

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload(['attribute_quantities' => $quantities]))
            ->assertOk()
            // 1000 product + 2000 material + 3 x 1500 attribute = 7500.
            ->assertJsonPath('quote.unit_price', '7500.00')
            ->assertJsonPath('quote.subtotal', '7500.00')
            ->assertJsonPath('quote.area', 0)
            ->assertJsonPath('quote.quantity', 1)
            ->assertJsonMissingPath('quote.unit_cost')
            ->assertJsonMissingPath('quote.cost')
            ->assertJsonMissingPath('quote.profit');

        $result = $this->serviceCalculate(['attribute_quantities' => $quantities]);

        // 500 product + 1000 material + 3 x 700 attribute = 3600.
        $this->assertSame('3600.00', $result['unit_cost']);
        $this->assertSame('3600.00', $result['cost']);
        $this->assertSame(1.0, $result['quantity']);
    }

    public function test_linked_material_price_and_cost_scale_with_count(): void
    {
        $this->attribute->update(['material_id' => $this->linkedMaterial->id]);

        $quantities = [$this->attribute->id => 2];

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload(['attribute_quantities' => $quantities]))
            ->assertOk()
            // 1000 + 2000 + (1500 + 99000) x 2.
            ->assertJsonPath('quote.unit_price', '204000.00')
            ->assertJsonPath('quote.subtotal', '204000.00');

        $result = $this->serviceCalculate(['attribute_quantities' => $quantities]);

        // 500 + 1000 + (700 + 88000) x 2.
        $this->assertSame('178900.00', $result['unit_cost']);
        $this->assertSame('178900.00', $result['cost']);
    }

    public function test_zero_attribute_price_still_charges_linked_material(): void
    {
        $this->attribute->update([
            'material_id' => $this->linkedMaterial->id,
            'price' => 0,
            'cost' => 0,
        ]);

        $quantities = [$this->attribute->id => 2];

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload(['attribute_quantities' => $quantities]))
            ->assertOk()
            // 1000 + 2000 + (0 + 99000) x 2.
            ->assertJsonPath('quote.unit_price', '201000.00')
            ->assertJsonPath('quote.subtotal', '201000.00');

        $result = $this->serviceCalculate(['attribute_quantities' => $quantities]);

        // 500 + 1000 + (0 + 88000) x 2.
        $this->assertSame('177500.00', $result['unit_cost']);
        $this->assertSame('177500.00', $result['cost']);
    }

    public function test_linked_material_follows_quantity_and_area_multiplier(): void
    {
        $this->product->update(['selling_unit' => 'm2']);
        $this->attribute->update(['material_id' => $this->linkedMaterial->id]);

        $quantities = [$this->attribute->id => 2];

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload([
                'attribute_quantities' => $quantities,
                'quantity' => 2,
                'width' => 2,
                'length' => 3,
            ]))
            ->assertOk()
            ->assertJsonPath('quote.unit_price', '204000.00')
            ->assertJsonPath('quote.area', 6)
            ->assertJsonPath('quote.quantity', 2)
            // 204000 x 2 x (2 x 3).
            ->assertJsonPath('quote.subtotal', '2448000.00');

        $result = $this->serviceCalculate([
            'attribute_quantities' => $quantities,
            'quantity' => 2,
            'width' => 2,
            'length' => 3,
        ]);

        // 178900 x 2 x 6.
        $this->assertSame('2146800.00', $result['cost']);
    }

    public function test_soft_deleted_linked_material_is_not_charged(): void
    {
        $this->attribute->update(['material_id' => $this->linkedMaterial->id]);
        $this->linkedMaterial->delete();

        $quantities = [$this->attribute->id => 2];

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload(['attribute_quantities' => $quantities]))
            ->assertOk()
            ->assertJsonPath('quote.unit_price', '6000.00')
            ->assertJsonPath('quote.subtotal', '6000.00');

        $result = $this->serviceCalculate(['attribute_quantities' => $quantities]);

        $this->assertSame('2900.00', $result['unit_cost']);
        $this->assertSame('2900.00', $result['cost']);
    }

    public function test_missing_count_defaults_to_one(): void
    {
        $legacy = $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload())
            ->assertOk()
            ->assertJsonPath('quote.unit_price', '4500.00')
            ->assertJsonPath('quote.subtotal', '4500.00');

        $explicit = $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload([
                'attribute_quantities' => [$this->attribute->id => 1],
            ]))
            ->assertOk()
            ->assertJsonPath('quote.unit_price', '4500.00')
            ->assertJsonPath('quote.subtotal', '4500.00');

        $this->assertSame($legacy->json('quote'), $explicit->json('quote'));

        $this->assertSame('2200.00', $this->serviceCalculate()['unit_cost']);
    }

    public function test_designer_sees_material_id_but_no_cost(): void
    {
        $this->attribute->update(['material_id' => $this->linkedMaterial->id]);

        $attribute = collect(
            $this->actingAs($this->designer)
                ->getJson('/api/v1/quotes/options')
                ->assertOk()
                ->json('attributes')
        )->firstWhere('id', $this->attribute->id);

        $this->assertNotNull($attribute);
        $this->assertSame($this->linkedMaterial->id, $attribute['material_id']);
        $this->assertSame('1500.00', $attribute['price']);
        $this->assertArrayNotHasKey('cost', $attribute);
        $this->assertArrayNotHasKey('material_cost', $attribute);

        $quote = $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload([
                'attribute_quantities' => [$this->attribute->id => 2],
            ]))
            ->assertOk()
            ->json('quote');

        $this->assertArrayNotHasKey('unit_cost', $quote);
        $this->assertArrayNotHasKey('cost', $quote);
        $this->assertArrayNotHasKey('profit', $quote);
    }

    public function test_numeric_string_count_returns_422(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload([
                'attribute_quantities' => [$this->attribute->id => '3'],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attribute_quantities.'.$this->attribute->id);
    }

    public function test_out_of_range_and_non_integer_counts_return_422(): void
    {
        foreach ([0, 1001, -1, 1.5, 'abc', ' 3', true] as $invalid) {
            $this->actingAs($this->designer)
                ->postJson('/api/v1/quotes', $this->payload([
                    'attribute_quantities' => [$this->attribute->id => $invalid],
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('attribute_quantities.'.$this->attribute->id);
        }
    }

    public function test_unselected_and_non_uuid_count_keys_return_422(): void
    {
        foreach ([(string) Str::uuid(), 'not-a-uuid'] as $invalidKey) {
            $this->actingAs($this->designer)
                ->postJson('/api/v1/quotes', $this->payload([
                    'attribute_quantities' => [$invalidKey => 2],
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('attribute_quantities');
        }
    }

    public function test_uppercase_count_key_scales_the_selected_attribute(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $this->payload([
                'attribute_quantities' => [strtoupper($this->attribute->id) => 2],
            ]))
            ->assertOk()
            ->assertJsonPath('quote.unit_price', '6000.00');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'product_id' => $this->product->id,
            'material_id' => $this->mainMaterial->id,
            'selected_attributes' => [$this->attribute->id],
            'quantity' => 1,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function serviceCalculate(array $overrides = []): array
    {
        return app(QuotePricingService::class)->calculate(array_merge([
            'width' => 0,
            'length' => 0,
            'customer_type' => 'Reguler',
            'branch_id' => $this->branch->id,
        ], $this->payload($overrides)));
    }
}
