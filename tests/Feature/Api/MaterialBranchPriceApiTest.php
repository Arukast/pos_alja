<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class MaterialBranchPriceApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $production;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 5,
            'min_stock' => 1,
            'price' => 2000,
            'cost' => 1000,
            'is_active' => true,
        ]);
    }

    public function test_guest_cannot_update_branch_price(): void
    {
        $this->patchJson($this->url(), [
            'branch_id' => $this->branchOne->id,
            'price' => '3000',
            'cost' => '1500',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_production_cannot_update_branch_price(): void
    {
        $this->actingAs($this->production)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchOne->id,
                'price' => '3000',
                'cost' => '1500',
            ])
            ->assertForbidden();

        $row = $this->branchOneStock();
        $this->assertSame('2000.00', $row->price);
        $this->assertSame('1000.00', $row->cost);
    }

    public function test_owner_full_reset_without_stock_row_returns_422(): void
    {
        Log::spy();

        $this->actingAs($this->owner)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchTwo->id,
                'price' => null,
                'cost' => null,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id')
            ->assertJsonPath('errors.branch_id.0', 'Stok cabang untuk bahan ini belum terdaftar.');

        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
        Log::shouldNotHaveReceived('error');
    }

    public function test_owner_can_set_only_cost(): void
    {
        $this->actingAs($this->owner)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchOne->id,
                'price' => null,
                'cost' => 5,
            ])
            ->assertOk()
            ->assertJsonPath('material.stocks.0.price', null)
            ->assertJsonPath('material.stocks.0.cost', '5.00');

        $row = $this->branchOneStock();
        $this->assertNull($row->price);
        $this->assertSame('5.00', $row->cost);
        $this->assertSame(5.0, (float) $row->current_stock);
        $this->assertSame(1.0, (float) $row->min_stock);
        $this->assertTrue((bool) $row->is_active);
    }

    public function test_owner_can_create_missing_row_with_only_price(): void
    {
        $this->actingAs($this->owner)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchTwo->id,
                'price' => '3000',
                'cost' => null,
            ])
            ->assertOk();

        $row = MaterialBranchStock::query()
            ->where('material_id', $this->material->id)
            ->where('branch_id', $this->branchTwo->id)
            ->firstOrFail();

        $this->assertSame('3000.00', $row->price);
        $this->assertNull($row->cost);
        $this->assertSame(0.0, (float) $row->current_stock);
        $this->assertSame(0.0, (float) $row->min_stock);
        $this->assertTrue((bool) $row->is_active);
    }

    public function test_owner_can_reset_existing_override_to_global_defaults(): void
    {
        $this->actingAs($this->owner)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchOne->id,
                'price' => null,
                'cost' => null,
            ])
            ->assertOk();

        $row = $this->branchOneStock();
        $this->assertNull($row->price);
        $this->assertNull($row->cost);
        $this->assertSame(5.0, (float) $row->current_stock);
        $this->assertSame(1.0, (float) $row->min_stock);
        $this->assertTrue((bool) $row->is_active);
    }

    public function test_owner_can_reset_existing_branch_overrides_to_global(): void
    {
        $this->branchOneStock()->update([
            'price' => 3000,
            'cost' => 1500,
        ]);

        $this->actingAs($this->owner)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchOne->id,
                'price' => null,
                'cost' => null,
            ])
            ->assertOk()
            ->assertJsonPath('material.stocks.0.price', null)
            ->assertJsonPath('material.stocks.0.cost', null)
            ->assertJsonPath('material.price', '2000.00')
            ->assertJsonPath('material.cost', '1000.00');

        $row = $this->branchOneStock();
        $this->assertNull($row->price);
        $this->assertNull($row->cost);

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->sole();

        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame([
            'price' => '3000.00',
            'cost' => '1500.00',
        ], $log->payload['before']);
        $this->assertSame([
            'price' => null,
            'cost' => null,
        ], $log->payload['after']);
    }

    public function test_manager_can_reset_own_branch_override_and_cross_branch_403(): void
    {
        $this->branchOneStock()->update([
            'price' => 3000,
            'cost' => 1500,
        ]);

        $branchTwoStock = MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 2,
            'min_stock' => 1,
            'price' => 4000,
            'cost' => 2000,
            'is_active' => true,
        ]);

        $this->actingAs($this->manager)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchTwo->id,
                'price' => null,
                'cost' => null,
            ])
            ->assertForbidden();

        $branchTwoFresh = $branchTwoStock->fresh();
        $this->assertNotNull($branchTwoFresh);
        $this->assertSame('4000.00', $branchTwoFresh->price);
        $this->assertSame('2000.00', $branchTwoFresh->cost);

        $this->actingAs($this->manager)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchOne->id,
                'price' => null,
                'cost' => null,
            ])
            ->assertOk()
            ->assertJsonPath('material.stocks.0.branch_id', $this->branchOne->id)
            ->assertJsonPath('material.stocks.0.price', null)
            ->assertJsonPath('material.stocks.0.cost', null)
            ->assertJsonPath('material.price', '2000.00')
            ->assertJsonPath('material.cost', '1000.00');

        $row = $this->branchOneStock();
        $this->assertNull($row->price);
        $this->assertNull($row->cost);
    }

    public function test_manager_foreign_branch_is_403(): void
    {
        $this->actingAs($this->manager)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchTwo->id,
                'price' => '3000',
                'cost' => '1500',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
        ]);
        $row = $this->branchOneStock();
        $this->assertSame('2000.00', $row->price);
        $this->assertSame('1000.00', $row->cost);
    }

    public function test_branchless_manager_is_403(): void
    {
        $branchlessManager = $this->user('manager', null);

        $this->actingAs($branchlessManager)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchOne->id,
                'price' => '3000',
                'cost' => '1500',
            ])
            ->assertForbidden();

        $row = $this->branchOneStock();
        $this->assertSame('2000.00', $row->price);
        $this->assertSame('1000.00', $row->cost);
    }

    public function test_manager_omitting_branch_updates_own_branch(): void
    {
        $this->actingAs($this->manager)
            ->patchJson($this->url(), [
                'price' => '3000',
                'cost' => '1500',
            ])
            ->assertOk();

        $row = $this->branchOneStock();
        $this->assertSame('3000.00', $row->price);
        $this->assertSame('1500.00', $row->cost);
    }

    public function test_audit_records_before_and_after_prices(): void
    {
        $this->actingAs($this->owner)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchOne->id,
                'price' => '3000',
                'cost' => '1500',
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame([
            'price' => '2000.00',
            'cost' => '1000.00',
        ], $log->payload['before']);
        $this->assertSame([
            'price' => '3000.00',
            'cost' => '1500.00',
        ], $log->payload['after']);
    }

    public function test_soft_deleted_branch_is_422(): void
    {
        $this->branchTwo->delete();

        $this->actingAs($this->owner)
            ->patchJson($this->url(), [
                'branch_id' => $this->branchTwo->id,
                'price' => '3000',
                'cost' => '1500',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
        ]);
    }

    public function test_owner_must_name_a_branch(): void
    {
        $this->actingAs($this->owner)
            ->patchJson($this->url(), [
                'price' => '3000',
                'cost' => '1500',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    private function url(): string
    {
        return "/api/v1/materials/{$this->material->id}/branch-price";
    }

    private function branchOneStock(): MaterialBranchStock
    {
        return MaterialBranchStock::query()
            ->where('material_id', $this->material->id)
            ->where('branch_id', $this->branchOne->id)
            ->firstOrFail();
    }
}
