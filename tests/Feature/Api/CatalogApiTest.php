<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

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
use App\Models\StockLedger;
use App\Models\User;
use App\Modules\Catalog\Http\Resources\ProductResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class CatalogApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    private Material $material;

    private Attribute $attributeOne;

    private Attribute $attributeTwo;

    private ProductQuantityDiscount $tierOne;

    private ProductQuantityDiscount $tierTwo;

    private StockLedger $ledgerOne;

    private StockLedger $ledgerTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $vinylBanner = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Vinyl Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->category->id,
        ]);

        $flyer = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Flyer',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'dimensions' => '1.2m',
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 15000,
        ]);

        $vinylBanner->materials()->sync([$this->material->id]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 2,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 3,
            'min_stock' => 5,
        ]);

        $this->attributeOne = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 3500,
            'cost' => 1500,
        ]);

        $this->attributeTwo = Attribute::create([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Matte',
            'type' => 'finishing',
            'price' => 2500,
            'cost' => 1000,
        ]);

        $this->tierOne = ProductQuantityDiscount::create([
            'product_id' => $vinylBanner->id,
            'min_qty' => 1,
            'discount_percent' => 10,
        ]);

        $this->tierTwo = ProductQuantityDiscount::create([
            'product_id' => $flyer->id,
            'min_qty' => 5,
            'discount_percent' => 20,
        ]);

        $this->ledgerOne = StockLedger::create([
            'branch_id' => $this->branchOne->id,
            'material_id' => $this->material->id,
            'type' => 'purchase',
            'reason' => 'Pembelian bahan baku',
            'user_id' => $this->manager->id,
            'reference_type' => 'purchase',
            'reference_id' => (string) Str::uuid(),
            'logged_at' => now(),
            'initial_stock' => 0,
            'added_stock' => 10,
            'used_stock' => 0,
            'wasted_stock' => 0,
            'remaining_stock' => 10,
            'notes' => 'Pembelian bahan baku',
        ]);

        $this->ledgerTwo = StockLedger::create([
            'branch_id' => $this->branchTwo->id,
            'material_id' => $this->material->id,
            'logged_at' => now(),
            'initial_stock' => 0,
            'added_stock' => 3,
            'used_stock' => 0,
            'wasted_stock' => 0,
            'remaining_stock' => 3,
            'notes' => 'Initial stock',
        ]);
    }

    public function test_owner_can_read_categories_attributes_products_and_tiers(): void
    {
        foreach ([
            '/api/v1/categories',
            '/api/v1/attributes',
            '/api/v1/products',
            '/api/v1/materials',
            '/api/v1/product-quantity-discounts',
            '/api/v1/stock-ledgers',
        ] as $path) {
            $this->actingAs($this->owner)->getJson($path)->assertOk();
        }
    }

    public function test_machine_endpoints_are_removed(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/machines')
            ->assertNotFound();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/machines', [])
            ->assertNotFound();
    }

    public function test_attribute_types_table_exists(): void
    {
        $this->assertTrue(Schema::hasTable('attribute_types'));
        $this->assertTrue(Schema::hasColumns('attribute_types', ['id', 'name', 'slug', 'sort_order', 'is_active']));
    }

    public function test_manager_reads_own_branch_catalog_scope(): void
    {
        $attributes = $this->actingAs($this->manager)
            ->getJson('/api/v1/attributes')
            ->assertOk()
            ->json('data');

        $this->assertContains($this->attributeOne->id, collect($attributes)->pluck('id')->all());
        $this->assertNotContains($this->attributeTwo->id, collect($attributes)->pluck('id')->all());

        $tiers = $this->actingAs($this->manager)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->json('data');

        $this->assertContains($this->tierOne->id, collect($tiers)->pluck('id')->all());
        $this->assertContains($this->tierTwo->id, collect($tiers)->pluck('id')->all());

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers?branch_id='.$this->branchTwo->id.'&sort=created_at&direction=desc')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->ledgerOne->id);
    }

    public function test_product_index_is_branch_scoped_for_staff_and_filterable_by_owner(): void
    {
        $foreign = Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Foreign Branch Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $managerProducts = $this->actingAs($this->manager)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $managerProducts);
        $this->assertNotContains($foreign->id, collect($managerProducts)->pluck('id')->all());
        $this->assertSame($this->branchOne->id, $managerProducts[0]['branch_id']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $foreign->id)
            ->assertJsonPath('data.0.branch_name', $this->branchTwo->name);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?branch_id=all')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/products?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_cashier_and_designer_can_read_products_but_not_management_catalogs(): void
    {
        foreach ([$this->cashier, $this->designer] as $user) {
            $this->actingAs($user)->getJson('/api/v1/products')->assertOk();
            $this->actingAs($user)->getJson('/api/v1/categories')->assertForbidden();
            $this->actingAs($user)->getJson('/api/v1/attributes')->assertForbidden();
            $this->actingAs($user)->getJson('/api/v1/materials')->assertForbidden();
            $this->actingAs($user)->getJson('/api/v1/product-quantity-discounts')->assertForbidden();
        }
    }

    public function test_production_can_read_materials_without_money_fields(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonMissingPath('data.0.price')
            ->assertJsonMissingPath('data.0.cost')
            ->assertJsonMissingPath('data.0.tiers');

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/materials')
            ->assertOk()
            ->assertJsonMissingPath('data.0.cost')
            ->assertJsonMissingPath('data.0.price');

        $this->assertEquals(10, (float) $response->json('data.0.current_stock'));
        $this->assertSame($this->material->id, $response->json('data.0.id'));
        $this->assertSame('m2', $response->json('data.0.unit'));
    }

    public function test_manager_material_list_is_scoped_to_own_branch(): void
    {
        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/materials?branch_id='.$this->branchTwo->id.'&sort=created_at&direction=desc')
            ->assertOk();

        $this->assertEquals(10, (float) $response->json('data.0.current_stock'));
        $this->assertCount(1, $response->json('data.0.stocks'));
        $this->assertSame($this->branchOne->id, $response->json('data.0.stocks.0.branch_id'));
    }

    public function test_owner_can_read_materials_across_branches(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all')
            ->assertOk();

        $this->assertCount(2, $response->json('data.0.stocks'));
        $this->assertNull($response->json('data.0.current_stock'));
    }

    public function test_product_search_filters_results(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=Banner')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Vinyl Banner')
            ->assertJsonPath('data.0.material_ids.0', $this->material->id)
            ->assertJsonPath('data.0.materials.0.name', 'Vinyl Roll');
    }

    public function test_owner_stock_ledgers_can_show_all_branches(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id=all')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($this->ledgerOne->id, $ids);
        $this->assertContains($this->ledgerTwo->id, $ids);
    }

    public function test_products_are_paginated_at_twenty_per_page(): void
    {
        for ($index = 1; $index <= 23; $index++) {
            Product::forceCreate([
                'branch_id' => $this->branchOne->id,
                'name' => sprintf('Produk %02d', $index),
                'selling_unit' => 'pcs',
                'product_category_id' => $this->category->id,
            ]);
        }

        $pageOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/products?page=1')
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 25);

        $pageTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/products?page=2')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.current_page', 2);

        $pageOneIds = collect($pageOne->json('data'))->pluck('id')->all();
        $pageTwoIds = collect($pageTwo->json('data'))->pluck('id')->all();

        $this->assertEmpty(array_intersect($pageOneIds, $pageTwoIds));
        $this->assertCount(25, array_unique([...$pageOneIds, ...$pageTwoIds]));
    }

    public function test_list_rejects_unknown_sort_column(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_list_rejects_invalid_direction(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?sort=name&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_list_sorts_by_allowed_column_in_both_directions(): void
    {
        Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Aaa Sortable Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);
        Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Zzz Sortable Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=Sortable&sort=name')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Aaa Sortable Product');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=Sortable&sort=name&direction=desc')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Zzz Sortable Product');
    }

    public function test_non_owner_cannot_sort_by_a_restricted_money_field(): void
    {
        foreach ([$this->designer, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/products?sort=cost')
                ->assertStatus(422)
                ->assertJsonValidationErrors('sort');
        }
    }

    public function test_production_cannot_sort_by_a_restricted_money_field(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/materials?sort=cost')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_materials_sort_by_allowed_column_in_both_directions(): void
    {
        Material::create([
            'name' => 'Aaa Sortable Material',
            'product_category_id' => $this->category->id,
            'unit' => 'pcs',
            'cost' => 1000,
            'price' => 2000,
        ]);
        Material::create([
            'name' => 'Zzz Sortable Material',
            'product_category_id' => $this->category->id,
            'unit' => 'pcs',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?search=Sortable&sort=name')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Aaa Sortable Material');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?search=Sortable&sort=name&direction=desc')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Zzz Sortable Material');
    }

    public function test_stock_ledgers_sort_by_allowed_column_in_both_directions(): void
    {
        $this->ledgerOne->update(['logged_at' => now()->subDay()]);
        $this->ledgerTwo->update(['logged_at' => now()]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id=all&sort=logged_at')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->ledgerOne->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id=all&sort=logged_at&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->ledgerTwo->id);
    }

    public function test_products_accept_a_per_page_bounded_to_one_hundred(): void
    {
        for ($index = 1; $index <= 12; $index++) {
            Product::forceCreate([
                'branch_id' => $this->branchOne->id,
                'name' => sprintf('Produk Opsi %02d', $index),
                'selling_unit' => 'pcs',
                'product_category_id' => $this->category->id,
            ]);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?is_active=1&per_page=100')
            ->assertOk()
            ->assertJsonCount(14, 'data')
            ->assertJsonPath('meta.per_page', 100)
            ->assertJsonPath('meta.last_page', 1);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_product_search_is_case_insensitive_and_filters_by_category_and_active_status(): void
    {
        $secondCategory = ProductCategory::create([
            'name' => 'Print Lembaran',
            'calculation_archetype' => 'per_piece',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $inactiveProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Goodie Bag',
            'selling_unit' => 'pcs',
            'product_category_id' => $secondCategory->id,
            'is_active' => false,
        ]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=banner')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Vinyl Banner');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=BANNER')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Vinyl Banner');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=lembaran')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inactiveProduct->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?is_active=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['id' => $inactiveProduct->id]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?is_active=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inactiveProduct->id);

        $byCategory = $this->actingAs($this->owner)
            ->getJson('/api/v1/products?category_id='.$secondCategory->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inactiveProduct->id);

        $this->assertStringContainsString(
            "category_id={$secondCategory->id}",
            (string) $byCategory->json('links.first')
        );
    }

    public function test_branchless_non_owner_cannot_read_products(): void
    {
        foreach (['manager', 'cashier', 'designer'] as $role) {
            $branchlessUser = $this->user($role, null);

            $this->actingAs($branchlessUser)
                ->getJson('/api/v1/products')
                ->assertForbidden();
        }
    }

    public function test_include_deleted_products_is_restricted_to_owner(): void
    {
        $deleted = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Deleted Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);
        $deleted->delete();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products')
            ->assertOk()
            ->assertJsonMissing(['id' => $deleted->id]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?include_deleted=1')
            ->assertOk()
            ->assertJsonFragment(['id' => $deleted->id]);

        foreach ([$this->manager, $this->cashier, $this->designer] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/products?include_deleted=1')
                ->assertOk()
                ->assertJsonMissing(['id' => $deleted->id]);
        }
    }

    public function test_categories_expose_description_active_state_and_product_count(): void
    {
        $vinylBanner = Product::query()->where('name', 'Vinyl Banner')->firstOrFail();

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/categories')
            ->assertOk();

        $category = collect($response->json('data'))->firstWhere('id', $this->category->id);

        $this->assertNotNull($category);
        $this->assertNull($category['description']);
        $this->assertTrue($category['is_active']);
        $this->assertSame(2, $category['products_count']);
        $this->assertArrayNotHasKey('discount_tiers', $category);

        $vinylBanner->delete();

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/categories')
            ->assertOk();

        $category = collect($response->json('data'))->firstWhere('id', $this->category->id);

        $this->assertNotNull($category);
        $this->assertSame(1, $category['products_count']);

        $branchlessManager = $this->user('manager', null);

        $this->actingAs($branchlessManager)
            ->getJson('/api/v1/categories')
            ->assertForbidden();
    }

    public function test_category_deactivation_is_allowed_and_does_not_touch_products(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$this->category->id}", [
                'name' => 'Large Format',
                'description' => 'Cetak besar',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('category.is_active', false)
            ->assertJsonPath('category.description', 'Cetak besar');

        $this->assertDatabaseHas('product_categories', [
            'id' => $this->category->id,
            'description' => 'Cetak besar',
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('products', ['name' => 'Vinyl Banner', 'is_active' => true]);
        $this->assertDatabaseHas('products', ['name' => 'Flyer', 'is_active' => true]);
    }

    public function test_manager_reads_attribute_price_and_cost_and_branchless_manager_is_denied(): void
    {
        $this->attributeOne->update([
            'price' => 3500,
            'cost' => 1500,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/attributes')
            ->assertOk();

        $attribute = collect($response->json('data'))->firstWhere('id', $this->attributeOne->id);

        $this->assertNotNull($attribute);
        $this->assertSame('3500.00', $attribute['price']);
        $this->assertSame('1500.00', $attribute['cost']);
        $this->assertTrue($attribute['is_active']);

        $branchlessManager = $this->user('manager', null);

        $this->actingAs($branchlessManager)
            ->getJson('/api/v1/attributes')
            ->assertForbidden();
    }

    public function test_attribute_list_returns_type_name(): void
    {
        $longName = str_repeat('T', 100);
        $longSlug = str_repeat('a', 100);

        AttributeType::create([
            'name' => $longName,
            'slug' => $longSlug,
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $longAttribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Long Type',
            'type' => $longSlug,
        ]);

        $rows = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes')
            ->assertOk()
            ->json('data');

        $finishing = collect($rows)->firstWhere('id', $this->attributeOne->id);

        $this->assertNotNull($finishing);
        $this->assertSame('Finishing', $finishing['type_name']);

        $longRow = collect($rows)->firstWhere('id', $longAttribute->id);

        $this->assertNotNull($longRow);
        $this->assertSame($longName, $longRow['type_name']);
        $this->assertSame(100, strlen($longRow['type_name']));
    }

    public function test_attribute_list_eager_loads_type_info(): void
    {
        DB::enableQueryLog();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes')
            ->assertOk();

        $typeQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'attribute_types'))
            ->count();

        $this->assertSame(1, $typeQueries);
    }

    public function test_stock_ledgers_carry_traceability_fields(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->ledgerOne->id)
            ->assertJsonPath('data.0.material.unit', 'm2')
            ->assertJsonPath('data.0.type', 'purchase')
            ->assertJsonPath('data.0.reason', 'Pembelian bahan baku')
            ->assertJsonPath('data.0.user.id', $this->manager->id)
            ->assertJsonPath('data.0.user.name', $this->manager->name)
            ->assertJsonPath('data.0.reference_type', 'purchase')
            ->assertJsonPath('data.0.reference_id', $this->ledgerOne->reference_id);
    }

    public function test_stock_ledger_keeps_a_soft_deleted_material_name(): void
    {
        $this->material->delete();

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers')
            ->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame($this->material->id, $response->json('data.0.material.id'));
        $this->assertSame('Vinyl Roll', $response->json('data.0.material.name'));
    }

    public function test_attribute_type_endpoints_enforce_read_roles(): void
    {
        $this->getJson('/api/v1/attribute-types')->assertUnauthorized();

        $this->actingAs($this->owner)->getJson('/api/v1/attribute-types')->assertOk();
        $this->actingAs($this->manager)->getJson('/api/v1/attribute-types')->assertOk();
        $this->actingAs($this->designer)->getJson('/api/v1/attribute-types')->assertForbidden();
    }

    public function test_attribute_type_writes_are_owner_only_and_delete_is_a_tombstone(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', ['name' => 'Packaging'])
            ->assertCreated()
            ->assertJsonPath('attribute_type.slug', 'packaging');

        $this->actingAs($this->manager)
            ->postJson('/api/v1/attribute-types', ['name' => 'Manager Packaging'])
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->deleteJson('/api/v1/attribute-types/finishing')
            ->assertNotFound();

        $this->assertDatabaseHas('attribute_types', ['slug' => 'finishing']);
    }

    public function test_product_resource_exposes_requires_design_for_all_roles(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Produk Jadi',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
            'requires_design' => false,
        ]);

        foreach (['owner', 'manager', 'designer', 'cashier', 'production'] as $role) {
            $request = Request::create('/');
            $request->setUserResolver(fn () => $this->user($role, $this->branchOne));
            $data = (new ProductResource($product))->resolve($request);

            $this->assertArrayHasKey('requires_design', $data);
            $this->assertFalse($data['requires_design']);
        }
    }

    public function test_product_resource_exposes_tiers_only_to_owner_manager_designer(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Gate Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);
        ProductQuantityDiscount::query()->create([
            'product_id' => $product->id, 'min_qty' => 15, 'discount_percent' => 10,
        ]);
        $product = $product->load('quantityDiscounts');

        foreach (['owner', 'manager', 'designer'] as $role) {
            $request = Request::create('/');
            $request->setUserResolver(fn () => $this->user($role, $this->branchOne));
            $data = (new ProductResource($product))->resolve($request);

            $this->assertArrayHasKey('tiers', $data);
            $this->assertSame([15], array_column($data['tiers'], 'min_qty'));
        }

        foreach (['cashier', 'production'] as $role) {
            $request = Request::create('/');
            $request->setUserResolver(fn () => $this->user($role, $this->branchOne));
            $data = (new ProductResource($product))->resolve($request);

            $this->assertArrayNotHasKey('tiers', $data);
        }
    }

    public function test_attribute_resource_exposes_pricing_unit_and_gates_usage(): void
    {
        $this->attributeOne->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
        ]);

        foreach ([$this->owner, $this->manager] as $actor) {
            $rows = $this->actingAs($actor)->getJson('/api/v1/attributes')->assertOk()->json('data');
            $row = collect($rows)->firstWhere('id', $this->attributeOne->id);

            $this->assertNotNull($row);
            $this->assertSame('per_m2', $row['pricing_unit']);
            $this->assertSame('0.0200', $row['material_usage_per_unit']);
            $this->assertSame($this->branchOne->id, $row['branch_id']);
        }

        $quoteAttributes = $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->json('attributes');
        $row = collect($quoteAttributes)->firstWhere('id', $this->attributeOne->id);

        $this->assertNotNull($row);
        $this->assertSame('per_m2', $row['pricing_unit']);
        $this->assertArrayNotHasKey('material_usage_per_unit', $row);
        $this->assertArrayNotHasKey('cost', $row);
    }

    public function test_product_resource_exposes_yields_overrides_and_effective_units(): void
    {
        $product = Product::query()->where('name', 'Vinyl Banner')->firstOrFail();
        $product->materials()->updateExistingPivot($this->material->id, ['yield_quantity' => 2]);
        $product->compatibleAttributes()->sync([$this->attributeOne->id]);
        $product->compatibleAttributes()->updateExistingPivot($this->attributeOne->id, [
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
        ]);
        $this->attributeOne->update(['pricing_unit' => 'per_m2']);

        $ownerRow = collect($this->actingAs($this->owner)->getJson('/api/v1/products')->assertOk()->json('data'))
            ->firstWhere('id', $product->id);

        $this->assertNotNull($ownerRow);
        $this->assertSame('2.0000', $ownerRow['materials'][0]['yield_quantity']);
        $this->assertSame([['material_id' => $this->material->id, 'yield_quantity' => '2.0000']], $ownerRow['material_yields']);
        $this->assertSame([[
            'attribute_id' => $this->attributeOne->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
        ]], $ownerRow['attribute_overrides']);
        $this->assertSame('per_pcs', $ownerRow['compatible_attributes'][0]['pricing_unit']);
        $this->assertSame('per_pcs', $ownerRow['compatible_attributes'][0]['pricing_unit_override']);
        $this->assertSame('0.0005', $ownerRow['compatible_attributes'][0]['material_usage_per_unit_override']);

        $designerRow = collect($this->actingAs($this->designer)->getJson('/api/v1/products')->assertOk()->json('data'))
            ->firstWhere('id', $product->id);

        $this->assertNotNull($designerRow);
        $this->assertSame('per_pcs', $designerRow['compatible_attributes'][0]['pricing_unit']);
        $this->assertArrayNotHasKey('material_yields', $designerRow);
        $this->assertArrayNotHasKey('attribute_overrides', $designerRow);
        $this->assertArrayNotHasKey('pricing_unit_override', $designerRow['compatible_attributes'][0]);
        $this->assertArrayNotHasKey('material_usage_per_unit_override', $designerRow['compatible_attributes'][0]);
    }

    public function test_owner_attribute_list_keeps_all_branches_while_product_and_quote_options_are_branch_scoped(): void
    {
        $thirdBranch = Branch::create([
            'name' => 'Branch Three',
            'code' => Str::upper(Str::random(6)),
        ]);
        $thirdAttribute = Attribute::create([
            'branch_id' => $thirdBranch->id,
            'name' => 'Third Branch Glossy',
            'type' => 'finishing',
            'price' => 1000,
            'cost' => 500,
        ]);

        $rows = $this->actingAs($this->owner)->getJson('/api/v1/attributes')->assertOk()->json('data');
        foreach ([$this->attributeOne->id, $this->attributeTwo->id, $thirdAttribute->id] as $id) {
            $this->assertNotNull(collect($rows)->firstWhere('id', $id));
        }

        $productId = Product::query()->where('name', 'Vinyl Banner')->value('id');
        $product = Product::query()->findOrFail($productId);
        $product->compatibleAttributes()->sync([$this->attributeOne->id]);

        // A stale cross-branch pivot must not surface on the product-facing resource.
        DB::table('attribute_product')->insert([
            'product_id' => $productId,
            'attribute_id' => $this->attributeTwo->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productRow = collect($this->actingAs($this->owner)->getJson('/api/v1/products')->assertOk()->json('data'))
            ->firstWhere('name', 'Vinyl Banner');
        $this->assertNotNull($productRow);
        $this->assertContains($this->attributeOne->id, $productRow['attribute_ids']);
        $this->assertNotContains($this->attributeTwo->id, $productRow['attribute_ids']);
        $this->assertNotContains($thirdAttribute->id, $productRow['attribute_ids']);

        $quoteIds = collect($this->actingAs($this->designer)->getJson('/api/v1/quotes/options')->assertOk()->json('attributes'))
            ->pluck('id')->all();
        $this->assertContains($this->attributeOne->id, $quoteIds);
        $this->assertNotContains($this->attributeTwo->id, $quoteIds);
        $this->assertNotContains($thirdAttribute->id, $quoteIds);
    }

    public function test_manager_category_product_count_is_branch_scoped(): void
    {
        Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Foreign Category Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $managerCategory = collect(
            $this->actingAs($this->manager)
                ->getJson('/api/v1/categories')
                ->assertOk()
                ->json('data')
        )->firstWhere('id', $this->category->id);

        $this->assertNotNull($managerCategory);
        $this->assertSame(2, $managerCategory['products_count']);

        $ownerCategory = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/categories')
                ->assertOk()
                ->json('data')
        )->firstWhere('id', $this->category->id);

        $this->assertNotNull($ownerCategory);
        $this->assertSame(3, $ownerCategory['products_count']);
    }

    public function test_manager_category_product_count_is_branch_scoped_on_every_page(): void
    {
        $pagedCategory = ProductCategory::create([
            'name' => 'AAA Paged',
            'calculation_archetype' => 'per_piece',
        ]);

        Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Paged Own Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $pagedCategory->id,
        ]);
        Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Paged Foreign Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $pagedCategory->id,
        ]);
        Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Large Foreign Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $pageOne = $this->actingAs($this->manager)
            ->getJson('/api/v1/categories?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $pagedCategory->id)
            ->assertJsonPath('data.0.products_count', 1);

        $pageTwo = $this->actingAs($this->manager)
            ->getJson('/api/v1/categories?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->category->id)
            ->assertJsonPath('data.0.products_count', 2);

        $this->assertSame(1, $pageOne->json('data.0.products_count'));
        $this->assertSame(2, $pageTwo->json('data.0.products_count'));
    }

    public function test_branchless_manager_is_denied_stock_ledgers(): void
    {
        $this->actingAs($this->user('manager', null))
            ->getJson('/api/v1/stock-ledgers')
            ->assertForbidden();
    }

    public function test_stock_ledgers_reject_a_malformed_branch_id(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_product_search_matches_sku_and_list_loads_bom_and_variants(): void
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Searchable Product',
            'sku' => 'UNIQUE-SKU-77',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $this->material->id,
            'usage_per_unit' => 2,
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Active Variant',
            'sku' => 'VAR-A',
            'price_delta' => 1500,
            'cost_delta' => 500,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Inactive Variant',
            'sku' => 'VAR-B',
            'price_delta' => 0,
            'cost_delta' => 0,
            'sort_order' => 2,
            'is_active' => false,
        ]);

        $ownerRow = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/products?search=unique-sku-77')
                ->assertOk()
                ->json('data')
        )->firstWhere('id', $product->id);

        $this->assertNotNull($ownerRow);
        $this->assertSame($this->material->id, $ownerRow['bom_items'][0]['material_id']);
        $this->assertCount(2, $ownerRow['variants']);

        $designerRow = collect(
            $this->actingAs($this->designer)
                ->getJson('/api/v1/products?search=unique-sku-77')
                ->assertOk()
                ->json('data')
        )->firstWhere('id', $product->id);

        $this->assertNotNull($designerRow);
        $this->assertArrayNotHasKey('bom_items', $designerRow);
        $this->assertCount(1, $designerRow['variants']);
        $this->assertSame('Active Variant', $designerRow['variants'][0]['name']);
        $this->assertArrayNotHasKey('cost_delta', $designerRow['variants'][0]);
    }
}
