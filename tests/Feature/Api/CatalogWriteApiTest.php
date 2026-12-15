<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class CatalogWriteApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private ProductCategory $category;

    private Product $product;

    private Material $material;

    private Material $otherMaterial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $this->product = Product::forceCreate([
            'name' => 'Vinyl Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->category->id,
            'branch_id' => $this->branchOne->id,
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $this->otherMaterial = Material::create([
            'name' => 'Paper Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 500,
            'price' => 1000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 5,
            'min_stock' => 1,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 7,
            'min_stock' => 1,
        ]);
    }

    public function test_owner_creates_material_and_initializes_all_branch_stock(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/materials', [
                'name' => 'New Vinyl',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'unit' => 'roll',
                'cost' => 1000,
                'price' => 2000,
                'initial_stock' => 10,
                'min_stock' => 2,
            ])
            ->assertCreated()
            ->assertJsonPath('material.is_active', true);

        $this->assertDatabaseCount('material_branch_stock', 4);
        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $response->json('material.id'),
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
        ]);
        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $response->json('material.id'),
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 10,
        ]);

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Material::class)
            ->where('model_id', $response->json('material.id'))
            ->firstOrFail();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame('Membuat bahan: New Vinyl', $log->description);
        $this->assertSame([
            'name' => 'New Vinyl',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'dimensions' => null,
            'unit' => 'roll',
            'purchase_unit' => null,
            'conversion_factor' => '1.0000',
            'cost' => '1000.00',
            'price' => '2000.00',
        ], $log->payload['after']);
    }

    public function test_material_create_requires_a_unit_from_the_fixed_set(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/materials', [
                'name' => 'Unitless',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/materials', [
                'name' => 'Unknown Unit',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'unit' => 'sheet',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/materials', [
                'name' => 'Measured Vinyl',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'unit' => 'm2',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('material.unit', 'm2');

        $this->assertDatabaseHas('materials', [
            'name' => 'Measured Vinyl',
            'unit' => 'm2',
        ]);
    }

    public function test_material_update_accepts_an_optional_unit_and_rejects_unknown_units(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'name' => 'Vinyl Roll',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertOk()
            ->assertJsonPath('material.unit', 'pcs');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'name' => 'Vinyl Roll',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'unit' => 'kg',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertOk()
            ->assertJsonPath('material.unit', 'kg');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'name' => 'Vinyl Roll',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'unit' => 'sheet',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit');

        $this->assertDatabaseHas('materials', [
            'id' => $this->material->id,
            'unit' => 'kg',
        ]);

        $logs = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->get();

        $this->assertCount(2, $logs);

        $kilograms = $logs->first(
            fn (ActivityLog $log): bool => $log->payload['after']['unit'] === 'kg'
        );

        $this->assertNotNull($kilograms);
        $this->assertSame('pcs', $kilograms->payload['before']['unit']);
        $this->assertSame('kg', $kilograms->payload['after']['unit']);
        $this->assertSame('1000.00', $kilograms->payload['before']['cost']);
        $this->assertSame('2000.00', $kilograms->payload['after']['price']);
    }

    public function test_manager_creates_material_only_for_own_branch(): void
    {
        $response = $this->actingAs($this->manager)
            ->postJson('/api/v1/materials', [
                'name' => 'Manager Vinyl',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'unit' => 'roll',
                'cost' => 1000,
                'price' => 2000,
                'initial_stock' => 4,
                'min_stock' => 1,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $response->json('material.id'),
            'branch_id' => $this->branchOne->id,
        ]);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $response->json('material.id'),
            'branch_id' => $this->branchTwo->id,
        ]);

        $this->actingAs($this->cashier)
            ->postJson('/api/v1/materials', [
                'name' => 'Nope',
                'product_category_id' => $this->category->id,
                'unit' => 'pcs',
            ])
            ->assertForbidden();
    }

    public function test_similar_material_lookup_returns_matches(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/materials/similar?name=Vinyl')
            ->assertOk()
            ->assertJsonFragment(['id' => $this->material->id]);
    }

    public function test_restock_writes_the_manager_branch_stock_and_audit(): void
    {
        $this->actingAs($this->manager)
            ->postJson("/api/v1/materials/{$this->material->id}/stock", [
                'quantity' => 3,
                'notes' => 'Restock',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertOk();

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 8,
        ]);
        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 7,
        ]);
        $this->assertDatabaseHas('stock_ledgers', [
            'material_id' => $this->material->id,
            'added_stock' => 3,
        ]);

        $ledger = StockLedger::query()
            ->where('material_id', $this->material->id)
            ->where('branch_id', $this->branchOne->id)
            ->where('type', 'restock')
            ->firstOrFail();

        $log = ActivityLog::query()
            ->where('action', 'STOCK')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->firstOrFail();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(3.0, (float) $log->payload['quantity']);
        $this->assertSame(5.0, (float) $log->payload['stock_before']);
        $this->assertSame(8.0, (float) $log->payload['stock_after']);
        $this->assertSame(3.0, (float) $log->payload['delta']);
        $this->assertSame('Restock', $log->payload['notes']);
        $this->assertSame($this->branchOne->id, $log->payload['branch_id']);
        $this->assertSame($ledger->id, $log->payload['ledger_id']);
    }

    public function test_global_material_delete_is_owner_only(): void
    {
        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/materials/{$this->material->id}")
            ->assertForbidden();

        $this->assertDatabaseCount('activity_logs', 0);

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/materials/{$this->material->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('materials', ['id' => $this->material->id]);

        $log = ActivityLog::query()
            ->where('action', 'DELETE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->firstOrFail();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame('Menghapus bahan: Vinyl Roll', $log->description);
        $this->assertSame('Vinyl Roll', $log->payload['before']['name']);
        $this->assertSame('roll', $log->payload['before']['type']);
        $this->assertSame('1000.00', $log->payload['before']['cost']);
        $this->assertSame('2000.00', $log->payload['before']['price']);
        $this->assertNull($log->payload['after']);
    }

    public function test_manager_cannot_update_global_material_master(): void
    {
        $this->actingAs($this->manager)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'name' => 'Manager Rename',
                'product_category_id' => $this->category->id,
                'cost' => 1,
                'price' => 2,
            ])
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'name' => 'Owner Rename',
                'product_category_id' => $this->category->id,
                'cost' => 1200,
                'price' => 2400,
            ])
            ->assertOk()
            ->assertJsonPath('material.cost', '1200.00')
            ->assertJsonPath('material.price', '2400.00');
    }

    public function test_material_restore_keeps_branch_stock(): void
    {
        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/materials/{$this->material->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('materials', ['id' => $this->material->id]);
        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 5,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->material->id}/restore")
            ->assertOk();

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 5,
        ]);

        $log = ActivityLog::query()
            ->where('action', 'RESTORE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->firstOrFail();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame('Memulihkan bahan: Vinyl Roll', $log->description);
        $this->assertSame('Vinyl Roll', $log->payload['after']['name']);
        $this->assertSame('1000.00', $log->payload['after']['cost']);
        $this->assertSame('2000.00', $log->payload['after']['price']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->material->id}/restore")
            ->assertOk();

        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'RESTORE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->count());
    }

    public function test_activate_material_writes_activate_audit(): void
    {
        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->otherMaterial->id}/activate", [
                'branch_id' => $this->branchOne->id,
                'initial_stock' => 4,
                'min_stock' => 2,
            ])
            ->assertOk();

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->otherMaterial->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 4,
            'min_stock' => 2,
        ]);

        $first = ActivityLog::query()
            ->where('action', 'ACTIVATE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->otherMaterial->id)
            ->firstOrFail();

        $this->assertSame($this->owner->id, $first->user_id);
        $this->assertSame($this->branchOne->id, $first->payload['branch_id']);
        $this->assertTrue($first->payload['created_stock_row']);
        $this->assertSame(4.0, (float) $first->payload['initial_stock']);
        $this->assertSame(2.0, (float) $first->payload['min_stock']);
        $this->assertSame(0.0, (float) $first->payload['stock_before']);
        $this->assertSame(4.0, (float) $first->payload['stock_after']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->otherMaterial->id}/activate", [
                'branch_id' => $this->branchOne->id,
                'initial_stock' => 9,
                'min_stock' => 3,
            ])
            ->assertOk();

        $logs = ActivityLog::query()
            ->where('action', 'ACTIVATE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->otherMaterial->id)
            ->get();

        $this->assertCount(2, $logs);

        $second = $logs->first(
            fn (ActivityLog $log): bool => $log->payload['created_stock_row'] === false
        );

        $this->assertNotNull($second);
        $this->assertSame(4.0, (float) $second->payload['stock_before']);
        $this->assertSame(4.0, (float) $second->payload['stock_after']);
        $this->assertSame(0.0, (float) $second->payload['initial_stock']);
        $this->assertSame(2.0, (float) $second->payload['min_stock']);
    }

    public function test_manager_material_list_hides_other_branch_stock(): void
    {
        $managerResponse = $this->actingAs($this->manager)
            ->getJson('/api/v1/materials')
            ->assertOk();

        $managerRow = collect($managerResponse->json('data'))->firstWhere('id', $this->material->id);

        $this->assertCount(1, $managerRow['stocks']);
        $this->assertSame($this->branchOne->id, $managerRow['stocks'][0]['branch_id']);

        $ownerResponse = $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id=all')
            ->assertOk();

        $ownerRow = collect($ownerResponse->json('data'))->firstWhere('id', $this->material->id);

        $this->assertCount(2, $ownerRow['stocks']);
    }

    public function test_manager_branch_price_write_is_forced_or_rejected(): void
    {
        $payload = ['branch_id' => $this->branchOne->id, 'price' => '15000', 'cost' => '7000'];

        $this->patchJson("/api/v1/materials/{$this->material->id}/branch-price", $payload)
            ->assertUnauthorized();

        $this->actingAs($this->manager)->patchJson("/api/v1/materials/{$this->material->id}/branch-price", $payload)
            ->assertOk()->assertJsonPath('material.stocks.0.price', '15000.00');
        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id, 'branch_id' => $this->branchOne->id,
            'price' => 15000, 'cost' => 7000,
        ]);

        $this->actingAs($this->manager)->patchJson("/api/v1/materials/{$this->material->id}/branch-price", [
            'branch_id' => $this->branchTwo->id, 'price' => '1', 'cost' => '1',
        ])->assertForbidden();

        $this->actingAs($this->user('cashier', $this->branchOne))->patchJson(
            "/api/v1/materials/{$this->material->id}/branch-price", $payload)->assertForbidden();
        $this->actingAs($this->user('manager', null))->patchJson(
            "/api/v1/materials/{$this->material->id}/branch-price", $payload)->assertForbidden();
        $this->actingAs($this->owner)->patchJson("/api/v1/materials/{$this->material->id}/branch-price", [
            'branch_id' => $this->branchTwo->id, 'price' => '1', 'cost' => '1',
        ])->assertOk();
        $this->actingAs($this->owner)->patchJson("/api/v1/materials/{$this->material->id}/branch-price", [
            'branch_id' => $this->branchOne->id, 'price' => '-1', 'cost' => '0',
        ])->assertStatus(422)->assertJsonValidationErrors('price');
    }

    public function test_branch_price_override_is_visible_without_touching_the_global_master(): void
    {
        $this->actingAs($this->manager)
            ->patchJson("/api/v1/materials/{$this->material->id}/branch-price", [
                'branch_id' => $this->branchOne->id, 'price' => '15000', 'cost' => '7000',
            ])
            ->assertOk()
            ->assertJsonPath('material.price', '15000.00')
            ->assertJsonPath('material.cost', '7000.00')
            ->assertJsonPath('material.stocks.0.price', '15000.00')
            ->assertJsonPath('material.stocks.0.cost', '7000.00');

        $this->assertDatabaseHas('materials', [
            'id' => $this->material->id, 'price' => 2000, 'cost' => 1000,
        ]);

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/materials/{$this->material->id}/branch-price", [
                'branch_id' => $this->branchOne->id, 'price' => '15000', 'cost' => '7000',
            ])
            ->assertOk()
            ->assertJsonPath('material.price', '15000.00')
            ->assertJsonPath('material.cost', '7000.00');

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->firstOrFail();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame('Memperbarui harga bahan di cabang: Vinyl Roll', $log->description);
        $this->assertSame(['price' => null, 'cost' => null], $log->payload['before']);
        $this->assertSame(['price' => '15000.00', 'cost' => '7000.00'], $log->payload['after']);

        $this->actingAs($this->manager)->getJson('/api/v1/materials')
            ->assertOk()
            ->assertJsonPath('data.0.price', '15000.00')
            ->assertJsonPath('data.0.cost', '7000.00')
            ->assertJsonPath('data.0.stocks.0.price', '15000.00');

        $ownerAll = $this->actingAs($this->owner)->getJson('/api/v1/materials?branch_id=all&search=Vinyl')
            ->assertOk()
            ->assertJsonPath('data.0.price', '2000.00')
            ->assertJsonPath('data.0.cost', '1000.00')
            ->json('data.0.stocks');

        $branchOneStock = collect($ownerAll)->firstWhere('branch_id', $this->branchOne->id);

        $this->assertNotNull($branchOneStock);
        $this->assertSame('15000.00', $branchOneStock['price']);
        $this->assertSame('7000.00', $branchOneStock['cost']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/materials?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('data.0.price', '15000.00')
            ->assertJsonPath('data.0.cost', '7000.00');

        $this->actingAs($this->user('production', $this->branchOne))
            ->getJson('/api/v1/materials')
            ->assertOk()
            ->assertJsonMissingPath('data.0.price')
            ->assertJsonMissingPath('data.0.cost')
            ->assertJsonMissingPath('data.0.stocks.0.price')
            ->assertJsonMissingPath('data.0.stocks.0.cost');
    }

    public function test_owner_creates_attributes_in_selected_branches(): void
    {
        $first = $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy',
                'type' => 'finishing',
                'branch_id' => $this->branchOne->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.branch_id', $this->branchOne->id)
            ->json('attribute');

        $this->assertDatabaseHas('attributes', [
            'id' => $first['id'],
            'branch_id' => $this->branchOne->id,
        ]);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Matte',
                'type' => 'display',
                'branch_id' => $this->branchTwo->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.branch_id', $this->branchTwo->id);
    }

    public function test_manager_attribute_create_is_forced_or_rejected_by_branch(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy',
                'type' => 'finishing',
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.branch_id', $this->branchOne->id);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy Own',
                'type' => 'finishing',
                'branch_id' => $this->branchOne->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.branch_id', $this->branchOne->id);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy Null Branch',
                'type' => 'finishing',
                'branch_id' => null,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.branch_id', $this->branchOne->id);

        $this->assertDatabaseMissing('attributes', [
            'name' => 'Glossy Null Branch',
            'branch_id' => null,
        ]);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy Other',
                'type' => 'finishing',
                'branch_id' => $this->branchTwo->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('attributes', ['name' => 'Glossy Other']);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy Unknown',
                'type' => 'finishing',
                'branch_id' => (string) Str::uuid(),
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $branchlessManager = $this->user('manager', null);

        $this->actingAs($branchlessManager)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy Branchless',
                'type' => 'finishing',
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('attributes', ['name' => 'Glossy Branchless']);
    }

    public function test_manager_updates_only_own_branch_attributes(): void
    {
        $own = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);
        $other = Attribute::create([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Matte',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);
        $shared = Attribute::create([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Shared',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/attributes/{$own->id}", [
                'name' => 'Glossy Updated',
                'type' => 'display',
                'price' => 6000,
                'cost' => 2500,
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('attribute.type', 'display')
            ->assertJsonPath('attribute.price', '6000.00')
            ->assertJsonPath('attribute.cost', '2500.00')
            ->assertJsonPath('attribute.is_active', false);

        $branchlessManager = $this->user('manager', null);

        $this->actingAs($branchlessManager)
            ->putJson("/api/v1/attributes/{$own->id}", [
                'name' => 'Glossy Branchless',
                'type' => 'display',
                'price' => 6000,
                'cost' => 2500,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('attributes', [
            'id' => $own->id,
            'name' => 'Glossy Updated',
        ]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/attributes/{$shared->id}", [
                'name' => 'Shared Updated',
                'type' => 'display',
                'price' => 6000,
                'cost' => 2500,
            ])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->putJson("/api/v1/attributes/{$other->id}", [
                'name' => 'Matte Updated',
                'type' => 'display',
                'price' => 6000,
                'cost' => 2500,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('attributes', ['id' => $shared->id, 'name' => 'Shared']);
        $this->assertDatabaseHas('attributes', ['id' => $other->id, 'name' => 'Matte']);
    }

    public function test_manager_cannot_move_an_attribute_to_another_branch(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/attributes/{$attribute->id}", [
                'name' => 'Glossy Moved',
                'type' => 'display',
                'branch_id' => $this->branchTwo->id,
                'price' => 6000,
                'cost' => 2500,
            ])
            ->assertOk()
            ->assertJsonPath('attribute.branch_id', $this->branchOne->id);

        $this->assertDatabaseHas('attributes', [
            'id' => $attribute->id,
            'branch_id' => $this->branchOne->id,
        ]);
    }

    public function test_attribute_delete_endpoint_is_removed(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $this->deleteJson("/api/v1/attributes/{$attribute->id}")
            ->assertNotFound();

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/attributes/{$attribute->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('attributes', ['id' => $attribute->id]);
    }

    public function test_attribute_writes_are_owner_or_manager_only(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $designer = $this->user('designer', $this->branchOne);
        $production = $this->user('production', $this->branchOne);

        foreach ([$this->cashier, $designer, $production] as $actor) {
            $this->actingAs($actor)
                ->postJson('/api/v1/attributes', [
                    'name' => 'Glossy Blocked',
                    'type' => 'finishing',
                    'price' => 5000,
                    'cost' => 2000,
                ])
                ->assertForbidden();

            $this->actingAs($actor)
                ->putJson("/api/v1/attributes/{$attribute->id}", [
                    'name' => 'Glossy Blocked',
                    'type' => 'finishing',
                    'price' => 5000,
                    'cost' => 2000,
                ])
                ->assertForbidden();
        }
    }

    public function test_attribute_write_endpoints_require_authentication(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $this->postJson('/api/v1/attributes', [
            'name' => 'Guest',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ])->assertUnauthorized();

        $this->putJson("/api/v1/attributes/{$attribute->id}", [
            'name' => 'Guest',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ])->assertUnauthorized();
    }

    public function test_attribute_create_requires_an_active_type(): void
    {
        $type = AttributeType::create([
            'name' => 'Packaging',
            'slug' => 'packaging',
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Box',
                'type' => 'packaging',
                'branch_id' => $this->branchOne->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.type_name', 'Packaging');

        $type->update(['is_active' => false]);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Box Inactive',
                'type' => 'packaging',
                'branch_id' => $this->branchOne->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Box Unknown',
                'type' => 'unknown-type',
                'branch_id' => $this->branchOne->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertDatabaseMissing('attributes', ['name' => 'Box Inactive']);
        $this->assertDatabaseMissing('attributes', ['name' => 'Box Unknown']);
    }

    public function test_attribute_update_may_keep_its_current_inactive_type(): void
    {
        $type = AttributeType::create([
            'name' => 'Packaging',
            'slug' => 'packaging',
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Box',
            'type' => 'packaging',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $type->update(['is_active' => false]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/attributes/{$attribute->id}", [
                'name' => 'Box Updated',
                'type' => 'packaging',
                'price' => 6000,
                'cost' => 2500,
            ])
            ->assertOk()
            ->assertJsonPath('attribute.type', 'packaging')
            ->assertJsonPath('attribute.type_name', 'Packaging')
            ->assertJsonPath('attribute.price', '6000.00');

        $this->assertDatabaseHas('attributes', [
            'id' => $attribute->id,
            'name' => 'Box Updated',
            'type' => 'packaging',
        ]);
    }

    public function test_attribute_update_rejects_a_different_inactive_type(): void
    {
        AttributeType::create([
            'name' => 'Packaging',
            'slug' => 'packaging',
            'sort_order' => 10,
            'is_active' => true,
        ]);

        AttributeType::create([
            'name' => 'Emboss',
            'slug' => 'emboss',
            'sort_order' => 11,
            'is_active' => false,
        ]);

        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Box',
            'type' => 'packaging',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/attributes/{$attribute->id}", [
                'name' => 'Box Emboss',
                'type' => 'emboss',
                'price' => 6000,
                'cost' => 2500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertDatabaseHas('attributes', [
            'id' => $attribute->id,
            'name' => 'Box',
            'type' => 'packaging',
        ]);
    }

    public function test_attribute_update_can_change_to_another_active_type(): void
    {
        AttributeType::create([
            'name' => 'Packaging',
            'slug' => 'packaging',
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Box',
            'type' => 'packaging',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/attributes/{$attribute->id}", [
                'name' => 'Box Display',
                'type' => 'display',
                'price' => 6000,
                'cost' => 2500,
            ])
            ->assertOk()
            ->assertJsonPath('attribute.type', 'display')
            ->assertJsonPath('attribute.type_name', 'Display');

        $this->assertDatabaseHas('attributes', [
            'id' => $attribute->id,
            'type' => 'display',
        ]);
    }

    public function test_cut_attribute_round_trips_and_reports_potong(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Half Cut',
            'type' => 'cut',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $rows = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes')
            ->assertOk()
            ->json('data');

        $row = collect($rows)->firstWhere('id', $attribute->id);

        $this->assertNotNull($row);
        $this->assertSame('Potong', $row['type_name']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/attributes/{$attribute->id}", [
                'name' => 'Half Cut Updated',
                'type' => 'cut',
                'price' => 5500,
                'cost' => 2200,
            ])
            ->assertOk()
            ->assertJsonPath('attribute.type_name', 'Potong');
    }

    public function test_custom_type_attribute_reports_type_name(): void
    {
        AttributeType::create([
            'name' => 'Packaging',
            'slug' => 'packaging',
            'sort_order' => 10,
            'is_active' => true,
        ]);

        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Box',
                'type' => 'packaging',
                'branch_id' => $this->branchOne->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.type_name', 'Packaging')
            ->json('attribute');

        $rows = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes')
            ->assertOk()
            ->json('data');

        $row = collect($rows)->firstWhere('id', $created['id']);

        $this->assertNotNull($row);
        $this->assertSame('Packaging', $row['type_name']);
    }

    public function test_attribute_type_allow_multiple_persists_true_false_and_defaults_false(): void
    {
        $default = $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', ['name' => 'Catalog Default Type'])
            ->assertCreated()
            ->assertJsonPath('attribute_type.allow_multiple', false)
            ->json('attribute_type');

        $this->assertDatabaseHas('attribute_types', [
            'id' => $default['id'],
            'allow_multiple' => false,
        ]);

        $multiple = $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', [
                'name' => 'Catalog Multi Type',
                'allow_multiple' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute_type.allow_multiple', true)
            ->json('attribute_type');

        $this->assertDatabaseHas('attribute_types', [
            'id' => $multiple['id'],
            'allow_multiple' => true,
        ]);

        $single = $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', [
                'name' => 'Catalog Single Type',
                'allow_multiple' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute_type.allow_multiple', false)
            ->json('attribute_type');

        $this->assertDatabaseHas('attribute_types', [
            'id' => $single['id'],
            'allow_multiple' => false,
        ]);

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attribute-types/catalog-multi-type', [
                'name' => 'Catalog Multi Type',
                'allow_multiple' => false,
            ])
            ->assertOk()
            ->assertJsonPath('attribute_type.allow_multiple', false);

        $this->assertDatabaseHas('attribute_types', [
            'slug' => 'catalog-multi-type',
            'allow_multiple' => false,
        ]);

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attribute-types/catalog-single-type', [
                'name' => 'Catalog Single Type',
                'allow_multiple' => true,
            ])
            ->assertOk()
            ->assertJsonPath('attribute_type.allow_multiple', true);

        $this->assertDatabaseHas('attribute_types', [
            'slug' => 'catalog-single-type',
            'allow_multiple' => true,
        ]);

        $rows = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/attribute-types')
                ->assertOk()
                ->json('data')
        )->keyBy('slug');

        $this->assertFalse($rows['catalog-default-type']['allow_multiple']);
        $this->assertFalse($rows['catalog-multi-type']['allow_multiple']);
        $this->assertTrue($rows['catalog-single-type']['allow_multiple']);
    }

    public function test_attribute_type_name_falls_back_to_the_raw_slug(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Orphan',
            'type' => 'orphan',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $rows = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes')
            ->assertOk()
            ->json('data');

        $row = collect($rows)->firstWhere('id', $attribute->id);

        $this->assertNotNull($row);
        $this->assertSame('orphan', $row['type_name']);
    }

    public function test_removed_pricing_matrix_routes_are_tombstoned(): void
    {
        $id = (string) Str::uuid();

        foreach ([$this->owner, $this->manager] as $user) {
            $this->actingAs($user)->getJson('/api/v1/pricing')->assertNotFound();
            $this->actingAs($user)->postJson('/api/v1/pricing', [])->assertNotFound();
            $this->actingAs($user)->postJson('/api/v1/pricing/clone-tiers', [])->assertNotFound();
            $this->actingAs($user)->putJson("/api/v1/pricing/{$id}", [])->assertNotFound();
            $this->actingAs($user)->deleteJson("/api/v1/pricing/{$id}")->assertNotFound();
        }
    }

    public function test_catalog_write_endpoints_require_authentication(): void
    {
        foreach (['/materials', '/categories', '/attributes', '/product-quantity-discounts'] as $path) {
            $this->postJson('/api/v1'.$path, [])->assertUnauthorized();
        }

        $this->getJson('/api/v1/categories')->assertUnauthorized();
        $this->putJson("/api/v1/categories/{$this->category->id}", ['name' => 'Guest'])
            ->assertUnauthorized();
    }

    public function test_catalog_write_validation_errors_are_422(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'name' => 'Ignored Legacy Fields',
                'calculation_archetype' => 'not-real',
                'allowed_attribute_types' => ['finishing'],
            ])
            ->assertCreated()
            ->assertJsonPath('category.name', 'Ignored Legacy Fields')
            ->assertJsonMissingPath('category.calculation_archetype')
            ->assertJsonMissingPath('category.allowed_attribute_types');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Invalid',
                'type' => 'not-real',
                'price' => 1000,
                'cost' => 500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Negative Price',
                'type' => 'finishing',
                'price' => -1,
                'cost' => 500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('price');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Missing Cost',
                'type' => 'display',
                'price' => 1000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cost');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('discount_percent');
    }

    public function test_product_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/products')->assertUnauthorized();
        $this->postJson('/api/v1/products', [])->assertUnauthorized();
        $this->putJson("/api/v1/products/{$this->product->id}", [])->assertUnauthorized();
        $this->deleteJson("/api/v1/products/{$this->product->id}")->assertUnauthorized();
        $this->postJson("/api/v1/products/{$this->product->id}/restore")->assertUnauthorized();
    }

    public function test_owner_can_create_update_delete_and_restore_products(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Banner Baru',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'm2',
                'material_ids' => [$this->material->id],
            ])
            ->assertCreated()
            ->assertJsonPath('product.is_active', true)
            ->assertJsonPath('product.material_ids.0', $this->material->id)
            ->assertJsonPath('product.materials.0.id', $this->material->id)
            ->json('product');

        $this->assertDatabaseHas('material_product', [
            'product_id' => $created['id'],
            'material_id' => $this->material->id,
        ]);

        $createLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Product::class)
            ->where('model_id', $created['id'])
            ->first();

        $this->assertNotNull($createLog);
        $this->assertSame([$this->material->id], $createLog->payload['material_ids']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", [
                'name' => 'Banner Baru Updated',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'is_active' => false,
                'material_ids' => [$this->otherMaterial->id],
                'tiers' => [],
            ])
            ->assertOk()
            ->assertJsonPath('product.is_active', false)
            ->assertJsonPath('product.selling_unit', 'pcs')
            ->assertJsonPath('product.material_ids.0', $this->otherMaterial->id);

        $this->assertDatabaseMissing('material_product', [
            'product_id' => $created['id'],
            'material_id' => $this->material->id,
        ]);
        $this->assertDatabaseHas('material_product', [
            'product_id' => $created['id'],
            'material_id' => $this->otherMaterial->id,
        ]);

        $updateLog = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Product::class)
            ->where('model_id', $created['id'])
            ->first();

        $this->assertNotNull($updateLog);
        $this->assertTrue((bool) $updateLog->payload['before']['is_active']);
        $this->assertFalse((bool) $updateLog->payload['after']['is_active']);
        $this->assertSame([$this->material->id], $updateLog->payload['before']['material_ids']);
        $this->assertSame([$this->otherMaterial->id], $updateLog->payload['after']['material_ids']);

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/products/{$created['id']}")
            ->assertNoContent();

        $this->assertSoftDeleted('products', ['id' => $created['id']]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'DELETE',
            'model_type' => Product::class,
            'model_id' => $created['id'],
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$created['id']}/restore")
            ->assertOk()
            ->assertJsonPath('product.deleted_at', null);

        $this->assertNotSoftDeleted('products', ['id' => $created['id']]);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'RESTORE',
            'model_type' => Product::class,
            'model_id' => $created['id'],
        ]);
    }

    public function test_manager_can_write_own_branch_products_but_not_another_branch(): void
    {
        $own = $this->actingAs($this->manager)->postJson('/api/v1/products', [
            'name' => 'Manager Product', 'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs', 'price' => '12500', 'cost' => '5000',
        ])->assertCreated()->assertJsonPath('product.branch_id', $this->branchOne->id);

        $this->actingAs($this->manager)->postJson('/api/v1/products', [
            'name' => 'Spoofed', 'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs', 'branch_id' => $this->branchTwo->id,
        ])->assertForbidden();

        $this->actingAs($this->manager)->putJson("/api/v1/products/{$own->json('product.id')}", [
            'name' => 'Spoofed Update', 'product_category_id' => $this->category->id,
            'branch_id' => $this->branchTwo->id,
        ])->assertForbidden();

        $this->actingAs($this->manager)->deleteJson("/api/v1/products/{$own->json('product.id')}")->assertForbidden();
        $this->actingAs($this->manager)->postJson("/api/v1/products/{$own->json('product.id')}/restore")->assertForbidden();

        $foreign = Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Foreign Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        // No branch_id in the payload: the 403 must come from the policy's record check.
        $this->actingAs($this->manager)->putJson("/api/v1/products/{$foreign->id}", [
            'name' => 'Foreign Spoofed Update',
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
        ])->assertForbidden();

        $this->assertDatabaseMissing('products', ['name' => 'Foreign Spoofed Update']);
        $this->assertDatabaseHas('products', ['id' => $foreign->id, 'name' => 'Foreign Product']);
        $this->assertDatabaseMissing('products', ['name' => 'Spoofed']);
        $this->assertDatabaseHas('products', ['id' => $own->json('product.id'), 'name' => 'Manager Product']);
    }

    public function test_branchless_manager_denied_and_production_has_no_money_keys(): void
    {
        $payload = ['name' => 'Blocked', 'product_category_id' => $this->category->id, 'selling_unit' => 'pcs'];
        $this->actingAs($this->user('manager', null))->postJson('/api/v1/products', $payload)->assertForbidden();
        $this->actingAs($this->user('designer', $this->branchOne))->postJson('/api/v1/products', $payload)->assertForbidden();
        $this->actingAs($this->user('production', $this->branchOne))->postJson('/api/v1/products', $payload)->assertForbidden();

        $json = $this->actingAs($this->user('production', $this->branchOne))
            ->getJson('/api/v1/products')->assertOk()->json();
        foreach (['price', 'cost', 'tiers'] as $key) {
            $this->assertArrayNotHasKey($key, $json['data'][0]);
        }
    }

    public function test_product_update_audit_snapshot_includes_yields_and_overrides(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $this->product->materials()->attach($this->material->id, ['yield_quantity' => '2.0000']);
        $this->product->compatibleAttributes()->attach($attribute->id, [
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '1.0000',
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'material_ids' => [$this->material->id],
                'attribute_ids' => [$attribute->id],
                'material_yields' => [
                    ['material_id' => $this->material->id, 'yield_quantity' => '3'],
                ],
                'attribute_overrides' => [
                    [
                        'attribute_id' => $attribute->id,
                        'pricing_unit' => 'per_pcs',
                        'material_usage_per_unit' => '2',
                    ],
                ],
                'tiers' => [],
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Product::class)
            ->where('model_id', $this->product->id)
            ->firstOrFail();

        $this->assertSame('2.0000', $log->payload['before']['material_yields'][$this->material->id]);
        $this->assertSame('3.0000', $log->payload['after']['material_yields'][$this->material->id]);
        $this->assertSame(
            ['pricing_unit' => 'per_pcs', 'material_usage_per_unit' => '1.0000'],
            $log->payload['before']['attribute_overrides'][$attribute->id],
        );
        $this->assertSame(
            ['pricing_unit' => 'per_pcs', 'material_usage_per_unit' => '2.0000'],
            $log->payload['after']['attribute_overrides'][$attribute->id],
        );
    }

    public function test_product_write_responses_include_branch_name(): void
    {
        $id = $this->actingAs($this->manager)
            ->postJson('/api/v1/products', [
                'name' => 'Manager Branch Product',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertCreated()
            ->assertJsonPath('product.branch_name', $this->branchOne->name)
            ->json('product.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$id}", [
                'name' => 'Owner Updated Product',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('product.branch_name', $this->branchOne->name);
    }

    public function test_non_manager_staff_cannot_write_or_delete_products(): void
    {
        $payload = ['name' => 'Blocked', 'product_category_id' => $this->category->id, 'selling_unit' => 'pcs'];

        foreach ([
            $this->cashier,
            $this->user('designer', $this->branchOne),
            $this->user('production', $this->branchOne),
        ] as $actor) {
            $this->actingAs($actor)->postJson('/api/v1/products', $payload)->assertForbidden();
            $this->actingAs($actor)->putJson("/api/v1/products/{$this->product->id}", $payload)->assertForbidden();
            $this->actingAs($actor)->deleteJson("/api/v1/products/{$this->product->id}")->assertForbidden();
            $this->actingAs($actor)->postJson("/api/v1/products/{$this->product->id}/restore")->assertForbidden();
        }
    }

    public function test_product_write_validation_errors_are_422(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Invalid Pricing Type',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'weight',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('selling_unit');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Missing Category',
                'product_category_id' => (string) Str::uuid(),
                'selling_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_category_id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => 'Invalid Active Flag',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'is_active' => 'not-a-bool',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => 'Invalid Design Flag',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'requires_design' => 'not-a-bool',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('requires_design');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Invalid Material Mapping',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'material_ids' => [(string) Str::uuid()],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('material_ids.0');

        $deletedMaterial = Material::create([
            'name' => 'Deleted Material',
            'product_category_id' => $this->category->id,
            'unit' => 'pcs',
            'cost' => 1000,
            'price' => 2000,
        ]);
        $deletedMaterial->delete();

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => 'Deleted Material Mapping',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'material_ids' => [$deletedMaterial->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('material_ids.0');
    }

    public function test_product_price_and_cost_respect_decimal_bounds(): void
    {
        foreach (['price', 'cost'] as $field) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/products', [
                    'name' => 'Over Bound Product',
                    'branch_id' => $this->branchOne->id,
                    'product_category_id' => $this->category->id,
                    'selling_unit' => 'pcs',
                    $field => '99999999999.99',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);

            $this->actingAs($this->owner)
                ->putJson("/api/v1/products/{$this->product->id}", [
                    'name' => $this->product->name,
                    'product_category_id' => $this->category->id,
                    'selling_unit' => 'pcs',
                    $field => '99999999999.99',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }
    }

    public function test_product_write_rejects_malformed_category_uuid_as_422(): void
    {
        $payload = [
            'name' => 'Malformed Category Product',
            'product_category_id' => 'not-a-uuid',
            'selling_unit' => 'pcs',
        ];

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_category_id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_category_id');

        $this->assertDatabaseMissing('products', ['name' => 'Malformed Category Product']);
    }

    public function test_product_write_rejects_soft_deleted_branch(): void
    {
        $deletedBranch = $this->branch('Deleted Branch');
        $deletedBranch->delete();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Deleted Branch Product',
                'branch_id' => $deletedBranch->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'branch_id' => $deletedBranch->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_product_write_rejects_soft_deleted_material(): void
    {
        $deletedMaterial = Material::create([
            'name' => 'Deleted Vinyl',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ]);
        $deletedMaterial->delete();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Deleted Material Product',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'material_ids' => [$deletedMaterial->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('material_ids.0');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'material_ids' => [$deletedMaterial->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('material_ids.0');
    }

    public function test_product_yields_reject_duplicate_materials(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Duplicate Yield Product',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'material_ids' => [$this->material->id],
                'material_yields' => [
                    ['material_id' => $this->material->id, 'yield_quantity' => 2],
                    ['material_id' => $this->material->id, 'yield_quantity' => 3],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'material_yields.0.material_id',
                'material_yields.1.material_id',
            ]);
    }

    public function test_product_yields_require_attached_material(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Unattached Yield Product',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'material_ids' => [$this->material->id],
                'material_yields' => [
                    ['material_id' => $this->otherMaterial->id, 'yield_quantity' => 2],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('material_yields.0.material_id');

        $this->product->materials()->attach($this->material->id);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'material_yields' => [
                    ['material_id' => $this->otherMaterial->id, 'yield_quantity' => 2],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('material_yields.0.material_id');
    }

    public function test_product_overrides_require_attached_attribute(): void
    {
        $attached = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Attached Glossy',
            'type' => 'finishing',
            'is_active' => true,
        ]);
        $unattached = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Unattached Matte',
            'type' => 'finishing',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Unattached Override Product',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'attribute_ids' => [$attached->id],
                'attribute_overrides' => [[
                    'attribute_id' => $unattached->id,
                    'pricing_unit' => 'per_pcs',
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_overrides.0.attribute_id');

        $this->product->compatibleAttributes()->attach($attached->id);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_overrides' => [[
                    'attribute_id' => $unattached->id,
                    'pricing_unit' => 'per_pcs',
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_overrides.0.attribute_id');
    }

    public function test_product_overrides_rejected_when_attribute_ids_empty(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Explicit Glossy',
            'type' => 'finishing',
            'is_active' => true,
        ]);

        $createResponse = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Empty Attribute Override Product',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'attribute_ids' => [],
                'attribute_overrides' => [[
                    'attribute_id' => $attribute->id,
                    'pricing_unit' => 'per_pcs',
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_overrides');

        $this->assertContains(
            'Override atribut memerlukan daftar atribut yang dipilih secara eksplisit.',
            $createResponse->json('errors.attribute_overrides'),
        );

        $this->product->compatibleAttributes()->attach($attribute->id);

        $updateResponse = $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
                'attribute_ids' => [],
                'attribute_overrides' => [[
                    'attribute_id' => $attribute->id,
                    'pricing_unit' => 'per_pcs',
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribute_overrides');

        $this->assertContains(
            'Override atribut memerlukan daftar atribut yang dipilih secara eksplisit.',
            $updateResponse->json('errors.attribute_overrides'),
        );
        $this->assertDatabaseHas('attribute_product', [
            'product_id' => $this->product->id,
            'attribute_id' => $attribute->id,
        ]);
    }

    public function test_product_create_and_update_use_selling_unit(): void
    {
        $response = $this->actingAs($this->owner)->postJson('/api/v1/products', [
            'name' => 'Banner Vinyl',
            'branch_id' => $this->branchOne->id,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'm2',
        ])->assertCreated();

        $this->assertSame('m2', $response->json('product.selling_unit'));
        $this->assertArrayNotHasKey('pricing_type', $response->json('product'));

        $updated = $this->actingAs($this->owner)
            ->putJson('/api/v1/products/'.$response->json('product.id'), [
                'name' => 'Banner Vinyl Baru',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'lembar',
                'tiers' => [],
            ])->assertOk();

        $this->assertSame('lembar', $updated->json('product.selling_unit'));
        $this->assertArrayNotHasKey('pricing_type', $updated->json('product'));
    }

    public function test_product_writes_reject_units_outside_material_unit_values(): void
    {
        foreach (['unit', 'area', 'weight', 'm²'] as $unit) {
            $this->actingAs($this->owner)->postJson('/api/v1/products', [
                'name' => 'Invalid Selling Unit',
                'product_category_id' => $this->category->id,
                'selling_unit' => $unit,
            ])->assertStatus(422)->assertJsonValidationErrors('selling_unit');
        }
    }

    public function test_legacy_pricing_type_key_is_ignored_and_update_keeps_stored_unit(): void
    {
        $this->actingAs($this->owner)->postJson('/api/v1/products', [
            'name' => 'Old Client',
            'product_category_id' => $this->category->id,
            'pricing_type' => 'area',
        ])->assertStatus(422)->assertJsonValidationErrors('selling_unit');

        $this->product->update(['selling_unit' => 'roll']);

        $response = $this->actingAs($this->owner)
            ->putJson('/api/v1/products/'.$this->product->id, [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'pricing_type' => 'area',
                'tiers' => [],
            ])->assertOk();

        $this->assertSame('roll', $response->json('product.selling_unit'));
        $this->assertArrayNotHasKey('pricing_type', $response->json('product'));
    }

    public function test_owner_creates_and_updates_a_category_with_description_and_active_state(): void
    {
        $category = $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'name' => 'Indoor',
                'description' => 'Bahan indoor',
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('category.description', 'Bahan indoor')
            ->assertJsonPath('category.is_active', true)
            ->assertJsonMissingPath('category.products_count')
            ->assertJsonMissingPath('category.discount_tiers')
            ->json('category');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$category['id']}", [
                'name' => 'Indoor Updated',
                'description' => null,
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('category.description', null)
            ->assertJsonPath('category.is_active', false);

        $this->assertDatabaseHas('product_categories', [
            'id' => $category['id'],
            'description' => null,
            'is_active' => false,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$category['id']}", [
                'name' => 'Indoor Kept',
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('category.description', null)
            ->assertJsonPath('category.is_active', true);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$category['id']}", [
                'name' => 'Indoor Kept',
                'description' => 'Bahan indoor lagi',
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('category.description', 'Bahan indoor lagi');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$category['id']}", [
                'name' => 'Indoor Kept',
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('category.description', 'Bahan indoor lagi');
    }

    public function test_category_delete_endpoint_is_removed(): void
    {
        $this->deleteJson("/api/v1/categories/{$this->category->id}")
            ->assertNotFound();

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/categories/{$this->category->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('product_categories', ['id' => $this->category->id]);
    }

    public function test_category_write_validation_errors_are_422(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'description' => 'Missing name',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'name' => 'Long Description',
                'description' => str_repeat('a', 256),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('description');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'name' => 'Array Description',
                'description' => ['nope'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('description');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'name' => 'Invalid Active Flag',
                'is_active' => 'not-a-bool',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');
    }

    public function test_legacy_discount_tiers_are_ignored(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'name' => 'Legacy',
                'discount_tiers' => [
                    ['min_qty' => 10, 'discount_percent' => 5],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('category.name', 'Legacy');

        $this->assertFalse(Schema::hasTable('product_category_discounts'));
    }

    public function test_new_inactive_category_is_rejected(): void
    {
        $inactiveCategory = ProductCategory::create([
            'name' => 'Retired',
            'is_active' => false,
        ]);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Retired Banner',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $inactiveCategory->id,
                'selling_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_category_id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $inactiveCategory->id,
                'selling_unit' => $this->product->selling_unit,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_category_id');

        $this->assertDatabaseMissing('products', ['name' => 'Retired Banner']);
    }

    public function test_existing_inactive_category_is_grandfathered_on_unrelated_update(): void
    {
        $this->category->update(['is_active' => false]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => 'Vinyl Banner Renamed',
                'product_category_id' => $this->category->id,
                'selling_unit' => $this->product->selling_unit,
            ])
            ->assertOk()
            ->assertJsonPath('product.name', 'Vinyl Banner Renamed')
            ->assertJsonPath('product.category.is_active', false);
    }

    public function test_restore_product_is_inactive_when_its_category_is_inactive(): void
    {
        $inactiveCategory = ProductCategory::create([
            'name' => 'Retired',
            'is_active' => false,
        ]);

        $inactiveProduct = Product::forceCreate([
            'name' => 'Retired Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $inactiveCategory->id,
            'is_active' => true,
            'branch_id' => $this->branchOne->id,
        ]);
        $inactiveProduct->delete();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$inactiveProduct->id}/restore")
            ->assertOk()
            ->assertJsonPath('product.is_active', false);

        $this->assertDatabaseHas('products', [
            'id' => $inactiveProduct->id,
            'is_active' => false,
        ]);

        $this->product->delete();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$this->product->id}/restore")
            ->assertOk()
            ->assertJsonPath('product.is_active', true);

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'is_active' => true,
        ]);
    }

    public function test_category_writes_record_audit(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'name' => 'Print Lembaran',
                'description' => 'Bahan outdoor',
                'is_active' => true,
            ])
            ->assertCreated()
            ->json('category');

        $createLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', ProductCategory::class)
            ->where('model_id', $created['id'])
            ->first();

        $this->assertNotNull($createLog);
        $this->assertSame([
            'name' => 'Print Lembaran',
            'description' => 'Bahan outdoor',
            'is_active' => true,
        ], $createLog->payload['after']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$created['id']}", [
                'name' => 'Print Lembaran Updated',
                'is_active' => false,
            ])
            ->assertOk();

        $updateLog = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', ProductCategory::class)
            ->where('model_id', $created['id'])
            ->first();

        $this->assertNotNull($updateLog);
        $this->assertSame('Print Lembaran', $updateLog->payload['before']['name']);
        $this->assertSame('Print Lembaran Updated', $updateLog->payload['after']['name']);
        $this->assertTrue($updateLog->payload['before']['is_active']);
        $this->assertFalse($updateLog->payload['after']['is_active']);
        $this->assertSame('Bahan outdoor', $updateLog->payload['after']['description']);
    }

    public function test_category_writes_are_owner_only(): void
    {
        $designer = $this->user('designer', $this->branchOne);
        $production = $this->user('production', $this->branchOne);
        $payload = ['name' => 'Blocked Category'];

        foreach ([$this->manager, $this->cashier, $designer, $production] as $actor) {
            $this->actingAs($actor)->postJson('/api/v1/categories', $payload)->assertForbidden();
            $this->actingAs($actor)
                ->putJson("/api/v1/categories/{$this->category->id}", $payload)
                ->assertForbidden();
        }

        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', ['name' => 'Owner Category'])
            ->assertCreated()
            ->json('category');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$created['id']}", [
                'name' => 'Owner Category Updated',
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('category.name', 'Owner Category Updated')
            ->assertJsonPath('category.is_active', false);

        $this->assertFalse(Schema::hasTable('product_category_discounts'));
    }

    public function test_product_create_without_tiers_is_valid(): void
    {
        $response = $this->actingAs($this->owner)->postJson('/api/v1/products', [
            'name' => 'Banner Tanpa Tier',
            'branch_id' => $this->branchOne->id,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
        ])->assertCreated();

        $product = Product::query()->findOrFail($response->json('product.id'));
        $this->assertSame(0, $product->quantityDiscounts()->count());
        $this->assertSame([], $response->json('product.tiers'));
    }

    public function test_owner_creates_product_with_tiers_in_one_transaction(): void
    {
        $response = $this->actingAs($this->owner)->postJson('/api/v1/products', [
            'name' => 'Banner Bertingkat',
            'branch_id' => $this->branchOne->id,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'tiers' => [
                ['min_qty' => 100, 'discount_percent' => '12.50'],
                ['min_qty' => 10, 'discount_percent' => '5.00'],
            ],
        ])->assertCreated();

        $id = $response->json('product.id');
        $rows = Product::query()->findOrFail($id)->quantityDiscounts()->orderBy('min_qty')->get();

        $this->assertSame([10, 100], $rows->pluck('min_qty')->all());
        $this->assertSame(['5.00', '12.50'], $rows->map(
            static fn (ProductQuantityDiscount $tier): string => Decimal::money($tier->discount_percent)
        )->all());
        $this->assertSame([10, 100], $response->json('product.tiers.*.min_qty'));
        $this->assertSame(['5.00', '12.50'], $response->json('product.tiers.*.discount_percent'));
    }

    public function test_owner_updates_adds_edits_and_deletes_tiers_in_one_transaction(): void
    {
        $keepId = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id, 'min_qty' => 10, 'discount_percent' => 5,
        ])->id;
        $droppedId = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id, 'min_qty' => 50, 'discount_percent' => 8,
        ])->id;

        $this->actingAs($this->owner)->putJson("/api/v1/products/{$this->product->id}", [
            'name' => $this->product->name,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'tiers' => [
                ['id' => $keepId, 'min_qty' => 50, 'discount_percent' => '7.50'],
                ['min_qty' => 100, 'discount_percent' => '15.00'],
            ],
        ])->assertOk()
            ->assertJsonPath('product.tiers.0.min_qty', 50)
            ->assertJsonPath('product.tiers.1.min_qty', 100);

        $this->assertSame([50, 100], $this->product->quantityDiscounts()->orderBy('min_qty')->pluck('min_qty')->all());
        $this->assertDatabaseMissing('product_quantity_discounts', ['id' => $droppedId]);
        $this->assertDatabaseHas('product_quantity_discounts', ['id' => $keepId, 'discount_percent' => 7.50]);
    }

    public function test_put_without_tiers_preserves_tiers_and_empty_array_clears(): void
    {
        ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id, 'min_qty' => 10, 'discount_percent' => 5,
        ]);

        $omitted = $this->actingAs($this->owner)->putJson("/api/v1/products/{$this->product->id}", [
            'name' => $this->product->name,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
        ])->assertOk();
        $this->assertSame(1, $this->product->quantityDiscounts()->count());
        $this->assertSame([10], $omitted->json('product.tiers.*.min_qty'));

        $empty = $this->actingAs($this->owner)->putJson("/api/v1/products/{$this->product->id}", [
            'name' => $this->product->name,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'tiers' => [],
        ])->assertOk();
        $this->assertSame(0, $this->product->quantityDiscounts()->count());
        $this->assertSame([], $empty->json('product.tiers'));
    }

    public function test_update_rejects_invalid_duplicate_and_foreign_tier_ids(): void
    {
        $own = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id, 'min_qty' => 10, 'discount_percent' => 5,
        ]);
        $otherProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Produk Lain', 'product_category_id' => $this->category->id, 'selling_unit' => 'pcs',
        ]);
        $foreign = ProductQuantityDiscount::query()->create([
            'product_id' => $otherProduct->id, 'min_qty' => 70, 'discount_percent' => 9,
        ]);

        $put = fn (array $tiers): TestResponse => $this->actingAs($this->owner)->putJson(
            "/api/v1/products/{$this->product->id}",
            ['name' => $this->product->name, 'product_category_id' => $this->category->id, 'selling_unit' => 'pcs', 'tiers' => $tiers]
        );

        $put([['min_qty' => 10, 'discount_percent' => '5.00'], ['min_qty' => 10, 'discount_percent' => '6.00']])
            ->assertStatus(422)->assertJsonValidationErrors('tiers.1.min_qty');
        $put([['id' => $own->id, 'min_qty' => 10, 'discount_percent' => '5.00'], ['id' => $own->id, 'min_qty' => 20, 'discount_percent' => '6.00']])
            ->assertStatus(422)->assertJsonValidationErrors('tiers.1.id');
        $put([['id' => $foreign->id, 'min_qty' => 30, 'discount_percent' => '6.00']])
            ->assertStatus(422)->assertJsonValidationErrors('tiers.0.id');
        $put([['min_qty' => 0, 'discount_percent' => '101.00']])
            ->assertStatus(422)->assertJsonValidationErrors(['tiers.0.min_qty', 'tiers.0.discount_percent']);
        $put([['min_qty' => 100001, 'discount_percent' => '-1.00']])
            ->assertStatus(422)->assertJsonValidationErrors(['tiers.0.min_qty', 'tiers.0.discount_percent']);

        $this->assertSame([10], $this->product->quantityDiscounts()->pluck('min_qty')->all());
    }

    public function test_update_rejects_malformed_tier_uuid_as_422(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'tiers' => [
                    ['id' => 'not-a-uuid', 'min_qty' => 10, 'discount_percent' => 5],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tiers.0.id');

        $this->assertSame(0, $this->product->quantityDiscounts()->count());
    }

    public function test_swapping_retained_tier_min_qty_succeeds_and_preserves_ids(): void
    {
        $tierA = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id, 'min_qty' => 10, 'discount_percent' => 5,
        ]);
        $tierB = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id, 'min_qty' => 20, 'discount_percent' => 8,
        ]);

        $put = fn (array $tiers): TestResponse => $this->actingAs($this->owner)->putJson(
            "/api/v1/products/{$this->product->id}",
            [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'tiers' => $tiers,
            ]
        );

        $swap = [
            ['id' => $tierA->id, 'min_qty' => 20, 'discount_percent' => '6.00'],
            ['id' => $tierB->id, 'min_qty' => 10, 'discount_percent' => '9.00'],
        ];

        $put($swap)->assertOk()
            ->assertJsonPath('product.tiers.0.min_qty', 10)
            ->assertJsonPath('product.tiers.1.min_qty', 20);

        $this->assertSame(20, (int) $tierA->fresh()->min_qty);
        $this->assertSame(10, (int) $tierB->fresh()->min_qty);
        $this->assertSame(2, $this->product->quantityDiscounts()->count());

        // Replay is stable: the same PUT preserves IDs and row count.
        $put($swap)->assertOk();
        $this->assertSame(2, $this->product->quantityDiscounts()->count());
        $this->assertEqualsCanonicalizing(
            [$tierA->id, $tierB->id],
            ProductQuantityDiscount::query()->where('product_id', $this->product->id)->pluck('id')->all()
        );

        // Removing one tier frees its min_qty for a retained tier to move into.
        $put([['id' => $tierA->id, 'min_qty' => 10, 'discount_percent' => '6.00']])->assertOk();
        $this->assertSame(1, $this->product->quantityDiscounts()->count());
        $this->assertDatabaseHas('product_quantity_discounts', ['id' => $tierA->id, 'min_qty' => 10]);
        $this->assertDatabaseMissing('product_quantity_discounts', ['id' => $tierB->id]);
    }

    public function test_product_audit_snapshot_includes_tiers(): void
    {
        $created = $this->actingAs($this->owner)->postJson('/api/v1/products', [
            'name' => 'Banner Audit',
            'branch_id' => $this->branchOne->id,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'tiers' => [['min_qty' => 25, 'discount_percent' => '11.00']],
        ])->assertCreated()->json('product.id');

        $createLog = ActivityLog::query()->where('action', 'CREATE')
            ->where('model_id', $created)->firstOrFail();
        $this->assertSame([25], array_column($createLog->payload['tiers'], 'min_qty'));

        $this->actingAs($this->owner)->putJson("/api/v1/products/{$created}", [
            'name' => 'Banner Audit Ubah',
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'tiers' => [['min_qty' => 30, 'discount_percent' => '12.00']],
        ])->assertOk();

        $updateLog = ActivityLog::query()->where('action', 'UPDATE')
            ->where('model_id', $created)->firstOrFail();
        $this->assertSame([25], array_column($updateLog->payload['before']['tiers'], 'min_qty'));
        $this->assertSame([30], array_column($updateLog->payload['after']['tiers'], 'min_qty'));
    }

    public function test_tier_with_empty_id_is_inserted_without_deleting_existing_tiers(): void
    {
        $existingId = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id, 'min_qty' => 10, 'discount_percent' => 5,
        ])->id;

        // Keep the raw '' in the payload so the validator sees exactly the value the review traced.
        $this->withoutMiddleware(ConvertEmptyStringsToNull::class);

        $this->actingAs($this->owner)->putJson("/api/v1/products/{$this->product->id}", [
            'name' => $this->product->name,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
            'tiers' => [
                ['id' => $existingId, 'min_qty' => 10, 'discount_percent' => '5.00'],
                ['id' => '', 'min_qty' => 30, 'discount_percent' => '9.00'],
            ],
        ])->assertOk()
            ->assertJsonPath('product.tiers.0.min_qty', 10)
            ->assertJsonPath('product.tiers.1.min_qty', 30);

        $this->assertSame([10, 30], $this->product->quantityDiscounts()->orderBy('min_qty')->pluck('min_qty')->all());
        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $existingId, 'min_qty' => 10, 'discount_percent' => 5,
        ]);
    }

    public function test_owner_persists_product_base_price_and_cost_on_create_and_update(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Priced Banner',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'm2',
                'price' => '150000.00',
                'cost' => '60000.00',
            ])
            ->assertCreated()
            ->json('product');

        $this->assertDatabaseHas('products', [
            'id' => $created['id'],
            'price' => '150000.00',
            'cost' => '60000.00',
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", [
                'name' => 'Priced Banner Updated',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'm2',
                'price' => '175000.00',
                'cost' => '70000.00',
            ])
            ->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $created['id'],
            'price' => '175000.00',
            'cost' => '70000.00',
        ]);
    }

    public function test_product_write_rejects_invalid_price_and_cost(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Negative Price',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'm2',
                'price' => -1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('price');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Invalid Cost',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'm2',
                'cost' => 'abc',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cost');
    }

    public function test_product_update_preserves_omitted_price_or_cost(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Partial Update',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'm2',
                'price' => '150000.00',
                'cost' => '60000.00',
            ])
            ->assertCreated()
            ->json('product');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", [
                'name' => 'Partial Update Price Only',
                'product_category_id' => $this->category->id,
                'price' => '175000.00',
            ])
            ->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $created['id'],
            'price' => '175000.00',
            'cost' => '60000.00',
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", [
                'name' => 'Partial Update Cost Only',
                'product_category_id' => $this->category->id,
                'cost' => '70000.00',
            ])
            ->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $created['id'],
            'price' => '175000.00',
            'cost' => '70000.00',
        ]);
    }

    public function test_product_requires_design_round_trips_through_create_and_update(): void
    {
        $withoutDesign = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Produk Jadi',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'requires_design' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('product.requires_design', false)
            ->json('product');

        $this->assertDatabaseHas('products', [
            'id' => $withoutDesign['id'],
            'requires_design' => false,
        ]);

        $withDesign = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Produk Desain',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'requires_design' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('product.requires_design', true)
            ->json('product');

        $this->assertDatabaseHas('products', [
            'id' => $withDesign['id'],
            'requires_design' => true,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$withoutDesign['id']}", [
                'name' => 'Produk Jadi',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'requires_design' => true,
            ])
            ->assertOk()
            ->assertJsonPath('product.requires_design', true);

        $this->assertDatabaseHas('products', [
            'id' => $withoutDesign['id'],
            'requires_design' => true,
        ]);
    }

    public function test_product_requires_design_defaults_true_and_is_preserved_when_omitted(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Produk Default Desain',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertCreated()
            ->assertJsonPath('product.requires_design', true)
            ->json('product');

        $this->assertDatabaseHas('products', [
            'id' => $created['id'],
            'requires_design' => true,
        ]);

        $this->product->update(['requires_design' => false]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => $this->product->name,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertOk()
            ->assertJsonPath('product.requires_design', false);

        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'requires_design' => false,
        ]);
    }

    public function test_branch_scoping_backfill_repoints_orders_and_copies_composition(): void
    {
        $path = database_path('migrations/2026_11_28_000001_add_branch_id_to_products.php');
        $this->assertFileExists($path);
        $migration = require $path;

        $catalogPath = database_path('migrations/2026_12_04_000005_require_attribute_branch_and_add_catalog_unique_indexes.php');
        $this->assertFileExists($catalogPath);
        $catalogMigration = require $catalogPath;

        // The newer product unique indexes block dropping products.branch_id; respect migration order.
        $catalogMigration->down();

        // The pricing v2 partial SKU index also references products.branch_id.
        DB::statement('DROP INDEX IF EXISTS products_branch_id_sku_unique');

        // Recreate the pre-migration state: global products with no branch column.
        $migration->down();

        $productId = (string) Str::uuid();
        DB::table('products')->insert([
            'id' => $productId,
            'product_category_id' => $this->category->id,
            'name' => 'Backfill Product',
            'selling_unit' => 'm2',
            'price' => 12500,
            'cost' => 5000,
            'is_active' => true,
            'requires_material' => true,
            'uses_attributes' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $deletedProductId = (string) Str::uuid();
        DB::table('products')->insert([
            'id' => $deletedProductId,
            'product_category_id' => $this->category->id,
            'name' => 'Deleted Backfill Product',
            'selling_unit' => 'pcs',
            'price' => 0,
            'cost' => 0,
            'is_active' => true,
            'requires_material' => true,
            'uses_attributes' => true,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => now()->subDay(),
        ]);

        DB::table('material_product')->insert([
            'product_id' => $productId,
            'material_id' => $this->material->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('product_quantity_discounts')->insert([
            'id' => (string) Str::uuid(),
            'product_id' => $productId,
            'min_qty' => 10,
            'discount_percent' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $customer = Customer::create(['name' => 'Backfill Customer']);

        $invoice = Invoice::create([
            'invoice_number' => 'INV-BACKFILL-'.Str::upper(Str::random(6)),
            'branch_id' => $this->branchTwo->id,
            'created_date' => now(),
            'customer_id' => $customer->id,
        ]);

        $order = Order::create([
            'invoice_id' => $invoice->id,
            'product_id' => $productId,
            'ordered_at' => now(),
        ]);

        $migration->up();
        $catalogMigration->up();

        if (! Schema::hasIndex('products', 'products_branch_id_sku_unique')) {
            DB::statement(
                'CREATE UNIQUE INDEX products_branch_id_sku_unique ON products (branch_id, sku)'
                .' WHERE sku IS NOT NULL AND deleted_at IS NULL'
            );
        }

        $copies = Product::query()->where('name', 'Backfill Product')->get();

        $this->assertSame(2, $copies->count());
        $this->assertDatabaseMissing('products', ['id' => $productId]);

        foreach ($copies as $copy) {
            $this->assertNotNull($copy->branch_id);
            $this->assertSame(12500.0, (float) $copy->price);
            $this->assertSame(5000.0, (float) $copy->cost);
            $this->assertSame(1, $copy->materials()->count());
            $this->assertSame(1, $copy->quantityDiscounts()->count());
        }

        $deletedCopies = Product::withTrashed()
            ->where('name', 'Deleted Backfill Product')->get();

        $this->assertSame(2, $deletedCopies->count());
        $this->assertSame(0, Product::query()->where('name', 'Deleted Backfill Product')->count());
        $this->assertDatabaseMissing('products', ['id' => $deletedProductId]);

        foreach ($deletedCopies as $copy) {
            $this->assertNotNull($copy->branch_id);
            $this->assertNotNull($copy->deleted_at);
        }

        $this->assertSame(
            Product::query()->where('name', 'Backfill Product')
                ->where('branch_id', $this->branchTwo->id)->value('id'),
            Order::query()->findOrFail($order->id)->product_id
        );
    }

    public function test_copy_actions_are_independent_and_do_not_copy_stock(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => '5000.00',
            'cost' => '2000.00',
            'material_id' => $this->material->id,
        ]);

        $attributeCopy = $this->actingAs($this->owner)
            ->postJson("/api/v1/attributes/{$attribute->id}/copy", ['branch_id' => $this->branchTwo->id])
            ->assertCreated()
            ->json('attribute');

        $this->assertNotSame($attribute->id, $attributeCopy['id']);
        $this->assertSame($this->branchTwo->id, $attributeCopy['branch_id']);
        $this->assertSame('Glossy', $attributeCopy['name']);
        $this->assertSame('finishing', $attributeCopy['type']);
        $this->assertSame('5000.00', $attributeCopy['price']);
        $this->assertSame('2000.00', $attributeCopy['cost']);
        $this->assertSame($this->material->id, $attributeCopy['material_id']);

        $this->product->update([
            'price' => '150000.00',
            'cost' => '60000.00',
            'is_active' => true,
            'requires_material' => true,
            'requires_design' => false,
            'uses_attributes' => true,
        ]);
        $this->product->materials()->attach([$this->material->id]);
        $this->product->attributeTypes()->attach([$type->id]);
        $this->product->compatibleAttributes()->attach([$attribute->id]);
        $tier = ProductQuantityDiscount::query()->create([
            'product_id' => $this->product->id,
            'min_qty' => 10,
            'discount_percent' => '5.50',
        ]);

        MaterialBranchStock::query()
            ->where('material_id', $this->material->id)
            ->where('branch_id', $this->branchOne->id)
            ->update(['price' => 15000, 'cost' => 7000]);

        $productCopy = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$this->product->id}/copy", ['branch_id' => $this->branchTwo->id])
            ->assertCreated()
            ->json('product');

        $this->assertNotSame($this->product->id, $productCopy['id']);
        $this->assertSame($this->branchTwo->id, $productCopy['branch_id']);
        $this->assertSame('Vinyl Banner', $productCopy['name']);
        $this->assertSame('150000.00', $productCopy['price']);
        $this->assertSame('60000.00', $productCopy['cost']);
        $this->assertFalse($productCopy['requires_design']);
        $this->assertSame([$this->material->id], $productCopy['material_ids']);
        $this->assertSame([$type->id], $productCopy['attribute_type_ids']);
        $this->assertSame([$attributeCopy['id']], $productCopy['attribute_ids']);
        $this->assertCount(1, $productCopy['tiers']);
        $this->assertNotSame($tier->id, $productCopy['tiers'][0]['id']);
        $this->assertSame(10, $productCopy['tiers'][0]['min_qty']);
        $this->assertSame('5.50', $productCopy['tiers'][0]['discount_percent']);
        $this->assertDatabaseHas('product_quantity_discounts', [
            'product_id' => $productCopy['id'],
            'min_qty' => 10,
            'discount_percent' => 5.5,
        ]);

        foreach ([
            ['material_product', 'material_id', $this->material->id],
            ['attribute_type_product', 'attribute_type_id', $type->id],
            ['attribute_product', 'attribute_id', $attributeCopy['id']],
        ] as [$table, $column, $id]) {
            $this->assertDatabaseHas($table, [
                'product_id' => $productCopy['id'],
                $column => $id,
            ]);
        }

        $materialCopy = $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->material->id}/copy", [
                'branch_id' => $this->branchTwo->id,
                'source_branch_id' => $this->branchOne->id,
            ])
            ->assertCreated()
            ->json('material');

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 7,
            'min_stock' => 1,
            'price' => 15000,
            'cost' => 7000,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 5,
        ]);
        $this->assertDatabaseHas('materials', [
            'id' => $this->material->id,
            'price' => 2000,
            'cost' => 1000,
        ]);

        $branchTwoStock = collect($materialCopy['stocks'])->firstWhere('branch_id', $this->branchTwo->id);
        $this->assertNotNull($branchTwoStock);
        $this->assertSame(7.0, (float) $branchTwoStock['current_stock']);
        $this->assertSame('15000.00', $branchTwoStock['price']);
        $this->assertSame('7000.00', $branchTwoStock['cost']);

        $this->actingAs($this->owner)->putJson("/api/v1/products/{$this->product->id}", [
            'name' => 'Source Renamed',
            'product_category_id' => $this->category->id,
            'selling_unit' => 'm2',
            'price' => '1',
        ])->assertOk();

        $this->assertDatabaseHas('products', ['id' => $productCopy['id'], 'name' => 'Vinyl Banner']);
        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'name' => 'Source Renamed']);
    }

    public function test_copy_actions_are_owner_only_and_validate_branch(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $endpoints = [
            "/api/v1/products/{$this->product->id}/copy" => ['branch_id' => $this->branchTwo->id],
            "/api/v1/attributes/{$attribute->id}/copy" => ['branch_id' => $this->branchTwo->id],
            "/api/v1/materials/{$this->material->id}/copy" => [
                'branch_id' => $this->branchTwo->id,
                'source_branch_id' => $this->branchOne->id,
            ],
        ];

        foreach ($endpoints as $path => $body) {
            $this->postJson($path, $body)->assertUnauthorized();
        }

        $designer = $this->user('designer', $this->branchOne);
        $production = $this->user('production', $this->branchOne);

        foreach ([$this->manager, $this->cashier, $designer, $production] as $actor) {
            foreach ($endpoints as $path => $body) {
                $this->actingAs($actor)->postJson($path, $body)->assertForbidden();
            }
        }

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$this->product->id}/copy", ['branch_id' => (string) Str::uuid()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
        $this->actingAs($this->owner)
            ->postJson("/api/v1/attributes/{$attribute->id}/copy", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->material->id}/copy", [
                'branch_id' => $this->branchTwo->id,
                'source_branch_id' => (string) Str::uuid(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('source_branch_id');
        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->material->id}/copy", [
                'branch_id' => $this->branchOne->id,
                'source_branch_id' => $this->branchOne->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('source_branch_id');

        $this->assertDatabaseMissing('products', ['branch_id' => $this->branchTwo->id]);
        $this->assertDatabaseMissing('attributes', ['branch_id' => $this->branchTwo->id]);
        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 7,
        ]);
    }

    public function test_material_copy_preserves_existing_stock_and_starts_new_rows_at_zero(): void
    {
        $this->actingAs($this->owner)->postJson("/api/v1/materials/{$this->otherMaterial->id}/activate", [
            'branch_id' => $this->branchTwo->id,
            'initial_stock' => 4,
            'min_stock' => 3,
        ])->assertOk();

        $row = MaterialBranchStock::query()
            ->where('material_id', $this->otherMaterial->id)
            ->where('branch_id', $this->branchTwo->id)
            ->firstOrFail();
        $row->update(['is_active' => false]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->otherMaterial->id}/copy", [
                'branch_id' => $this->branchTwo->id,
                'source_branch_id' => $this->branchOne->id,
            ])
            ->assertCreated();

        $fresh = $row->fresh();
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame(4.0, (float) $fresh->current_stock);
        $this->assertSame(3.0, (float) $fresh->min_stock);
        $this->assertSame(1000.0, (float) $fresh->price);
        $this->assertSame(500.0, (float) $fresh->cost);
        $this->assertSame(1, MaterialBranchStock::query()
            ->where('material_id', $this->otherMaterial->id)
            ->where('branch_id', $this->branchTwo->id)
            ->count());

        $log = ActivityLog::query()
            ->where('model_type', Material::class)
            ->where('model_id', $this->otherMaterial->id)
            ->where('description', 'Menyalin bahan ke cabang: Paper Roll')
            ->firstOrFail();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame($this->branchTwo->id, $log->branch_id);
        $this->assertSame($this->branchOne->id, $log->payload['source_branch_id']);
        $this->assertSame('1000.00', $log->payload['price']);
        $this->assertSame('500.00', $log->payload['cost']);
        $this->assertSame('4.00', $log->payload['current_stock']);
        $this->assertFalse($log->payload['created_stock_row']);

        $this->actingAs($this->owner)->patchJson("/api/v1/materials/{$this->otherMaterial->id}/branch-price", [
            'branch_id' => $this->branchOne->id,
            'price' => '9999',
            'cost' => '8888',
        ])->assertOk();

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->otherMaterial->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 4,
            'min_stock' => 3,
            'price' => 1000,
            'cost' => 500,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$this->otherMaterial->id}/copy", [
                'branch_id' => $this->branchOne->id,
                'source_branch_id' => $this->branchTwo->id,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $this->otherMaterial->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 0,
            'min_stock' => 0,
            'price' => 1000,
            'cost' => 500,
            'is_active' => true,
        ]);
    }

    public function test_owner_attribute_create_requires_a_branch_and_defaults_the_pricing_unit(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'No Branch Attribute',
                'type' => 'finishing',
                'price' => 100,
                'cost' => 50,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Default Unit Attribute',
                'type' => 'finishing',
                'branch_id' => $this->branchOne->id,
                'price' => 100,
                'cost' => 50,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.branch_id', $this->branchOne->id)
            ->assertJsonPath('attribute.pricing_unit', 'per_pcs')
            ->json('attribute');

        $this->assertDatabaseHas('attributes', [
            'id' => $created['id'],
            'branch_id' => $this->branchOne->id,
            'pricing_unit' => 'per_pcs',
        ]);
    }

    public function test_attribute_pricing_unit_and_usage_round_trip_and_branch_is_immutable(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Liquid Laminate',
                'type' => 'finishing',
                'branch_id' => $this->branchOne->id,
                'price' => 3000,
                'cost' => 1500,
                'material_id' => $this->material->id,
                'pricing_unit' => 'per_m2',
                'material_usage_per_unit' => '0.0200',
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.pricing_unit', 'per_m2')
            ->assertJsonPath('attribute.material_usage_per_unit', '0.0200')
            ->json('attribute');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/attributes/{$created['id']}", [
                'name' => 'Liquid Laminate',
                'type' => 'finishing',
                'branch_id' => $this->branchTwo->id,
                'price' => 3000,
                'cost' => 1500,
                'material_id' => $this->material->id,
                'pricing_unit' => 'per_pcs',
                'material_usage_per_unit' => '0.0005',
            ])
            ->assertOk()
            ->assertJsonPath('attribute.branch_id', $this->branchOne->id)
            ->assertJsonPath('attribute.pricing_unit', 'per_pcs')
            ->assertJsonPath('attribute.material_usage_per_unit', '0.0005');

        $this->assertDatabaseHas('attributes', [
            'id' => $created['id'],
            'branch_id' => $this->branchOne->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => 0.0005,
        ]);
    }

    public function test_attribute_pricing_unit_and_usage_validation(): void
    {
        foreach ([
            ['pricing_unit' => 'per_liter'],
            ['material_usage_per_unit' => -1],
        ] as $invalid) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/attributes', array_merge([
                    'name' => 'Invalid Unit Attribute',
                    'type' => 'finishing',
                    'branch_id' => $this->branchOne->id,
                    'price' => 100,
                    'cost' => 50,
                ], $invalid))
                ->assertStatus(422)
                ->assertJsonValidationErrors(array_key_first($invalid));
        }
    }

    public function test_duplicate_attribute_names_return_422_on_name(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Dup Glossy',
                'type' => 'finishing',
                'branch_id' => $this->branchOne->id,
                'price' => 100,
                'cost' => 50,
            ])
            ->assertCreated();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Dup Glossy',
                'type' => 'finishing',
                'branch_id' => $this->branchOne->id,
                'price' => 100,
                'cost' => 50,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Dup Glossy',
                'type' => 'finishing',
                'branch_id' => $this->branchTwo->id,
                'price' => 100,
                'cost' => 50,
            ])
            ->assertCreated();

        $other = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Other Glossy',
            'type' => 'finishing',
            'price' => 100,
            'cost' => 50,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/attributes/{$other->id}", [
                'name' => 'Dup Glossy',
                'type' => 'finishing',
                'price' => 100,
                'cost' => 50,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->assertSame('Other Glossy', $other->fresh()->name);
    }

    public function test_copy_attribute_rejects_duplicate_name_and_copies_unit_and_usage(): void
    {
        $source = $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Copy Laminate',
                'type' => 'finishing',
                'branch_id' => $this->branchOne->id,
                'price' => 3000,
                'cost' => 1500,
                'material_id' => $this->material->id,
                'pricing_unit' => 'per_m2',
                'material_usage_per_unit' => '0.0200',
            ])
            ->assertCreated()
            ->json('attribute');

        $copy = $this->actingAs($this->owner)
            ->postJson("/api/v1/attributes/{$source['id']}/copy", ['branch_id' => $this->branchTwo->id])
            ->assertCreated()
            ->assertJsonPath('attribute.pricing_unit', 'per_m2')
            ->assertJsonPath('attribute.material_usage_per_unit', '0.0200')
            ->assertJsonPath('attribute.material_id', $this->material->id)
            ->json('attribute');

        $this->assertSame($this->branchTwo->id, $copy['branch_id']);
        $this->assertNotSame($source['id'], $copy['id']);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/attributes/{$source['id']}/copy", ['branch_id' => $this->branchTwo->id])
            ->assertStatus(422);

        $this->assertSame(1, Attribute::query()
            ->where('branch_id', $this->branchTwo->id)
            ->where('name', 'Copy Laminate')
            ->count());
    }

    public function test_owner_may_change_product_branch_only_before_it_has_orders(): void
    {
        $id = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Movable Product',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertCreated()
            ->json('product.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$id}", [
                'name' => 'Movable Product',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'branch_id' => $this->branchTwo->id,
            ])
            ->assertOk()
            ->assertJsonPath('product.branch_id', $this->branchTwo->id);

        $customer = Customer::create(['name' => 'Move Customer']);
        $invoice = Invoice::create([
            'invoice_number' => 'INV-MOVE-1',
            'branch_id' => $this->branchTwo->id,
            'created_date' => now(),
            'customer_id' => $customer->id,
        ]);
        Order::create([
            'invoice_id' => $invoice->id,
            'product_id' => $id,
            'ordered_at' => now(),
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$id}", [
                'name' => 'Movable Product',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->assertDatabaseHas('products', ['id' => $id, 'branch_id' => $this->branchTwo->id]);
    }

    public function test_manager_cannot_change_a_product_branch(): void
    {
        $id = $this->actingAs($this->manager)
            ->postJson('/api/v1/products', [
                'name' => 'Manager Fixed Product',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertCreated()
            ->json('product.id');

        $this->actingAs($this->manager)
            ->putJson("/api/v1/products/{$id}", [
                'name' => 'Manager Fixed Product',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'branch_id' => $this->branchTwo->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('products', ['id' => $id, 'branch_id' => $this->branchOne->id]);
    }

    public function test_duplicate_product_names_return_422_on_name(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Dup Product',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertCreated();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Dup Product',
                'branch_id' => $this->branchOne->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', [
                'name' => 'Dup Product',
                'branch_id' => $this->branchTwo->id,
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertCreated();

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => 'Dup Product',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->assertSame('Vinyl Banner', $this->product->fresh()->name);
    }

    public function test_copy_product_rejects_a_branch_that_already_has_the_name(): void
    {
        Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Vinyl Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$this->product->id}/copy", ['branch_id' => $this->branchTwo->id])
            ->assertStatus(422);

        $this->assertSame(1, Product::query()
            ->where('branch_id', $this->branchTwo->id)
            ->where('name', 'Vinyl Banner')
            ->count());
    }
}
