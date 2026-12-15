<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\StockLedger;
use App\Models\User;
use App\Services\InventoryService;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class PurchaseVoidReturnApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $managerWithoutBranch;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->managerWithoutBranch = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);
    }

    public function test_guest_wrong_roles_branchless_and_cross_branch_on_void_and_return(): void
    {
        $material = $this->makeMaterial();
        $this->stock($material, $this->branchOne, 100);
        $this->stock($material, $this->branchTwo, 100);

        $forbiddenPurchase = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);
        $foreignReturnPurchase = $this->createPurchase($this->branchTwo, $this->owner, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);
        $foreignVoidPurchase = $this->createPurchase($this->branchTwo, $this->owner, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);
        $ownVoidPurchase = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);
        $ownReturnPurchase = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);

        $foreignItem = $foreignReturnPurchase->items()->firstOrFail();
        $ownReturnItem = $ownReturnPurchase->items()->firstOrFail();
        $voidPayload = ['reason' => 'Kesalahan input'];
        $returnPayload = [
            'reason' => 'Bahan rusak',
            'items' => [['purchase_item_id' => $ownReturnItem->id, 'quantity' => '2']],
        ];

        $this->postJson($this->voidUrl($forbiddenPurchase), $voidPayload)->assertUnauthorized();
        $this->postJson($this->returnUrl($forbiddenPurchase), $returnPayload)->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson($this->voidUrl($forbiddenPurchase), $voidPayload)
                ->assertForbidden();

            $this->actingAs($user)
                ->postJson($this->returnUrl($forbiddenPurchase), $returnPayload)
                ->assertForbidden();
        }

        $this->actingAs($this->managerWithoutBranch)
            ->postJson($this->voidUrl($forbiddenPurchase), $voidPayload)
            ->assertForbidden();

        $this->actingAs($this->managerWithoutBranch)
            ->postJson($this->returnUrl($forbiddenPurchase), $returnPayload)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson($this->voidUrl($foreignVoidPurchase), $voidPayload)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson($this->returnUrl($foreignReturnPurchase), [
                'reason' => 'Bahan rusak',
                'items' => [['purchase_item_id' => $foreignItem->id, 'quantity' => '2']],
            ])
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->postJson($this->voidUrl($foreignVoidPurchase), $voidPayload)
            ->assertOk()
            ->assertJsonPath('purchase.id', $foreignVoidPurchase->id)
            ->assertJsonPath('purchase.void_reason', 'Kesalahan input');

        $this->actingAs($this->owner)
            ->postJson($this->returnUrl($foreignReturnPurchase), [
                'reason' => 'Bahan rusak',
                'items' => [['purchase_item_id' => $foreignItem->id, 'quantity' => '2']],
            ])
            ->assertCreated()
            ->assertJsonPath('purchase_return.purchase_id', $foreignReturnPurchase->id);

        $this->actingAs($this->manager)
            ->postJson($this->voidUrl($ownVoidPurchase), $voidPayload)
            ->assertOk()
            ->assertJsonPath('purchase.void_reason', 'Kesalahan input');

        $this->actingAs($this->manager)
            ->postJson($this->returnUrl($ownReturnPurchase), $returnPayload)
            ->assertCreated()
            ->assertJsonPath('purchase_return.purchase_id', $ownReturnPurchase->id);

        $this->assertSame(2, Purchase::query()->whereNotNull('voided_at')->count());
        $this->assertSame(2, PurchaseReturn::query()->count());
    }

    public function test_void_validation_and_business_guards(): void
    {
        Event::fake([OrderUpdated::class]);

        $material = $this->makeMaterial();
        $this->stock($material, $this->branchOne, 50);

        $purchase = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);

        $cases = [
            [[], 'reason'],
            [['reason' => 'ab'], 'reason'],
            [['reason' => str_repeat('a', 256)], 'reason'],
        ];

        foreach ($cases as [$payload, $key]) {
            $this->actingAs($this->manager)
                ->postJson($this->voidUrl($purchase), $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors([$key]);
        }

        $alreadyVoided = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]], [
            'voided_at' => now(),
            'voided_by' => $this->owner->id,
            'void_reason' => 'Pembatalan lama',
        ]);

        $alreadyVoidedResponse = $this->actingAs($this->manager)
            ->postJson($this->voidUrl($alreadyVoided), ['reason' => 'Kesalahan input'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase']);

        $this->assertSame(
            'Pembelian sudah dibatalkan.',
            $alreadyVoidedResponse->json('errors')['purchase'][0]
        );

        $withReturn = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);

        PurchaseReturn::create([
            'purchase_id' => $withReturn->id,
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->manager->id,
            'returned_at' => now()->toDateString(),
            'total_amount' => '1000.00',
            'reason' => 'Retur sebelumnya',
            'notes' => null,
        ]);

        $withReturnResponse = $this->actingAs($this->manager)
            ->postJson($this->voidUrl($withReturn), ['reason' => 'Kesalahan input'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase']);

        $this->assertSame(
            'Pembelian yang sudah memiliki retur tidak dapat dibatalkan.',
            $withReturnResponse->json('errors')['purchase'][0]
        );

        $withPayment = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]], [
            'payment_method' => 'Tempo',
            'payment_status' => 'partial',
            'paid_amount' => '1000.00',
        ]);

        PurchasePayment::create([
            'purchase_id' => $withPayment->id,
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->manager->id,
            'amount' => '1000.00',
            'payment_method' => 'Cash',
            'paid_at' => now()->toDateString(),
        ]);

        $withPaymentResponse = $this->actingAs($this->manager)
            ->postJson($this->voidUrl($withPayment), ['reason' => 'Kesalahan input'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase']);

        $this->assertSame(
            'Pembelian tempo yang sudah dibayar tidak dapat dibatalkan.',
            $withPaymentResponse->json('errors')['purchase'][0]
        );

        $this->assertSame(0, ActivityLog::query()->where('action', 'VOID_PURCHASE')->count());
        $this->assertSame(0, StockLedger::query()->where('type', 'purchase_void')->count());

        foreach ([$purchase, $withReturn, $withPayment] as $guardedPurchase) {
            $fresh = Purchase::query()->whereKey($guardedPurchase->id)->firstOrFail();
            $this->assertNull($fresh->voided_at);
        }

        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_void_reverses_stock_via_purchase_void_and_audits_broadcasts_atomically(): void
    {
        Event::fake([OrderUpdated::class]);

        $material = $this->makeMaterial();
        $this->stock($material, $this->branchOne, 10);

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', [
                'branch_id' => $this->branchOne->id,
                'purchased_at' => now()->toDateString(),
                'supplier' => 'Supplier A',
                'idempotency_key' => (string) Str::uuid(),
                'items' => [[
                    'material_id' => $material->id,
                    'quantity' => '4',
                    'unit_cost' => '1000',
                ]],
            ])
            ->assertCreated();

        $purchaseId = (string) $created->json('purchase.id');
        $this->assertSame('14.00', number_format((float) $this->stockRow($material, $this->branchOne)->current_stock, 2, '.', ''));

        DB::transaction(function () use ($material): void {
            app(InventoryService::class)->applyMovement(
                $material->id,
                $this->branchOne->id,
                'usage',
                3.0,
                actor: $this->manager,
            );
        });

        $this->assertSame('11.00', number_format((float) $this->stockRow($material, $this->branchOne)->current_stock, 2, '.', ''));

        $reason = 'Kesalahan input pembelian';

        $response = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases/'.$purchaseId.'/void', ['reason' => $reason])
            ->assertOk()
            ->assertJsonPath('purchase.id', $purchaseId)
            ->assertJsonPath('purchase.void_reason', $reason)
            ->assertJsonPath('purchase.voided_by.id', $this->manager->id)
            ->assertJsonPath('purchase.returned_amount', '0.00');

        $this->assertNotNull($response->json('purchase.voided_at'));
        $this->assertSame('7.00', number_format((float) $this->stockRow($material, $this->branchOne)->current_stock, 2, '.', ''));

        $ledger = StockLedger::query()
            ->where('type', 'purchase_void')
            ->where('reference_id', $purchaseId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $ledger->branch_id);
        $this->assertSame($material->id, $ledger->material_id);
        $this->assertSame($this->manager->id, $ledger->user_id);
        $this->assertSame('purchase', $ledger->reference_type);
        $this->assertSame($reason, $ledger->reason);
        $this->assertSame('11.00', number_format((float) $ledger->initial_stock, 2, '.', ''));
        $this->assertSame('4.00', number_format((float) $ledger->used_stock, 2, '.', ''));
        $this->assertSame('7.00', number_format((float) $ledger->remaining_stock, 2, '.', ''));

        $fresh = Purchase::query()->whereKey($purchaseId)->firstOrFail();
        $this->assertNotNull($fresh->voided_at);
        $this->assertSame($this->manager->id, $fresh->voided_by);
        $this->assertSame($reason, $fresh->void_reason);

        $audit = ActivityLog::query()
            ->where('action', 'VOID_PURCHASE')
            ->where('model_type', Purchase::class)
            ->where('model_id', $purchaseId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->manager->id, $audit->user_id);
        $this->assertSame('4000.00', $audit->payload['before']['total_amount']);
        $this->assertNull($audit->payload['before']['voided_at']);
        $this->assertSame('4000.00', $audit->payload['after']['total_amount']);
        $this->assertSame($this->manager->id, $audit->payload['after']['voided_by']);
        $this->assertSame($reason, $audit->payload['after']['void_reason']);
        $this->assertNotNull($audit->payload['after']['voided_at']);

        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id);
    }

    public function test_void_rejects_when_stock_was_consumed_and_rolls_back(): void
    {
        $materialA = $this->makeMaterial('Banner A');
        $materialB = $this->makeMaterial('Banner B');
        $this->stock($materialA, $this->branchOne, 10);
        $this->stock($materialB, $this->branchOne, 10);

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', [
                'branch_id' => $this->branchOne->id,
                'purchased_at' => now()->toDateString(),
                'supplier' => 'Supplier A',
                'idempotency_key' => (string) Str::uuid(),
                'items' => [
                    [
                        'material_id' => $materialA->id,
                        'quantity' => '4',
                        'unit_cost' => '1000',
                    ],
                    [
                        'material_id' => $materialB->id,
                        'quantity' => '4',
                        'unit_cost' => '1000',
                    ],
                ],
            ])
            ->assertCreated();

        $purchaseId = (string) $created->json('purchase.id');

        $purchaseItems = PurchaseItem::query()->where('purchase_id', $purchaseId)->get();
        foreach ($purchaseItems as $purchaseItem) {
            $createdAt = $purchaseItem->material_id === $materialA->id
                ? now()->subMinutes(2)
                : now()->subMinute();
            DB::table('purchase_items')
                ->where('id', $purchaseItem->id)
                ->update(['created_at' => $createdAt]);
        }

        DB::transaction(function () use ($materialB): void {
            app(InventoryService::class)->applyMovement(
                $materialB->id,
                $this->branchOne->id,
                'usage',
                12.0,
                actor: $this->manager,
            );
        });

        $this->assertSame('14.00', number_format((float) $this->stockRow($materialA, $this->branchOne)->current_stock, 2, '.', ''));
        $this->assertSame('2.00', number_format((float) $this->stockRow($materialB, $this->branchOne)->current_stock, 2, '.', ''));

        Event::fake([OrderUpdated::class]);

        $response = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases/'.$purchaseId.'/void', ['reason' => 'Kesalahan input'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['quantity']);

        $this->assertSame(
            'Stok cabang tidak mencukupi untuk membatalkan pembelian ini.',
            $response->json('errors')['quantity'][0]
        );

        $fresh = Purchase::query()->whereKey($purchaseId)->firstOrFail();
        $this->assertNull($fresh->voided_at);
        $this->assertNull($fresh->voided_by);
        $this->assertNull($fresh->void_reason);

        $this->assertSame('14.00', number_format((float) $this->stockRow($materialA, $this->branchOne)->current_stock, 2, '.', ''));
        $this->assertSame('2.00', number_format((float) $this->stockRow($materialB, $this->branchOne)->current_stock, 2, '.', ''));
        $this->assertSame(0, StockLedger::query()->where('type', 'purchase_void')->count());
        $this->assertSame(0, ActivityLog::query()->where('action', 'VOID_PURCHASE')->count());
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_return_validation_ownership_and_over_return_guard(): void
    {
        Event::fake([OrderUpdated::class]);

        $material = $this->makeMaterial();
        $this->stock($material, $this->branchOne, 100);

        $purchase = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
            'returned_quantity' => '1.00',
        ]]);
        $item = $purchase->items()->firstOrFail();

        $base = [
            'reason' => 'Bahan rusak',
            'items' => [['purchase_item_id' => $item->id, 'quantity' => '1']],
        ];

        $cases = [
            [array_diff_key($base, ['items' => true]), 'items'],
            [array_merge($base, ['items' => []]), 'items'],
            [array_diff_key($base, ['reason' => true]), 'reason'],
            [array_merge($base, ['reason' => 'ab']), 'reason'],
            [array_merge($base, ['items' => [['purchase_item_id' => $item->id, 'quantity' => '0']]]), 'items.0.quantity'],
            [array_merge($base, ['items' => [['purchase_item_id' => $item->id, 'quantity' => '-1']]]), 'items.0.quantity'],
            [array_merge($base, ['returned_at' => now()->addDay()->toDateString()]), 'returned_at'],
        ];

        foreach ($cases as [$payload, $key]) {
            $this->actingAs($this->manager)
                ->postJson($this->returnUrl($purchase), $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors([$key]);
        }

        $duplicate = $this->actingAs($this->manager)
            ->postJson($this->returnUrl($purchase), array_merge($base, [
                'items' => [
                    ['purchase_item_id' => $item->id, 'quantity' => '1'],
                    ['purchase_item_id' => $item->id, 'quantity' => '1'],
                ],
            ]))
            ->assertStatus(422);

        $duplicateKeys = array_keys($duplicate->json('errors'));
        $this->assertTrue(
            collect($duplicateKeys)->contains(
                fn (mixed $key): bool => is_string($key) && str_starts_with($key, 'items.')
            )
        );

        $otherPurchase = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);
        $foreignItem = $otherPurchase->items()->firstOrFail();

        $foreignResponse = $this->actingAs($this->manager)
            ->postJson($this->returnUrl($purchase), array_merge($base, [
                'items' => [['purchase_item_id' => $foreignItem->id, 'quantity' => '1']],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.purchase_item_id']);

        $this->assertSame(
            'Item pembelian tidak ditemukan pada pembelian ini.',
            $foreignResponse->json('errors')['items.0.purchase_item_id'][0]
        );

        $overReturnResponse = $this->actingAs($this->manager)
            ->postJson($this->returnUrl($purchase), array_merge($base, [
                'items' => [['purchase_item_id' => $item->id, 'quantity' => '4']],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity']);

        $this->assertSame(
            'Jumlah retur melebihi sisa jumlah pembelian.',
            $overReturnResponse->json('errors')['items.0.quantity'][0]
        );

        $voided = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $material->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]], [
            'voided_at' => now(),
            'voided_by' => $this->owner->id,
            'void_reason' => 'Batal',
        ]);
        $voidedItem = $voided->items()->firstOrFail();

        $voidedResponse = $this->actingAs($this->manager)
            ->postJson($this->returnUrl($voided), [
                'reason' => 'Bahan rusak',
                'items' => [['purchase_item_id' => $voidedItem->id, 'quantity' => '1']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase']);

        $this->assertSame(
            'Pembelian yang sudah dibatalkan tidak dapat diretur.',
            $voidedResponse->json('errors')['purchase'][0]
        );

        $insufficientMaterial = $this->makeMaterial('Banner Langka');
        $this->stock($insufficientMaterial, $this->branchOne, 2);
        $insufficient = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $insufficientMaterial->id,
            'quantity' => '4',
            'unit_cost' => '1000',
        ]]);
        $insufficientItem = $insufficient->items()->firstOrFail();

        $insufficientResponse = $this->actingAs($this->manager)
            ->postJson($this->returnUrl($insufficient), [
                'reason' => 'Bahan rusak',
                'items' => [['purchase_item_id' => $insufficientItem->id, 'quantity' => '3']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['quantity']);

        $this->assertSame(
            'Stok cabang tidak mencukupi untuk retur bahan ini.',
            $insufficientResponse->json('errors')['quantity'][0]
        );

        $freshInsufficient = Purchase::query()->whereKey($insufficient->id)->firstOrFail();
        $this->assertSame('0.00', $freshInsufficient->returned_amount);
        $freshInsufficientItem = PurchaseItem::query()->whereKey($insufficientItem->id)->firstOrFail();
        $this->assertSame('0.00', $freshInsufficientItem->returned_quantity);
        $this->assertSame('2.00', number_format((float) $this->stockRow($insufficientMaterial, $this->branchOne)->current_stock, 2, '.', ''));
        $this->assertSame(0, PurchaseReturn::query()->count());
        $this->assertSame(0, PurchaseReturnItem::query()->count());
        $this->assertSame(0, StockLedger::query()->where('type', 'purchase_return')->count());
        $this->assertSame(0, ActivityLog::query()->where('action', 'PURCHASE_RETURN')->count());
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_partial_and_full_returns_reconcile_subtotal_and_tempo_payment_status(): void
    {
        Event::fake([OrderUpdated::class]);

        $material = $this->makeMaterial();

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', [
                'branch_id' => $this->branchOne->id,
                'purchased_at' => '2026-12-10',
                'supplier' => 'PT Kertas',
                'payment_method' => 'Tempo',
                'idempotency_key' => (string) Str::uuid(),
                'items' => [[
                    'material_id' => $material->id,
                    'purchase_unit' => 'roll',
                    'purchase_quantity' => '2',
                    'purchase_unit_cost' => '150000',
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('purchase.total_amount', '300000.00')
            ->assertJsonPath('purchase.payment_status', 'unpaid')
            ->assertJsonPath('purchase.paid_amount', '0.00');

        $purchaseId = (string) $created->json('purchase.id');
        $purchase = Purchase::query()->whereKey($purchaseId)->firstOrFail();
        $item = $purchase->items()->firstOrFail();

        $this->assertSame('448.00', (string) $item->quantity);
        $this->assertSame('669.64', (string) $item->unit_cost);
        $this->assertSame('300000.00', (string) $item->subtotal);
        $this->assertSame('448.00', number_format((float) $this->stockRow($material, $this->branchOne)->current_stock, 2, '.', ''));

        $returnedAt = now()->subDay()->toDateString();

        $partial = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases/'.$purchaseId.'/returns', [
                'returned_at' => $returnedAt,
                'reason' => 'Bahan rusak',
                'notes' => 'Retur parsial',
                'items' => [['purchase_item_id' => $item->id, 'quantity' => '100']],
            ])
            ->assertCreated()
            ->assertJsonPath('purchase.returned_amount', '66964.00')
            ->assertJsonPath('purchase.items.0.returned_quantity', '100.00')
            ->assertJsonPath('purchase.payment_status', 'unpaid')
            ->assertJsonPath('purchase_return.purchase_id', $purchaseId)
            ->assertJsonPath('purchase_return.branch_id', $this->branchOne->id)
            ->assertJsonPath('purchase_return.returned_at', $returnedAt)
            ->assertJsonPath('purchase_return.total_amount', '66964.00')
            ->assertJsonPath('purchase_return.reason', 'Bahan rusak')
            ->assertJsonPath('purchase_return.notes', 'Retur parsial')
            ->assertJsonPath('purchase_return.user.id', $this->manager->id)
            ->assertJsonPath('purchase_return.user.name', $this->manager->name)
            ->assertJsonPath('purchase_return.items.0.purchase_item_id', $item->id)
            ->assertJsonPath('purchase_return.items.0.material_id', $material->id)
            ->assertJsonPath('purchase_return.items.0.quantity', '100.00')
            ->assertJsonPath('purchase_return.items.0.unit_cost', '669.64')
            ->assertJsonPath('purchase_return.items.0.subtotal', '66964.00');

        $firstReturnId = (string) $partial->json('purchase_return.id');
        $this->assertSame('348.00', number_format((float) $this->stockRow($material, $this->branchOne)->current_stock, 2, '.', ''));

        $returnLedgers = StockLedger::query()
            ->where('type', 'purchase_return')
            ->where('reference_id', $purchaseId)
            ->get();

        $partialLedger = $returnLedgers->first(
            fn (StockLedger $ledger): bool => abs((float) $ledger->remaining_stock - 348.0) < 0.001
        );
        $this->assertNotNull($partialLedger);
        $this->assertSame($this->branchOne->id, $partialLedger->branch_id);
        $this->assertSame($material->id, $partialLedger->material_id);
        $this->assertSame($this->manager->id, $partialLedger->user_id);
        $this->assertSame('purchase', $partialLedger->reference_type);
        $this->assertSame('Bahan rusak', $partialLedger->reason);
        $this->assertSame('448.00', number_format((float) $partialLedger->initial_stock, 2, '.', ''));
        $this->assertSame('100.00', number_format((float) $partialLedger->used_stock, 2, '.', ''));
        $this->assertSame('348.00', number_format((float) $partialLedger->remaining_stock, 2, '.', ''));

        $partialAudit = ActivityLog::query()
            ->where('action', 'PURCHASE_RETURN')
            ->where('model_type', PurchaseReturn::class)
            ->where('model_id', $firstReturnId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $partialAudit->branch_id);
        $this->assertSame($this->manager->id, $partialAudit->user_id);
        $this->assertSame($purchaseId, $partialAudit->payload['purchase_id']);
        $this->assertSame($firstReturnId, $partialAudit->payload['purchase_return_id']);
        $this->assertSame($returnedAt, $partialAudit->payload['returned_at']);
        $this->assertSame('Bahan rusak', $partialAudit->payload['reason']);
        $this->assertSame('Retur parsial', $partialAudit->payload['notes']);
        $this->assertSame('66964.00', $partialAudit->payload['total_amount']);
        $this->assertSame('0.00', $partialAudit->payload['returned_amount_before']);
        $this->assertSame('66964.00', $partialAudit->payload['returned_amount_after']);
        $this->assertSame('unpaid', $partialAudit->payload['payment_status_before']);
        $this->assertSame('unpaid', $partialAudit->payload['payment_status_after']);
        $this->assertArrayNotHasKey('overpaid_credit', $partialAudit->payload);
        $this->assertSame('66964.00', $partialAudit->payload['items'][0]['subtotal']);

        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id);
        $dispatchedAfterPartial = Event::dispatched(OrderUpdated::class)->count();

        $payment = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases/'.$purchaseId.'/payments', [
                'amount' => '233036',
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('purchase.paid_amount', '233036.00')
            ->assertJsonPath('purchase.payment_status', 'paid');

        $dispatchedAfterPayment = Event::dispatched(OrderUpdated::class)->count();
        $this->assertGreaterThan($dispatchedAfterPartial, $dispatchedAfterPayment);

        $final = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases/'.$purchaseId.'/returns', [
                'reason' => 'Sisa rusak',
                'items' => [['purchase_item_id' => $item->id, 'quantity' => '348']],
            ])
            ->assertCreated()
            ->assertJsonPath('purchase.returned_amount', '300000.00')
            ->assertJsonPath('purchase.items.0.returned_quantity', '448.00')
            ->assertJsonPath('purchase.payment_status', 'paid')
            ->assertJsonPath('purchase_return.returned_at', now()->toDateString())
            ->assertJsonPath('purchase_return.total_amount', '233036.00')
            ->assertJsonPath('purchase_return.items.0.subtotal', '233036.00');

        $finalReturnId = (string) $final->json('purchase_return.id');
        $this->assertSame('0.00', number_format((float) $this->stockRow($material, $this->branchOne)->current_stock, 2, '.', ''));
        $this->assertGreaterThan($dispatchedAfterPayment, Event::dispatched(OrderUpdated::class)->count());
        $this->assertNotSame($firstReturnId, $finalReturnId);

        $returnItems = PurchaseReturnItem::query()
            ->where('purchase_item_id', $item->id)
            ->get();
        $this->assertCount(2, $returnItems);
        $sum = '0.00';
        foreach ($returnItems as $returnItem) {
            $sum = Decimal::add($sum, Decimal::money($returnItem->subtotal));
        }
        $this->assertSame('300000.00', $sum);

        $finalAudit = ActivityLog::query()
            ->where('action', 'PURCHASE_RETURN')
            ->where('model_type', PurchaseReturn::class)
            ->where('model_id', $finalReturnId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $finalAudit->branch_id);
        $this->assertSame('233036.00', $finalAudit->payload['total_amount']);
        $this->assertSame('66964.00', $finalAudit->payload['returned_amount_before']);
        $this->assertSame('300000.00', $finalAudit->payload['returned_amount_after']);
        $this->assertSame('paid', $finalAudit->payload['payment_status_before']);
        $this->assertSame('paid', $finalAudit->payload['payment_status_after']);
        $this->assertSame('233036.00', $finalAudit->payload['overpaid_credit']);
        $this->assertSame('Sisa rusak', $finalAudit->payload['reason']);
        $this->assertNull($finalAudit->payload['notes']);

        $otherMaterial = $this->makeMaterial('Kertas Rim', 1);
        $this->stock($otherMaterial, $this->branchOne, 10);

        $tempoPurchase = $this->createPurchase($this->branchOne, $this->manager, [[
            'material_id' => $otherMaterial->id,
            'quantity' => '10',
            'unit_cost' => '10000',
        ]], [
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'paid_amount' => '30000.00',
            'total_amount' => '100000.00',
        ]);
        $tempoItem = $tempoPurchase->items()->firstOrFail();

        $transition = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases/'.$tempoPurchase->id.'/returns', [
                'reason' => 'Bahan cacat',
                'items' => [['purchase_item_id' => $tempoItem->id, 'quantity' => '7']],
            ])
            ->assertCreated()
            ->assertJsonPath('purchase.returned_amount', '70000.00')
            ->assertJsonPath('purchase.payment_status', 'paid')
            ->assertJsonPath('purchase_return.total_amount', '70000.00');

        $transitionReturnId = (string) $transition->json('purchase_return.id');
        $this->assertSame('70000.00', $transition->json('purchase_return.total_amount'));
        $this->assertSame('3.00', number_format((float) $this->stockRow($otherMaterial, $this->branchOne)->current_stock, 2, '.', ''));

        $transitionAudit = ActivityLog::query()
            ->where('action', 'PURCHASE_RETURN')
            ->where('model_type', PurchaseReturn::class)
            ->where('model_id', $transitionReturnId)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $transitionAudit->branch_id);
        $this->assertSame('unpaid', $transitionAudit->payload['payment_status_before']);
        $this->assertSame('paid', $transitionAudit->payload['payment_status_after']);
        $this->assertArrayNotHasKey('overpaid_credit', $transitionAudit->payload);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $overrides
     */
    private function createPurchase(Branch $branch, User $user, array $items, array $overrides = []): Purchase
    {
        $total = '0.00';
        $normalized = [];

        foreach ($items as $item) {
            $quantity = (string) $item['quantity'];
            $unitCost = (string) $item['unit_cost'];
            $subtotal = isset($item['subtotal']) && is_string($item['subtotal'])
                ? $item['subtotal']
                : Decimal::multiply($quantity, $unitCost);

            $total = Decimal::add($total, $subtotal);
            $normalized[] = array_merge([
                'material_id' => $item['material_id'],
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'subtotal' => $subtotal,
                'purchase_unit' => 'm2',
                'purchase_quantity' => $quantity,
                'purchase_unit_cost' => $unitCost,
                'conversion_factor' => '1.0000',
                'returned_quantity' => '0.00',
            ], $item, ['subtotal' => $subtotal]);
        }

        $method = is_string($overrides['payment_method'] ?? null) ? $overrides['payment_method'] : 'Cash';
        $totalOverride = isset($overrides['total_amount']) ? (string) $overrides['total_amount'] : $total;
        $paid = isset($overrides['paid_amount'])
            ? (string) $overrides['paid_amount']
            : ($method === 'Tempo' ? '0.00' : $totalOverride);
        $status = is_string($overrides['payment_status'] ?? null)
            ? $overrides['payment_status']
            : ($method === 'Tempo' ? 'unpaid' : 'paid');

        $purchase = Purchase::create(array_merge([
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'purchased_at' => now()->subDays(5)->toDateString(),
            'supplier' => 'Supplier '.Str::random(4),
            'supplier_id' => null,
            'invoice_number' => null,
            'payment_method' => $method,
            'payment_status' => $status,
            'paid_amount' => $paid,
            'returned_amount' => '0.00',
            'due_date' => null,
            'voided_at' => null,
            'voided_by' => null,
            'void_reason' => null,
            'total_amount' => $totalOverride,
            'notes' => null,
            'idempotency_key' => (string) Str::uuid(),
        ], $overrides));

        foreach ($normalized as $line) {
            PurchaseItem::create([
                'purchase_id' => $purchase->id,
                'material_id' => $line['material_id'],
                'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost'],
                'subtotal' => $line['subtotal'],
                'purchase_unit' => $line['purchase_unit'],
                'purchase_quantity' => $line['purchase_quantity'],
                'purchase_unit_cost' => $line['purchase_unit_cost'],
                'conversion_factor' => $line['conversion_factor'],
                'previous_branch_cost' => null,
                'returned_quantity' => $line['returned_quantity'],
            ]);
        }

        return $purchase;
    }

    private function makeMaterial(string $name = 'Banner Flexi', float $conversionFactor = 224): Material
    {
        return Material::create([
            'name' => $name,
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'purchase_unit' => 'roll',
            'conversion_factor' => $conversionFactor,
            'cost' => 1000,
            'price' => 2000,
        ]);
    }

    private function stock(Material $material, Branch $branch, float $current): MaterialBranchStock
    {
        return MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $branch->id,
            'current_stock' => $current,
            'min_stock' => 0,
        ]);
    }

    private function stockRow(Material $material, Branch $branch): MaterialBranchStock
    {
        return MaterialBranchStock::query()
            ->where('material_id', $material->id)
            ->where('branch_id', $branch->id)
            ->firstOrFail();
    }

    private function voidUrl(Purchase $purchase): string
    {
        return '/api/v1/purchases/'.$purchase->id.'/void';
    }

    private function returnUrl(Purchase $purchase): string
    {
        return '/api/v1/purchases/'.$purchase->id.'/returns';
    }
}
