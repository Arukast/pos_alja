<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class BulkPriceUpdateApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $branchTwoManager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    private Product $productOne;

    private Product $productTwo;

    private Product $productOther;

    private Attribute $attributeOne;

    private Attribute $attributeTwo;

    private Attribute $attributeOther;

    private Material $materialOne;

    private Material $materialTwo;

    private Material $materialNoStock;

    private MaterialBranchStock $stockOne;

    private MaterialBranchStock $stockTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->branchTwoManager = $this->user('manager', $this->branchTwo);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Printing',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $this->productOne = $this->makeProduct([
            'name' => 'Produk Satu',
            'price' => 100000,
            'cost' => 40000,
        ]);
        $this->productTwo = $this->makeProduct([
            'name' => 'Produk Dua',
            'price' => 12345,
            'cost' => 5000,
        ]);
        $this->productOther = $this->makeProduct([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Produk Cabang Lain',
            'price' => 80000,
            'cost' => 30000,
        ]);

        $this->attributeOne = $this->makeAttribute('Finishing A', [
            'price' => 5000,
            'cost' => 2000,
        ]);
        $this->attributeTwo = $this->makeAttribute('Finishing B', [
            'price' => 10000,
            'cost' => 3000,
        ]);
        $this->attributeOther = $this->makeAttribute('Finishing Lain', [
            'branch_id' => $this->branchTwo->id,
            'price' => 7000,
            'cost' => 2500,
        ]);

        $this->materialOne = $this->makeMaterial('Bahan Satu', [
            'price' => 2000,
            'cost' => 1000,
        ]);
        $this->materialTwo = $this->makeMaterial('Bahan Dua', [
            'price' => 3000,
            'cost' => 1500,
        ]);
        $this->materialNoStock = $this->makeMaterial('Bahan Tanpa Stok', [
            'price' => 4000,
            'cost' => 2000,
        ]);

        $this->stockOne = MaterialBranchStock::create([
            'material_id' => $this->materialOne->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 1,
            'price' => null,
            'cost' => null,
            'is_active' => true,
        ]);
        $this->stockTwo = MaterialBranchStock::create([
            'material_id' => $this->materialTwo->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 10,
            'min_stock' => 1,
            'price' => 3000,
            'cost' => 1200,
            'is_active' => true,
        ]);
        MaterialBranchStock::create([
            'material_id' => $this->materialNoStock->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 10,
            'min_stock' => 1,
            'price' => 4000,
            'cost' => 2000,
            'is_active' => true,
        ]);
    }

    public function test_guest_cannot_bulk_update_prices(): void
    {
        $this->postJson($this->url(), $this->payload())->assertUnauthorized();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_cashier_designer_and_production_cannot_bulk_update_prices(): void
    {
        $responses = [];

        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            $response = $this->actingAs($actor)
                ->postJson($this->url(), $this->payload(['dry_run' => false]));

            $response->assertForbidden();
            $responses[] = $response;
        }

        $productionResponse = $responses[2];
        $this->assertStringNotContainsString('price_before', $productionResponse->getContent());
        $this->assertStringNotContainsString('cost_before', $productionResponse->getContent());
        $productionResponse->assertJsonMissingPath('items');

        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertSame('100000.00', $this->formatMoney($this->productOne->fresh()?->price));
    }

    public function test_branchless_manager_cannot_bulk_update_prices(): void
    {
        $this->actingAs($this->branchlessManager)
            ->postJson($this->url(), $this->payload(['dry_run' => false]))
            ->assertForbidden();

        $this->assertDatabaseCount('activity_logs', 0);
        $this->assertSame('100000.00', $this->formatMoney($this->productOne->fresh()?->price));
    }

    public function test_manager_sending_foreign_branch_is_forbidden(): void
    {
        Event::fake([OrderUpdated::class]);

        $this->actingAs($this->manager)
            ->postJson($this->url(), $this->payload([
                'branch_id' => $this->branchTwo->id,
                'ids' => [$this->productOther->id],
                'dry_run' => false,
            ]))
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => $this->branchTwo->id,
                'ids' => [$this->materialOne->id],
                'dry_run' => false,
            ]))
            ->assertForbidden();

        $this->assertSame('80000.00', $this->formatMoney($this->productOther->fresh()?->price));
        $this->assertSame('2000.00', $this->formatMoney($this->materialOne->fresh()?->price));
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_owner_can_update_any_selected_branch(): void
    {
        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'products',
                'branch_id' => $this->branchTwo->id,
                'ids' => [$this->productOther->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 500,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_after', '80500.00');

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'attributes',
                'branch_id' => $this->branchTwo->id,
                'ids' => [$this->attributeOther->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 1000,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_after', '8000.00');

        $this->assertSame('80500.00', $this->formatMoney($this->productOther->fresh()?->price));
        $this->assertSame('8000.00', $this->formatMoney($this->attributeOther->fresh()?->price));
        $this->assertSame('100000.00', $this->formatMoney($this->productOne->fresh()?->price));
        $this->assertSame('5000.00', $this->formatMoney($this->attributeOne->fresh()?->price));
    }

    public function test_manager_is_forced_to_own_branch_when_branch_omitted_or_own(): void
    {
        $this->actingAs($this->manager)
            ->postJson($this->url(), $this->payload([
                'branch_id' => null,
                'ids' => [$this->productOne->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 1000,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $this->productOne->id)
            ->assertJsonPath('items.0.price_after', '101000.00')
            ->assertJsonPath('affected_count', 1);

        $this->actingAs($this->manager)
            ->postJson($this->url(), $this->payload([
                'branch_id' => $this->branchOne->id,
                'ids' => [$this->productTwo->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 2000,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.id', $this->productTwo->id)
            ->assertJsonPath('items.0.price_after', '14345.00');

        $this->actingAs($this->branchTwoManager)
            ->postJson($this->url(), $this->payload([
                'branch_id' => null,
                'ids' => [$this->productOther->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 500,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_after', '80500.00');

        $this->assertSame('101000.00', $this->formatMoney($this->productOne->fresh()?->price));
        $this->assertSame('14345.00', $this->formatMoney($this->productTwo->fresh()?->price));
        $this->assertSame('80500.00', $this->formatMoney($this->productOther->fresh()?->price));

        $log = ActivityLog::query()->where('action', AuditLogger::BULK_PRICE_UPDATE)->firstOrFail();
        $this->assertSame($this->branchOne->id, $log->branch_id);
    }

    public function test_manager_material_override_resolves_null_columns_and_preserves_untouched_columns(): void
    {
        Event::fake([OrderUpdated::class]);

        $response = $this->actingAs($this->manager)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => null,
                'ids' => [$this->materialOne->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 500,
                'dry_run' => false,
            ]));

        $response->assertOk();
        $this->assertSame([
            'items' => [[
                'id' => $this->materialOne->id,
                'name' => 'Bahan Satu',
                'price_before' => '2000.00',
                'price_after' => '2500.00',
                'cost_before' => '1000.00',
                'cost_after' => '1000.00',
                'cost_exceeds_price' => false,
            ]],
            'affected_count' => 1,
        ], $response->json());

        $stock = $this->stockOne->fresh();
        $this->assertNotNull($stock);
        $this->assertSame('2500.00', $this->formatMoney($stock->price));
        $this->assertNull($stock->cost);

        $material = $this->materialOne->fresh();
        $this->assertNotNull($material);
        $this->assertSame('2000.00', $this->formatMoney($material->price));
        $this->assertSame('1000.00', $this->formatMoney($material->cost));

        $log = ActivityLog::query()->where('action', AuditLogger::BULK_PRICE_UPDATE)->sole();
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame('materials', $log->payload['target_type']);
        $this->assertSame($this->branchOne->id, $log->payload['branch_id']);

        Event::assertDispatchedTimes(OrderUpdated::class, 1);
        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_manager_material_override_rejects_any_missing_stock_row_with_exact_message(): void
    {
        Event::fake([OrderUpdated::class]);

        $response = $this->actingAs($this->manager)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => null,
                'ids' => [$this->materialOne->id, $this->materialNoStock->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 500,
                'dry_run' => false,
            ]));

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['ids']);
        $response->assertJsonPath(
            'errors.ids.0',
            'Beberapa bahan belum terdaftar di cabang ini.'
        );

        $stock = $this->stockOne->fresh();
        $this->assertNotNull($stock);
        $this->assertNull($stock->price);
        $this->assertNull($stock->cost);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->materialNoStock->id,
            'branch_id' => $this->branchOne->id,
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_owner_branch_validation_and_requirements(): void
    {
        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['branch_id' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'attributes',
                'branch_id' => null,
                'ids' => [$this->attributeOne->id],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['branch_id' => 'not-a-uuid']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['branch_id' => (string) Str::uuid()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $deletedBranch = $this->branch('Deleted Branch');
        $deletedBranch->delete();

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['branch_id' => $deletedBranch->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => 'not-a-uuid',
                'ids' => [$this->materialOne->id],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => (string) Str::uuid(),
                'ids' => [$this->materialOne->id],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_validation_rejects_invalid_target_type_ids_fields_modes_values_rounding_and_dry_run(): void
    {
        $missingIds = $this->payload();
        unset($missingIds['ids']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $missingIds)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['ids' => []]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $tooManyIds = array_map(static fn (): string => (string) Str::uuid(), range(1, 201));

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['ids' => $tooManyIds]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['ids' => ['not-a-uuid']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids.0']);

        $duplicateResponse = $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'ids' => [$this->productOne->id, strtoupper((string) $this->productOne->id)],
            ]));

        $this->assertIdsValidationError($duplicateResponse);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['target_type' => 'bogus']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['target_type']);

        $missingTarget = $this->payload();
        unset($missingTarget['target_type']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $missingTarget)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['target_type']);

        foreach (['field', 'mode', 'value'] as $requiredField) {
            $missingField = $this->payload();
            unset($missingField[$requiredField]);

            $this->actingAs($this->owner)
                ->postJson($this->url(), $missingField)
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$requiredField]);
        }

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['field' => 'sku']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['field']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['mode' => 'multiply']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mode']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['value' => 'abc']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['value']);

        foreach ([-101, 1001] as $invalidPercent) {
            $this->actingAs($this->owner)
                ->postJson($this->url(), $this->payload([
                    'mode' => 'percent',
                    'value' => $invalidPercent,
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['value']);
        }

        foreach ([-1000000000, 1000000000] as $invalidFlat) {
            $this->actingAs($this->owner)
                ->postJson($this->url(), $this->payload([
                    'mode' => 'flat',
                    'value' => $invalidFlat,
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['value']);
        }

        foreach ([2, 250, 'abc'] as $invalidRoundTo) {
            $this->actingAs($this->owner)
                ->postJson($this->url(), $this->payload(['round_to' => $invalidRoundTo]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['round_to']);
        }

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['dry_run' => 'maybe']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dry_run']);

        foreach ([-100, 1000] as $validPercent) {
            $this->actingAs($this->owner)
                ->postJson($this->url(), $this->payload([
                    'mode' => 'percent',
                    'value' => $validPercent,
                ]))
                ->assertOk();
        }

        foreach ([-999999999, 999999999] as $validFlat) {
            $this->actingAs($this->owner)
                ->postJson($this->url(), $this->payload([
                    'mode' => 'flat',
                    'value' => $validFlat,
                ]))
                ->assertOk();
        }

        foreach ([1, 100, 500, 1000] as $validRoundTo) {
            $this->actingAs($this->owner)
                ->postJson($this->url(), $this->payload(['round_to' => $validRoundTo]))
                ->assertOk();
        }
    }

    public function test_dry_run_defaults_to_false_when_omitted(): void
    {
        $payload = $this->payload([
            'ids' => [$this->productOne->id],
            'field' => 'price',
            'mode' => 'flat',
            'value' => 1000,
        ]);
        unset($payload['dry_run']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $payload)
            ->assertOk()
            ->assertJsonPath('items.0.price_after', '101000.00');

        $this->assertSame('101000.00', $this->formatMoney($this->productOne->fresh()?->price));
        $this->assertEquals(1, ActivityLog::query()->where('action', AuditLogger::BULK_PRICE_UPDATE)->count());
    }

    public function test_unknown_and_soft_deleted_ids_return_422_on_ids(): void
    {
        $unknown = (string) Str::uuid();

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['ids' => [$unknown]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $deletedProduct = $this->makeProduct(['name' => 'Produk Terhapus']);
        $deletedProduct->delete();

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload(['ids' => [$deletedProduct->id]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $deletedAttribute = $this->makeAttribute('Atribut Terhapus');
        $deletedAttribute->delete();

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'attributes',
                'ids' => [$deletedAttribute->id],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'attributes',
                'ids' => [$unknown],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $deletedMaterial = $this->makeMaterial('Bahan Terhapus');
        $deletedMaterial->delete();

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => null,
                'ids' => [$deletedMaterial->id],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => null,
                'ids' => [$unknown],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => $this->branchOne->id,
                'ids' => [$deletedMaterial->id],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_cross_branch_product_and_attribute_ids_return_403_without_partial_writes(): void
    {
        Event::fake([OrderUpdated::class]);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'ids' => [$this->productOne->id, $this->productOther->id],
                'dry_run' => false,
            ]))
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson($this->url(), $this->payload([
                'branch_id' => null,
                'ids' => [$this->productOther->id],
                'dry_run' => false,
            ]))
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'attributes',
                'ids' => [$this->attributeOne->id, $this->attributeOther->id],
                'dry_run' => false,
            ]))
            ->assertForbidden();

        $this->assertSame('100000.00', $this->formatMoney($this->productOne->fresh()?->price));
        $this->assertSame('80000.00', $this->formatMoney($this->productOther->fresh()?->price));
        $this->assertSame('5000.00', $this->formatMoney($this->attributeOne->fresh()?->price));
        $this->assertSame('7000.00', $this->formatMoney($this->attributeOther->fresh()?->price));
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_owner_global_materials_update_only_requested_columns_and_audit_null_branch(): void
    {
        Event::fake([OrderUpdated::class]);

        $materialCeiling = $this->makeMaterial('Bahan Batas', [
            'price' => 999999999.99,
            'cost' => 100,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => null,
                'ids' => [$this->materialOne->id, $this->materialTwo->id, $materialCeiling->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 1000,
                'dry_run' => false,
            ]));

        $response->assertOk();
        $this->assertEquals(1, ActivityLog::query()->where('action', AuditLogger::BULK_PRICE_UPDATE)->count());
        $this->assertSame([
            'items' => [
                [
                    'id' => $this->materialOne->id,
                    'name' => 'Bahan Satu',
                    'price_before' => '2000.00',
                    'price_after' => '3000.00',
                    'cost_before' => '1000.00',
                    'cost_after' => '1000.00',
                    'cost_exceeds_price' => false,
                ],
                [
                    'id' => $this->materialTwo->id,
                    'name' => 'Bahan Dua',
                    'price_before' => '3000.00',
                    'price_after' => '4000.00',
                    'cost_before' => '1500.00',
                    'cost_after' => '1500.00',
                    'cost_exceeds_price' => false,
                ],
                [
                    'id' => $materialCeiling->id,
                    'name' => 'Bahan Batas',
                    'price_before' => '999999999.99',
                    'price_after' => '999999999.99',
                    'cost_before' => '100.00',
                    'cost_after' => '100.00',
                    'cost_exceeds_price' => false,
                ],
            ],
            'affected_count' => 3,
        ], $response->json());

        $first = $this->materialOne->fresh();
        $this->assertNotNull($first);
        $this->assertSame('3000.00', $this->formatMoney($first->price));
        $this->assertSame('1000.00', $this->formatMoney($first->cost));

        $stockOne = $this->stockOne->fresh();
        $stockTwo = $this->stockTwo->fresh();
        $this->assertNotNull($stockOne);
        $this->assertNotNull($stockTwo);
        $this->assertNull($stockOne->price);
        $this->assertNull($stockOne->cost);
        $this->assertSame('3000.00', $this->formatMoney($stockTwo->price));
        $this->assertSame('1200.00', $this->formatMoney($stockTwo->cost));

        $log = ActivityLog::query()->where('action', AuditLogger::BULK_PRICE_UPDATE)->sole();
        $this->assertNull($log->branch_id);
        $this->assertNull($log->payload['branch_id']);
        $this->assertSame('materials', $log->payload['target_type']);
        $this->assertSame($response->json('items'), $log->payload['changes']);
        $this->assertSame(3, $log->payload['affected_count']);

        Event::assertDispatchedTimes(OrderUpdated::class, 1);
        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === null
        );
    }

    public function test_owner_branch_materials_update_stock_override_only_and_require_stock_row(): void
    {
        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => $this->branchOne->id,
                'ids' => [$this->materialOne->id, $this->materialTwo->id],
                'field' => 'cost',
                'mode' => 'flat',
                'value' => 200,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_before', '2000.00')
            ->assertJsonPath('items.0.price_after', '2000.00')
            ->assertJsonPath('items.0.cost_before', '1000.00')
            ->assertJsonPath('items.0.cost_after', '1200.00')
            ->assertJsonPath('items.1.price_before', '3000.00')
            ->assertJsonPath('items.1.price_after', '3000.00')
            ->assertJsonPath('items.1.cost_before', '1200.00')
            ->assertJsonPath('items.1.cost_after', '1400.00');

        $stock = $this->stockOne->fresh();
        $material = $this->materialOne->fresh();
        $stockTwo = $this->stockTwo->fresh();
        $materialTwo = $this->materialTwo->fresh();
        $this->assertNotNull($stock);
        $this->assertNotNull($material);
        $this->assertNotNull($stockTwo);
        $this->assertNotNull($materialTwo);
        $this->assertNull($stock->price);
        $this->assertSame('1200.00', $this->formatMoney($stock->cost));
        $this->assertSame('2000.00', $this->formatMoney($material->price));
        $this->assertSame('1000.00', $this->formatMoney($material->cost));
        $this->assertSame('3000.00', $this->formatMoney($stockTwo->price));
        $this->assertSame('1400.00', $this->formatMoney($stockTwo->cost));
        $this->assertSame('3000.00', $this->formatMoney($materialTwo->price));
        $this->assertSame('1500.00', $this->formatMoney($materialTwo->cost));

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => $this->branchOne->id,
                'ids' => [$this->materialOne->id, $this->materialNoStock->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 100,
                'dry_run' => false,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ids'])
            ->assertJsonPath('errors.ids.0', 'Beberapa bahan belum terdaftar di cabang ini.');

        $unchangedStock = $this->stockOne->fresh();
        $this->assertNotNull($unchangedStock);
        $this->assertNull($unchangedStock->price);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->materialNoStock->id,
            'branch_id' => $this->branchOne->id,
        ]);
        $this->assertEquals(1, ActivityLog::query()->where('action', AuditLogger::BULK_PRICE_UPDATE)->count());
    }

    public function test_dry_run_returns_preview_without_writes_audit_or_broadcast(): void
    {
        Event::fake([OrderUpdated::class]);

        $response = $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'branch_id' => $this->branchOne->id,
                'ids' => [$this->productTwo->id, $this->productOne->id],
                'field' => 'both',
                'mode' => 'percent',
                'value' => 10,
                'round_to' => 100,
                'dry_run' => true,
            ]));

        $response->assertOk();
        $this->assertSame([
            'items' => [
                [
                    'id' => $this->productTwo->id,
                    'name' => 'Produk Dua',
                    'price_before' => '12345.00',
                    'price_after' => '13600.00',
                    'cost_before' => '5000.00',
                    'cost_after' => '5500.00',
                    'cost_exceeds_price' => false,
                ],
                [
                    'id' => $this->productOne->id,
                    'name' => 'Produk Satu',
                    'price_before' => '100000.00',
                    'price_after' => '110000.00',
                    'cost_before' => '40000.00',
                    'cost_after' => '44000.00',
                    'cost_exceeds_price' => false,
                ],
            ],
            'affected_count' => 2,
        ], $response->json());

        $this->assertSame('12345.00', $this->formatMoney($this->productTwo->fresh()?->price));
        $this->assertSame('5000.00', $this->formatMoney($this->productTwo->fresh()?->cost));
        $this->assertSame('100000.00', $this->formatMoney($this->productOne->fresh()?->price));
        $this->assertSame('40000.00', $this->formatMoney($this->productOne->fresh()?->cost));
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);

        $this->actingAs($this->manager)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'materials',
                'branch_id' => null,
                'ids' => [$this->materialOne->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 500,
                'dry_run' => true,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_before', '2000.00')
            ->assertJsonPath('items.0.price_after', '2500.00')
            ->assertJsonPath('items.0.cost_before', '1000.00')
            ->assertJsonPath('items.0.cost_after', '1000.00');

        $stock = $this->stockOne->fresh();
        $material = $this->materialOne->fresh();
        $this->assertNotNull($stock);
        $this->assertNotNull($material);
        $this->assertNull($stock->price);
        $this->assertNull($stock->cost);
        $this->assertSame('2000.00', $this->formatMoney($material->price));
        $this->assertSame('1000.00', $this->formatMoney($material->cost));
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_commit_applies_rounding_clamping_and_cost_warning_without_blocking(): void
    {
        $productZero = $this->makeProduct([
            'name' => 'Produk Nol',
            'price' => 100,
            'cost' => 50,
        ]);
        $productCeiling = $this->makeProduct([
            'name' => 'Produk Batas',
            'price' => 9999999999.99,
            'cost' => 1,
        ]);
        $productWarning = $this->makeProduct([
            'name' => 'Produk Peringatan',
            'price' => 100000,
            'cost' => 60000,
        ]);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'ids' => [$this->productTwo->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 333,
                'round_to' => 100,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_after', '12700.00')
            ->assertJsonPath('items.0.cost_after', '5000.00');

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'ids' => [$productZero->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => -500,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_before', '100.00')
            ->assertJsonPath('items.0.price_after', '0.00')
            ->assertJsonPath('items.0.cost_after', '50.00')
            ->assertJsonPath('items.0.cost_exceeds_price', true);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'ids' => [$productCeiling->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => 100,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_after', '9999999999.99');

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'ids' => [$productWarning->id],
                'field' => 'price',
                'mode' => 'flat',
                'value' => -50000,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_after', '50000.00')
            ->assertJsonPath('items.0.cost_after', '60000.00')
            ->assertJsonPath('items.0.cost_exceeds_price', true);

        $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'ids' => [$this->productOne->id],
                'field' => 'cost',
                'mode' => 'flat',
                'value' => 500,
                'dry_run' => false,
            ]))
            ->assertOk()
            ->assertJsonPath('items.0.price_before', '100000.00')
            ->assertJsonPath('items.0.price_after', '100000.00')
            ->assertJsonPath('items.0.cost_before', '40000.00')
            ->assertJsonPath('items.0.cost_after', '40500.00')
            ->assertJsonPath('items.0.cost_exceeds_price', false);

        $this->assertSame('12700.00', $this->formatMoney($this->productTwo->fresh()?->price));
        $this->assertSame('0.00', $this->formatMoney($productZero->fresh()?->price));
        $this->assertSame('9999999999.99', $this->formatMoney($productCeiling->fresh()?->price));
        $this->assertSame('50000.00', $this->formatMoney($productWarning->fresh()?->price));

        $warning = $productWarning->fresh();
        $this->assertNotNull($warning);
        $this->assertSame('60000.00', $this->formatMoney($warning->cost));

        $one = $this->productOne->fresh();
        $this->assertNotNull($one);
        $this->assertSame('100000.00', $this->formatMoney($one->price));
        $this->assertSame('40500.00', $this->formatMoney($one->cost));
    }

    public function test_commit_products_preserves_request_order_and_writes_audit_and_broadcast(): void
    {
        Event::fake([OrderUpdated::class]);

        $response = $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'branch_id' => $this->branchOne->id,
                'ids' => [$this->productTwo->id, $this->productOne->id],
                'field' => 'both',
                'mode' => 'flat',
                'value' => 1000,
                'dry_run' => false,
            ]));

        $response->assertOk();
        $items = [
            [
                'id' => $this->productTwo->id,
                'name' => 'Produk Dua',
                'price_before' => '12345.00',
                'price_after' => '13345.00',
                'cost_before' => '5000.00',
                'cost_after' => '6000.00',
                'cost_exceeds_price' => false,
            ],
            [
                'id' => $this->productOne->id,
                'name' => 'Produk Satu',
                'price_before' => '100000.00',
                'price_after' => '101000.00',
                'cost_before' => '40000.00',
                'cost_after' => '41000.00',
                'cost_exceeds_price' => false,
            ],
        ];
        $this->assertSame(['items' => $items, 'affected_count' => 2], $response->json());

        $two = $this->productTwo->fresh();
        $one = $this->productOne->fresh();
        $this->assertNotNull($two);
        $this->assertNotNull($one);
        $this->assertSame('13345.00', $this->formatMoney($two->price));
        $this->assertSame('6000.00', $this->formatMoney($two->cost));
        $this->assertSame('101000.00', $this->formatMoney($one->price));
        $this->assertSame('41000.00', $this->formatMoney($one->cost));
        $this->assertSame('80000.00', $this->formatMoney($this->productOther->fresh()?->price));

        $log = ActivityLog::query()->where('action', AuditLogger::BULK_PRICE_UPDATE)->sole();
        $this->assertSame(AuditLogger::BULK_PRICE_UPDATE, $log->action);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame($this->owner->username, $log->username);
        $this->assertSame('owner', $log->role);
        $this->assertSame('products', $log->payload['target_type']);
        $this->assertSame($this->branchOne->id, $log->payload['branch_id']);
        $this->assertSame('both', $log->payload['field']);
        $this->assertSame('flat', $log->payload['mode']);
        $this->assertEquals(1000, $log->payload['value']);
        $this->assertNull($log->payload['round_to']);
        $this->assertSame(2, $log->payload['affected_count']);
        $this->assertSame($items, $log->payload['changes']);

        Event::assertDispatchedTimes(OrderUpdated::class, 1);
        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_attributes_update_clamps_at_attribute_ceiling_and_audits(): void
    {
        Event::fake([OrderUpdated::class]);

        $attributeCeiling = $this->makeAttribute('Finishing Batas', [
            'price' => 999999999.99,
            'cost' => 100,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson($this->url(), $this->payload([
                'target_type' => 'attributes',
                'branch_id' => $this->branchOne->id,
                'ids' => [$this->attributeOne->id, $attributeCeiling->id],
                'field' => 'both',
                'mode' => 'flat',
                'value' => 1000,
                'dry_run' => false,
            ]));

        $response->assertOk();
        $this->assertSame([
            'items' => [
                [
                    'id' => $this->attributeOne->id,
                    'name' => 'Finishing A',
                    'price_before' => '5000.00',
                    'price_after' => '6000.00',
                    'cost_before' => '2000.00',
                    'cost_after' => '3000.00',
                    'cost_exceeds_price' => false,
                ],
                [
                    'id' => $attributeCeiling->id,
                    'name' => 'Finishing Batas',
                    'price_before' => '999999999.99',
                    'price_after' => '999999999.99',
                    'cost_before' => '100.00',
                    'cost_after' => '1100.00',
                    'cost_exceeds_price' => false,
                ],
            ],
            'affected_count' => 2,
        ], $response->json());

        $one = $this->attributeOne->fresh();
        $ceiling = $attributeCeiling->fresh();
        $this->assertNotNull($one);
        $this->assertNotNull($ceiling);
        $this->assertSame('6000.00', $this->formatMoney($one->price));
        $this->assertSame('3000.00', $this->formatMoney($one->cost));
        $this->assertSame('999999999.99', $this->formatMoney($ceiling->price));
        $this->assertSame('1100.00', $this->formatMoney($ceiling->cost));
        $this->assertSame('7000.00', $this->formatMoney($this->attributeOther->fresh()?->price));

        $log = ActivityLog::query()->where('action', AuditLogger::BULK_PRICE_UPDATE)->sole();
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame('attributes', $log->payload['target_type']);
        $this->assertSame(2, $log->payload['affected_count']);

        Event::assertDispatchedTimes(OrderUpdated::class, 1);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'target_type' => 'products',
            'branch_id' => $this->branchOne->id,
            'ids' => [$this->productOne->id],
            'field' => 'price',
            'mode' => 'flat',
            'value' => 1000,
            'dry_run' => true,
        ], $overrides);
    }

    private function url(): string
    {
        return '/api/v1/catalog/bulk-price';
    }

    private function assertIdsValidationError(TestResponse $response): void
    {
        $response->assertStatus(422);
        $keys = array_keys($response->json('errors') ?? []);
        $hasIdsError = false;

        foreach ($keys as $key) {
            if ($key === 'ids' || str_starts_with((string) $key, 'ids.')) {
                $hasIdsError = true;
                break;
            }
        }

        $this->assertTrue(
            $hasIdsError,
            'Expected a validation error on ids, got: '.implode(', ', $keys)
        );
    }

    private function formatMoney(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProduct(array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'branch_id' => $this->branchOne->id,
            'name' => 'Test Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
            'price' => 100000,
            'cost' => 40000,
            'is_active' => true,
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
            'min_charge_mode' => 'total',
            'min_charge_amount' => 0,
            'setup_fee' => 0,
            'setup_cost' => 0,
            'supports_double_sided' => false,
            'double_sided_price_multiplier' => 1,
            'supports_pages' => false,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeAttribute(string $name, array $overrides = []): Attribute
    {
        return Attribute::create(array_merge([
            'branch_id' => $this->branchOne->id,
            'name' => $name,
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
            'pricing_unit' => 'per_pcs',
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeMaterial(string $name, array $overrides = []): Material
    {
        return Material::create(array_merge([
            'name' => $name,
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => 'pcs',
            'cost' => 1000,
            'price' => 2000,
        ], $overrides));
    }
}
