<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\StockLedger;
use App\Models\StockOpname;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class StockOpnameApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $foreignManager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    private ProductCategory $otherCategory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Cabang Satu');
        $this->branchTwo = $this->branch('Cabang Dua');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->foreignManager = $this->user('manager', $this->branchTwo);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $this->otherCategory = ProductCategory::create([
            'name' => 'Small Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);
    }

    public function test_guest_wrong_roles_branchless_and_cross_branch_guards(): void
    {
        $material = $this->makeMaterial('Bahan Guard');
        $this->stock($material, $this->branchOne, 10);

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['notes' => 'Sesi guard'])
            ->assertCreated();

        $opnameId = (string) $created->json('opname.id');
        $this->app['auth']->forgetGuards();

        $routes = [
            ['GET', '/api/v1/stock-opnames', []],
            ['POST', '/api/v1/stock-opnames', ['branch_id' => $this->branchOne->id]],
            ['GET', "/api/v1/stock-opnames/{$opnameId}", []],
            ['PUT', "/api/v1/stock-opnames/{$opnameId}", [
                'items' => [['material_id' => $material->id, 'physical_quantity' => '10']],
            ]],
            ['POST', "/api/v1/stock-opnames/{$opnameId}/finalize", []],
            ['POST', "/api/v1/stock-opnames/{$opnameId}/cancel", []],
        ];

        foreach ($routes as [$method, $uri, $body]) {
            $this->json($method, $uri, $body)->assertUnauthorized();
        }

        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            foreach ($routes as [$method, $uri, $body]) {
                $this->actingAs($actor)
                    ->json($method, $uri, $body)
                    ->assertForbidden();
            }
        }

        foreach ($routes as [$method, $uri, $body]) {
            $this->actingAs($this->branchlessManager)
                ->json($method, $uri, $body)
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['branch_id' => $this->branchTwo->id])
            ->assertForbidden();

        $this->actingAs($this->foreignManager)
            ->getJson("/api/v1/stock-opnames/{$opnameId}")
            ->assertForbidden();

        $this->actingAs($this->foreignManager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [['material_id' => $material->id, 'physical_quantity' => '10']],
            ])
            ->assertForbidden();

        $this->actingAs($this->foreignManager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/finalize")
            ->assertForbidden();

        $this->actingAs($this->foreignManager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/cancel")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-opnames?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-opnames?branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        foreach (['not-a-uuid', (string) Str::uuid()] as $invalidBranch) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/stock-opnames?branch_id='.$invalidBranch)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['branch_id']);
        }

        $this->actingAs($this->owner)
            ->getJson("/api/v1/stock-opnames/{$opnameId}")
            ->assertOk()
            ->assertJsonPath('opname.id', $opnameId);

        $this->stock($material, $this->branchTwo, 4);

        $ownerCreated = $this->actingAs($this->owner)
            ->postJson('/api/v1/stock-opnames', ['branch_id' => $this->branchTwo->id])
            ->assertCreated()
            ->assertJsonPath('opname.branch.id', $this->branchTwo->id);

        $ownerOpnameId = (string) $ownerCreated->json('opname.id');

        $this->actingAs($this->manager)
            ->getJson("/api/v1/stock-opnames/{$ownerOpnameId}")
            ->assertForbidden();

        $this->actingAs($this->foreignManager)
            ->getJson("/api/v1/stock-opnames/{$ownerOpnameId}")
            ->assertOk()
            ->assertJsonPath('opname.id', $ownerOpnameId);
    }

    public function test_create_snapshots_expected_items_validates_and_prevents_duplicate_draft(): void
    {
        $activeWithOverride = $this->makeMaterial('Bahan Aktif Override', 1000);
        $activeGlobal = $this->makeMaterial('Bahan Aktif Global', 800, [], $this->otherCategory);
        $retiredWithLeftover = $this->makeMaterial('Bahan Pensiun Sisa', 600, ['is_active' => false]);
        $inactiveZero = $this->makeMaterial('Bahan Nonaktif Nol', 700, ['is_active' => false]);
        $inactiveStockZero = $this->makeMaterial('Bahan Stok Nonaktif', 650);
        $deleted = $this->makeMaterial('Bahan Dihapus', 500);
        $noStockRow = $this->makeMaterial('Bahan Tanpa Stok', 400);
        $otherBranchMaterial = $this->makeMaterial('Bahan Cabang Lain', 300);

        $this->stock($activeWithOverride, $this->branchOne, 10, 1500);
        $this->stock($activeGlobal, $this->branchOne, '3.5');
        $this->stock($retiredWithLeftover, $this->branchOne, '2.25', null, ['is_active' => false]);
        $this->stock($inactiveZero, $this->branchOne, 0, null, ['is_active' => false]);
        $this->stock($inactiveStockZero, $this->branchOne, 0, null, ['is_active' => false]);
        $this->stock($deleted, $this->branchOne, 5);
        $deleted->delete();
        $this->stock($otherBranchMaterial, $this->branchTwo, 9);

        $response = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['notes' => 'Hitung bulanan'])
            ->assertCreated()
            ->assertJsonPath('opname.branch.id', $this->branchOne->id)
            ->assertJsonPath('opname.branch.name', $this->branchOne->name)
            ->assertJsonPath('opname.status', 'draft')
            ->assertJsonPath('opname.created_by.id', $this->manager->id)
            ->assertJsonPath('opname.created_by.name', $this->manager->name)
            ->assertJsonPath('opname.finalized_by', null)
            ->assertJsonPath('opname.finalized_at', null)
            ->assertJsonPath('opname.notes', 'Hitung bulanan')
            ->assertJsonPath('opname.total_variance_value', '0.00')
            ->assertJsonPath('opname.items_count', 3)
            ->assertJsonCount(3, 'opname.items');

        $opnameId = (string) $response->json('opname.id');
        $opnameNumber = (string) $response->json('opname.opname_number');
        $this->assertMatchesRegularExpression('/^OPN-\d{8}-\d{4}$/', $opnameNumber);

        $items = collect($response->json('opname.items'))->keyBy(
            static fn (array $item): string => (string) $item['material']['id']
        );

        $this->assertCount(3, $items);
        $this->assertEqualsCanonicalizing(
            [$activeWithOverride->id, $activeGlobal->id, $retiredWithLeftover->id],
            $items->keys()->all()
        );
        $this->assertArrayNotHasKey($inactiveZero->id, $items->all());
        $this->assertArrayNotHasKey($inactiveStockZero->id, $items->all());
        $this->assertArrayNotHasKey($deleted->id, $items->all());
        $this->assertArrayNotHasKey($noStockRow->id, $items->all());
        $this->assertArrayNotHasKey($otherBranchMaterial->id, $items->all());

        $overrideItem = $items[$activeWithOverride->id];
        $this->assertSame('10.00', $overrideItem['system_quantity']);
        $this->assertSame('1500.00', $overrideItem['unit_cost']);
        $this->assertNull($overrideItem['physical_quantity']);
        $this->assertSame('0.00', $overrideItem['variance_quantity']);
        $this->assertSame('0.00', $overrideItem['variance_value']);
        $this->assertNull($overrideItem['notes']);

        $globalItem = $items[$activeGlobal->id];
        $this->assertSame('3.50', $globalItem['system_quantity']);
        $this->assertSame('800.00', $globalItem['unit_cost']);

        $retiredItem = $items[$retiredWithLeftover->id];
        $this->assertSame('2.25', $retiredItem['system_quantity']);
        $this->assertSame('600.00', $retiredItem['unit_cost']);

        $audit = ActivityLog::query()
            ->where('action', 'STOCK_OPNAME_CREATE')
            ->where('model_type', StockOpname::class)
            ->where('model_id', $opnameId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->manager->id, $audit->user_id);
        $this->assertSame($opnameNumber, $audit->payload['opname_number']);
        $this->assertSame(3, $audit->payload['item_count']);
        $this->assertCount(3, $audit->payload['materials']);

        $duplicate = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', [])
            ->assertStatus(409);

        $this->assertSame(
            'Masih ada sesi stok opname berstatus draf untuk cabang ini.',
            $duplicate->json('message')
        );

        $inactiveExplicit = $this->makeMaterial('Bahan Nonaktif Eksplisit', 950, ['is_active' => false]);
        $this->stock($inactiveExplicit, $this->branchTwo, '4', 1200, ['is_active' => false]);

        $branchTwoResponse = $this->actingAs($this->owner)
            ->postJson('/api/v1/stock-opnames', [
                'branch_id' => $this->branchTwo->id,
                'material_ids' => [$otherBranchMaterial->id, $inactiveExplicit->id],
            ])
            ->assertCreated()
            ->assertJsonPath('opname.items_count', 2)
            ->assertJsonPath('opname.branch.id', $this->branchTwo->id);

        $this->assertMatchesRegularExpression(
            '/^OPN-\d{8}-\d{4}$/',
            (string) $branchTwoResponse->json('opname.opname_number')
        );

        $branchTwoItems = collect($branchTwoResponse->json('opname.items'))->keyBy(
            static fn (array $item): string => (string) $item['material']['id']
        );

        $this->assertTrue($branchTwoItems->has($inactiveExplicit->id));
        $this->assertSame('4.00', $branchTwoItems[$inactiveExplicit->id]['system_quantity']);
        $this->assertSame('1200.00', $branchTwoItems[$inactiveExplicit->id]['unit_cost']);
        $this->assertSame('300.00', $branchTwoItems[$otherBranchMaterial->id]['unit_cost']);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/cancel")
            ->assertOk();

        $filtered = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['category_id' => $this->otherCategory->id])
            ->assertCreated()
            ->assertJsonPath('opname.items_count', 1)
            ->assertJsonCount(1, 'opname.items')
            ->assertJsonPath('opname.items.0.material.id', $activeGlobal->id);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$filtered->json('opname.id')}/cancel")
            ->assertOk();

        $emptyCategory = ProductCategory::create([
            'name' => 'Kategori Kosong',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $empty = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['category_id' => $emptyCategory->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);

        $this->assertSame(
            'Tidak ada bahan yang cocok untuk sesi stok opname.',
            $empty->json('errors.branch_id.0')
        );

        $noStock = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['material_ids' => [$noStockRow->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['material_ids']);

        $this->assertSame(
            'Tidak ada bahan yang cocok untuk sesi stok opname.',
            $noStock->json('errors.material_ids.0')
        );

        $inactiveBranch = $this->branch('Cabang Nonaktif');
        $inactiveBranch->update(['is_active' => false]);
        $deletedBranch = $this->branch('Cabang Dihapus');
        $deletedBranch->delete();

        foreach ([
            [],
            ['branch_id' => 'not-a-uuid'],
            ['branch_id' => $inactiveBranch->id],
            ['branch_id' => $deletedBranch->id],
            ['branch_id' => $this->branchOne->id, 'category_id' => 'not-a-uuid'],
            ['branch_id' => $this->branchOne->id, 'material_ids' => []],
            ['branch_id' => $this->branchOne->id, 'material_ids' => ['not-a-uuid']],
            ['branch_id' => $this->branchOne->id, 'material_ids' => [$deleted->id]],
            ['branch_id' => $this->branchOne->id, 'material_ids' => [$activeGlobal->id, $activeGlobal->id]],
            ['branch_id' => $this->branchOne->id, 'notes' => str_repeat('a', 1001)],
        ] as $invalidPayload) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/stock-opnames', $invalidPayload)
                ->assertStatus(422);
        }

        $this->actingAs($this->owner)
            ->postJson('/api/v1/stock-opnames', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/stock-opnames', ['branch_id' => $this->branchOne->id, 'notes' => str_repeat('a', 1001)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notes']);
    }

    public function test_update_draft_recalculates_preview_and_blocks_non_draft_or_foreign_items(): void
    {
        $materialA = $this->makeMaterial('Bahan A', 1000);
        $materialB = $this->makeMaterial('Bahan B', 800);
        $this->stock($materialA, $this->branchOne, 10, 1500);
        $this->stock($materialB, $this->branchOne, 6);

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['notes' => 'Awal'])
            ->assertCreated();

        $opnameId = (string) $created->json('opname.id');

        $updated = $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'notes' => 'Hitungan sementara',
                'items' => [
                    ['material_id' => $materialA->id, 'physical_quantity' => '7', 'notes' => 'Kurang'],
                    ['material_id' => $materialB->id, 'physical_quantity' => 8],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('opname.id', $opnameId)
            ->assertJsonPath('opname.status', 'draft')
            ->assertJsonPath('opname.notes', 'Hitungan sementara');

        $items = collect($updated->json('opname.items'))->keyBy(
            static fn (array $item): string => (string) $item['material']['id']
        );

        $this->assertSame('7.00', $items[$materialA->id]['physical_quantity']);
        $this->assertSame('-3.00', $items[$materialA->id]['variance_quantity']);
        $this->assertSame('-4500.00', $items[$materialA->id]['variance_value']);
        $this->assertSame('Kurang', $items[$materialA->id]['notes']);
        $this->assertSame('8.00', $items[$materialB->id]['physical_quantity']);
        $this->assertSame('2.00', $items[$materialB->id]['variance_quantity']);
        $this->assertSame('1600.00', $items[$materialB->id]['variance_value']);
        $this->assertNull($items[$materialB->id]['notes']);

        $reset = $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [
                    ['material_id' => $materialA->id, 'physical_quantity' => null],
                ],
            ])
            ->assertOk();

        $resetItems = collect($reset->json('opname.items'))->keyBy(
            static fn (array $item): string => (string) $item['material']['id']
        );

        $this->assertNull($resetItems[$materialA->id]['physical_quantity']);
        $this->assertSame('0.00', $resetItems[$materialA->id]['variance_quantity']);
        $this->assertSame('0.00', $resetItems[$materialA->id]['variance_value']);
        $this->assertSame('8.00', $resetItems[$materialB->id]['physical_quantity']);

        $unknown = (string) Str::uuid();
        $unknownResponse = $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [
                    ['material_id' => $unknown, 'physical_quantity' => '1'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.material_id']);

        $unknownErrors = $unknownResponse->json('errors');
        $this->assertSame(
            'Bahan tidak terdaftar pada sesi stok opname ini.',
            $unknownErrors['items.0.material_id'][0]
        );

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [['material_id' => $materialA->id, 'physical_quantity' => '-1']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.physical_quantity']);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [['material_id' => $materialA->id, 'physical_quantity' => '100000000']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.physical_quantity']);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [
                    ['material_id' => $materialA->id, 'physical_quantity' => '1'],
                    ['material_id' => $materialA->id, 'physical_quantity' => '2'],
                ],
            ])
            ->assertStatus(422);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'notes' => str_repeat('a', 1001),
                'items' => [['material_id' => $materialA->id, 'physical_quantity' => '1']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notes']);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [['material_id' => $materialA->id, 'physical_quantity' => '10', 'notes' => str_repeat('a', 256)]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.notes']);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [
                    ['material_id' => $materialA->id, 'physical_quantity' => '10'],
                    ['material_id' => $materialB->id, 'physical_quantity' => '6'],
                ],
            ])
            ->assertOk();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/finalize")
            ->assertOk()
            ->assertJsonPath('opname.status', 'finalized');

        $lockedMessage = 'Stok opname tidak dapat diubah karena sudah difinalisasi atau dibatalkan.';

        foreach ([$opnameId] as $finalizedId) {
            $finalizedUpdate = $this->actingAs($this->manager)
                ->putJson("/api/v1/stock-opnames/{$finalizedId}", [
                    'items' => [['material_id' => $materialA->id, 'physical_quantity' => '9']],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['status']);

            $this->assertSame($lockedMessage, $finalizedUpdate->json('errors.status.0'));
        }

        $cancelled = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', [])
            ->assertCreated();

        $cancelledId = (string) $cancelled->json('opname.id');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$cancelledId}/cancel")
            ->assertOk();

        $cancelledUpdate = $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$cancelledId}", [
                'items' => [['material_id' => $materialA->id, 'physical_quantity' => '9']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->assertSame($lockedMessage, $cancelledUpdate->json('errors.status.0'));
    }

    public function test_finalize_requires_all_physical_counts_rechecks_live_stock_writes_only_nonzero_opname_ledgers_and_audits(): void
    {
        $materialA = $this->makeMaterial('Bahan A', 1000);
        $materialB = $this->makeMaterial('Bahan B', 800);
        $materialC = $this->makeMaterial('Bahan C', 500);
        $this->stock($materialA, $this->branchOne, 10, 1500);
        $stockB = $this->stock($materialB, $this->branchOne, 5);
        $this->stock($materialC, $this->branchOne, 4);

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['notes' => 'Sesi hitung'])
            ->assertCreated();

        $opnameId = (string) $created->json('opname.id');
        $opnameNumber = (string) $created->json('opname.opname_number');

        $incomplete = $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/finalize")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        $this->assertSame(
            'Semua bahan pada sesi opname harus diisi jumlah fisiknya sebelum finalisasi.',
            $incomplete->json('errors.items.0')
        );

        $this->assertSame('draft', StockOpname::query()->findOrFail($opnameId)->status);
        $this->assertSame(0, StockLedger::query()->where('reference_id', $opnameId)->count());

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$opnameId}", [
                'items' => [
                    ['material_id' => $materialA->id, 'physical_quantity' => '7'],
                    ['material_id' => $materialB->id, 'physical_quantity' => '8'],
                    ['material_id' => $materialC->id, 'physical_quantity' => '4'],
                ],
            ])
            ->assertOk();

        $inventory = app(InventoryService::class);
        $inventory->applyMovement(
            $materialA->id,
            $this->branchOne->id,
            'usage',
            1,
            reason: 'Pemakaian saat sesi opname',
            actor: $this->manager,
        );

        $stockB->cost = 900;
        $stockB->save();

        Event::fake([OrderUpdated::class]);

        $finalized = $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/finalize")
            ->assertOk()
            ->assertJsonPath('opname.id', $opnameId)
            ->assertJsonPath('opname.status', 'finalized')
            ->assertJsonPath('opname.finalized_by.id', $this->manager->id)
            ->assertJsonPath('opname.finalized_by.name', $this->manager->name)
            ->assertJsonPath('opname.total_variance_value', '-300.00');

        $this->assertNotNull($finalized->json('opname.finalized_at'));

        $finalItems = collect($finalized->json('opname.items'))->keyBy(
            static fn (array $item): string => (string) $item['material']['id']
        );

        $this->assertSame('9.00', $finalItems[$materialA->id]['system_quantity']);
        $this->assertSame('7.00', $finalItems[$materialA->id]['physical_quantity']);
        $this->assertSame('-2.00', $finalItems[$materialA->id]['variance_quantity']);
        $this->assertSame('1500.00', $finalItems[$materialA->id]['unit_cost']);
        $this->assertSame('-3000.00', $finalItems[$materialA->id]['variance_value']);

        $this->assertSame('5.00', $finalItems[$materialB->id]['system_quantity']);
        $this->assertSame('8.00', $finalItems[$materialB->id]['physical_quantity']);
        $this->assertSame('3.00', $finalItems[$materialB->id]['variance_quantity']);
        $this->assertSame('900.00', $finalItems[$materialB->id]['unit_cost']);
        $this->assertSame('2700.00', $finalItems[$materialB->id]['variance_value']);

        $this->assertSame('4.00', $finalItems[$materialC->id]['system_quantity']);
        $this->assertSame('0.00', $finalItems[$materialC->id]['variance_quantity']);
        $this->assertSame('0.00', $finalItems[$materialC->id]['variance_value']);

        $this->assertSame('7.00', $this->stockAmount($materialA, $this->branchOne));
        $this->assertSame('8.00', $this->stockAmount($materialB, $this->branchOne));
        $this->assertSame('4.00', $this->stockAmount($materialC, $this->branchOne));

        $ledgers = StockLedger::query()
            ->where('type', 'opname')
            ->where('reference_id', $opnameId)
            ->get()
            ->keyBy('material_id');

        $this->assertCount(2, $ledgers);
        $this->assertArrayNotHasKey($materialC->id, $ledgers->all());

        $ledgerA = $ledgers->get($materialA->id);
        $this->assertNotNull($ledgerA);
        $this->assertSame($this->branchOne->id, $ledgerA->branch_id);
        $this->assertSame($materialA->id, $ledgerA->material_id);
        $this->assertSame($this->manager->id, $ledgerA->user_id);
        $this->assertSame("Stok Opname {$opnameNumber}", $ledgerA->reason);
        $this->assertSame('stock_opname', $ledgerA->reference_type);
        $this->assertSame($opnameId, $ledgerA->reference_id);
        $this->assertSame('9.00', number_format((float) $ledgerA->initial_stock, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $ledgerA->added_stock, 2, '.', ''));
        $this->assertSame('2.00', number_format((float) $ledgerA->used_stock, 2, '.', ''));
        $this->assertSame('7.00', number_format((float) $ledgerA->remaining_stock, 2, '.', ''));

        $ledgerB = $ledgers->get($materialB->id);
        $this->assertNotNull($ledgerB);
        $this->assertSame('5.00', number_format((float) $ledgerB->initial_stock, 2, '.', ''));
        $this->assertSame('3.00', number_format((float) $ledgerB->added_stock, 2, '.', ''));
        $this->assertSame('0.00', number_format((float) $ledgerB->used_stock, 2, '.', ''));
        $this->assertSame('8.00', number_format((float) $ledgerB->remaining_stock, 2, '.', ''));

        $audit = ActivityLog::query()
            ->where('action', 'STOCK_OPNAME_FINALIZE')
            ->where('model_type', StockOpname::class)
            ->where('model_id', $opnameId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->manager->id, $audit->user_id);
        $this->assertSame($opnameNumber, $audit->payload['opname_number']);
        $this->assertSame('-300.00', $audit->payload['total_variance_value']);
        $this->assertCount(3, $audit->payload['items']);

        $auditedA = collect($audit->payload['items'])->firstWhere('material_id', $materialA->id);
        $this->assertSame('-3000.00', $auditedA['variance_value']);
        $this->assertSame('-2.00', $auditedA['variance_quantity']);
        $this->assertSame('900.00', collect($audit->payload['items'])->firstWhere('material_id', $materialB->id)['unit_cost']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/finalize")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $materialD = $this->makeMaterial('Bahan D', 400);
        $this->stock($materialD, $this->branchTwo, 3);

        $ownerCreated = $this->actingAs($this->owner)
            ->postJson('/api/v1/stock-opnames', ['branch_id' => $this->branchTwo->id])
            ->assertCreated();

        $ownerOpnameId = (string) $ownerCreated->json('opname.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/stock-opnames/{$ownerOpnameId}", [
                'items' => [['material_id' => $materialD->id, 'physical_quantity' => '3']],
            ])
            ->assertOk();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/stock-opnames/{$ownerOpnameId}/finalize")
            ->assertOk()
            ->assertJsonPath('opname.status', 'finalized')
            ->assertJsonPath('opname.finalized_by.id', $this->owner->id)
            ->assertJsonPath('opname.total_variance_value', '0.00');
    }

    public function test_cancel_draft_sets_status_and_audits_and_rejects_non_draft(): void
    {
        $material = $this->makeMaterial('Bahan Batal', 1000);
        $this->stock($material, $this->branchOne, 5);

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['notes' => 'Akan dibatalkan'])
            ->assertCreated();

        $opnameId = (string) $created->json('opname.id');
        $opnameNumber = (string) $created->json('opname.opname_number');
        $ledgerCountBefore = StockLedger::query()->count();

        $cancelled = $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/cancel")
            ->assertOk()
            ->assertJsonPath('opname.id', $opnameId)
            ->assertJsonPath('opname.status', 'cancelled');

        $this->assertSame($opnameNumber, $cancelled->json('opname.opname_number'));
        $this->assertSame('5.00', $this->stockAmount($material, $this->branchOne));
        $this->assertSame($ledgerCountBefore, StockLedger::query()->count());

        $audit = ActivityLog::query()
            ->where('action', 'STOCK_OPNAME_CANCEL')
            ->where('model_type', StockOpname::class)
            ->where('model_id', $opnameId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->manager->id, $audit->user_id);
        $this->assertSame($opnameNumber, $audit->payload['opname_number']);
        $this->assertSame('draft', $audit->payload['status_before']);
        $this->assertSame('cancelled', $audit->payload['status_after']);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$opnameId}/cancel")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $second = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', [])
            ->assertCreated();

        $secondId = (string) $second->json('opname.id');

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$secondId}", [
                'items' => [['material_id' => $material->id, 'physical_quantity' => '5']],
            ])
            ->assertOk();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$secondId}/finalize")
            ->assertOk();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$secondId}/cancel")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->stock($material, $this->branchTwo, 2);
        $branchTwoDraft = $this->actingAs($this->owner)
            ->postJson('/api/v1/stock-opnames', ['branch_id' => $this->branchTwo->id])
            ->assertCreated();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/stock-opnames/'.$branchTwoDraft->json('opname.id').'/cancel')
            ->assertOk()
            ->assertJsonPath('opname.status', 'cancelled');
    }

    public function test_list_show_and_pagination_sorting(): void
    {
        $material = $this->makeMaterial('Bahan List', 1000);
        $this->stock($material, $this->branchOne, 10);
        $this->stock($material, $this->branchTwo, 5);

        $first = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['notes' => 'Pertama'])
            ->assertCreated();

        $firstId = (string) $first->json('opname.id');
        $firstNumber = (string) $first->json('opname.opname_number');

        $this->actingAs($this->manager)
            ->putJson("/api/v1/stock-opnames/{$firstId}", [
                'items' => [['material_id' => $material->id, 'physical_quantity' => '10']],
            ])
            ->assertOk();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$firstId}/finalize")
            ->assertOk();

        $second = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-opnames', ['notes' => 'Kedua'])
            ->assertCreated();

        $secondId = (string) $second->json('opname.id');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-opnames/{$secondId}/cancel")
            ->assertOk();

        $third = $this->actingAs($this->owner)
            ->postJson('/api/v1/stock-opnames', ['branch_id' => $this->branchTwo->id, 'notes' => 'Ketiga'])
            ->assertCreated();

        $thirdId = (string) $third->json('opname.id');

        $managerList = $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-opnames')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$firstId, $secondId],
            collect($managerList->json('data'))->pluck('id')->all()
        );

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-opnames?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-opnames?branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $ownerList = $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->assertEqualsCanonicalizing(
            [$firstId, $secondId, $thirdId],
            collect($ownerList->json('data'))->pluck('id')->all()
        );

        $ownerFiltered = $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$firstId, $secondId],
            collect($ownerFiltered->json('data'))->pluck('id')->all()
        );

        $ownerBranchTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame($thirdId, $ownerBranchTwo->json('data.0.id'));

        foreach ([
            'finalized' => $firstId,
            'cancelled' => $secondId,
            'draft' => $thirdId,
        ] as $status => $expectedId) {
            $filtered = $this->actingAs($this->owner)
                ->getJson("/api/v1/stock-opnames?status={$status}")
                ->assertOk()
                ->assertJsonCount(1, 'data');

            $this->assertSame($expectedId, $filtered->json('data.0.id'));
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?status=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 3);

        foreach (['0', '101'] as $invalidPerPage) {
            $this->actingAs($this->owner)
                ->getJson("/api/v1/stock-opnames?per_page={$invalidPerPage}")
                ->assertStatus(422)
                ->assertJsonValidationErrors(['per_page']);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?sort=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sort']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?sort=opname_number&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['direction']);

        $ascending = $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?sort=opname_number&direction=asc')
            ->assertOk();

        $this->assertSame($firstId, $ascending->json('data.0.id'));
        $this->assertSame($firstNumber, $ascending->json('data.0.opname_number'));

        $descending = $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?sort=opname_number&direction=desc')
            ->assertOk();

        $this->assertSame($thirdId, $descending->json('data.0.id'));

        $forDateSort = $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?sort=created_at&direction=desc')
            ->assertOk();
        $this->assertCount(3, $forDateSort->json('data'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-opnames?sort=finalized_at&direction=asc')
            ->assertOk();

        $show = $this->actingAs($this->owner)
            ->getJson("/api/v1/stock-opnames/{$firstId}")
            ->assertOk();

        $data = $show->json('opname');
        $this->assertEqualsCanonicalizing(
            [
                'id',
                'opname_number',
                'branch',
                'status',
                'created_by',
                'finalized_by',
                'finalized_at',
                'notes',
                'total_variance_value',
                'items_count',
                'items',
            ],
            array_keys($data)
        );

        $this->assertSame($firstId, $data['id']);
        $this->assertSame('finalized', $data['status']);
        $this->assertSame($this->branchOne->id, $data['branch']['id']);
        $this->assertSame($this->branchOne->name, $data['branch']['name']);
        $this->assertSame($this->manager->id, $data['created_by']['id']);
        $this->assertSame($this->manager->id, $data['finalized_by']['id']);
        $this->assertNotNull($data['finalized_at']);
        $this->assertSame('Pertama', $data['notes']);
        $this->assertSame('0.00', $data['total_variance_value']);
        $this->assertSame(1, $data['items_count']);
        $this->assertCount(1, $data['items']);

        $item = $data['items'][0];
        $this->assertEqualsCanonicalizing(
            [
                'id',
                'material',
                'system_quantity',
                'physical_quantity',
                'variance_quantity',
                'unit_cost',
                'variance_value',
                'notes',
            ],
            array_keys($item)
        );

        $this->assertEqualsCanonicalizing(['id', 'name', 'unit'], array_keys($item['material']));
        $this->assertSame($material->id, $item['material']['id']);
        $this->assertSame($material->name, $item['material']['name']);
        $this->assertSame($material->unit, $item['material']['unit']);
        $this->assertSame('10.00', $item['system_quantity']);
        $this->assertSame('10.00', $item['physical_quantity']);
        $this->assertSame('0.00', $item['variance_quantity']);
        $this->assertSame('1000.00', $item['unit_cost']);
        $this->assertSame('0.00', $item['variance_value']);
        $this->assertNull($item['notes']);

        $draftShow = $this->actingAs($this->owner)
            ->getJson("/api/v1/stock-opnames/{$thirdId}")
            ->assertOk();

        $this->assertSame($thirdId, $draftShow->json('opname.id'));
        $this->assertNull($draftShow->json('opname.finalized_by'));
        $this->assertNull($draftShow->json('opname.finalized_at'));
        $this->assertNull($draftShow->json('opname.items.0.physical_quantity'));
        $this->assertSame('5.00', $draftShow->json('opname.items.0.system_quantity'));

        $this->actingAs($this->manager)
            ->getJson("/api/v1/stock-opnames/{$firstId}")
            ->assertOk()
            ->assertJsonPath('opname.id', $firstId);

        $this->actingAs($this->manager)
            ->getJson("/api/v1/stock-opnames/{$thirdId}")
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeMaterial(
        string $name = 'Bahan Uji',
        float $cost = 1000,
        array $overrides = [],
        ?ProductCategory $category = null,
    ): Material {
        return Material::create(array_merge([
            'name' => $name,
            'product_category_id' => ($category ?? $this->category)->id,
            'type' => 'roll',
            'unit' => 'm2',
            'purchase_unit' => 'roll',
            'conversion_factor' => 1,
            'cost' => $cost,
            'price' => $cost * 2,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function stock(
        Material $material,
        Branch $branch,
        float|int|string $current,
        ?float $cost = null,
        array $overrides = [],
    ): MaterialBranchStock {
        return MaterialBranchStock::create(array_merge([
            'material_id' => $material->id,
            'branch_id' => $branch->id,
            'current_stock' => $current,
            'min_stock' => 0,
            'cost' => $cost,
            'is_active' => true,
        ], $overrides));
    }

    private function stockAmount(Material $material, Branch $branch): string
    {
        $stock = MaterialBranchStock::query()
            ->where('material_id', $material->id)
            ->where('branch_id', $branch->id)
            ->firstOrFail();

        return number_format((float) $stock->current_stock, 2, '.', '');
    }
}
