<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Modules\Catalog\Support\ProductComposition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductCompositionTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_writes_override_and_yield_pivots_and_accessors(): void
    {
        $branch = Branch::create(['name' => 'Pricing Branch']);
        $category = ProductCategory::create(['name' => 'Composition Category']);
        $product = Product::forceCreate([
            'branch_id' => $branch->id,
            'name' => 'Composed Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);
        $material = Material::create([
            'name' => 'Composition Material',
            'product_category_id' => $category->id,
            'price' => 100,
            'cost' => 50,
        ]);
        $attribute = Attribute::create([
            'branch_id' => $branch->id,
            'name' => 'Laminating Glossy',
            'type' => 'finishing',
            'price' => 10,
            'cost' => 5,
            'is_active' => true,
        ]);

        (new ProductComposition)->sync($product, [
            'material_ids' => [$material->id],
            'attribute_ids' => [$attribute->id],
            'attribute_overrides' => [[
                'attribute_id' => $attribute->id,
                'pricing_unit' => 'per_pcs',
                'material_usage_per_unit' => '0.0005',
            ]],
            'material_yields' => [[
                'material_id' => $material->id,
                'yield_quantity' => '2.0000',
            ]],
        ]);

        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $product->id,
            'attribute_id' => $attribute->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
        ]);
        $this->assertDatabaseHas('material_product', [
            'product_id' => $product->id,
            'material_id' => $material->id,
            'yield_quantity' => '2.0000',
        ]);

        $fresh = $product->fresh();
        $this->assertSame([[
            'attribute_id' => $attribute->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
        ]], $fresh->attribute_overrides);
        $this->assertSame([[
            'material_id' => $material->id,
            'yield_quantity' => '2.0000',
        ]], $fresh->material_yields);
    }

    public function test_validate_rejects_an_attribute_from_another_branch(): void
    {
        $target = Branch::create(['name' => 'Target Branch']);
        $source = Branch::create(['name' => 'Source Branch']);
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $category = ProductCategory::create(['name' => 'Branch Category']);
        $product = Product::forceCreate([
            'branch_id' => $target->id,
            'name' => 'Target Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);
        $attribute = Attribute::create([
            'branch_id' => $source->id,
            'name' => 'Foreign Glossy',
            'type' => $type->slug,
            'is_active' => true,
        ]);

        try {
            (new ProductComposition)->validate([
                'attribute_type_ids' => [$type->id],
                'attribute_ids' => [$attribute->id],
                'branch_id' => $target->id,
            ], $product);
            $this->fail('A foreign-branch attribute must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('attribute_ids', $exception->errors());
        }
    }

    public function test_sync_rejects_a_non_positive_yield(): void
    {
        $branch = Branch::create(['name' => 'Yield Branch']);
        $category = ProductCategory::create(['name' => 'Yield Category']);
        $product = Product::forceCreate([
            'branch_id' => $branch->id,
            'name' => 'Yield Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);
        $material = Material::create([
            'name' => 'Yield Material',
            'product_category_id' => $category->id,
        ]);

        try {
            (new ProductComposition)->sync($product, [
                'material_ids' => [$material->id],
                'material_yields' => [[
                    'material_id' => $material->id,
                    'yield_quantity' => '0',
                ]],
            ]);
            $this->fail('A zero yield must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('material_yields', $exception->errors());
        }
    }

    public function test_compatible_attributes_exclude_the_other_branch(): void
    {
        $target = Branch::create(['name' => 'Visible Branch']);
        $other = Branch::create(['name' => 'Hidden Branch']);
        $category = ProductCategory::create(['name' => 'Visible Category']);
        $product = Product::forceCreate([
            'branch_id' => $target->id,
            'name' => 'Visible Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);
        $local = Attribute::create([
            'branch_id' => $target->id,
            'name' => 'Local Cut',
            'type' => 'cut',
        ]);
        $foreign = Attribute::create([
            'branch_id' => $other->id,
            'name' => 'Foreign Cut',
            'type' => 'cut',
        ]);

        $product->compatibleAttributes()->sync([$local->id, $foreign->id]);

        $this->assertSame([$local->id], $product->compatibleAttributes()->pluck('attributes.id')->all());
    }

    public function test_sync_clears_overrides_removed_by_a_later_save(): void
    {
        $branch = Branch::create(['name' => 'Override Branch']);
        $category = ProductCategory::create(['name' => 'Override Category']);
        $product = Product::forceCreate([
            'branch_id' => $branch->id,
            'name' => 'Override Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);
        $material = Material::create([
            'name' => 'Override Material',
            'product_category_id' => $category->id,
        ]);
        $attribute = Attribute::create([
            'branch_id' => $branch->id,
            'name' => 'Cut B',
            'type' => 'cut',
            'is_active' => true,
        ]);

        $composition = new ProductComposition;
        $composition->sync($product, [
            'material_ids' => [$material->id],
            'attribute_ids' => [$attribute->id],
            'attribute_overrides' => [[
                'attribute_id' => $attribute->id,
                'pricing_unit' => 'per_pcs',
                'material_usage_per_unit' => '0.0200',
            ]],
            'material_yields' => [[
                'material_id' => $material->id,
                'yield_quantity' => '2.0000',
            ]],
        ]);
        $composition->sync($product, [
            'attribute_ids' => [$attribute->id],
            'attribute_overrides' => [],
        ]);

        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $product->id,
            'attribute_id' => $attribute->id,
            'pricing_unit' => null,
            'material_usage_per_unit' => null,
        ]);
        $this->assertSame([], $product->fresh()->attribute_overrides);
    }
}
