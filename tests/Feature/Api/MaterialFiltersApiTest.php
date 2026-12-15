<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class MaterialFiltersApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchA;

    private Branch $branchB;

    private User $owner;

    private User $managerA;

    private User $managerB;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $categoryOne;

    private ProductCategory $categoryTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchA = $this->branch('Branch A');
        $this->branchB = $this->branch('Branch B');

        $this->owner = $this->user('owner', null);
        $this->managerA = $this->user('manager', $this->branchA);
        $this->managerB = $this->user('manager', $this->branchB);
        $this->cashier = $this->user('cashier', $this->branchA);
        $this->designer = $this->user('designer', $this->branchA);
        $this->production = $this->user('production', $this->branchA);

        $this->categoryOne = ProductCategory::create([
            'name' => 'Large Format',
        ]);

        $this->categoryTwo = ProductCategory::create([
            'name' => 'Paper',
        ]);
    }

    public function test_guest_and_forbidden_roles_on_material_list_filters(): void
    {
        $this->getJson('/api/v1/materials?is_active=1')->assertUnauthorized();

        foreach ([$this->cashier, $this->designer] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/materials?is_active=1')
                ->assertForbidden();
        }

        foreach ([$this->user('manager', null), $this->user('production', null)] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/materials?is_active=1')
                ->assertForbidden();
        }
    }

    public function test_manager_foreign_branch_id_is_ignored_and_owner_malformed_branch_is_422(): void
    {
        $material = $this->material('Shared Vinyl', $this->categoryOne);
        $this->stock($material, $this->branchA, 7, 1);
        $this->stock($material, $this->branchB, 3, 1);

        $managerForeign = $this->actingAs($this->managerA)
            ->getJson('/api/v1/materials?branch_id='.$this->branchB->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(1, 'data.0.stocks')
            ->assertJsonPath('data.0.stocks.0.branch_id', $this->branchA->id);
        $this->assertEquals(7.0, (float) $managerForeign->json('data.0.current_stock'));

        $this->actingAs($this->managerA)
            ->getJson('/api/v1/materials?branch_id=all')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(1, 'data.0.stocks')
            ->assertJsonPath('data.0.stocks.0.branch_id', $this->branchA->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(2, 'data.0.stocks');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id='.$this->branchA->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(1, 'data.0.stocks')
            ->assertJsonPath('data.0.stocks.0.branch_id', $this->branchA->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id='.Str::uuid()->toString())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_category_active_status_and_search_filters(): void
    {
        $active = $this->material('Active Vinyl', $this->categoryOne);
        $this->stock($active, $this->branchA, 5, 1);
        $this->stock($active, $this->branchB, 2, 1);

        $globalInactive = $this->material('Retired Vinyl', $this->categoryOne, ['is_active' => false]);
        $this->stock($globalInactive, $this->branchA, 1, 1);

        $branchInactive = $this->material('Paused Vinyl', $this->categoryOne);
        $this->stock($branchInactive, $this->branchA, 4, 1, false);
        $this->stock($branchInactive, $this->branchB, 4, 1);

        $otherBranchOnly = $this->material('Other Branch Paper', $this->categoryTwo);
        $this->stock($otherBranchOnly, $this->branchB, 6, 1);

        $managerActive = $this->actingAs($this->managerA)
            ->getJson('/api/v1/materials?is_active=1')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['Active Vinyl'],
            collect($managerActive->json('data'))->pluck('name')->all()
        );

        $managerInactive = $this->actingAs($this->managerA)
            ->getJson('/api/v1/materials?is_active=0')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['Retired Vinyl', 'Paused Vinyl'],
            collect($managerInactive->json('data'))->pluck('name')->all()
        );

        $ownerAllActive = $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all&is_active=1')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['Active Vinyl', 'Paused Vinyl', 'Other Branch Paper'],
            collect($ownerAllActive->json('data'))->pluck('name')->all()
        );

        $ownerAllInactive = $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all&is_active=0')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['Retired Vinyl'],
            collect($ownerAllInactive->json('data'))->pluck('name')->all()
        );

        $ownerBranchActive = $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id='.$this->branchA->id.'&is_active=1')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['Active Vinyl'],
            collect($ownerBranchActive->json('data'))->pluck('name')->all()
        );

        $ownerBranchInactive = $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id='.$this->branchA->id.'&is_active=0')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['Retired Vinyl', 'Paused Vinyl'],
            collect($ownerBranchInactive->json('data'))->pluck('name')->all()
        );

        $byCategory = $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all&category_id='.$this->categoryTwo->id)
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['Other Branch Paper'],
            collect($byCategory->json('data'))->pluck('name')->all()
        );

        $search = $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all&search=PAUSED')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['Paused Vinyl'],
            collect($search->json('data'))->pluck('name')->all()
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all&category_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('category_id');

        $page = $this->actingAs($this->managerA)
            ->getJson('/api/v1/materials?per_page=1&sort=name')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1);
        $this->assertStringContainsString('per_page=1', (string) $page->json('links.first'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all&per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all&per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        for ($index = 1; $index <= 17; $index++) {
            $this->material(sprintf('Bulk Material %02d', $index), $this->categoryOne);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all')
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 21);
    }

    public function test_manager_unassigned_lists_globally_active_materials_without_branch_stock_row_and_activate_adopts(): void
    {
        $created = $this->actingAs($this->managerA)
            ->postJson('/api/v1/materials', [
                'name' => 'Shared Material',
                'product_category_id' => $this->categoryOne->id,
                'type' => 'roll',
                'unit' => 'm2',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertCreated();

        $sharedId = (string) $created->json('material.id');

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $sharedId,
            'branch_id' => $this->branchA->id,
        ]);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $sharedId,
            'branch_id' => $this->branchB->id,
        ]);

        $inactiveGlobal = $this->material('Inactive Global', $this->categoryOne, ['is_active' => false]);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $inactiveGlobal->id,
            'branch_id' => $this->branchB->id,
        ]);

        $alreadyInBranchB = $this->material('Already In Branch B', $this->categoryOne);
        $this->stock($alreadyInBranchB, $this->branchB, 2, 1);

        $unassigned = $this->actingAs($this->managerB)
            ->getJson('/api/v1/materials?unassigned=1')
            ->assertOk();
        $names = collect($unassigned->json('data'))->pluck('name')->all();

        $this->assertContains('Shared Material', $names);
        $this->assertNotContains('Inactive Global', $names);
        $this->assertNotContains('Already In Branch B', $names);

        $this->actingAs($this->managerB)
            ->postJson("/api/v1/materials/{$sharedId}/activate", [])
            ->assertOk();

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $sharedId,
            'branch_id' => $this->branchB->id,
        ]);

        $after = $this->actingAs($this->managerB)
            ->getJson('/api/v1/materials?unassigned=1')
            ->assertOk();
        $this->assertNotContains('Shared Material', collect($after->json('data'))->pluck('name')->all());
    }

    public function test_similar_matches_case_insensitively_and_denies_non_managers(): void
    {
        $target = $this->material('Vinyl Roll', $this->categoryOne);
        $this->material('Sticker Paper', $this->categoryOne);

        $this->getJson('/api/v1/materials/similar?name=vinyl')->assertUnauthorized();

        foreach ([$this->owner, $this->managerA] as $actor) {
            $response = $this->actingAs($actor)
                ->getJson('/api/v1/materials/similar?name=vinyl')
                ->assertOk();

            $ids = collect($response->json('data'))->pluck('id')->all();
            $this->assertContains($target->id, $ids);
            $this->assertNotContains(Str::uuid()->toString(), $ids);
            $this->assertCount(1, $ids);
        }

        foreach ([$this->production, $this->cashier, $this->designer] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/materials/similar?name=vinyl')
                ->assertForbidden();
        }
    }

    public function test_production_material_response_omits_money_and_conversion_fields(): void
    {
        $material = $this->material('Production Vinyl', $this->categoryOne, [
            'purchase_unit' => 'roll',
            'conversion_factor' => '224',
        ]);
        $this->stock($material, $this->branchA, 5, 1);

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/materials')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $row = $response->json('data.0');

        $this->assertIsArray($row);
        $this->assertArrayNotHasKey('cost', $row);
        $this->assertArrayNotHasKey('price', $row);
        $this->assertArrayNotHasKey('purchase_unit', $row);
        $this->assertArrayNotHasKey('conversion_factor', $row);
        $this->assertSame('Production Vinyl', $row['name']);
        $this->assertSame('m2', $row['unit']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function material(string $name, ProductCategory $category, array $overrides = []): Material
    {
        return Material::create(array_merge([
            'name' => $name,
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 1000,
            'price' => 2000,
        ], $overrides));
    }

    private function stock(
        Material $material,
        Branch $branch,
        float $currentStock,
        float $minStock,
        bool $active = true,
    ): MaterialBranchStock {
        return MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $branch->id,
            'current_stock' => $currentStock,
            'min_stock' => $minStock,
            'is_active' => $active,
        ]);
    }
}
