<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class MaterialCrudApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private ProductCategory $category;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'dimensions' => '1m x 10m',
            'unit' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ]);
    }

    public function test_store_update_delete_restore_preserve_response_shape_and_audit_payloads(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/materials', [
                'name' => 'Fresh Vinyl',
                'product_category_id' => $this->category->id,
                'type' => 'roll',
                'dimensions' => '1m x 20m',
                'unit' => 'roll',
                'cost' => 1000,
                'price' => 2000,
                'initial_stock' => 5,
                'min_stock' => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('material.name', 'Fresh Vinyl')
            ->assertJsonPath('material.cost', '1000.00')
            ->assertJsonPath('material.price', '2000.00');

        $this->assertSame(['material'], array_keys($created->json()));
        $this->assertArrayHasKey('stocks', $created->json('material'));

        $materialId = $created->json('material.id');

        $createdSnapshot = [
            'name' => 'Fresh Vinyl',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'dimensions' => '1m x 20m',
            'unit' => 'roll',
            'purchase_unit' => null,
            'conversion_factor' => '1.0000',
            'cost' => '1000.00',
            'price' => '2000.00',
        ];

        $createLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Material::class)
            ->where('model_id', $materialId)
            ->sole();

        $this->assertSame('Membuat bahan: Fresh Vinyl', $createLog->description);
        $this->assertSame(['after'], array_keys($createLog->payload));
        $this->assertSame($createdSnapshot, $createLog->payload['after']);

        $updated = $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$materialId}", [
                'name' => 'Fresh Vinyl Updated',
                'product_category_id' => $this->category->id,
                'type' => 'sheet',
                'dimensions' => '2m x 20m',
                'unit' => 'kg',
                'cost' => 1500,
                'price' => 2500,
            ])
            ->assertOk()
            ->assertJsonPath('material.name', 'Fresh Vinyl Updated')
            ->assertJsonPath('material.unit', 'kg')
            ->assertJsonPath('material.cost', '1500.00')
            ->assertJsonPath('material.price', '2500.00');

        $this->assertSame(['material'], array_keys($updated->json()));

        $updatedSnapshot = [
            'name' => 'Fresh Vinyl Updated',
            'product_category_id' => $this->category->id,
            'type' => 'sheet',
            'dimensions' => '2m x 20m',
            'unit' => 'kg',
            'purchase_unit' => null,
            'conversion_factor' => '1.0000',
            'cost' => '1500.00',
            'price' => '2500.00',
        ];

        $updateLog = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Material::class)
            ->where('model_id', $materialId)
            ->sole();

        $this->assertSame('Memperbarui bahan: Fresh Vinyl Updated', $updateLog->description);
        $this->assertSame(['before', 'after'], array_keys($updateLog->payload));
        $this->assertSame($createdSnapshot, $updateLog->payload['before']);
        $this->assertSame($updatedSnapshot, $updateLog->payload['after']);

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/materials/{$materialId}")
            ->assertNoContent();

        $this->assertSoftDeleted('materials', ['id' => $materialId]);

        $deleteLog = ActivityLog::query()
            ->where('action', 'DELETE')
            ->where('model_type', Material::class)
            ->where('model_id', $materialId)
            ->sole();

        $this->assertSame('Menghapus bahan: Fresh Vinyl Updated', $deleteLog->description);
        $this->assertSame(['before', 'after'], array_keys($deleteLog->payload));
        $this->assertSame($updatedSnapshot, $deleteLog->payload['before']);
        $this->assertNull($deleteLog->payload['after']);

        $restored = $this->actingAs($this->owner)
            ->postJson("/api/v1/materials/{$materialId}/restore")
            ->assertOk()
            ->assertJsonPath('material.id', $materialId)
            ->assertJsonPath('material.name', 'Fresh Vinyl Updated');

        $this->assertSame(['material'], array_keys($restored->json()));
        $this->assertNotSoftDeleted('materials', ['id' => $materialId]);

        $restoreLog = ActivityLog::query()
            ->where('action', 'RESTORE')
            ->where('model_type', Material::class)
            ->where('model_id', $materialId)
            ->sole();

        $this->assertSame('Memulihkan bahan: Fresh Vinyl Updated', $restoreLog->description);
        $this->assertSame(['after'], array_keys($restoreLog->payload));
        $this->assertSame($updatedSnapshot, $restoreLog->payload['after']);
    }

    public function test_manager_cannot_update_global_material(): void
    {
        $this->actingAs($this->manager)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'name' => 'Manager Rename',
                'product_category_id' => $this->category->id,
                'cost' => 1,
                'price' => 2,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('materials', [
            'id' => $this->material->id,
            'name' => 'Vinyl Roll',
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_manager_cannot_delete_or_restore_global_material(): void
    {
        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/materials/{$this->material->id}")
            ->assertForbidden();

        $this->assertNotSoftDeleted('materials', ['id' => $this->material->id]);

        $this->material->delete();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/materials/{$this->material->id}/restore")
            ->assertForbidden();

        $this->assertSoftDeleted('materials', ['id' => $this->material->id]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_manager_creates_material_for_own_branch_only(): void
    {
        $response = $this->actingAs($this->manager)
            ->postJson('/api/v1/materials', $this->payload([
                'name' => 'Manager Vinyl',
                'initial_stock' => 4,
                'min_stock' => 1,
            ]))
            ->assertCreated()
            ->assertJsonPath('material.name', 'Manager Vinyl');

        $this->assertDatabaseHas('material_branch_stock', [
            'material_id' => $response->json('material.id'),
            'branch_id' => $this->branchOne->id,
            'current_stock' => 4,
            'min_stock' => 1,
        ]);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $response->json('material.id'),
            'branch_id' => $this->branchTwo->id,
        ]);

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Material::class)
            ->where('model_id', $response->json('material.id'))
            ->sole();

        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(['after'], array_keys($log->payload));
    }

    public function test_guest_gets_401_on_material_crud_endpoints(): void
    {
        $this->postJson('/api/v1/materials', $this->payload())->assertUnauthorized();
        $this->putJson("/api/v1/materials/{$this->material->id}", $this->payload())->assertUnauthorized();
        $this->deleteJson("/api/v1/materials/{$this->material->id}")->assertUnauthorized();
        $this->postJson("/api/v1/materials/{$this->material->id}/restore")->assertUnauthorized();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_material_store_and_update_require_a_name(): void
    {
        $payload = $this->payload();
        unset($payload['name']);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/materials', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'product_category_id' => $this->category->id,
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->assertDatabaseHas('materials', [
            'id' => $this->material->id,
            'name' => 'Vinyl Roll',
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_material_update_validation_errors_are_422_without_writes(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'name' => 'Vinyl Roll',
                'product_category_id' => $this->category->id,
                'unit' => 'sheet',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('unit');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$this->material->id}", [
                'name' => 'Vinyl Roll',
                'product_category_id' => 'not-a-uuid',
                'cost' => 1000,
                'price' => 2000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('product_category_id');

        $this->assertDatabaseHas('materials', [
            'id' => $this->material->id,
            'name' => 'Vinyl Roll',
            'unit' => 'roll',
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_production_and_non_owner_roles_cannot_write_materials(): void
    {
        $payload = $this->payload();

        $production = $this->user('production', $this->branchOne);

        $this->actingAs($production)
            ->postJson('/api/v1/materials', $payload)
            ->assertForbidden();
        $this->actingAs($production)
            ->putJson("/api/v1/materials/{$this->material->id}", $payload)
            ->assertForbidden();
        $this->actingAs($production)
            ->deleteJson("/api/v1/materials/{$this->material->id}")
            ->assertForbidden();
        $this->actingAs($production)
            ->postJson("/api/v1/materials/{$this->material->id}/restore")
            ->assertForbidden();

        foreach (['cashier', 'designer'] as $role) {
            $user = $this->user($role, $this->branchOne);

            $this->actingAs($user)
                ->postJson('/api/v1/materials', $payload)
                ->assertForbidden();
            $this->actingAs($user)
                ->putJson("/api/v1/materials/{$this->material->id}", $payload)
                ->assertForbidden();
        }

        $this->assertDatabaseHas('materials', [
            'id' => $this->material->id,
            'name' => 'Vinyl Roll',
        ]);
        $this->assertDatabaseMissing('materials', ['name' => 'New Vinyl']);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_branchless_non_owner_cannot_write_materials(): void
    {
        $branchless = $this->user('manager', null);

        $this->actingAs($branchless)
            ->postJson('/api/v1/materials', $this->payload(['name' => 'Branchless Material']))
            ->assertForbidden();
        $this->actingAs($branchless)
            ->putJson("/api/v1/materials/{$this->material->id}", $this->payload())
            ->assertForbidden();
        $this->actingAs($branchless)
            ->deleteJson("/api/v1/materials/{$this->material->id}")
            ->assertForbidden();
        $this->actingAs($branchless)
            ->postJson("/api/v1/materials/{$this->material->id}/restore")
            ->assertForbidden();

        $this->assertDatabaseMissing('materials', ['name' => 'Branchless Material']);
        $this->assertDatabaseHas('materials', [
            'id' => $this->material->id,
            'name' => 'Vinyl Roll',
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'New Vinyl',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'dimensions' => '1m x 10m',
            'unit' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ], $overrides);
    }
}
