<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class CatalogAuditCoverageTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchA;

    private Branch $branchB;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private Material $material;

    private MaterialBranchStock $stockA;

    private MaterialBranchStock $stockB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchA = $this->branch('Branch A');
        $this->branchB = $this->branch('Branch B');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchA);
        $this->cashier = $this->user('cashier', $this->branchA);
        $this->designer = $this->user('designer', $this->branchA);
        $this->production = $this->user('production', $this->branchA);

        $category = ProductCategory::create([
            'name' => 'Large Format',
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $this->stockA = MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchA->id,
            'current_stock' => 5,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $this->stockB = MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchB->id,
            'current_stock' => 7,
            'min_stock' => 2,
            'is_active' => true,
        ]);
    }

    public function test_owner_creates_attribute_records_complete_audit(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy',
                'type' => 'finishing',
                'branch_id' => $this->branchA->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->assertJsonPath('attribute.name', 'Glossy')
            ->assertJsonPath('attribute.type', 'finishing')
            ->assertJsonPath('attribute.branch_id', $this->branchA->id)
            ->assertJsonPath('attribute.price', '5000.00')
            ->assertJsonPath('attribute.cost', '2000.00');

        $attributeId = (string) $response->json('attribute.id');

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Attribute::class)
            ->where('model_id', $attributeId)
            ->sole();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame($this->branchA->id, $log->branch_id);
        $this->assertSame('Membuat atribut: Glossy', $log->description);
        $this->assertIsArray($log->payload);
        $this->assertSame('Glossy', $log->payload['name']);
        $this->assertSame('finishing', $log->payload['type']);
        $this->assertSame($this->branchA->id, $log->payload['branch_id']);
        $this->assertSame('5000.00', $log->payload['price']);
        $this->assertSame('2000.00', $log->payload['cost']);
        $this->assertSame('per_pcs', $log->payload['pricing_unit']);
        $this->assertTrue($log->payload['is_active']);
        $this->assertNull($log->payload['material_id']);
        $this->assertNoSensitiveKeys($log->payload);
    }

    public function test_owner_updates_attribute_records_before_and_after_snapshot(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchA->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
            'pricing_unit' => 'per_pcs',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/attributes/{$attribute->id}", [
                'name' => 'Glossy Updated',
                'type' => 'display',
                'price' => 6000,
                'cost' => 2500,
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('attribute.name', 'Glossy Updated')
            ->assertJsonPath('attribute.type', 'display')
            ->assertJsonPath('attribute.price', '6000.00')
            ->assertJsonPath('attribute.cost', '2500.00')
            ->assertJsonPath('attribute.is_active', false);

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Attribute::class)
            ->where('model_id', $attribute->id)
            ->sole();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame($this->branchA->id, $log->branch_id);
        $this->assertSame('Memperbarui atribut: Glossy Updated', $log->description);
        $this->assertIsArray($log->payload);
        $this->assertSame(['before', 'after'], array_keys($log->payload));
        $this->assertSame('Glossy', $log->payload['before']['name']);
        $this->assertSame('Glossy Updated', $log->payload['after']['name']);
        $this->assertSame('finishing', $log->payload['before']['type']);
        $this->assertSame('display', $log->payload['after']['type']);
        $this->assertSame('5000.00', $log->payload['before']['price']);
        $this->assertSame('6000.00', $log->payload['after']['price']);
        $this->assertSame('2000.00', $log->payload['before']['cost']);
        $this->assertSame('2500.00', $log->payload['after']['cost']);
        $this->assertTrue($log->payload['before']['is_active']);
        $this->assertFalse($log->payload['after']['is_active']);
        $this->assertSame($this->branchA->id, $log->payload['before']['branch_id']);
        $this->assertSame($this->branchA->id, $log->payload['after']['branch_id']);
        $this->assertNoSensitiveKeys($log->payload);
    }

    public function test_owner_creates_attribute_type_records_global_audit(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', ['name' => 'UV Coating'])
            ->assertCreated()
            ->assertJsonPath('attribute_type.name', 'UV Coating')
            ->assertJsonPath('attribute_type.slug', 'uv-coating')
            ->assertJsonPath('attribute_type.sort_order', 4)
            ->assertJsonPath('attribute_type.is_active', true);

        $typeId = (string) $response->json('attribute_type.id');

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', AttributeType::class)
            ->where('model_id', $typeId)
            ->sole();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertNull($log->branch_id);
        $this->assertSame('Membuat jenis atribut: UV Coating', $log->description);
        $this->assertIsArray($log->payload);
        $this->assertSame('UV Coating', $log->payload['name']);
        $this->assertSame('uv-coating', $log->payload['slug']);
        $this->assertSame(4, $log->payload['sort_order']);
        $this->assertTrue($log->payload['is_active']);
        $this->assertNoSensitiveKeys($log->payload);
    }

    public function test_owner_updates_attribute_type_records_before_and_after_snapshot(): void
    {
        $type = AttributeType::query()->where('slug', 'cut')->firstOrFail();

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attribute-types/cut', [
                'name' => 'Cutting',
                'sort_order' => 7,
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('attribute_type.name', 'Cutting')
            ->assertJsonPath('attribute_type.slug', 'cut')
            ->assertJsonPath('attribute_type.sort_order', 7)
            ->assertJsonPath('attribute_type.is_active', false);

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', AttributeType::class)
            ->where('model_id', $type->id)
            ->sole();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertNull($log->branch_id);
        $this->assertSame('Memperbarui jenis atribut: Cutting', $log->description);
        $this->assertIsArray($log->payload);
        $this->assertSame(['before', 'after'], array_keys($log->payload));
        $this->assertSame('Potong', $log->payload['before']['name']);
        $this->assertSame('Cutting', $log->payload['after']['name']);
        $this->assertSame('cut', $log->payload['before']['slug']);
        $this->assertSame('cut', $log->payload['after']['slug']);
        $this->assertSame(2, $log->payload['before']['sort_order']);
        $this->assertSame(7, $log->payload['after']['sort_order']);
        $this->assertTrue($log->payload['before']['is_active']);
        $this->assertFalse($log->payload['after']['is_active']);
        $this->assertNoSensitiveKeys($log->payload);
    }

    public function test_owner_sets_branch_minimum_stock_records_target_branch_audit(): void
    {
        $response = $this->actingAs($this->owner)
            ->patchJson("/api/v1/materials/{$this->material->id}/min-stock", [
                'branch_id' => $this->branchB->id,
                'min_stock' => 4.5,
            ])
            ->assertOk();

        $stock = collect($response->json('material.stocks'))
            ->firstWhere('branch_id', $this->branchB->id);

        $this->assertNotNull($stock);
        $this->assertSame(4.5, (float) $stock['min_stock']);

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->sole();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame($this->branchB->id, $log->branch_id);
        $this->assertSame('Memperbarui stok minimum bahan: Vinyl Roll', $log->description);
        $this->assertIsArray($log->payload);
        $this->assertSame(['branch_id', 'before', 'after'], array_keys($log->payload));
        $this->assertSame($this->branchB->id, $log->payload['branch_id']);
        $this->assertSame(['min_stock'], array_keys($log->payload['before']));
        $this->assertSame(['min_stock'], array_keys($log->payload['after']));
        $this->assertSame(2.0, (float) $log->payload['before']['min_stock']);
        $this->assertSame(4.5, (float) $log->payload['after']['min_stock']);
        $this->assertNoSensitiveKeys($log->payload);
    }

    public function test_manager_updates_branch_availability_records_branch_audit(): void
    {
        $this->actingAs($this->manager)
            ->patchJson("/api/v1/materials/{$this->material->id}/branch-availability", [
                'is_active' => false,
            ])
            ->assertOk()
            ->assertJsonPath('material.stocks.0.branch_id', $this->branchA->id)
            ->assertJsonPath('material.stocks.0.is_active', false);

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Material::class)
            ->where('model_id', $this->material->id)
            ->sole();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchA->id, $log->branch_id);
        $this->assertSame('Mengubah ketersediaan cabang bahan: Vinyl Roll', $log->description);
        $this->assertSame([
            'branch_id' => $this->branchA->id,
            'before' => ['is_active' => true],
            'after' => ['is_active' => false],
        ], $log->payload);
        $this->assertNoSensitiveKeys($log->payload);
    }

    public function test_guest_gets_401_on_all_catalog_and_stock_writes_without_audit(): void
    {
        $attribute = $this->attribute($this->branchA, 'Glossy');

        $this->postJson('/api/v1/attributes', $this->attributePayload('Guest'))->assertUnauthorized();
        $this->putJson("/api/v1/attributes/{$attribute->id}", $this->attributePayload('Guest'))->assertUnauthorized();
        $this->postJson('/api/v1/attribute-types', ['name' => 'Guest Type'])->assertUnauthorized();
        $this->putJson('/api/v1/attribute-types/finishing', ['name' => 'Guest Type'])->assertUnauthorized();
        $this->patchJson($this->minStockUrl(), [
            'branch_id' => $this->branchA->id,
            'min_stock' => 2,
        ])->assertUnauthorized();
        $this->patchJson($this->availabilityUrl(), [
            'branch_id' => $this->branchA->id,
            'is_active' => false,
        ])->assertUnauthorized();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_wrong_roles_get_403_on_all_catalog_and_stock_writes_without_audit(): void
    {
        $attribute = $this->attribute($this->branchA, 'Glossy');

        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            $this->actingAs($actor)
                ->postJson('/api/v1/attributes', $this->attributePayload('Blocked'))
                ->assertForbidden();
            $this->actingAs($actor)
                ->putJson("/api/v1/attributes/{$attribute->id}", $this->attributePayload('Blocked'))
                ->assertForbidden();
            $this->actingAs($actor)
                ->patchJson($this->minStockUrl(), ['min_stock' => 3])
                ->assertForbidden();
            $this->actingAs($actor)
                ->patchJson($this->availabilityUrl(), ['is_active' => false])
                ->assertForbidden();
        }

        foreach ([$this->manager, $this->cashier, $this->designer, $this->production] as $actor) {
            $this->actingAs($actor)
                ->postJson('/api/v1/attribute-types', ['name' => 'Blocked Type'])
                ->assertForbidden();
            $this->actingAs($actor)
                ->putJson('/api/v1/attribute-types/finishing', ['name' => 'Blocked Type'])
                ->assertForbidden();
        }

        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseHas('attributes', ['id' => $attribute->id, 'name' => 'Glossy']);
        $this->assertDatabaseMissing('attribute_types', ['name' => 'Blocked Type']);
    }

    public function test_cross_branch_and_branchless_managers_get_403_without_audit(): void
    {
        $attributeA = $this->attribute($this->branchA, 'Glossy A');
        $attributeB = $this->attribute($this->branchB, 'Glossy B');
        $branchlessManager = $this->user('manager', null);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/attributes', array_merge($this->attributePayload('Cross Branch'), [
                'branch_id' => $this->branchB->id,
            ]))
            ->assertForbidden();
        $this->actingAs($this->manager)
            ->putJson("/api/v1/attributes/{$attributeB->id}", $this->attributePayload('Cross Branch Updated'))
            ->assertForbidden();
        $this->actingAs($this->manager)
            ->patchJson($this->minStockUrl(), [
                'branch_id' => $this->branchB->id,
                'min_stock' => 9,
            ])
            ->assertForbidden();
        $this->actingAs($this->manager)
            ->patchJson($this->availabilityUrl(), [
                'branch_id' => $this->branchB->id,
                'is_active' => false,
            ])
            ->assertForbidden();

        $this->actingAs($branchlessManager)
            ->postJson('/api/v1/attributes', array_merge($this->attributePayload('Branchless'), [
                'branch_id' => $this->branchA->id,
            ]))
            ->assertForbidden();
        $this->actingAs($branchlessManager)
            ->putJson("/api/v1/attributes/{$attributeA->id}", $this->attributePayload('Branchless Updated'))
            ->assertForbidden();
        $this->actingAs($branchlessManager)
            ->patchJson($this->minStockUrl(), ['min_stock' => 3])
            ->assertForbidden();
        $this->actingAs($branchlessManager)
            ->patchJson($this->availabilityUrl(), ['is_active' => false])
            ->assertForbidden();

        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseHas('attributes', ['id' => $attributeA->id, 'name' => 'Glossy A']);
        $this->assertDatabaseHas('attributes', ['id' => $attributeB->id, 'name' => 'Glossy B']);
        $this->assertDatabaseHas('material_branch_stock', [
            'id' => $this->stockB->id,
            'min_stock' => 2,
            'is_active' => true,
        ]);
    }

    public function test_attribute_and_attribute_type_validation_failures_write_no_audit_rows(): void
    {
        $attribute = $this->attribute($this->branchA, 'Existing');
        $this->attribute($this->branchA, 'Second');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Bad Type',
                'type' => 'missing-type',
                'branch_id' => $this->branchA->id,
                'price' => 1000,
                'cost' => 500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Existing',
                'type' => 'finishing',
                'branch_id' => $this->branchA->id,
                'price' => 1000,
                'cost' => 500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'No Branch',
                'type' => 'finishing',
                'price' => 1000,
                'cost' => 500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/attributes/{$attribute->id}", [
                'name' => 'Second',
                'type' => 'finishing',
                'price' => 1000,
                'cost' => 500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/attributes/{$attribute->id}", [
                'name' => 'Existing Changed',
                'type' => 'missing-type',
                'price' => 1000,
                'cost' => 500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', ['name' => '!!!'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', ['name' => 'Finishing'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attribute-types', ['name' => 'Bad Order', 'sort_order' => -1])
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort_order');

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attribute-types/cut', ['name' => 'Finishing'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attribute-types/cut', ['name' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseHas('attributes', ['id' => $attribute->id, 'name' => 'Existing']);
        $this->assertDatabaseHas('attribute_types', ['slug' => 'cut', 'name' => 'Potong']);
    }

    public function test_stock_configuration_validation_failures_write_no_audit_rows(): void
    {
        $branchWithoutStock = $this->branch('Branch Without Stock');

        $this->actingAs($this->owner)
            ->patchJson($this->minStockUrl(), ['branch_id' => $this->branchA->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('min_stock');

        $this->actingAs($this->owner)
            ->patchJson($this->minStockUrl(), ['min_stock' => 2])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->patchJson($this->minStockUrl(), [
                'branch_id' => $this->branchA->id,
                'min_stock' => -1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('min_stock');

        $this->actingAs($this->owner)
            ->patchJson($this->minStockUrl(), [
                'branch_id' => (string) Str::uuid(),
                'min_stock' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->patchJson($this->minStockUrl(), [
                'branch_id' => $branchWithoutStock->id,
                'min_stock' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->patchJson($this->availabilityUrl(), ['branch_id' => $this->branchA->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');

        $this->actingAs($this->owner)
            ->patchJson($this->availabilityUrl(), ['is_active' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->patchJson($this->availabilityUrl(), [
                'branch_id' => $this->branchA->id,
                'is_active' => 'maybe',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_active');

        $this->actingAs($this->owner)
            ->patchJson($this->availabilityUrl(), [
                'branch_id' => (string) Str::uuid(),
                'is_active' => false,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->patchJson($this->availabilityUrl(), [
                'branch_id' => $branchWithoutStock->id,
                'is_active' => false,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertDatabaseHas('material_branch_stock', [
            'id' => $this->stockA->id,
            'min_stock' => 1,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('material_branch_stock', [
            'id' => $this->stockB->id,
            'min_stock' => 2,
            'is_active' => true,
        ]);
    }

    public function test_production_is_denied_catalog_writes_and_material_reads_stay_money_free(): void
    {
        $attribute = $this->attribute($this->branchA, 'Glossy');

        $this->actingAs($this->production)
            ->postJson('/api/v1/attributes', $this->attributePayload('Blocked'))
            ->assertForbidden();
        $this->actingAs($this->production)
            ->putJson("/api/v1/attributes/{$attribute->id}", $this->attributePayload('Blocked'))
            ->assertForbidden();
        $this->actingAs($this->production)
            ->postJson('/api/v1/attribute-types', ['name' => 'Blocked Type'])
            ->assertForbidden();
        $this->actingAs($this->production)
            ->putJson('/api/v1/attribute-types/finishing', ['name' => 'Blocked Type'])
            ->assertForbidden();
        $this->actingAs($this->production)
            ->patchJson($this->minStockUrl(), ['min_stock' => 3])
            ->assertForbidden();
        $this->actingAs($this->production)
            ->patchJson($this->availabilityUrl(), ['is_active' => false])
            ->assertForbidden();

        $this->actingAs($this->production)->getJson('/api/v1/attributes')->assertForbidden();
        $this->actingAs($this->production)->getJson('/api/v1/attribute-types')->assertForbidden();

        $materials = $this->actingAs($this->production)
            ->getJson('/api/v1/materials')
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($materials);

        foreach ($materials as $material) {
            $this->assertIsArray($material);
            $this->assertArrayNotHasKey('cost', $material);
            $this->assertArrayNotHasKey('price', $material);
            $this->assertArrayNotHasKey('stocks', $material);
        }

        $this->assertDatabaseCount('activity_logs', 0);
    }

    private function attribute(Branch $branch, string $name): Attribute
    {
        return Attribute::create([
            'branch_id' => $branch->id,
            'name' => $name,
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
            'pricing_unit' => 'per_pcs',
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributePayload(string $name): array
    {
        return [
            'name' => $name,
            'type' => 'finishing',
            'branch_id' => $this->branchA->id,
            'price' => 5000,
            'cost' => 2000,
        ];
    }

    private function minStockUrl(): string
    {
        return "/api/v1/materials/{$this->material->id}/min-stock";
    }

    private function availabilityUrl(): string
    {
        return "/api/v1/materials/{$this->material->id}/branch-availability";
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function assertNoSensitiveKeys(array $payload): void
    {
        $forbidden = [
            'password',
            'password_confirmation',
            'current_password',
            'new_password',
            'remember_token',
            'token',
            'secret',
            'access_key',
            'secret_key',
        ];

        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $lower = strtolower($key);
                $this->assertFalse(
                    in_array($lower, $forbidden, true),
                    "Unexpected sensitive audit key: {$key}"
                );
                $this->assertStringNotContainsString('password', $lower);
            }

            if (is_array($value)) {
                $this->assertNoSensitiveKeys($value);
            }
        }
    }
}
