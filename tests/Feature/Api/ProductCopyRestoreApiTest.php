<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ProductCopyRestoreApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $owner;

    private User $manager;

    private ProductCategory $category;

    private Material $material;

    private AttributeType $finishingType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Branch One');
        $this->otherBranch = $this->branch('Branch Two');
        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branch);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $this->finishingType = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
    }

    public function test_restore_collision_with_active_name_returns_422(): void
    {
        $product = $this->createProduct('Vinyl Banner', $this->branch);
        $product->delete();

        $this->createProduct('Vinyl Banner', $this->branch);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/restore")
            ->assertStatus(422)
            ->assertJsonValidationErrors('name')
            ->assertJsonPath('errors.name.0', 'Produk dengan nama ini sudah ada di cabang.');

        $this->assertSoftDeleted('products', ['id' => $product->id]);
    }

    public function test_restore_returns_populated_tiers(): void
    {
        $product = $this->createProduct('Tiered Product', $this->branch);
        ProductQuantityDiscount::query()->create([
            'product_id' => $product->id,
            'min_qty' => 10,
            'discount_percent' => '5.50',
        ]);

        $product->delete();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/restore")
            ->assertOk()
            ->assertJsonCount(1, 'product.tiers')
            ->assertJsonPath('product.tiers.0.min_qty', 10)
            ->assertJsonPath('product.tiers.0.discount_percent', '5.50');
    }

    public function test_copy_requires_matching_attribute_type(): void
    {
        $sourceAttribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'is_active' => true,
        ]);
        $product = $this->createProduct('Typed Attribute Product', $this->branch);
        $product->compatibleAttributes()->sync([$sourceAttribute->id]);

        Attribute::create([
            'branch_id' => $this->otherBranch->id,
            'name' => 'Glossy',
            'type' => 'display',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/copy", [
                'branch_id' => $this->otherBranch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids')
            ->assertJsonPath(
                'errors.attribute_ids.0',
                'Atribut tidak ditemukan atau tidak aktif di cabang tujuan: Glossy.',
            );

        $this->assertDatabaseMissing('products', [
            'branch_id' => $this->otherBranch->id,
            'name' => 'Typed Attribute Product',
        ]);
    }

    public function test_copy_rejects_inactive_target_attribute(): void
    {
        $sourceAttribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Matte',
            'type' => 'finishing',
            'is_active' => true,
        ]);
        $product = $this->createProduct('Inactive Target Product', $this->branch);
        $product->compatibleAttributes()->sync([$sourceAttribute->id]);

        Attribute::create([
            'branch_id' => $this->otherBranch->id,
            'name' => 'Matte',
            'type' => 'finishing',
            'is_active' => false,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/copy", [
                'branch_id' => $this->otherBranch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids')
            ->assertJsonPath(
                'errors.attribute_ids.0',
                'Atribut tidak ditemukan atau tidak aktif di cabang tujuan: Matte.',
            );

        $this->assertDatabaseMissing('products', [
            'branch_id' => $this->otherBranch->id,
            'name' => 'Inactive Target Product',
        ]);
    }

    public function test_copy_preserves_yields_and_overrides_with_remapped_ids(): void
    {
        $sourceAttribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'is_active' => true,
        ]);
        $targetAttribute = Attribute::create([
            'branch_id' => $this->otherBranch->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'is_active' => true,
        ]);

        $product = $this->createProduct('Equipped Product', $this->branch);
        $product->attributeTypes()->sync([$this->finishingType->id]);
        $product->compatibleAttributes()->sync([$sourceAttribute->id]);
        $product->compatibleAttributes()->updateExistingPivot($sourceAttribute->id, [
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
        ]);
        $product->materials()->sync([$this->material->id]);
        $product->materials()->updateExistingPivot($this->material->id, [
            'yield_quantity' => '2.5000',
        ]);

        $copy = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/copy", [
                'branch_id' => $this->otherBranch->id,
            ])
            ->assertCreated()
            ->assertJsonPath('product.attribute_ids.0', $targetAttribute->id)
            ->assertJsonPath('product.material_ids.0', $this->material->id)
            ->assertJsonPath('product.material_yields.0.material_id', $this->material->id)
            ->assertJsonPath('product.material_yields.0.yield_quantity', '2.5000')
            ->assertJsonPath('product.attribute_overrides.0.attribute_id', $targetAttribute->id)
            ->assertJsonPath('product.attribute_overrides.0.pricing_unit', 'per_pcs')
            ->assertJsonPath('product.attribute_overrides.0.material_usage_per_unit', '0.0005')
            ->json('product');

        $this->assertSame([[
            'material_id' => $this->material->id,
            'yield_quantity' => '2.5000',
        ]], $copy['material_yields']);
    }

    public function test_copy_does_not_create_target_branch_stock(): void
    {
        MaterialBranchStock::query()->create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 5,
            'min_stock' => 1,
        ]);

        $product = $this->createProduct('Stockless Copy Product', $this->branch);
        $product->materials()->sync([$this->material->id]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/copy", [
                'branch_id' => $this->otherBranch->id,
            ])
            ->assertCreated()
            ->assertJsonPath('product.material_ids.0', $this->material->id);

        $this->assertDatabaseCount('material_branch_stock', 1);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->otherBranch->id,
        ]);
    }

    public function test_copy_rejects_soft_deleted_branch(): void
    {
        $deletedBranch = $this->branch('Deleted Branch');
        $deletedBranch->delete();

        $product = $this->createProduct('Soft Deleted Target Product', $this->branch);
        $attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/copy", [
                'branch_id' => $deletedBranch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/attributes/{$attribute->id}/copy", [
                'branch_id' => $deletedBranch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->material->id}/copy", [
                'branch_id' => $deletedBranch->id,
                'source_branch_id' => $this->branch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->material->id}/copy", [
                'branch_id' => $this->otherBranch->id,
                'source_branch_id' => $deletedBranch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('source_branch_id');

        $this->assertDatabaseCount('material_branch_stock', 0);
    }

    public function test_product_copy_requires_owner(): void
    {
        $product = $this->createProduct('Guarded Copy Product', $this->branch);

        $this->postJson("/api/v1/products/{$product->id}/copy", [
            'branch_id' => $this->otherBranch->id,
        ])->assertUnauthorized();

        $this->postJson("/api/v1/products/{$product->id}/restore")->assertUnauthorized();

        foreach ([
            $this->manager,
            $this->user('manager', null),
            $this->user('cashier', $this->branch),
            $this->user('designer', $this->branch),
            $this->user('production', $this->branch),
        ] as $actor) {
            $this->actingAs($actor)
                ->postJson("/api/v1/products/{$product->id}/copy", [
                    'branch_id' => $this->otherBranch->id,
                ])
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->postJson("/api/v1/products/{$product->id}/restore")
            ->assertForbidden();
    }

    public function test_copy_carries_v2_metadata_bom_variants_requirements_and_tier_fields(): void
    {
        $displayType = AttributeType::query()->where('slug', 'display')->firstOrFail();
        $secondMaterial = Material::create([
            'name' => 'Ink Bottle',
            'product_category_id' => $this->category->id,
            'type' => 'pcs',
            'unit' => 'pcs',
            'cost' => 500,
            'price' => 1000,
        ]);

        $product = $this->createProduct('V2 Single Copy Source', $this->branch, [
            'sku' => 'SINGLE-V2-SKU',
            'selling_unit' => 'meter_lari',
            'price' => '175000.00',
            'cost' => '70000.00',
            'requires_material' => true,
            'requires_design' => false,
            'uses_attributes' => true,
            'estimated_lead_hours' => 24,
            'fixed_roll_width' => '0.6000',
            'min_charge_unit' => '0.5000',
            'min_charge_mode' => 'per_piece',
            'min_charge_amount' => '30000.00',
            'setup_fee' => '12000.00',
            'setup_cost' => '4000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.7500',
            'supports_pages' => true,
            'default_pages' => 24,
            'pages_per_sheet' => 3,
        ]);

        $product->materials()->sync([$this->material->id]);
        $product->materials()->updateExistingPivot($this->material->id, [
            'yield_quantity' => '3.0000',
        ]);
        $product->attributeTypes()->sync([
            $this->finishingType->id => ['is_required' => true],
            $displayType->id => ['is_required' => false],
        ]);

        $sourceBom = ProductBomItem::query()->create([
            'product_id' => $product->id,
            'material_id' => $secondMaterial->id,
            'usage_per_unit' => '0.5000',
            'usage_basis' => 'per_page',
            'include_price' => true,
        ]);

        $activeVariant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'name' => 'XL',
            'sku' => 'VAR-XL',
            'price_delta' => '4000.00',
            'cost_delta' => '1500.00',
            'material_id' => $secondMaterial->id,
            'sort_order' => 2,
            'is_active' => true,
        ]);
        $inactiveVariant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'name' => 'Retired',
            'sku' => null,
            'price_delta' => '-1000.00',
            'cost_delta' => '-300.00',
            'material_id' => null,
            'sort_order' => 1,
            'is_active' => false,
        ]);

        $percentTier = ProductQuantityDiscount::query()->create([
            'product_id' => $product->id,
            'min_qty' => 10,
            'discount_percent' => '7.50',
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'percent_discount',
            'unit_price' => null,
        ]);
        $fixedTier = ProductQuantityDiscount::query()->create([
            'product_id' => $product->id,
            'min_qty' => 50,
            'discount_percent' => '0.00',
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '4000.00',
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$product->id}/copy", [
                'branch_id' => $this->otherBranch->id,
            ]);

        $response->assertCreated()
            ->assertJsonPath('product.branch_id', $this->otherBranch->id)
            ->assertJsonPath('product.sku', 'SINGLE-V2-SKU')
            ->assertJsonPath('product.selling_unit', 'meter_lari')
            ->assertJsonPath('product.price', '175000.00')
            ->assertJsonPath('product.cost', '70000.00')
            ->assertJsonPath('product.requires_material', true)
            ->assertJsonPath('product.requires_design', false)
            ->assertJsonPath('product.uses_attributes', true)
            ->assertJsonPath('product.estimated_lead_hours', 24)
            ->assertJsonPath('product.fixed_roll_width', '0.6000')
            ->assertJsonPath('product.min_charge_unit', '0.5000')
            ->assertJsonPath('product.min_charge_mode', 'per_piece')
            ->assertJsonPath('product.min_charge_amount', '30000.00')
            ->assertJsonPath('product.setup_fee', '12000.00')
            ->assertJsonPath('product.setup_cost', '4000.00')
            ->assertJsonPath('product.supports_double_sided', true)
            ->assertJsonPath('product.double_sided_price_multiplier', '1.7500')
            ->assertJsonPath('product.supports_pages', true)
            ->assertJsonPath('product.default_pages', 24)
            ->assertJsonPath('product.pages_per_sheet', 3)
            ->assertJsonPath('product.material_ids.0', $this->material->id)
            ->assertJsonPath('product.material_yields.0.material_id', $this->material->id)
            ->assertJsonPath('product.material_yields.0.yield_quantity', '3.0000');

        $copied = $response->json('product');
        $this->assertIsArray($copied);
        $this->assertCount(1, $copied['bom_items']);
        $this->assertNotSame($sourceBom->id, $copied['bom_items'][0]['id']);
        $this->assertSame($secondMaterial->id, $copied['bom_items'][0]['material_id']);
        $this->assertSame('0.5000', $copied['bom_items'][0]['usage_per_unit']);
        $this->assertSame('per_page', $copied['bom_items'][0]['usage_basis']);
        $this->assertTrue($copied['bom_items'][0]['include_price']);

        $types = collect($copied['attribute_types'])->keyBy('id');
        $this->assertTrue($types[$this->finishingType->id]['is_required']);
        $this->assertFalse($types[$displayType->id]['is_required']);
        $this->assertSame([$this->finishingType->id], array_values($copied['required_attribute_type_ids']));

        $variants = collect($copied['variants'])->keyBy('name');
        $this->assertCount(2, $variants);
        $this->assertNotSame($activeVariant->id, $variants['XL']['id']);
        $this->assertNotSame($inactiveVariant->id, $variants['Retired']['id']);
        $this->assertSame('VAR-XL', $variants['XL']['sku']);
        $this->assertSame('4000.00', $variants['XL']['price_delta']);
        $this->assertSame('1500.00', $variants['XL']['cost_delta']);
        $this->assertSame($secondMaterial->id, $variants['XL']['material_id']);
        $this->assertSame(2, $variants['XL']['sort_order']);
        $this->assertTrue($variants['XL']['is_active']);
        $this->assertNull($variants['Retired']['sku']);
        $this->assertSame('-1000.00', $variants['Retired']['price_delta']);
        $this->assertSame('-300.00', $variants['Retired']['cost_delta']);
        $this->assertNull($variants['Retired']['material_id']);
        $this->assertSame(1, $variants['Retired']['sort_order']);
        $this->assertFalse($variants['Retired']['is_active']);

        $tiers = collect($copied['tiers'])->keyBy('min_qty');
        $this->assertCount(2, $tiers);
        $this->assertSame('7.50', $tiers[10]['discount_percent']);
        $this->assertSame('charge_units', $tiers[10]['tier_basis']);
        $this->assertSame('percent_discount', $tiers[10]['pricing_mode']);
        $this->assertNull($tiers[10]['unit_price']);
        $this->assertSame('0.00', $tiers[50]['discount_percent']);
        $this->assertSame('charge_units', $tiers[50]['tier_basis']);
        $this->assertSame('fixed_unit_price', $tiers[50]['pricing_mode']);
        $this->assertSame('4000.00', $tiers[50]['unit_price']);
        $this->assertNotSame($percentTier->id, $tiers[10]['id']);
        $this->assertNotSame($fixedTier->id, $tiers[50]['id']);

        $log = ActivityLog::query()->where('model_type', Product::class)->sole();
        $this->assertSame('CREATE', $log->action);
        $this->assertSame($this->otherBranch->id, $log->branch_id);
        $this->assertSame('Menyalin produk: V2 Single Copy Source', $log->description);
        $this->assertSame($product->id, $log->payload['source_id']);
        $this->assertSame($this->otherBranch->id, $log->payload['after']['branch_id']);
    }

    public function test_copy_nulls_sku_only_when_target_branch_non_deleted_product_uses_it(): void
    {
        $this->createProduct('Existing SKU Holder', $this->otherBranch, [
            'sku' => 'COLLIDE-SKU',
        ]);

        $collidingSource = $this->createProduct('SKU Collision Copy', $this->branch, [
            'sku' => 'COLLIDE-SKU',
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$collidingSource->id}/copy", [
                'branch_id' => $this->otherBranch->id,
            ])
            ->assertCreated()
            ->assertJsonPath('product.sku', null);

        $this->assertDatabaseHas('products', [
            'branch_id' => $this->otherBranch->id,
            'name' => 'SKU Collision Copy',
            'sku' => null,
        ]);

        $deletedHolder = $this->createProduct('Deleted SKU Holder', $this->otherBranch, [
            'sku' => 'SOFT-ONLY-SKU',
        ]);
        $deletedHolder->delete();

        $softOnlySource = $this->createProduct('Soft Deleted SKU Copy', $this->branch, [
            'sku' => 'SOFT-ONLY-SKU',
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$softOnlySource->id}/copy", [
                'branch_id' => $this->otherBranch->id,
            ])
            ->assertCreated()
            ->assertJsonPath('product.sku', 'SOFT-ONLY-SKU');

        $this->assertDatabaseHas('products', [
            'branch_id' => $this->otherBranch->id,
            'name' => 'Soft Deleted SKU Copy',
            'sku' => 'SOFT-ONLY-SKU',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(string $name, Branch $branch, array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'branch_id' => $branch->id,
            'name' => $name,
            'selling_unit' => 'm2',
            'product_category_id' => $this->category->id,
            'price' => '150000.00',
            'cost' => '60000.00',
        ], $overrides));
    }
}
