<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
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

    private function createProduct(string $name, Branch $branch): Product
    {
        return Product::forceCreate([
            'branch_id' => $branch->id,
            'name' => $name,
            'selling_unit' => 'm2',
            'product_category_id' => $this->category->id,
            'price' => '150000.00',
            'cost' => '60000.00',
        ]);
    }
}
