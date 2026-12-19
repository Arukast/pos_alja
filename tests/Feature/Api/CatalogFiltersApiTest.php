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

class CatalogFiltersApiTest extends TestCase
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
            'description' => 'Cetak format besar',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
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
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(Branch $branch, array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'branch_id' => $branch->id,
            'name' => 'Produk '.Str::random(6),
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createAttribute(Branch $branch, array $overrides = []): Attribute
    {
        return Attribute::create(array_merge([
            'branch_id' => $branch->id,
            'name' => 'Atribut '.Str::random(6),
            'type' => 'finishing',
            'price' => 1000,
            'cost' => 500,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createCategory(array $overrides = []): ProductCategory
    {
        return ProductCategory::create(array_merge([
            'name' => 'Kategori '.Str::random(6),
            'calculation_archetype' => 'per_piece',
            'allowed_attribute_types' => ['finishing'],
            'is_active' => true,
        ], $overrides));
    }

    public function test_guest_and_branchless_non_owner_cannot_list_products(): void
    {
        $this->getJson('/api/v1/products')->assertUnauthorized();

        foreach (['manager', 'cashier', 'designer', 'production'] as $role) {
            $this->actingAs($this->user($role, null))
                ->getJson('/api/v1/products')
                ->assertForbidden();
        }
    }

    public function test_product_branch_filter_is_owner_only_and_validates_branch_ids(): void
    {
        $own = $this->createProduct($this->branchOne, ['name' => 'Own Product']);
        $foreign = $this->createProduct($this->branchTwo, ['name' => 'Foreign Product']);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/products?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $foreign->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?branch_id=all')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?branch_id='.(string) Str::uuid())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_product_search_matches_sku_name_and_category_name(): void
    {
        $secondCategory = $this->createCategory(['name' => 'Digital Print']);
        $banner = $this->createProduct($this->branchOne, [
            'name' => 'Vinyl Banner',
            'sku' => 'BAN-001',
        ]);
        $flyer = $this->createProduct($this->branchOne, [
            'name' => 'Flyer',
            'sku' => 'FLY-999',
        ]);
        $sticker = $this->createProduct($this->branchTwo, [
            'name' => 'Sticker',
            'sku' => 'DIG-777',
            'product_category_id' => $secondCategory->id,
        ]);

        $bySku = $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=ban-001')
            ->assertOk()
            ->json('data');
        $this->assertSame([$banner->id], collect($bySku)->pluck('id')->all());

        $byName = $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=flyer')
            ->assertOk()
            ->json('data');
        $this->assertSame([$flyer->id], collect($byName)->pluck('id')->all());

        $byCategory = $this->actingAs($this->owner)
            ->getJson('/api/v1/products?search=DIGITAL')
            ->assertOk()
            ->json('data');
        $this->assertSame([$sticker->id], collect($byCategory)->pluck('id')->all());
    }

    public function test_product_sorting_respects_role_restrictions(): void
    {
        $this->createProduct($this->branchOne, [
            'name' => 'Cheap Product',
            'price' => 1000,
            'cost' => 100,
        ]);
        $this->createProduct($this->branchOne, [
            'name' => 'Expensive Product',
            'price' => 2000,
            'cost' => 900,
        ]);

        foreach ([$this->owner, $this->manager, $this->cashier, $this->designer] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/products?sort=price&direction=asc')
                ->assertOk()
                ->assertJsonPath('data.0.name', 'Cheap Product');
        }

        $this->actingAs($this->production)
            ->getJson('/api/v1/products?sort=price')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/products?sort=cost')
                ->assertStatus(422)
                ->assertJsonValidationErrors('sort');
        }

        foreach ([$this->owner, $this->manager] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/products?sort=cost&direction=desc')
                ->assertOk()
                ->assertJsonPath('data.0.name', 'Expensive Product');
        }
    }

    public function test_product_pagination_shape_is_preserved(): void
    {
        $this->createProduct($this->branchOne, ['name' => 'Alpha']);
        $this->createProduct($this->branchOne, ['name' => 'Beta']);
        $this->createProduct($this->branchOne, ['name' => 'Gamma']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/products?per_page=2&page=1')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data', 'links', 'meta'])
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);
    }

    public function test_production_product_rows_are_free_of_money_and_v2_money_fields(): void
    {
        $product = $this->createProduct($this->branchOne, [
            'name' => 'Money Product',
            'price' => 50000,
            'cost' => 20000,
            'setup_fee' => 5000,
            'setup_cost' => 3000,
            'min_charge_amount' => 10000,
        ]);

        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 5,
            'discount_percent' => 10,
        ]);

        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $this->material->id,
            'usage_per_unit' => 1.5,
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Large',
            'sku' => 'VAR-L',
            'price_delta' => 2500,
            'cost_delta' => 1000,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/products')
            ->assertOk();

        $row = collect($response->json('data'))->firstWhere('id', $product->id);
        $this->assertNotNull($row);

        foreach ([
            'price',
            'cost',
            'setup_cost',
            'setup_fee',
            'min_charge_amount',
            'tiers',
            'bom_items',
            'variants',
            'required_attribute_type_ids',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $row);
        }

        $content = (string) $response->getContent();
        $this->assertStringNotContainsString('price_delta', $content);
        $this->assertStringNotContainsString('cost_delta', $content);
    }

    public function test_guest_and_unauthorized_roles_cannot_list_attributes(): void
    {
        $this->getJson('/api/v1/attributes')->assertUnauthorized();

        foreach ([$this->designer, $this->cashier, $this->production] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/attributes')
                ->assertForbidden();
        }

        $this->actingAs($this->user('manager', null))
            ->getJson('/api/v1/attributes')
            ->assertForbidden();
    }

    public function test_attribute_list_is_unpaginated_when_page_and_per_page_are_absent(): void
    {
        $this->createAttribute($this->branchOne, ['name' => 'Alpha']);
        $this->createAttribute($this->branchOne, ['name' => 'Beta']);

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertTrue(array_is_list($response->json('data')));
        $this->assertArrayNotHasKey('links', $response->json());
        $this->assertArrayNotHasKey('meta', $response->json());
    }

    public function test_attribute_list_paginates_when_page_or_per_page_is_present(): void
    {
        $this->createAttribute($this->branchOne, ['name' => 'Alpha']);
        $this->createAttribute($this->branchOne, ['name' => 'Beta']);
        $this->createAttribute($this->branchOne, ['name' => 'Gamma']);

        $pageOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?page=1&per_page=2')
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta'])
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 3);

        $pageTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?page=2&per_page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2);

        $pageOneIds = collect($pageOne->json('data'))->pluck('id')->all();
        $pageTwoIds = collect($pageTwo->json('data'))->pluck('id')->all();
        $this->assertEmpty(array_intersect($pageOneIds, $pageTwoIds));
        $this->assertStringContainsString('per_page=2', (string) $pageOne->json('links.first'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?per_page=2')
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta'])
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors('page');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_attribute_filters_combine_for_owner(): void
    {
        $glossyFinish = $this->createAttribute($this->branchOne, [
            'name' => 'Glossy Finish',
            'type' => 'finishing',
            'is_active' => true,
            'price' => 100,
        ]);
        $matteCut = $this->createAttribute($this->branchOne, [
            'name' => 'Matte Cut',
            'type' => 'cut',
            'is_active' => false,
            'price' => 300,
        ]);
        $glossyCut = $this->createAttribute($this->branchTwo, [
            'name' => 'Glossy Cut',
            'type' => 'cut',
            'is_active' => true,
            'price' => 200,
        ]);
        $glossyLamin = $this->createAttribute($this->branchOne, [
            'name' => 'Glossy Lamin',
            'type' => 'finishing',
            'is_active' => true,
            'price' => 400,
        ]);

        $search = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?search=glossy')
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing(
            [$glossyFinish->id, $glossyCut->id, $glossyLamin->id],
            collect($search)->pluck('id')->all()
        );

        $byType = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?type=cut')
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing(
            [$matteCut->id, $glossyCut->id],
            collect($byType)->pluck('id')->all()
        );

        $inactive = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?is_active=0')
            ->assertOk()
            ->json('data');
        $this->assertSame([$matteCut->id], collect($inactive)->pluck('id')->all());

        $active = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?is_active=1')
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing(
            [$glossyFinish->id, $glossyCut->id, $glossyLamin->id],
            collect($active)->pluck('id')->all()
        );

        $branchOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing(
            [$glossyFinish->id, $matteCut->id, $glossyLamin->id],
            collect($branchOne)->pluck('id')->all()
        );

        $all = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?branch_id=all')
            ->assertOk()
            ->json('data');
        $this->assertCount(4, $all);

        $combined = $this->actingAs($this->owner)
            ->getJson(
                '/api/v1/attributes?search=glossy&type=cut&is_active=1&branch_id='.$this->branchTwo->id
            )
            ->assertOk()
            ->json('data');
        $this->assertSame([$glossyCut->id], collect($combined)->pluck('id')->all());

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?type=missing-type')
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?search='.str_repeat('a', 101))
            ->assertStatus(422)
            ->assertJsonValidationErrors('search');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?is_active=maybe')
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');
    }

    public function test_attribute_branch_filter_validation_and_non_owner_scope(): void
    {
        $ownAttribute = $this->createAttribute($this->branchOne, ['name' => 'Own Attribute']);
        $foreignAttribute = $this->createAttribute($this->branchTwo, ['name' => 'Foreign Attribute']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?branch_id='.(string) Str::uuid())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/attributes?branch_id='.$this->branchTwo->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/attributes?branch_id=all')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $ownBranch = $this->actingAs($this->manager)
            ->getJson('/api/v1/attributes?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->json('data');
        $this->assertSame([$ownAttribute->id], collect($ownBranch)->pluck('id')->all());
        $this->assertNotContains($foreignAttribute->id, collect($ownBranch)->pluck('id')->all());

        $defaultScope = $this->actingAs($this->manager)
            ->getJson('/api/v1/attributes')
            ->assertOk()
            ->json('data');
        $this->assertSame([$ownAttribute->id], collect($defaultScope)->pluck('id')->all());
    }

    public function test_attribute_sorting_and_validation_are_preserved(): void
    {
        $this->createAttribute($this->branchOne, ['name' => 'Alpha', 'price' => 900]);
        $this->createAttribute($this->branchOne, ['name' => 'Zeta', 'price' => 100]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=price&direction=asc&page=1&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Zeta')
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=price&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=price&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction')
            ->assertJsonPath('errors.direction.0', 'Invalid sort direction.');
    }

    public function test_guest_unauthorized_roles_and_branchless_manager_cannot_list_categories(): void
    {
        $this->getJson('/api/v1/categories')->assertUnauthorized();

        foreach ([$this->designer, $this->cashier, $this->production] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/categories')
                ->assertForbidden();
        }

        $this->actingAs($this->user('manager', null))
            ->getJson('/api/v1/categories')
            ->assertForbidden();
    }

    public function test_category_filters_search_name_description_and_active_state(): void
    {
        $banner = $this->createCategory([
            'name' => 'Banner',
            'description' => 'Cetak outdoor',
            'is_active' => true,
        ]);
        $cards = $this->createCategory([
            'name' => 'Kartu',
            'description' => 'Banner kecil',
            'is_active' => false,
        ]);
        $other = $this->createCategory([
            'name' => 'Lain',
            'description' => null,
            'is_active' => true,
        ]);

        $bannerSearch = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?search=banner')
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing(
            [$banner->id, $cards->id],
            collect($bannerSearch)->pluck('id')->all()
        );

        $descriptionSearch = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?search=OUTDOOR')
            ->assertOk()
            ->json('data');
        $this->assertSame([$banner->id], collect($descriptionSearch)->pluck('id')->all());

        $combined = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?search=banner&is_active=1')
            ->assertOk()
            ->json('data');
        $this->assertSame([$banner->id], collect($combined)->pluck('id')->all());

        $inactive = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?is_active=0')
            ->assertOk()
            ->json('data');
        $this->assertSame([$cards->id], collect($inactive)->pluck('id')->all());

        $active = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?is_active=1')
            ->assertOk()
            ->json('data');
        $this->assertEqualsCanonicalizing(
            [$banner->id, $other->id, $this->category->id],
            collect($active)->pluck('id')->all()
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?search='.str_repeat('a', 101))
            ->assertStatus(422)
            ->assertJsonValidationErrors('search');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?is_active=maybe')
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');
    }

    public function test_category_sorting_validation_and_branch_aware_counts(): void
    {
        $banner = $this->createCategory([
            'name' => 'Banner',
            'description' => 'Banner utama',
            'is_active' => true,
        ]);
        $cards = $this->createCategory([
            'name' => 'Kartu',
            'description' => 'Banner kecil',
            'is_active' => true,
        ]);

        $this->createProduct($this->branchOne, [
            'name' => 'Branch One Banner',
            'product_category_id' => $banner->id,
        ]);
        $this->createProduct($this->branchOne, [
            'name' => 'Second Branch One Banner',
            'product_category_id' => $banner->id,
        ]);
        $this->createProduct($this->branchTwo, [
            'name' => 'Branch Two Banner',
            'product_category_id' => $banner->id,
        ]);

        $ownerRows = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?search=banner&sort=name&direction=desc')
            ->assertOk()
            ->json('data');
        $this->assertSame('Kartu', $ownerRows[0]['name']);
        $ownerBanner = collect($ownerRows)->firstWhere('id', $banner->id);
        $this->assertNotNull($ownerBanner);
        $this->assertSame(3, $ownerBanner['products_count']);

        $managerRows = $this->actingAs($this->manager)
            ->getJson('/api/v1/categories?search=banner')
            ->assertOk()
            ->json('data');
        $managerBanner = collect($managerRows)->firstWhere('id', $banner->id);
        $this->assertNotNull($managerBanner);
        $this->assertSame(2, $managerBanner['products_count']);
        $this->assertNotNull(collect($managerRows)->firstWhere('id', $cards->id));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=name&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction')
            ->assertJsonPath('errors.direction.0', 'Invalid sort direction.');

        $this->actingAs($this->production)
            ->getJson('/api/v1/categories')
            ->assertForbidden();
    }
}
