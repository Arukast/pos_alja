<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class PurchaseConversionApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $this->material = Material::create([
            'name' => 'Banner Flexi',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'purchase_unit' => 'roll',
            'conversion_factor' => 224,
            'cost' => 1000,
            'price' => 2000,
        ]);
    }

    public function test_purchase_unit_mode_converts_quantity_subtotal_and_base_unit_cost(): void
    {
        $this->stock($this->material, $this->branchOne, 10, 500);

        $response = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $this->material->id,
                    'purchase_unit' => 'roll',
                    'purchase_quantity' => '2',
                    'purchase_unit_cost' => '150000',
                ]],
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.total_amount', '300000.00')
            ->assertJsonPath('purchase.items.0.quantity', '448.00')
            ->assertJsonPath('purchase.items.0.unit_cost', '669.64')
            ->assertJsonPath('purchase.items.0.subtotal', '300000.00')
            ->assertJsonPath('purchase.items.0.purchase_unit', 'roll')
            ->assertJsonPath('purchase.items.0.purchase_quantity', '2.00')
            ->assertJsonPath('purchase.items.0.purchase_unit_cost', '150000.00')
            ->assertJsonPath('purchase.items.0.conversion_factor', '224.0000')
            ->assertJsonPath('purchase.items.0.returned_quantity', '0.00');

        $purchaseId = $response->json('purchase.id');

        $stock = $this->stockRow($this->material, $this->branchOne);
        $this->assertSame('665.94', $stock->cost);
        $this->assertSame('458.00', number_format((float) $stock->current_stock, 2, '.', ''));

        $this->assertDatabaseHas('purchase_items', [
            'purchase_id' => $purchaseId,
            'material_id' => $this->material->id,
            'purchase_unit' => 'roll',
            'purchase_quantity' => 2,
            'purchase_unit_cost' => 150000,
            'conversion_factor' => 224,
            'previous_branch_cost' => 500,
        ]);
        $this->assertDatabaseHas('stock_ledgers', [
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'type' => 'purchase',
            'reference_type' => 'purchase',
            'reference_id' => $purchaseId,
            'added_stock' => 448,
        ]);

        $log = ActivityLog::query()
            ->where('model_type', Purchase::class)
            ->where('model_id', $purchaseId)
            ->where('action', 'CREATE')
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame([[
            'material_id' => $this->material->id,
            'before' => '500.00',
            'after' => '665.94',
        ]], $log->payload['cost_changes']);
    }

    public function test_conversion_factor_default_and_override_rules(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $this->material->id,
                    'purchase_unit' => 'roll',
                    'purchase_quantity' => '1',
                    'purchase_unit_cost' => '100000',
                ]],
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.items.0.quantity', '224.00')
            ->assertJsonPath('purchase.items.0.unit_cost', '446.43')
            ->assertJsonPath('purchase.items.0.conversion_factor', '224.0000');

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $this->material->id,
                    'purchase_unit' => 'pcs',
                    'purchase_quantity' => '5',
                    'purchase_unit_cost' => '2000',
                ]],
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.items.0.quantity', '5.00')
            ->assertJsonPath('purchase.items.0.unit_cost', '2000.00')
            ->assertJsonPath('purchase.items.0.conversion_factor', '1.0000');

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $this->material->id,
                    'purchase_unit' => 'pcs',
                    'purchase_quantity' => '2',
                    'purchase_unit_cost' => '5000',
                    'conversion_factor' => '10',
                ]],
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.items.0.quantity', '20.00')
            ->assertJsonPath('purchase.items.0.unit_cost', '500.00')
            ->assertJsonPath('purchase.items.0.conversion_factor', '10.0000');

        $zeroQuantity = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $this->material->id,
                    'purchase_unit' => 'roll',
                    'purchase_quantity' => '0.01',
                    'purchase_unit_cost' => '1000',
                    'conversion_factor' => '0.1',
                ]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity']);

        $this->assertSame(
            'Jumlah hasil konversi harus antara 0.01 dan 999999.99.',
            $zeroQuantity->json('errors')['items.0.quantity'][0]
        );

        $overflow = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $this->material->id,
                    'purchase_unit' => 'roll',
                    'purchase_quantity' => '999999.99',
                    'purchase_unit_cost' => '1000',
                    'conversion_factor' => '2',
                ]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity']);

        $this->assertSame(
            'Jumlah hasil konversi harus antara 0.01 dan 999999.99.',
            $overflow->json('errors')['items.0.quantity'][0]
        );

        foreach (['0', '-1', 'abc', '100000000'] as $invalidFactor) {
            $this->actingAs($this->manager)
                ->postJson('/api/v1/purchases', $this->payload([
                    'items' => [[
                        'material_id' => $this->material->id,
                        'purchase_unit' => 'roll',
                        'purchase_quantity' => '1',
                        'purchase_unit_cost' => '1000',
                        'conversion_factor' => $invalidFactor,
                    ]],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['items.0.conversion_factor']);
        }

        $this->assertDatabaseCount('purchases', 3);
        $this->assertDatabaseCount('stock_ledgers', 3);
    }

    public function test_base_mode_payload_remains_backward_compatible(): void
    {
        $this->stock($this->material, $this->branchOne, 5);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $this->material->id,
                    'quantity' => '3',
                    'unit_cost' => '1000',
                ]],
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.total_amount', '3000.00')
            ->assertJsonPath('purchase.items.0.quantity', '3.00')
            ->assertJsonPath('purchase.items.0.unit_cost', '1000.00')
            ->assertJsonPath('purchase.items.0.subtotal', '3000.00')
            ->assertJsonPath('purchase.items.0.purchase_unit', 'm2')
            ->assertJsonPath('purchase.items.0.purchase_quantity', '3.00')
            ->assertJsonPath('purchase.items.0.purchase_unit_cost', '1000.00')
            ->assertJsonPath('purchase.items.0.conversion_factor', '1.0000')
            ->assertJsonPath('purchase.items.0.returned_quantity', '0.00');

        $stock = $this->stockRow($this->material, $this->branchOne);
        $this->assertSame('1000.00', $stock->cost);
        $this->assertSame('8.00', number_format((float) $stock->current_stock, 2, '.', ''));

        $this->assertDatabaseHas('purchase_items', [
            'material_id' => $this->material->id,
            'purchase_unit' => 'm2',
            'purchase_quantity' => 3,
            'purchase_unit_cost' => 1000,
            'conversion_factor' => 1,
            'previous_branch_cost' => null,
        ]);

        $missingBase = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [['material_id' => $this->material->id]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity', 'items.0.unit_cost']);

        $this->assertArrayHasKey('items.0.quantity', $missingBase->json('errors'));
        $this->assertArrayHasKey('items.0.unit_cost', $missingBase->json('errors'));

        $missingQuantity = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [['material_id' => $this->material->id, 'unit_cost' => 1000]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity']);

        $this->assertArrayNotHasKey('items.0.unit_cost', $missingQuantity->json('errors'));

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $this->material->id,
                    'purchase_quantity' => '2',
                    'purchase_unit_cost' => '1000',
                ]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.purchase_unit']);

        $this->assertDatabaseCount('purchases', 1);
    }

    public function test_due_date_uses_today_floor_when_purchased_at_is_omitted(): void
    {
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        $missingPurchasedAt = $this->payload([
            'due_date' => $yesterday,
            'payment_method' => 'Tempo',
        ]);
        unset($missingPurchasedAt['purchased_at']);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $missingPurchasedAt)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['due_date']);

        $dueToday = $this->payload([
            'due_date' => $today,
            'payment_method' => 'Tempo',
        ]);
        unset($dueToday['purchased_at']);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $dueToday)
            ->assertCreated()
            ->assertJsonPath('purchase.due_date', $today);

        $historicalDate = now()->subDays(10)->toDateString();

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'purchased_at' => $historicalDate,
                'due_date' => $historicalDate,
                'payment_method' => 'Tempo',
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.due_date', $historicalDate);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'purchased_at' => now()->subDays(2)->toDateString(),
                'due_date' => now()->subDays(3)->toDateString(),
                'payment_method' => 'Tempo',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['due_date']);
    }

    public function test_supplier_invoice_payment_method_and_due_date(): void
    {
        $supplier = $this->supplier('PT Sumber Kertas', 14);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'purchased_at' => '2026-12-10',
                'supplier_id' => $supplier->id,
                'supplier' => 'Legacy Ignored',
                'invoice_number' => 'INV-001',
                'payment_method' => 'Tempo',
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.supplier_id', $supplier->id)
            ->assertJsonPath('purchase.supplier', 'PT Sumber Kertas')
            ->assertJsonPath('purchase.invoice_number', 'INV-001')
            ->assertJsonPath('purchase.payment_method', 'Tempo')
            ->assertJsonPath('purchase.payment_status', 'unpaid')
            ->assertJsonPath('purchase.paid_amount', '0.00')
            ->assertJsonPath('purchase.returned_amount', '0.00')
            ->assertJsonPath('purchase.due_date', '2026-12-24')
            ->assertJsonPath('purchase.total_amount', '6000.00');

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'purchased_at' => '2026-12-10',
                'supplier' => 'Toko Bebas',
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.supplier_id', null)
            ->assertJsonPath('purchase.supplier', 'Toko Bebas')
            ->assertJsonPath('purchase.invoice_number', null)
            ->assertJsonPath('purchase.payment_method', 'Cash')
            ->assertJsonPath('purchase.payment_status', 'paid')
            ->assertJsonPath('purchase.paid_amount', '6000.00')
            ->assertJsonPath('purchase.due_date', null);

        foreach (['Transfer', 'QRIS'] as $method) {
            $this->actingAs($this->manager)
                ->postJson('/api/v1/purchases', $this->payload([
                    'purchased_at' => '2026-12-10',
                    'payment_method' => $method,
                ]))
                ->assertCreated()
                ->assertJsonPath('purchase.payment_method', $method)
                ->assertJsonPath('purchase.payment_status', 'paid')
                ->assertJsonPath('purchase.paid_amount', '6000.00')
                ->assertJsonPath('purchase.due_date', null);
        }

        $noTerms = $this->supplier('Tanpa Termin', 0);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'purchased_at' => '2026-12-10',
                'supplier_id' => $noTerms->id,
                'payment_method' => 'Tempo',
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.due_date', null)
            ->assertJsonPath('purchase.payment_status', 'unpaid')
            ->assertJsonPath('purchase.paid_amount', '0.00');

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'purchased_at' => '2026-12-10',
                'supplier_id' => $supplier->id,
                'payment_method' => 'Tempo',
                'due_date' => '2027-01-05',
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.due_date', '2027-01-05');

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'purchased_at' => '2026-12-10',
                'payment_method' => 'Tempo',
                'due_date' => '2026-12-09',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['due_date']);

        $inactive = Supplier::create([
            'name' => 'Nonaktif',
            'is_active' => false,
        ]);
        $deleted = $this->supplier('Terhapus', 5);
        $deleted->delete();

        foreach ([(string) Str::uuid(), $inactive->id, $deleted->id, 'not-a-uuid'] as $supplierId) {
            $this->actingAs($this->manager)
                ->postJson('/api/v1/purchases', $this->payload([
                    'supplier_id' => $supplierId,
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['supplier_id']);
        }

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'payment_method' => 'Cheque',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method']);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'invoice_number' => str_repeat('a', 101),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['invoice_number']);

        $this->assertDatabaseCount('purchases', 6);
    }

    public function test_wac_fallbacks_and_zero_cost_skip(): void
    {
        $zeroStock = $this->makeMaterial('Zero Stock Material', 1000);
        $this->stock($zeroStock, $this->branchOne, 0);

        $zeroStockResponse = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $zeroStock->id,
                    'quantity' => '5',
                    'unit_cost' => '800',
                ]],
            ]))
            ->assertCreated();

        $zeroStockRow = $this->stockRow($zeroStock, $this->branchOne);
        $this->assertSame('800.00', $zeroStockRow->cost);
        $this->assertSame('5.00', number_format((float) $zeroStockRow->current_stock, 2, '.', ''));

        $lastAudit = $this->latestPurchaseAudit((string) $zeroStockResponse->json('purchase.id'));
        $this->assertSame([[
            'material_id' => $zeroStock->id,
            'before' => null,
            'after' => '800.00',
        ]], $lastAudit->payload['cost_changes']);

        $fallback = $this->makeMaterial('Global Fallback Material', 1000);
        $this->stock($fallback, $this->branchOne, 4);

        $fallbackResponse = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $fallback->id,
                    'quantity' => '2',
                    'unit_cost' => '1500',
                ]],
            ]))
            ->assertCreated();

        $fallbackRow = $this->stockRow($fallback, $this->branchOne);
        $this->assertSame('1166.67', $fallbackRow->cost);
        $this->assertSame('6.00', number_format((float) $fallbackRow->current_stock, 2, '.', ''));

        $fallbackAudit = $this->latestPurchaseAudit((string) $fallbackResponse->json('purchase.id'));
        $this->assertSame([[
            'material_id' => $fallback->id,
            'before' => null,
            'after' => '1166.67',
        ]], $fallbackAudit->payload['cost_changes']);

        $zeroCost = $this->makeMaterial('Zero Cost Material', 1000);
        $this->stock($zeroCost, $this->branchOne, 5, 900);

        $zeroCostResponse = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $this->payload([
                'items' => [[
                    'material_id' => $zeroCost->id,
                    'quantity' => '2',
                    'unit_cost' => '0',
                ]],
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.total_amount', '0.00');

        $zeroCostRow = $this->stockRow($zeroCost, $this->branchOne);
        $this->assertSame('900.00', $zeroCostRow->cost);
        $this->assertSame('7.00', number_format((float) $zeroCostRow->current_stock, 2, '.', ''));

        $zeroCostAudit = $this->latestPurchaseAudit((string) $zeroCostResponse->json('purchase.id'));
        $this->assertSame([], $zeroCostAudit->payload['cost_changes']);
    }

    public function test_idempotent_replay_returns_200_without_duplicate_stock_or_cost_writes(): void
    {
        $this->stock($this->material, $this->branchOne, 10, 500);
        $key = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
        $payload = $this->payload([
            'idempotency_key' => $key,
            'items' => [[
                'material_id' => $this->material->id,
                'quantity' => '2',
                'unit_cost' => '1000',
            ]],
        ]);

        $first = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $payload)
            ->assertCreated();

        $stockAfterCreate = $this->stockRow($this->material, $this->branchOne);
        $this->assertSame('583.33', $stockAfterCreate->cost);
        $this->assertSame('12.00', number_format((float) $stockAfterCreate->current_stock, 2, '.', ''));

        $replay = $this->actingAs($this->manager)
            ->postJson('/api/v1/purchases', $payload)
            ->assertOk();

        $replay->assertJsonPath('purchase.id', $first->json('purchase.id'));

        $stockAfterReplay = $this->stockRow($this->material, $this->branchOne);
        $this->assertSame('583.33', $stockAfterReplay->cost);
        $this->assertSame('12.00', number_format((float) $stockAfterReplay->current_stock, 2, '.', ''));

        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('purchase_items', 1);
        $this->assertDatabaseCount('stock_ledgers', 1);
        $this->assertSame(1, ActivityLog::query()
            ->where('model_type', Purchase::class)
            ->where('model_id', $first->json('purchase.id'))
            ->where('action', 'CREATE')
            ->count());
    }

    public function test_audit_includes_supplier_invoice_payment_method_due_date_and_cost_changes_with_branch(): void
    {
        $supplier = $this->supplier('PT Kertas Nusantara', 7);
        $this->stock($this->material, $this->branchOne, 5, 900);

        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/purchases', $this->payload([
                'branch_id' => $this->branchOne->id,
                'purchased_at' => '2026-12-10',
                'supplier_id' => $supplier->id,
                'invoice_number' => 'INV-777',
                'payment_method' => 'Tempo',
                'items' => [[
                    'material_id' => $this->material->id,
                    'quantity' => '3',
                    'unit_cost' => '1500',
                ]],
            ]))
            ->assertCreated()
            ->assertJsonPath('purchase.due_date', '2026-12-17')
            ->assertJsonPath('purchase.payment_status', 'unpaid')
            ->assertJsonPath('purchase.paid_amount', '0.00');

        $purchaseId = $response->json('purchase.id');

        $log = $this->latestPurchaseAudit($purchaseId);

        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertSame('CREATE', $log->action);
        $this->assertSame('Mencatat pembelian bahan', $log->description);

        $this->assertSame($supplier->id, $log->payload['supplier_id']);
        $this->assertSame('PT Kertas Nusantara', $log->payload['supplier']);
        $this->assertSame('INV-777', $log->payload['invoice_number']);
        $this->assertSame('Tempo', $log->payload['payment_method']);
        $this->assertSame('2026-12-17', $log->payload['due_date']);
        $this->assertSame('4500.00', $log->payload['total_amount']);
        $this->assertSame(1, $log->payload['item_count']);

        $items = $log->payload['items'];
        $this->assertCount(1, $items);
        $this->assertSame($this->material->id, $items[0]['material_id']);
        $this->assertSame(3.0, (float) $items[0]['quantity']);
        $this->assertSame('1500', $items[0]['unit_cost']);
        $this->assertSame('4500.00', $items[0]['subtotal']);
        $this->assertSame('m2', $items[0]['purchase_unit']);
        $this->assertSame('1.0000', $items[0]['conversion_factor']);

        $this->assertSame([[
            'material_id' => $this->material->id,
            'before' => '900.00',
            'after' => '1125.00',
        ]], $log->payload['cost_changes']);

        $stock = $this->stockRow($this->material, $this->branchOne);
        $this->assertSame('1125.00', $stock->cost);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'branch_id' => $this->branchOne->id,
            'purchased_at' => '2026-12-10',
            'supplier' => 'Supplier A',
            'notes' => 'Restock for the week',
            'idempotency_key' => (string) Str::uuid(),
            'items' => [[
                'material_id' => $this->material->id,
                'quantity' => '2',
                'unit_cost' => '3000',
            ]],
        ], $overrides);
    }

    private function supplier(string $name, int $paymentTermsDays): Supplier
    {
        return Supplier::create([
            'name' => $name,
            'is_active' => true,
            'payment_terms_days' => $paymentTermsDays,
        ]);
    }

    private function makeMaterial(string $name, float $cost): Material
    {
        return Material::create([
            'name' => $name,
            'product_category_id' => $this->material->product_category_id,
            'type' => 'roll',
            'unit' => 'm2',
            'purchase_unit' => 'roll',
            'conversion_factor' => 224,
            'cost' => $cost,
            'price' => 2000,
        ]);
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

    private function latestPurchaseAudit(string $purchaseId): ActivityLog
    {
        return ActivityLog::query()
            ->where('model_type', Purchase::class)
            ->where('model_id', $purchaseId)
            ->where('action', 'CREATE')
            ->orderByDesc('created_at')
            ->firstOrFail();
    }
}
