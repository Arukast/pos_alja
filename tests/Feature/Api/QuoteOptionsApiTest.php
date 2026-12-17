<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class QuoteOptionsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_designer_only_sees_products_from_their_branch(): void
    {
        $branchOne = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);
        $branchTwo = Branch::create([
            'name' => 'Branch Two',
            'code' => Str::upper(Str::random(6)),
        ]);

        $designer = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $branchOne->id,
        ]);

        $category = ProductCategory::create(['name' => 'Banners']);

        $own = Product::forceCreate([
            'branch_id' => $branchOne->id,
            'name' => 'Own Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);
        $other = Product::forceCreate([
            'branch_id' => $branchTwo->id,
            'name' => 'Other Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);

        $ids = collect(
            $this->actingAs($designer)
                ->getJson('/api/v1/quotes/options')
                ->assertOk()
                ->json('products')
        )->pluck('id')->all();

        $this->assertContains($own->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_quote_options_expose_the_actor_branch_priority_surcharges(): void
    {
        $branchOne = Branch::create([
            'name' => 'Surcharge One',
            'code' => Str::upper(Str::random(6)),
            'priority_high_fee_type' => 'percent',
            'priority_high_fee_value' => 10,
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);
        $branchTwo = Branch::create([
            'name' => 'Surcharge Two',
            'code' => Str::upper(Str::random(6)),
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 5000,
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 20,
        ]);

        $designer = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $branchOne->id,
        ]);
        $otherDesigner = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $branchTwo->id,
        ]);

        $this->actingAs($designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->assertJsonPath('priority_surcharges.high.type', 'percent')
            ->assertJsonPath('priority_surcharges.high.value', '10.00')
            ->assertJsonPath('priority_surcharges.urgent.type', 'flat')
            ->assertJsonPath('priority_surcharges.urgent.value', '25000.00');

        $this->actingAs($otherDesigner)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->assertJsonPath('priority_surcharges.high.type', 'flat')
            ->assertJsonPath('priority_surcharges.high.value', '5000.00')
            ->assertJsonPath('priority_surcharges.urgent.type', 'percent')
            ->assertJsonPath('priority_surcharges.urgent.value', '20.00');
    }

    public function test_quote_options_attributes_are_branch_scoped_and_expose_pricing_unit(): void
    {
        $branchOne = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);
        $branchTwo = Branch::create([
            'name' => 'Branch Two',
            'code' => Str::upper(Str::random(6)),
        ]);

        $designer = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $branchOne->id,
        ]);

        $own = Attribute::create([
            'branch_id' => $branchOne->id,
            'name' => 'Own Laminate',
            'type' => 'finishing',
            'price' => 1000,
            'cost' => 500,
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
            'is_active' => true,
        ]);
        $foreign = Attribute::create([
            'branch_id' => $branchTwo->id,
            'name' => 'Foreign Laminate',
            'type' => 'finishing',
            'price' => 1000,
            'cost' => 500,
            'is_active' => true,
        ]);

        $rows = collect($this->actingAs($designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->json('attributes'));
        $ids = $rows->pluck('id')->all();

        $this->assertContains($own->id, $ids);
        $this->assertNotContains($foreign->id, $ids);
        $this->assertSame('per_m2', $rows->firstWhere('id', $own->id)['pricing_unit']);
        $this->assertArrayNotHasKey('material_usage_per_unit', $rows->firstWhere('id', $own->id));
    }

    public function test_quote_options_returns_all_categories_and_attribute_types_beyond_one_page(): void
    {
        $branch = Branch::create([
            'name' => 'Options Branch',
            'code' => Str::upper(Str::random(6)),
        ]);

        $designer = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $branch->id,
        ]);

        $categoryIds = [];
        $inactiveCategory = null;

        for ($index = 1; $index <= 25; $index++) {
            $isActive = $index !== 25;
            $category = ProductCategory::create([
                'name' => sprintf('Quote Category %02d', $index),
                'calculation_archetype' => 'per_piece',
                'is_active' => $isActive,
            ]);

            if ($isActive) {
                $categoryIds[] = $category->id;
            } else {
                $inactiveCategory = $category;
            }
        }

        $typeSlugs = [];

        for ($index = 1; $index <= 25; $index++) {
            $slug = sprintf('quote-type-%02d', $index);
            AttributeType::create([
                'name' => sprintf('Quote Type %02d', $index),
                'slug' => $slug,
                'sort_order' => 100 + $index,
                'is_active' => true,
            ]);
            $typeSlugs[] = $slug;
        }

        $response = $this->actingAs($designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk();

        // Shape unchanged: flat lists under their keys, no paginated envelope.
        $this->assertArrayNotHasKey('meta', $response->json());
        $this->assertArrayNotHasKey('links', $response->json());
        $this->assertArrayNotHasKey('data', $response->json());

        $categories = $response->json('categories');
        $this->assertIsArray($categories);
        $this->assertGreaterThan(20, count($categories));

        foreach ($categoryIds as $id) {
            $this->assertContains($id, collect($categories)->pluck('id')->all());
        }

        if ($inactiveCategory instanceof ProductCategory) {
            $this->assertNotContains($inactiveCategory->id, collect($categories)->pluck('id')->all());
        }

        $attributeTypes = $response->json('attribute_types');
        $this->assertIsArray($attributeTypes);
        $this->assertGreaterThan(20, count($attributeTypes));

        foreach ($typeSlugs as $slug) {
            $this->assertContains($slug, collect($attributeTypes)->pluck('slug')->all());
        }

        // Rows remain flat resource rows, not envelopes.
        $this->assertArrayHasKey('slug', $attributeTypes[0]);
        $this->assertArrayNotHasKey('data', $attributeTypes[0]);
    }
}
