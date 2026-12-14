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

class MaterialConversionApiTest extends TestCase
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

    private ProductCategory $category;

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

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
        ]);
    }

    public function test_owner_and_manager_create_and_update_purchase_unit_and_conversion_factor(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/materials', $this->payload([
                'name' => 'Vinyl Roll',
                'unit' => 'm2',
                'purchase_unit' => 'roll',
                'conversion_factor' => 224,
            ]))
            ->assertCreated()
            ->assertJsonPath('material.unit', 'm2')
            ->assertJsonPath('material.purchase_unit', 'roll')
            ->assertJsonPath('material.conversion_factor', '224.0000');

        $materialId = (string) $created->json('material.id');
        $material = Material::query()->findOrFail($materialId);
        $this->assertSame('roll', $material->purchase_unit);
        $this->assertSame('224.0000', $material->conversion_factor);

        $createLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Material::class)
            ->where('model_id', $materialId)
            ->sole();
        $this->assertSame('roll', $createLog->payload['after']['purchase_unit']);
        $this->assertSame('224.0000', $createLog->payload['after']['conversion_factor']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$materialId}", $this->payload([
                'name' => 'Vinyl Roll Updated',
                'unit' => 'm2',
                'purchase_unit' => 'pack',
                'conversion_factor' => '12.5',
            ]))
            ->assertOk()
            ->assertJsonPath('material.name', 'Vinyl Roll Updated')
            ->assertJsonPath('material.purchase_unit', 'pack')
            ->assertJsonPath('material.conversion_factor', '12.5000');

        $updateLog = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Material::class)
            ->where('model_id', $materialId)
            ->sole();
        $this->assertSame('roll', $updateLog->payload['before']['purchase_unit']);
        $this->assertSame('224.0000', $updateLog->payload['before']['conversion_factor']);
        $this->assertSame('pack', $updateLog->payload['after']['purchase_unit']);
        $this->assertSame('12.5000', $updateLog->payload['after']['conversion_factor']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$materialId}", $this->payload([
                'name' => 'Vinyl Roll Updated',
                'unit' => 'm2',
            ]))
            ->assertOk()
            ->assertJsonPath('material.purchase_unit', 'pack')
            ->assertJsonPath('material.conversion_factor', '12.5000');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$materialId}", $this->payload([
                'name' => 'Vinyl Roll Updated',
                'unit' => 'm2',
                'purchase_unit' => null,
            ]))
            ->assertOk()
            ->assertJsonPath('material.purchase_unit', null)
            ->assertJsonPath('material.conversion_factor', '1.0000');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$materialId}", $this->payload([
                'name' => 'Vinyl Roll Updated',
                'unit' => 'm2',
                'purchase_unit' => 'm2',
            ]))
            ->assertOk()
            ->assertJsonPath('material.purchase_unit', 'm2')
            ->assertJsonPath('material.conversion_factor', '1.0000');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$materialId}", $this->payload([
                'name' => 'Vinyl Roll Updated',
                'unit' => 'm2',
                'purchase_unit' => 'm2',
                'conversion_factor' => 10,
            ]))
            ->assertOk()
            ->assertJsonPath('material.purchase_unit', 'm2')
            ->assertJsonPath('material.conversion_factor', '10.0000');

        $managerCreated = $this->actingAs($this->manager)
            ->postJson('/api/v1/materials', $this->payload([
                'name' => 'Manager Rim',
                'unit' => 'lembar',
                'purchase_unit' => 'rim',
                'conversion_factor' => 500,
            ]))
            ->assertCreated()
            ->assertJsonPath('material.purchase_unit', 'rim')
            ->assertJsonPath('material.conversion_factor', '500.0000');

        $managerMaterialId = (string) $managerCreated->json('material.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$managerMaterialId}", $this->payload([
                'name' => 'Manager Rim Updated',
                'unit' => 'lembar',
                'purchase_unit' => 'box',
                'conversion_factor' => 100,
            ]))
            ->assertOk()
            ->assertJsonPath('material.purchase_unit', 'box')
            ->assertJsonPath('material.conversion_factor', '100.0000');
    }

    public function test_validation_422_for_invalid_purchase_unit_and_conversion_factor(): void
    {
        $cases = [
            [['purchase_unit' => 'sak'], 'purchase_unit'],
            [['conversion_factor' => 0], 'conversion_factor'],
            [['conversion_factor' => -1], 'conversion_factor'],
            [['conversion_factor' => 100000000], 'conversion_factor'],
            [['conversion_factor' => 'not-a-number'], 'conversion_factor'],
        ];

        foreach ($cases as [$overrides, $errorKey]) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/materials', $this->payload($overrides))
                ->assertStatus(422)
                ->assertJsonValidationErrors($errorKey);
        }

        $material = $this->material();

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$material->id}", $this->payload([
                'purchase_unit' => 'sak',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('purchase_unit');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/materials/{$material->id}", $this->payload([
                'conversion_factor' => 0,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('conversion_factor');

        $this->assertDatabaseCount('materials', 1);
        $this->assertSame('1.0000', $material->fresh()?->conversion_factor);
    }

    public function test_forbidden_and_guest_and_branchless(): void
    {
        $material = $this->material();

        $this->postJson('/api/v1/materials', $this->payload())
            ->assertUnauthorized();
        $this->putJson("/api/v1/materials/{$material->id}", $this->payload())
            ->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/materials', $this->payload())
                ->assertForbidden();
            $this->actingAs($user)
                ->putJson("/api/v1/materials/{$material->id}", $this->payload())
                ->assertForbidden();
        }

        $this->actingAs($this->branchlessManager)
            ->postJson('/api/v1/materials', $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('materials', 1);
        $this->assertDatabaseHas('materials', [
            'id' => $material->id,
            'name' => 'Existing Material',
        ]);
    }

    private function material(): Material
    {
        return Material::create([
            'name' => 'Existing Material',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 1000,
            'price' => 2000,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'New Material',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'dimensions' => null,
            'unit' => 'm2',
            'cost' => 1000,
            'price' => 2000,
        ], $overrides);
    }
}
