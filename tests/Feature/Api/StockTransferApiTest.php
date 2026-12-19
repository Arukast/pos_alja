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
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class StockTransferApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private Branch $branchThree;

    private User $owner;

    private User $manager;

    private User $destinationManager;

    private User $unrelatedManager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Cabang Satu');
        $this->branchTwo = $this->branch('Cabang Dua');
        $this->branchThree = $this->branch('Cabang Tiga');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->destinationManager = $this->user('manager', $this->branchTwo);
        $this->unrelatedManager = $this->user('manager', $this->branchThree);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);
    }

    public function test_guest_wrong_roles_and_branchless_manager_get_401_403_on_all_transfer_routes(): void
    {
        $material = $this->makeMaterial();
        $this->stock($material, $this->branchOne, 10);

        $transferId = $this->makeTransfer($this->branchOne, $this->branchTwo, $material)->id;

        $routes = [
            ['GET', '/api/v1/stock-transfers/branch-options', []],
            ['GET', '/api/v1/stock-transfers', []],
            ['POST', '/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchTwo, [
                ['material_id' => $material->id, 'quantity' => '1'],
            ])],
            ['GET', "/api/v1/stock-transfers/{$transferId}", []],
            ['POST', "/api/v1/stock-transfers/{$transferId}/receive", []],
            ['POST', "/api/v1/stock-transfers/{$transferId}/cancel", ['reason' => 'Batal kirim']],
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
    }

    public function test_manager_cannot_create_from_foreign_source_or_same_source_destination(): void
    {
        $material = $this->makeMaterial();
        $this->stock($material, $this->branchOne, 10);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-transfers', $this->payload($this->branchTwo, $this->branchOne, [
                ['material_id' => $material->id, 'quantity' => '1'],
            ]))
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchOne, [
                ['material_id' => $material->id, 'quantity' => '1'],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['destination_branch_id']);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-transfers', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['source_branch_id', 'destination_branch_id', 'items']);

        foreach (['0', '-1'] as $invalidQuantity) {
            $this->actingAs($this->manager)
                ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchTwo, [
                    ['material_id' => $material->id, 'quantity' => $invalidQuantity],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['items.0.quantity']);
        }

        $inactiveBranch = $this->branch('Cabang Nonaktif');
        $inactiveBranch->update(['is_active' => false]);
        $deletedBranch = $this->branch('Cabang Dihapus');
        $deletedBranch->delete();

        foreach ([$inactiveBranch, $deletedBranch] as $invalidBranch) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $invalidBranch, [
                    ['material_id' => $material->id, 'quantity' => '1'],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['destination_branch_id']);

            $this->actingAs($this->owner)
                ->postJson('/api/v1/stock-transfers', $this->payload($invalidBranch, $this->branchTwo, [
                    ['material_id' => $material->id, 'quantity' => '1'],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['source_branch_id']);
        }

        $inactiveMaterial = $this->makeMaterial('Bahan Nonaktif', 1000, ['is_active' => false]);
        $deletedMaterial = $this->makeMaterial('Bahan Dihapus');
        $deletedMaterial->delete();

        foreach ([$inactiveMaterial, $deletedMaterial, (string) Str::uuid()] as $invalidMaterial) {
            $materialId = $invalidMaterial instanceof Material ? $invalidMaterial->id : $invalidMaterial;

            $this->actingAs($this->manager)
                ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchTwo, [
                    ['material_id' => $materialId, 'quantity' => '1'],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['items.0.material_id']);
        }

        $duplicate = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchTwo, [
                ['material_id' => $material->id, 'quantity' => '1'],
                ['material_id' => $material->id, 'quantity' => '1'],
            ]))
            ->assertStatus(422);

        $duplicateKeys = array_keys($duplicate->json('errors'));
        $this->assertTrue(
            collect($duplicateKeys)->contains(
                fn (mixed $key): bool => is_string($key) && str_starts_with($key, 'items.')
            )
        );

        $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-transfers', array_merge(
                $this->payload($this->branchOne, $this->branchTwo, [
                    ['material_id' => $material->id, 'quantity' => '1'],
                ]),
                ['notes' => str_repeat('a', 1001)]
            ))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['notes']);

        $this->actingAs($this->branchlessManager)
            ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchTwo, [
                ['material_id' => $material->id, 'quantity' => '1'],
            ]))
            ->assertForbidden();

        $this->assertSame(0, StockTransfer::query()->count());
    }

    public function test_source_manager_creates_transfer_deducts_stock_snapshots_unit_cost_and_audits(): void
    {
        Event::fake([OrderUpdated::class]);

        $materialA = $this->makeMaterial('Bahan Override', 1000);
        $materialB = $this->makeMaterial('Bahan Global', 800);
        $this->stock($materialA, $this->branchOne, 10, 1500);
        $this->stock($materialB, $this->branchOne, 6);

        $response = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchTwo, [
                ['material_id' => $materialA->id, 'quantity' => '2'],
                ['material_id' => $materialB->id, 'quantity' => '1.5'],
            ], 'Kirim bahan'))
            ->assertCreated()
            ->assertJsonPath('transfer.source_branch.id', $this->branchOne->id)
            ->assertJsonPath('transfer.source_branch.name', $this->branchOne->name)
            ->assertJsonPath('transfer.destination_branch.id', $this->branchTwo->id)
            ->assertJsonPath('transfer.destination_branch.name', $this->branchTwo->name)
            ->assertJsonPath('transfer.status', 'in_transit')
            ->assertJsonPath('transfer.created_by.id', $this->manager->id)
            ->assertJsonPath('transfer.created_by.name', $this->manager->name)
            ->assertJsonPath('transfer.notes', 'Kirim bahan')
            ->assertJsonPath('transfer.cancel_reason', null)
            ->assertJsonCount(2, 'transfer.items');

        $transferId = (string) $response->json('transfer.id');
        $transferNumber = (string) $response->json('transfer.transfer_number');
        $this->assertMatchesRegularExpression('/^TRF-\d{8}-\d{4}$/', $transferNumber);
        $this->assertNotNull($response->json('transfer.sent_at'));

        $items = collect($response->json('transfer.items'))->keyBy(
            fn (array $item): string => (string) $item['material']['id']
        );

        $this->assertSame('2.00', $items[$materialA->id]['quantity']);
        $this->assertSame('1500.00', $items[$materialA->id]['unit_cost']);
        $this->assertSame('1.50', $items[$materialB->id]['quantity']);
        $this->assertSame('800.00', $items[$materialB->id]['unit_cost']);

        $this->assertSame('8.00', $this->stockAmount($materialA, $this->branchOne));
        $this->assertSame('4.50', $this->stockAmount($materialB, $this->branchOne));

        $ledgers = StockLedger::query()
            ->where('type', 'transfer_out')
            ->where('reference_id', $transferId)
            ->get()
            ->keyBy('material_id');

        $this->assertCount(2, $ledgers);
        $ledgerA = $ledgers->get($materialA->id);
        $this->assertNotNull($ledgerA);
        $this->assertSame($this->branchOne->id, $ledgerA->branch_id);
        $this->assertSame($this->manager->id, $ledgerA->user_id);
        $this->assertSame('stock_transfer', $ledgerA->reference_type);
        $this->assertSame('10.00', number_format((float) $ledgerA->initial_stock, 2, '.', ''));
        $this->assertSame('2.00', number_format((float) $ledgerA->used_stock, 2, '.', ''));
        $this->assertSame('8.00', number_format((float) $ledgerA->remaining_stock, 2, '.', ''));

        $audit = ActivityLog::query()
            ->where('action', 'STOCK_TRANSFER_CREATE')
            ->where('model_type', StockTransfer::class)
            ->where('model_id', $transferId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->manager->id, $audit->user_id);
        $this->assertSame($transferNumber, $audit->payload['transfer_number']);
        $this->assertSame($this->branchOne->id, $audit->payload['source_branch_id']);
        $this->assertSame($this->branchTwo->id, $audit->payload['destination_branch_id']);
        $this->assertSame('Kirim bahan', $audit->payload['notes']);
        $this->assertCount(2, $audit->payload['items']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchTwo->id
        );

        $second = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchTwo, [
                ['material_id' => $materialA->id, 'quantity' => '0.5'],
            ]))
            ->assertCreated();

        $this->assertMatchesRegularExpression('/^TRF-\d{8}-0002$/', (string) $second->json('transfer.transfer_number'));

        Event::fake([OrderUpdated::class]);

        $materialC = $this->makeMaterial('Bahan Langka', 500);
        $this->stock($materialC, $this->branchOne, 1);

        $transferCountBefore = StockTransfer::query()->count();
        $itemCountBefore = StockTransferItem::query()->count();
        $ledgerCountBefore = StockLedger::query()->where('type', 'transfer_out')->count();
        $auditCountBefore = ActivityLog::query()->where('action', 'STOCK_TRANSFER_CREATE')->count();

        $insufficient = $this->actingAs($this->manager)
            ->postJson('/api/v1/stock-transfers', $this->payload($this->branchOne, $this->branchTwo, [
                ['material_id' => $materialA->id, 'quantity' => '1'],
                ['material_id' => $materialC->id, 'quantity' => '5'],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['quantity']);

        $this->assertSame(
            'Stok cabang asal tidak mencukupi untuk mutasi ini.',
            $insufficient->json('errors')['quantity'][0]
        );

        $this->assertSame($transferCountBefore, StockTransfer::query()->count());
        $this->assertSame($itemCountBefore, StockTransferItem::query()->count());
        $this->assertSame($ledgerCountBefore, StockLedger::query()->where('type', 'transfer_out')->count());
        $this->assertSame($auditCountBefore, ActivityLog::query()->where('action', 'STOCK_TRANSFER_CREATE')->count());
        $this->assertSame('7.50', $this->stockAmount($materialA, $this->branchOne));
        $this->assertSame('1.00', $this->stockAmount($materialC, $this->branchOne));
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_list_and_show_scoping_for_manager_owner_filters(): void
    {
        $materialOne = $this->makeMaterial('Bahan Satu');
        $materialTwo = $this->makeMaterial('Bahan Dua');
        $this->stock($materialOne, $this->branchOne, 100);
        $this->stock($materialOne, $this->branchTwo, 100);
        $this->stock($materialTwo, $this->branchOne, 100);
        $this->stock($materialTwo, $this->branchTwo, 100);
        $this->stock($materialTwo, $this->branchThree, 100);

        $sourceOwn = $this->createTransferViaApi($this->owner, $this->branchOne, $this->branchTwo, $materialOne);
        $destOwn = $this->createTransferViaApi($this->owner, $this->branchTwo, $this->branchOne, $materialOne);
        $unrelated = $this->createTransferViaApi($this->owner, $this->branchTwo, $this->branchThree, $materialTwo);
        $alsoUnrelated = $this->createTransferViaApi($this->owner, $this->branchThree, $this->branchTwo, $materialTwo);

        $managerList = $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-transfers')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $managerIds = collect($managerList->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$sourceOwn, $destOwn], $managerIds);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-transfers?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-transfers?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-transfers?branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-transfers')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-transfers?branch_id=all')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $ownerFiltered = $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-transfers?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$sourceOwn, $destOwn],
            collect($ownerFiltered->json('data'))->pluck('id')->all()
        );

        foreach (['not-a-uuid', (string) Str::uuid()] as $invalidBranch) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/stock-transfers?branch_id='.$invalidBranch)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['branch_id']);
        }

        $this->actingAs($this->manager)
            ->getJson("/api/v1/stock-transfers/{$sourceOwn}")
            ->assertOk()
            ->assertJsonPath('transfer.id', $sourceOwn);

        $this->actingAs($this->manager)
            ->getJson("/api/v1/stock-transfers/{$destOwn}")
            ->assertOk()
            ->assertJsonPath('transfer.id', $destOwn);

        $this->actingAs($this->manager)
            ->getJson("/api/v1/stock-transfers/{$unrelated}")
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/stock-transfers/{$unrelated}")
            ->assertOk()
            ->assertJsonPath('transfer.id', $unrelated);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/stock-transfers/{$alsoUnrelated}")
            ->assertOk()
            ->assertJsonPath('transfer.id', $alsoUnrelated);

        StockTransfer::query()->whereKey($sourceOwn)->update(['status' => 'received']);

        $receivedList = $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-transfers?status=received')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame($sourceOwn, $receivedList->json('data.0.id'));

        $inTransitList = $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-transfers?status=in_transit')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame($destOwn, $inTransitList->json('data.0.id'));

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-transfers?status=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-transfers?sort=transfer_number&direction=asc&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 4);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-transfers?sort=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sort']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-transfers?sort=sent_at&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['direction']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-transfers?per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    public function test_branch_options_returns_only_id_name_code_of_active_branches(): void
    {
        $this->getJson('/api/v1/stock-transfers/branch-options')->assertUnauthorized();

        $alpha = $this->branch('Alpha Cabang');
        $inactive = $this->branch('Beta Nonaktif');
        $inactive->update(['is_active' => false]);
        $deleted = $this->branch('Gamma Dihapus');
        $deleted->delete();

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-transfers/branch-options')
            ->assertOk();

        $options = $response->json();
        $this->assertIsArray($options);
        $this->assertCount(4, $options);

        $ids = collect($options)->pluck('id')->all();
        $this->assertEqualsCanonicalizing(
            [$this->branchOne->id, $this->branchTwo->id, $this->branchThree->id, $alpha->id],
            $ids
        );
        $this->assertNotContains($inactive->id, $ids);
        $this->assertNotContains($deleted->id, $ids);

        $names = collect($options)->pluck('name')->all();
        $sortedNames = $names;
        sort($sortedNames);
        $this->assertSame($sortedNames, $names);

        foreach ($options as $option) {
            $this->assertSame(['id', 'name', 'code'], array_keys($option));
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-transfers/branch-options')
            ->assertOk();

        foreach ([$this->cashier, $this->designer, $this->production, $this->branchlessManager] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/stock-transfers/branch-options')
                ->assertForbidden();
        }
    }

    public function test_destination_manager_receives_transfer_blends_destination_wac_and_blocks_self_receive(): void
    {
        Event::fake([OrderUpdated::class]);

        $material = $this->makeMaterial('Banner Flexi', 1000);
        $this->stock($material, $this->branchOne, 50, 2000);
        $this->stock($material, $this->branchTwo, 5, 1000);

        $transferId = $this->createTransferViaApi(
            $this->manager,
            $this->branchOne,
            $this->branchTwo,
            $material,
            '2'
        );

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-transfers/{$transferId}/receive")
            ->assertForbidden();

        $this->actingAs($this->unrelatedManager)
            ->postJson("/api/v1/stock-transfers/{$transferId}/receive")
            ->assertForbidden();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/stock-transfers/{$transferId}/receive")
            ->assertForbidden();

        $received = $this->actingAs($this->destinationManager)
            ->postJson("/api/v1/stock-transfers/{$transferId}/receive")
            ->assertOk()
            ->assertJsonPath('transfer.id', $transferId)
            ->assertJsonPath('transfer.status', 'received')
            ->assertJsonPath('transfer.received_by.id', $this->destinationManager->id)
            ->assertJsonPath('transfer.received_by.name', $this->destinationManager->name);

        $this->assertNotNull($received->json('transfer.received_at'));
        $this->assertSame('7.00', $this->stockAmount($material, $this->branchTwo));

        $destinationStock = $this->stockRow($material, $this->branchTwo);
        $this->assertSame('1285.71', number_format((float) $destinationStock->cost, 2, '.', ''));

        $ledger = StockLedger::query()
            ->where('type', 'transfer_in')
            ->where('reference_id', $transferId)
            ->firstOrFail();

        $this->assertSame($this->branchTwo->id, $ledger->branch_id);
        $this->assertSame($material->id, $ledger->material_id);
        $this->assertSame($this->destinationManager->id, $ledger->user_id);
        $this->assertSame('stock_transfer', $ledger->reference_type);
        $this->assertSame('5.00', number_format((float) $ledger->initial_stock, 2, '.', ''));
        $this->assertSame('2.00', number_format((float) $ledger->added_stock, 2, '.', ''));
        $this->assertSame('7.00', number_format((float) $ledger->remaining_stock, 2, '.', ''));

        $audit = ActivityLog::query()
            ->where('action', 'STOCK_TRANSFER_RECEIVE')
            ->where('model_type', StockTransfer::class)
            ->where('model_id', $transferId)
            ->firstOrFail();

        $this->assertSame($this->branchTwo->id, $audit->branch_id);
        $this->assertSame($this->destinationManager->id, $audit->user_id);
        $this->assertSame($transferId, $audit->model_id);
        $this->assertNotEmpty($audit->payload['items']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchTwo->id
        );

        $this->actingAs($this->destinationManager)
            ->postJson("/api/v1/stock-transfers/{$transferId}/receive")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $secondTransferId = $this->createTransferViaApi(
            $this->manager,
            $this->branchOne,
            $this->branchTwo,
            $material,
            '1'
        );

        $this->actingAs($this->owner)
            ->postJson("/api/v1/stock-transfers/{$secondTransferId}/receive")
            ->assertOk()
            ->assertJsonPath('transfer.status', 'received')
            ->assertJsonPath('transfer.received_by.id', $this->owner->id);

        $cancelledTransferId = $this->createTransferViaApi(
            $this->manager,
            $this->branchOne,
            $this->branchTwo,
            $material,
            '1'
        );

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-transfers/{$cancelledTransferId}/cancel", ['reason' => 'Batal kirim'])
            ->assertOk();

        $this->actingAs($this->destinationManager)
            ->postJson("/api/v1/stock-transfers/{$cancelledTransferId}/receive")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_source_manager_or_owner_cancels_transfer_restores_stock_and_blocks_invalid_cancel(): void
    {
        Event::fake([OrderUpdated::class]);

        $material = $this->makeMaterial('Kertas Roll', 1000);
        $this->stock($material, $this->branchOne, 10, 1500);

        $transferId = $this->createTransferViaApi(
            $this->manager,
            $this->branchOne,
            $this->branchTwo,
            $material,
            '4'
        );

        $this->assertSame('6.00', $this->stockAmount($material, $this->branchOne));

        $this->actingAs($this->destinationManager)
            ->postJson("/api/v1/stock-transfers/{$transferId}/cancel", ['reason' => 'Batal kirim'])
            ->assertForbidden();

        foreach ([[], ['reason' => 'ab'], ['reason' => str_repeat('a', 256)]] as $invalidPayload) {
            $this->actingAs($this->manager)
                ->postJson("/api/v1/stock-transfers/{$transferId}/cancel", $invalidPayload)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['reason']);
        }

        $cancelled = $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-transfers/{$transferId}/cancel", ['reason' => 'Batal kirim'])
            ->assertOk()
            ->assertJsonPath('transfer.status', 'cancelled')
            ->assertJsonPath('transfer.cancel_reason', 'Batal kirim')
            ->assertJsonPath('transfer.cancelled_by.id', $this->manager->id);

        $this->assertNotNull($cancelled->json('transfer.cancelled_at'));
        $this->assertSame('10.00', $this->stockAmount($material, $this->branchOne));

        $ledger = StockLedger::query()
            ->where('type', 'transfer_reversal')
            ->where('reference_id', $transferId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $ledger->branch_id);
        $this->assertSame($material->id, $ledger->material_id);
        $this->assertSame($this->manager->id, $ledger->user_id);
        $this->assertSame('stock_transfer', $ledger->reference_type);
        $this->assertSame('Batal kirim', $ledger->reason);
        $this->assertSame('4.00', number_format((float) $ledger->added_stock, 2, '.', ''));
        $this->assertSame('10.00', number_format((float) $ledger->remaining_stock, 2, '.', ''));

        $audit = ActivityLog::query()
            ->where('action', 'STOCK_TRANSFER_CANCEL')
            ->where('model_type', StockTransfer::class)
            ->where('model_id', $transferId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->manager->id, $audit->user_id);
        $this->assertSame('Batal kirim', $audit->payload['reason']);
        $this->assertNotEmpty($audit->payload['items']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchTwo->id
        );

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-transfers/{$transferId}/cancel", ['reason' => 'Batal lagi'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->stock($material, $this->branchTwo, 10);
        $ownerTransferId = $this->createTransferViaApi(
            $this->owner,
            $this->branchTwo,
            $this->branchOne,
            $material,
            '1'
        );

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-transfers/{$ownerTransferId}/cancel", ['reason' => 'Batal kirim'])
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/stock-transfers/{$ownerTransferId}/cancel", ['reason' => 'Dibatalkan owner'])
            ->assertOk()
            ->assertJsonPath('transfer.status', 'cancelled')
            ->assertJsonPath('transfer.cancelled_by.id', $this->owner->id)
            ->assertJsonPath('transfer.cancel_reason', 'Dibatalkan owner');

        $this->assertSame('10.00', $this->stockAmount($material, $this->branchTwo));

        $receivedTransferId = $this->createTransferViaApi(
            $this->manager,
            $this->branchOne,
            $this->branchTwo,
            $material,
            '1'
        );

        $this->actingAs($this->destinationManager)
            ->postJson("/api/v1/stock-transfers/{$receivedTransferId}/receive")
            ->assertOk();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/stock-transfers/{$receivedTransferId}/cancel", ['reason' => 'Batal kirim'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    /**
     * @param  list<array{material_id: string, quantity: string}>  $items
     * @return array<string, mixed>
     */
    private function payload(Branch $source, Branch $destination, array $items, ?string $notes = null): array
    {
        return [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $destination->id,
            'notes' => $notes,
            'items' => $items,
        ];
    }

    private function makeTransfer(
        Branch $source,
        Branch $destination,
        Material $material,
        string $quantity = '1',
        string $status = 'in_transit',
    ): StockTransfer {
        $transfer = StockTransfer::create([
            'transfer_number' => 'TRF-TEST-'.Str::upper(Str::random(8)),
            'source_branch_id' => $source->id,
            'destination_branch_id' => $destination->id,
            'status' => $status,
            'created_by' => $this->manager->id,
            'sent_at' => now(),
        ]);

        StockTransferItem::create([
            'stock_transfer_id' => $transfer->id,
            'material_id' => $material->id,
            'quantity' => $quantity,
            'unit_cost' => '1000.00',
        ]);

        return $transfer;
    }

    private function createTransferViaApi(
        User $actor,
        Branch $source,
        Branch $destination,
        Material $material,
        string $quantity = '1',
    ): string {
        return (string) $this->actingAs($actor)
            ->postJson('/api/v1/stock-transfers', $this->payload($source, $destination, [
                ['material_id' => $material->id, 'quantity' => $quantity],
            ]))
            ->assertCreated()
            ->json('transfer.id');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeMaterial(string $name = 'Banner Flexi', float $cost = 1000, array $overrides = []): Material
    {
        return Material::create(array_merge([
            'name' => $name,
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'purchase_unit' => 'roll',
            'conversion_factor' => 1,
            'cost' => $cost,
            'price' => $cost * 2,
            'is_active' => true,
        ], $overrides));
    }

    private function stock(Material $material, Branch $branch, float $current, ?float $cost = null): MaterialBranchStock
    {
        return MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $branch->id,
            'current_stock' => $current,
            'min_stock' => 0,
            'cost' => $cost,
        ]);
    }

    private function stockRow(Material $material, Branch $branch): MaterialBranchStock
    {
        return MaterialBranchStock::query()
            ->where('material_id', $material->id)
            ->where('branch_id', $branch->id)
            ->firstOrFail();
    }

    private function stockAmount(Material $material, Branch $branch): string
    {
        return number_format((float) $this->stockRow($material, $branch)->current_stock, 2, '.', '');
    }
}
