<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class MaterialWriteScopeApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchA;

    private Branch $branchB;

    private User $owner;

    private User $manager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchA = $this->branch('Branch A');
        $this->branchB = $this->branch('Branch B');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchA);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchA);
        $this->designer = $this->user('designer', $this->branchA);
        $this->production = $this->user('production', $this->branchA);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'lembar',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $this->stock($this->branchA, 5, 1);
    }

    public function test_guest_gets_401_on_restock_and_activate(): void
    {
        $this->postJson($this->stockUrl(), ['quantity' => 1])->assertUnauthorized();
        $this->postJson($this->activateUrl(), ['branch_id' => $this->branchA->id])->assertUnauthorized();

        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_wrong_roles_cannot_restock_or_activate(): void
    {
        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson($this->stockUrl(), [
                    'quantity' => 3,
                    'branch_id' => $this->branchA->id,
                ])
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson($this->activateUrl(), ['branch_id' => $this->branchA->id])
                ->assertForbidden();
        }

        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_manager_cannot_restock_another_branch(): void
    {
        $this->actingAs($this->manager)
            ->postJson($this->stockUrl(), [
                'quantity' => 3,
                'branch_id' => $this->branchB->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchB->id,
        ]);
    }

    public function test_branchless_manager_cannot_restock_or_activate(): void
    {
        $this->actingAs($this->branchlessManager)
            ->postJson($this->stockUrl(), [
                'quantity' => 3,
                'branch_id' => $this->branchA->id,
            ])
            ->assertForbidden();

        $this->actingAs($this->branchlessManager)
            ->postJson($this->activateUrl(), ['branch_id' => $this->branchA->id])
            ->assertForbidden();

        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_owner_must_name_a_branch_to_restock(): void
    {
        $this->actingAs($this->owner)
            ->postJson($this->stockUrl(), ['quantity' => 3])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cabang wajib diisi.');

        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_restock_rejects_soft_deleted_branch(): void
    {
        $this->branchA->delete();

        $this->actingAs($this->owner)
            ->postJson($this->stockUrl(), [
                'quantity' => 3,
                'branch_id' => $this->branchA->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);

        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_manager_cannot_activate_another_branch(): void
    {
        $this->actingAs($this->manager)
            ->postJson($this->activateUrl(), ['branch_id' => $this->branchB->id])
            ->assertForbidden();

        $this->assertDatabaseCount('stock_ledgers', 0);
        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchB->id,
        ]);
    }

    public function test_owner_must_name_a_branch_to_activate(): void
    {
        $this->actingAs($this->owner)
            ->postJson($this->activateUrl(), [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cabang wajib diisi.');

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_activate_rejects_soft_deleted_branch(): void
    {
        $this->branchB->delete();

        $this->actingAs($this->owner)
            ->postJson($this->activateUrl(), ['branch_id' => $this->branchB->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);

        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchB->id,
        ]);
    }

    public function test_manager_restocks_own_branch_and_production_sees_no_money(): void
    {
        $response = $this->actingAs($this->manager)
            ->postJson($this->stockUrl(), ['quantity' => 3, 'notes' => 'Restock'])
            ->assertOk();

        $this->assertEquals(8, (float) $response->json('material.current_stock'));

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchA->id,
            'current_stock' => 8,
        ]);
        $this->assertDatabaseHas('stock_ledgers', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchA->id,
            'type' => 'restock',
            'added_stock' => 3,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'branch_id' => $this->branchA->id,
            'user_id' => $this->manager->id,
            'action' => 'STOCK',
        ]);

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/materials?branch_id=all')
            ->assertOk();

        $rows = $response->json('data');

        $this->assertNotEmpty($rows);

        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('cost', $row);
            $this->assertArrayNotHasKey('price', $row);
        }
    }

    private function stockUrl(): string
    {
        return "/api/v1/materials/{$this->material->id}/stock";
    }

    private function activateUrl(): string
    {
        return "/api/v1/materials/{$this->material->id}/activate";
    }

    private function stock(Branch $branch, float $current, float $minimum): MaterialBranchStock
    {
        return MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $branch->id,
            'current_stock' => $current,
            'min_stock' => $minimum,
        ]);
    }
}
