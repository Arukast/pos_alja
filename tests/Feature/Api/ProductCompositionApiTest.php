<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ProductCompositionApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $designer;

    private User $manager;

    private User $cashier;

    private AttributeType $type;

    private AttributeType $finishingType;

    private AttributeType $displayType;

    private Attribute $attribute;

    private Attribute $displayAttribute;

    private ProductCategory $category;

    private Product $product;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->owner = $this->user('owner', null);
        $this->designer = $this->user('designer', $this->branch);
        $this->manager = $this->user('manager', $this->branch);
        $this->cashier = $this->user('cashier', $this->branch);

        $this->type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $this->finishingType = $this->type;
        $this->displayType = AttributeType::query()->where('slug', 'display')->firstOrFail();
        $this->attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'is_active' => true,
        ]);
        $this->displayAttribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'X-Banner Stand',
            'type' => 'display',
            'is_active' => true,
        ]);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
        ]);

        $this->product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Vinyl Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->category->id,
            'price' => '150000.00',
            'cost' => '60000.00',
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ]);
    }

    public function test_product_composition_schema_and_defaults(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Banner Tanpa Bahan',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $this->assertTrue($product->fresh()->requires_material);
        $this->assertTrue($product->fresh()->uses_attributes);
        $this->assertDatabaseCount('attribute_type_product', 0);
        $this->assertDatabaseCount('attribute_product', 0);
    }

    public function test_product_composition_relations_use_explicit_pivot_tables(): void
    {
        $this->assertSame('attribute_type_product', $this->product->attributeTypes()->getTable());
        $this->assertSame('attribute_product', $this->product->compatibleAttributes()->getTable());
        $this->assertFalse(method_exists($this->product, 'attributes'));
    }

    public function test_product_resource_serializes_flags_ids_and_name_arrays(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $attribute = $this->attribute;

        $this->product->attributeTypes()->sync([$type->id]);
        $this->product->compatibleAttributes()->sync([$attribute->id]);
        $this->product->materials()->sync([$this->material->id]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.0.requires_material', true)
            ->assertJsonPath('data.0.uses_attributes', true)
            ->assertJsonPath('data.0.attribute_type_ids.0', $type->id)
            ->assertJsonPath('data.0.attribute_types.0.name', 'Finishing')
            ->assertJsonPath('data.0.attribute_ids.0', $attribute->id)
            ->assertJsonPath('data.0.compatible_attributes.0.name', 'Glossy')
            ->assertJsonPath('data.0.compatible_attributes.0.type_name', 'Finishing');
    }

    public function test_owner_sees_product_price_and_cost(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', '150000.00')
            ->assertJsonPath('data.0.cost', '60000.00');
    }

    public function test_manager_sees_product_price_and_cost(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', '150000.00')
            ->assertJsonPath('data.0.cost', '60000.00');
    }

    public function test_cashier_sees_product_price_but_not_cost(): void
    {
        $this->actingAs($this->cashier)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', '150000.00')
            ->assertJsonMissingPath('data.0.cost');
    }

    public function test_designer_sees_product_price_but_not_cost(): void
    {
        $this->actingAs($this->designer)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.0.price', '150000.00')
            ->assertJsonMissingPath('data.0.cost');
    }

    public function test_quote_options_expose_price_without_cost_to_designer(): void
    {
        $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->assertJsonPath('products.0.price', '150000.00')
            ->assertJsonMissingPath('products.0.cost');
    }

    public function test_quote_options_include_product_composition(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $attribute = $this->attribute;

        $this->product->attributeTypes()->sync([$type->id]);
        $this->product->compatibleAttributes()->sync([$attribute->id]);

        $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->assertJsonPath('products.0.requires_material', true)
            ->assertJsonPath('products.0.uses_attributes', true)
            ->assertJsonPath('products.0.attribute_type_ids.0', $type->id)
            ->assertJsonPath('products.0.attribute_ids.0', $attribute->id)
            ->assertJsonPath('products.0.compatible_attributes.0.type_name', 'Finishing');
    }

    public function test_loaded_empty_pivots_serialize_as_empty_arrays(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonPath('data.0.attribute_type_ids', [])
            ->assertJsonPath('data.0.attribute_types', [])
            ->assertJsonPath('data.0.attribute_ids', [])
            ->assertJsonPath('data.0.compatible_attributes', []);
    }

    public function test_owner_creates_product_with_flags_and_composition(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Banner Tanpa Bahan',
                'branch_id' => $this->branch->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'requires_material' => false,
                'uses_attributes' => true,
                'material_ids' => [],
                'attribute_type_ids' => [$this->type->id],
                'attribute_ids' => [$this->attribute->id],
            ])
            ->assertCreated()
            ->assertJsonPath('product.requires_material', false)
            ->assertJsonPath('product.attribute_type_ids.0', $this->type->id)
            ->assertJsonPath('product.attribute_ids.0', $this->attribute->id);

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Product::class)
            ->where('model_id', $response->json('product.id'))
            ->firstOrFail();

        $this->assertFalse((bool) $log->payload['requires_material']);
        $this->assertTrue((bool) $log->payload['uses_attributes']);
        $this->assertSame([], $log->payload['material_ids']);
        $this->assertSame([$this->type->id], $log->payload['attribute_type_ids']);
        $this->assertSame([$this->attribute->id], $log->payload['attribute_ids']);
    }

    public function test_update_audits_before_and_after_composition(): void
    {
        $this->product->materials()->sync([$this->material->id]);
        $this->product->attributeTypes()->sync([$this->type->id]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'requires_material' => false,
                'uses_attributes' => false,
                'material_ids' => [],
                'attribute_type_ids' => [$this->displayType->id],
                'attribute_ids' => [$this->displayAttribute->id],
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Product::class)
            ->where('model_id', $this->product->id)
            ->latest()
            ->firstOrFail();

        $payload = $log->payload;

        foreach (['before', 'after'] as $side) {
            $this->assertArrayHasKey('requires_material', $payload[$side]);
            $this->assertArrayHasKey('uses_attributes', $payload[$side]);
            $this->assertArrayHasKey('material_ids', $payload[$side]);
            $this->assertArrayHasKey('attribute_type_ids', $payload[$side]);
            $this->assertArrayHasKey('attribute_ids', $payload[$side]);
        }

        $this->assertTrue((bool) $payload['before']['requires_material']);
        $this->assertSame([$this->material->id], $payload['before']['material_ids']);
        $this->assertSame([$this->type->id], $payload['before']['attribute_type_ids']);
        $this->assertSame([$this->attribute->id], $payload['before']['attribute_ids']);
        $this->assertFalse((bool) $payload['after']['requires_material']);
        $this->assertFalse((bool) $payload['after']['uses_attributes']);
        $this->assertSame([], $payload['after']['material_ids']);
        $this->assertSame([$this->displayType->id], $payload['after']['attribute_type_ids']);
        $this->assertSame([$this->displayAttribute->id], $payload['after']['attribute_ids']);
    }

    public function test_new_attribute_outside_allowed_types_is_rejected(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_type_ids' => [$this->finishingType->id],
                'attribute_ids' => [$this->displayAttribute->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids');
    }

    public function test_existing_inactive_membership_is_kept_on_update(): void
    {
        $this->product->attributeTypes()->sync([$this->type->id]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);

        $this->type->update(['is_active' => false]);
        $this->attribute->update(['is_active' => false]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_type_ids' => [$this->type->id],
                'attribute_ids' => [$this->attribute->id],
            ])
            ->assertOk()
            ->assertJsonPath('product.requires_material', true)
            ->assertJsonPath('product.uses_attributes', true);

        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $this->product->id,
            'attribute_type_id' => $this->type->id,
        ]);
        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $this->product->id,
            'attribute_id' => $this->attribute->id,
        ]);
    }

    public function test_new_inactive_type_is_rejected_on_update(): void
    {
        $inactiveType = AttributeType::create([
            'name' => 'Stempel',
            'slug' => 'stempel',
            'is_active' => false,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_type_ids' => [$inactiveType->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_type_ids');
    }

    public function test_uses_attributes_false_keeps_pivots(): void
    {
        $this->product->attributeTypes()->sync([$this->type->id]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'uses_attributes' => false,
            ])
            ->assertOk()
            ->assertJsonPath('product.uses_attributes', false)
            ->assertJsonPath('product.attribute_type_ids.0', $this->type->id)
            ->assertJsonPath('product.attribute_ids.0', $this->attribute->id);

        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $this->product->id,
            'attribute_type_id' => $this->type->id,
        ]);
        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $this->product->id,
            'attribute_id' => $this->attribute->id,
        ]);
    }

    public function test_manager_writes_product_composition_in_own_branch(): void
    {
        $payload = [
            'name' => 'Manager Product',
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'attribute_type_ids' => [$this->type->id],
            'attribute_ids' => [$this->attribute->id],
        ];

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/products', $payload)
            ->assertCreated()
            ->assertJsonPath('product.branch_id', $this->branch->id)
            ->assertJsonPath('product.attribute_type_ids.0', $this->type->id)
            ->assertJsonPath('product.attribute_ids.0', $this->attribute->id)
            ->json('product.id');

        $this->assertDatabaseHas('products', ['id' => $created, 'branch_id' => $this->branch->id]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/products/{$this->product->id}", array_merge($payload, ['name' => 'Vinyl Banner Updated']))
            ->assertOk()
            ->assertJsonPath('product.attribute_type_ids.0', $this->type->id)
            ->assertJsonPath('product.attribute_ids.0', $this->attribute->id);
    }

    public function test_restore_returns_composition(): void
    {
        $this->product->attributeTypes()->sync([$this->type->id]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/products/{$this->product->id}")
            ->assertNoContent();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$this->product->id}/restore")
            ->assertOk()
            ->assertJsonPath('product.attribute_type_ids.0', $this->type->id)
            ->assertJsonPath('product.attribute_ids.0', $this->attribute->id)
            ->assertJsonPath('product.compatible_attributes.0.type_name', 'Finishing');
    }

    public function test_cross_branch_attribute_ids_are_rejected(): void
    {
        $otherBranch = Branch::create([
            'name' => 'Branch Two',
            'code' => Str::upper(Str::random(6)),
        ]);
        $foreign = Attribute::create([
            'branch_id' => $otherBranch->id,
            'name' => 'Foreign Glossy',
            'type' => 'finishing',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Foreign Create',
                'branch_id' => $this->branch->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'attribute_type_ids' => [$this->type->id],
                'attribute_ids' => [$foreign->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_type_ids' => [$this->type->id],
                'attribute_ids' => [$foreign->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids');

        $this->assertDatabaseMissing('attribute_product', ['attribute_id' => $foreign->id]);
    }

    public function test_material_yields_are_validated_and_round_trip(): void
    {
        $extraMaterial = Material::create([
            'name' => 'Extra Material',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 100,
            'price' => 200,
        ]);

        $base = [
            'name' => 'Yield Product',
            'branch_id' => $this->branch->id,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'material_ids' => [$this->material->id],
        ];

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', $base + [
                'material_yields' => [['material_id' => $extraMaterial->id, 'yield_quantity' => 2]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('material_yields.0.material_id');

        foreach ([0, -2, 'abc', 100001] as $invalidYield) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/products', $base + [
                    'material_yields' => [['material_id' => $this->material->id, 'yield_quantity' => $invalidYield]],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('material_yields.0.yield_quantity');
        }

        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', $base + [
                'material_yields' => [['material_id' => $this->material->id, 'yield_quantity' => 2]],
            ])
            ->assertCreated()
            ->assertJsonPath('product.materials.0.yield_quantity', '2.0000')
            ->assertJsonPath('product.material_yields.0.material_id', $this->material->id)
            ->assertJsonPath('product.material_yields.0.yield_quantity', '2.0000')
            ->json('product.id');

        $this->assertDatabaseHas('material_product', [
            'product_id' => $created,
            'material_id' => $this->material->id,
            'yield_quantity' => 2,
        ]);
    }

    public function test_attribute_overrides_are_validated_and_round_trip(): void
    {
        $base = [
            'name' => 'Override Product',
            'branch_id' => $this->branch->id,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'attribute_type_ids' => [$this->type->id],
            'attribute_ids' => [$this->attribute->id],
        ];

        foreach ([
            ['values' => ['attribute_id' => $this->displayAttribute->id, 'pricing_unit' => 'per_pcs'], 'field' => 'attribute_overrides.0.attribute_id'],
            ['values' => ['attribute_id' => $this->attribute->id, 'pricing_unit' => 'per_liter'], 'field' => 'attribute_overrides.0.pricing_unit'],
            ['values' => ['attribute_id' => $this->attribute->id, 'material_usage_per_unit' => -1], 'field' => 'attribute_overrides.0.material_usage_per_unit'],
            ['values' => ['attribute_id' => $this->attribute->id, 'material_usage_per_unit' => '100000000'], 'field' => 'attribute_overrides.0.material_usage_per_unit'],
            ['values' => ['attribute_id' => $this->attribute->id, 'material_usage_per_unit' => 1000000000000], 'field' => 'attribute_overrides.0.material_usage_per_unit'],
        ] as $case) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/products', $base + ['attribute_overrides' => [$case['values']]])
                ->assertStatus(422)
                ->assertJsonValidationErrors($case['field']);
        }

        $this->attribute->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
        ]);

        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', $base + [
                'attribute_overrides' => [[
                    'attribute_id' => $this->attribute->id,
                    'pricing_unit' => 'per_pcs',
                    'material_usage_per_unit' => '0.0005',
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('product.compatible_attributes.0.pricing_unit', 'per_pcs')
            ->assertJsonPath('product.compatible_attributes.0.pricing_unit_override', 'per_pcs')
            ->assertJsonPath('product.compatible_attributes.0.material_usage_per_unit_override', '0.0005')
            ->assertJsonPath('product.attribute_overrides.0.attribute_id', $this->attribute->id)
            ->assertJsonPath('product.attribute_overrides.0.pricing_unit', 'per_pcs')
            ->assertJsonPath('product.attribute_overrides.0.material_usage_per_unit', '0.0005')
            ->json('product.id');

        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $created,
            'attribute_id' => $this->attribute->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => 0.0005,
        ]);
    }

    public function test_owner_sees_yields_and_overrides_while_designer_sees_only_effective_unit(): void
    {
        $this->product->materials()->sync([$this->material->id]);
        $this->product->materials()->updateExistingPivot($this->material->id, ['yield_quantity' => 2]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);
        $this->product->compatibleAttributes()->updateExistingPivot($this->attribute->id, [
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
        ]);
        $this->attribute->update(['pricing_unit' => 'per_m2', 'material_usage_per_unit' => '0.0200']);

        $owner = collect($this->actingAs($this->owner)->getJson('/api/v1/products')->assertOk()->json('data'))
            ->firstWhere('id', $this->product->id);

        $this->assertNotNull($owner);
        $this->assertSame('2.0000', $owner['materials'][0]['yield_quantity']);
        $this->assertSame('2.0000', $owner['material_yields'][0]['yield_quantity']);
        $this->assertCount(1, $owner['attribute_overrides']);
        $this->assertSame('per_pcs', $owner['compatible_attributes'][0]['pricing_unit']);
        $this->assertSame('per_pcs', $owner['compatible_attributes'][0]['pricing_unit_override']);
        $this->assertSame('0.0005', $owner['compatible_attributes'][0]['material_usage_per_unit_override']);
        $this->assertSame('60000.00', $owner['cost']);

        $designer = collect($this->actingAs($this->designer)->getJson('/api/v1/products')->assertOk()->json('data'))
            ->firstWhere('id', $this->product->id);

        $this->assertNotNull($designer);
        $this->assertSame('2.0000', $designer['materials'][0]['yield_quantity']);
        $this->assertSame('per_pcs', $designer['compatible_attributes'][0]['pricing_unit']);
        $this->assertArrayNotHasKey('material_yields', $designer);
        $this->assertArrayNotHasKey('attribute_overrides', $designer);
        $this->assertArrayNotHasKey('cost', $designer);
        $this->assertArrayNotHasKey('pricing_unit_override', $designer['compatible_attributes'][0]);
        $this->assertArrayNotHasKey('material_usage_per_unit_override', $designer['compatible_attributes'][0]);
    }

    public function test_copy_product_remaps_attributes_by_name_and_reports_missing_names(): void
    {
        $targetBranch = Branch::create([
            'name' => 'Branch Two',
            'code' => Str::upper(Str::random(6)),
        ]);

        $targetAttribute = Attribute::create([
            'branch_id' => $targetBranch->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'pricing_unit' => 'per_pcs',
            'is_active' => true,
        ]);

        $this->product->materials()->sync([$this->material->id]);
        $this->product->materials()->updateExistingPivot($this->material->id, ['yield_quantity' => 2]);
        $this->product->attributeTypes()->sync([$this->type->id]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);
        $this->product->compatibleAttributes()->updateExistingPivot($this->attribute->id, [
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
        ]);
        $tier = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id,
            'min_qty' => 10,
            'discount_percent' => '5.50',
        ]);

        $copy = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$this->product->id}/copy", ['branch_id' => $targetBranch->id])
            ->assertCreated()
            ->assertJsonPath('product.branch_id', $targetBranch->id)
            ->assertJsonPath('product.attribute_ids.0', $targetAttribute->id)
            ->assertJsonPath('product.materials.0.yield_quantity', '2.0000')
            ->assertJsonPath('product.material_yields.0.yield_quantity', '2.0000')
            ->assertJsonPath('product.attribute_overrides.0.attribute_id', $targetAttribute->id)
            ->assertJsonPath('product.compatible_attributes.0.pricing_unit', 'per_pcs')
            ->assertJsonPath('product.compatible_attributes.0.material_usage_per_unit_override', '0.0005')
            ->assertJsonCount(1, 'product.tiers')
            ->json('product');

        $this->assertNotSame($this->attribute->id, $copy['attribute_ids'][0]);
        $this->assertNotSame($tier->id, $copy['tiers'][0]['id']);
        $this->assertSame(10, $copy['tiers'][0]['min_qty']);
        $this->assertSame('5.50', $copy['tiers'][0]['discount_percent']);

        $missing = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Only Here',
            'type' => 'finishing',
            'is_active' => true,
        ]);
        $source = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Missing Remap Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);
        $source->compatibleAttributes()->sync([$missing->id]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy", ['branch_id' => $targetBranch->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids');

        $this->assertStringContainsString('Only Here', $response->json('errors.attribute_ids.0'));
        $this->assertDatabaseMissing('products', [
            'branch_id' => $targetBranch->id,
            'name' => 'Missing Remap Product',
        ]);
    }

    public function test_put_without_tiers_preserves_existing_tiers(): void
    {
        $tier = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id,
            'min_qty' => 10,
            'discount_percent' => '5.50',
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
            ])
            ->assertOk()
            ->assertJsonCount(1, 'product.tiers')
            ->assertJsonPath('product.tiers.0.id', $tier->id)
            ->assertJsonPath('product.tiers.0.min_qty', 10);

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $tier->id,
            'product_id' => $this->product->id,
            'min_qty' => 10,
        ]);
    }

    public function test_put_with_empty_tiers_clears_tiers(): void
    {
        $tier = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id,
            'min_qty' => 10,
            'discount_percent' => '5.50',
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'tiers' => [],
            ])
            ->assertOk()
            ->assertJsonCount(0, 'product.tiers');

        $this->assertDatabaseMissing('product_quantity_discounts', [
            'id' => $tier->id,
        ]);
    }

    public function test_material_yields_empty_resets_pivots_to_default(): void
    {
        $this->product->materials()->attach($this->material->id, ['yield_quantity' => '2.5000']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'material_ids' => [$this->material->id],
                'material_yields' => [],
            ])
            ->assertOk();

        $this->assertDatabaseHas('material_product', [
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'yield_quantity' => '1.0000',
        ]);
    }

    public function test_material_yields_without_material_ids_updates_existing_pivot(): void
    {
        $this->product->materials()->attach($this->material->id, ['yield_quantity' => '2.0000']);

        $unattached = Material::create([
            'name' => 'Unattached Vinyl',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 100,
            'price' => 200,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'material_yields' => [
                    ['material_id' => $this->material->id, 'yield_quantity' => '4.0000'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('product.materials.0.yield_quantity', '4.0000');

        $this->assertDatabaseHas('material_product', [
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'yield_quantity' => '4.0000',
        ]);
        $this->assertDatabaseMissing('material_product', [
            'product_id' => $this->product->id,
            'material_id' => $unattached->id,
        ]);
    }

    public function test_attribute_overrides_without_attribute_ids_updates_existing_pivot(): void
    {
        $this->product->attributeTypes()->sync([$this->type->id]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);

        $unattached = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Matte',
            'type' => 'finishing',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_overrides' => [[
                    'attribute_id' => $this->attribute->id,
                    'pricing_unit' => 'per_pcs',
                    'material_usage_per_unit' => '0.0005',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('product.compatible_attributes.0.pricing_unit_override', 'per_pcs')
            ->assertJsonPath('product.compatible_attributes.0.material_usage_per_unit_override', '0.0005');

        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $this->product->id,
            'attribute_id' => $this->attribute->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => 0.0005,
        ]);
        $this->assertDatabaseMissing('attribute_product', [
            'product_id' => $this->product->id,
            'attribute_id' => $unattached->id,
        ]);
    }

    public function test_narrowing_attribute_types_rejects_attached_out_of_type_attribute(): void
    {
        $this->product->attributeTypes()->sync([$this->type->id]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);

        $response = $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_type_ids' => [$this->displayType->id],
                'attribute_ids' => [$this->attribute->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids');

        $this->assertContains(
            'Atribut harus berada dalam tipe yang diizinkan.',
            $response->json('errors.attribute_ids'),
        );
        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $this->product->id,
            'attribute_id' => $this->attribute->id,
        ]);
        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $this->product->id,
            'attribute_type_id' => $this->type->id,
        ]);
    }

    public function test_narrowing_attribute_types_without_attribute_ids_rejects_attached_out_of_type_attribute(): void
    {
        $this->product->attributeTypes()->sync([$this->type->id]);
        $this->product->compatibleAttributes()->sync([$this->attribute->id]);

        $response = $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_type_ids' => [$this->displayType->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids');

        $this->assertContains(
            'Atribut harus berada dalam tipe yang diizinkan.',
            $response->json('errors.attribute_ids'),
        );
        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $this->product->id,
            'attribute_id' => $this->attribute->id,
        ]);
        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $this->product->id,
            'attribute_type_id' => $this->type->id,
        ]);
        $this->assertDatabaseMissing('attribute_type_product', [
            'product_id' => $this->product->id,
            'attribute_type_id' => $this->displayType->id,
        ]);
    }
}
