<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\Inventory\Actions\CreateSupplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class SupplierApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Cabang Satu');
        $this->branchTwo = $this->branch('Cabang Dua');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
    }

    public function test_guest_and_wrong_roles_are_denied_on_all_supplier_routes(): void
    {
        $supplier = $this->makeSupplier('Existing Supplier');
        $deleted = $this->makeSupplier('Deleted Supplier');
        $deleted->delete();

        $routes = [
            ['GET', '/api/v1/suppliers'],
            ['POST', '/api/v1/suppliers'],
            ['GET', "/api/v1/suppliers/{$supplier->id}"],
            ['PUT', "/api/v1/suppliers/{$supplier->id}"],
            ['PATCH', "/api/v1/suppliers/{$supplier->id}/status"],
            ['DELETE', "/api/v1/suppliers/{$supplier->id}"],
            ['POST', "/api/v1/suppliers/{$deleted->id}/restore"],
        ];

        foreach ($routes as [$method, $uri]) {
            $this->json($method, $uri)->assertUnauthorized();
        }

        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            foreach ($routes as [$method, $uri]) {
                $this->actingAs($actor)
                    ->json($method, $uri, [])
                    ->assertForbidden();
            }
        }

        foreach (array_slice($routes, 0, 5) as [$method, $uri]) {
            $this->actingAs($this->branchlessManager)
                ->json($method, $uri, [])
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/suppliers/{$supplier->id}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/suppliers/{$deleted->id}/restore")
            ->assertForbidden();
    }

    public function test_owner_can_crud_toggle_delete_restore_supplier_with_audit(): void
    {
        $create = $this->actingAs($this->owner)
            ->postJson('/api/v1/suppliers', ['name' => 'PT Sumber Kertas'])
            ->assertCreated()
            ->assertJsonPath('supplier.name', 'PT Sumber Kertas')
            ->assertJsonPath('supplier.code', null)
            ->assertJsonPath('supplier.payment_terms_days', 0)
            ->assertJsonPath('supplier.is_active', true)
            ->assertJsonPath('supplier.outstanding_payable', '0.00')
            ->assertJsonPath('supplier.purchase_count', 0);

        $supplierId = (string) $create->json('supplier.id');

        $this->assertAudit($supplierId, 'CREATE', null);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/suppliers/{$supplierId}", [
                'name' => 'PT Sumber Kertas Abadi',
                'code' => 'SUP-001',
                'phone' => '08123456789',
                'email' => 'sumber@example.test',
                'address' => 'Jalan Merdeka 1',
                'payment_terms_days' => 14,
                'notes' => 'Pemasok utama',
            ])
            ->assertOk()
            ->assertJsonPath('supplier.name', 'PT Sumber Kertas Abadi')
            ->assertJsonPath('supplier.code', 'SUP-001')
            ->assertJsonPath('supplier.phone', '08123456789')
            ->assertJsonPath('supplier.email', 'sumber@example.test')
            ->assertJsonPath('supplier.address', 'Jalan Merdeka 1')
            ->assertJsonPath('supplier.payment_terms_days', 14)
            ->assertJsonPath('supplier.notes', 'Pemasok utama');

        $this->assertAudit($supplierId, 'UPDATE', null);

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/suppliers/{$supplierId}/status")
            ->assertOk()
            ->assertJsonPath('supplier.is_active', false);

        $this->assertAudit($supplierId, 'UPDATE', null, [
            'before' => ['is_active' => true],
            'after' => ['is_active' => false],
        ]);

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/suppliers/{$supplierId}/status")
            ->assertOk()
            ->assertJsonPath('supplier.is_active', true);

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/suppliers/{$supplierId}")
            ->assertNoContent();

        $this->assertSoftDeleted('suppliers', ['id' => $supplierId]);
        $this->assertAudit($supplierId, 'DELETE', null);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/suppliers/{$supplierId}/restore")
            ->assertOk()
            ->assertJsonPath('supplier.id', $supplierId)
            ->assertJsonPath('supplier.is_active', true);

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplierId,
            'deleted_at' => null,
        ]);
        $this->assertAudit($supplierId, 'RESTORE', null);

        $activityLogs = ActivityLog::query()
            ->where('model_type', Supplier::class)
            ->where('model_id', $supplierId)
            ->get();

        $this->assertTrue($activityLogs->every(
            fn (ActivityLog $log): bool => $log->branch_id === null
        ));

        $this->actingAs($this->owner)
            ->postJson('/api/v1/suppliers/'.Str::uuid().'/restore')
            ->assertNotFound();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/suppliers', ['name' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/suppliers', [
                'name' => 'Email Salah',
                'email' => 'not-an-email',
                'payment_terms_days' => -1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'payment_terms_days']);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/suppliers', [
                'name' => 'Duplikat Kode',
                'code' => 'SUP-001',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $softDeleted = $this->makeSupplier('Pemasok Lama', 'SUP-OLD');
        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/suppliers/{$softDeleted->id}")
            ->assertNoContent();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/suppliers', [
                'name' => 'Pemasok Baru',
                'code' => 'SUP-OLD',
            ])
            ->assertCreated()
            ->assertJsonPath('supplier.code', 'SUP-OLD');

        $raceSupplier = $this->makeSupplier('Race Supplier', 'RACE-1');

        try {
            app(CreateSupplier::class)->execute([
                'name' => 'Race Duplicate',
                'code' => $raceSupplier->code,
            ], $this->owner);
            $this->fail('A duplicate supplier code must map to a validation error.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('code', $exception->errors());
            $this->assertSame('Kode pemasok sudah digunakan.', $exception->errors()['code'][0]);
        }
    }

    public function test_manager_can_manage_suppliers_and_audit_uses_own_branch(): void
    {
        $create = $this->actingAs($this->manager)
            ->postJson('/api/v1/suppliers', [
                'name' => 'Mitra Cabang',
                'code' => 'CAB-001',
                'payment_terms_days' => 7,
            ])
            ->assertCreated()
            ->assertJsonPath('supplier.name', 'Mitra Cabang')
            ->assertJsonPath('supplier.is_active', true);

        $supplierId = (string) $create->json('supplier.id');

        $this->assertAudit($supplierId, 'CREATE', $this->branchOne->id);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/suppliers/{$supplierId}", [
                'name' => 'Mitra Cabang Update',
                'code' => 'CAB-001',
                'payment_terms_days' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('supplier.name', 'Mitra Cabang Update');

        $this->assertAudit($supplierId, 'UPDATE', $this->branchOne->id);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/suppliers/{$supplierId}/status")
            ->assertOk()
            ->assertJsonPath('supplier.is_active', false);

        $logs = ActivityLog::query()
            ->where('model_type', Supplier::class)
            ->where('model_id', $supplierId)
            ->get();

        $this->assertTrue($logs->every(
            fn (ActivityLog $log): bool => $log->branch_id === $this->branchOne->id
                && $log->user_id === $this->manager->id
        ));

        $this->actingAs($this->manager)
            ->getJson("/api/v1/suppliers/{$supplierId}")
            ->assertOk()
            ->assertJsonPath('supplier.id', $supplierId)
            ->assertJsonStructure([
                'supplier' => [
                    'id',
                    'name',
                    'code',
                    'phone',
                    'email',
                    'address',
                    'payment_terms_days',
                    'notes',
                    'is_active',
                    'outstanding_payable',
                    'purchase_count',
                    'created_at',
                    'updated_at',
                ],
            ]);

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/suppliers/{$supplierId}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/suppliers/{$supplierId}/restore")
            ->assertForbidden();
    }

    public function test_supplier_list_filters_search_sorting_and_branch_validation(): void
    {
        $alpha = $this->makeSupplier('Alpha Supplier', 'ALP-01');
        $alpha->update(['phone' => '0812000001']);

        $beta = $this->makeSupplier('Beta Supplier', 'BET-01');
        $beta->update(['is_active' => false, 'email' => 'beta@example.test']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?search=alpha')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $alpha->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?search=0812000001')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $alpha->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?search=BETA@EXAMPLE')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $beta->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?is_active=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $beta->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?sort=name&direction=desc&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $beta->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?sort=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sort']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?sort=name&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['direction']);

        foreach (['not-a-uuid', (string) Str::uuid()] as $branchId) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/suppliers?branch_id='.$branchId)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['branch_id']);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?branch_id=all')
            ->assertOk();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?branch_id='.$this->branchOne->id)
            ->assertOk();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/suppliers?branch_id=all')
            ->assertOk();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/suppliers?branch_id='.$this->branchTwo->id)
            ->assertOk();
    }

    public function test_outstanding_payable_and_purchase_count_are_branch_scoped_and_exclude_voided_and_non_tempo(): void
    {
        $supplier = $this->makeSupplier('Pemasok Tempo', 'TMP-01');
        $otherSupplier = $this->makeSupplier('Pemasok Lain', 'LAIN-01');

        $this->makePurchase($supplier, $this->branchOne, [
            'total_amount' => '100.00',
            'returned_amount' => '20.00',
            'paid_amount' => '30.00',
            'payment_method' => 'Tempo',
            'payment_status' => 'partial',
        ]);

        $this->makePurchase($supplier, $this->branchOne, [
            'total_amount' => '80.00',
            'paid_amount' => '50.00',
            'payment_method' => 'Tempo',
            'payment_status' => 'partial',
        ]);

        $this->makePurchase($supplier, $this->branchOne, [
            'total_amount' => '60.00',
            'paid_amount' => '60.00',
            'payment_method' => 'Tempo',
            'payment_status' => 'paid',
        ]);

        $this->makePurchase($supplier, $this->branchOne, [
            'total_amount' => '40.00',
            'paid_amount' => '40.00',
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
        ]);

        $this->makePurchase($supplier, $this->branchOne, [
            'total_amount' => '200.00',
            'paid_amount' => '0.00',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'voided_at' => now(),
            'voided_by' => $this->owner->id,
            'void_reason' => 'Kesalahan input',
        ]);

        $this->makePurchase($supplier, $this->branchOne, [
            'total_amount' => '50.00',
            'paid_amount' => '80.00',
            'payment_method' => 'Tempo',
            'payment_status' => 'paid',
        ]);

        $this->makePurchase($supplier, $this->branchTwo, [
            'total_amount' => '70.00',
            'returned_amount' => '10.00',
            'paid_amount' => '20.00',
            'payment_method' => 'Tempo',
            'payment_status' => 'partial',
        ]);

        $this->makePurchase($otherSupplier, $this->branchOne, [
            'total_amount' => '999.00',
            'paid_amount' => '0.00',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
        ]);

        $managerShow = $this->actingAs($this->manager)
            ->getJson("/api/v1/suppliers/{$supplier->id}")
            ->assertOk()
            ->assertJsonPath('supplier.outstanding_payable', '80.00')
            ->assertJsonPath('supplier.purchase_count', 6);

        $this->assertIsString($managerShow->json('supplier.outstanding_payable'));

        $managerList = $this->actingAs($this->manager)
            ->getJson('/api/v1/suppliers?search=TMP-01')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame('80.00', $managerList->json('data.0.outstanding_payable'));
        $this->assertSame(6, $managerList->json('data.0.purchase_count'));

        $this->actingAs($this->manager)
            ->getJson('/api/v1/suppliers?branch_id='.$this->branchTwo->id.'&search=TMP-01')
            ->assertOk()
            ->assertJsonPath('data.0.outstanding_payable', '80.00')
            ->assertJsonPath('data.0.purchase_count', 6);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/suppliers/{$supplier->id}")
            ->assertOk()
            ->assertJsonPath('supplier.outstanding_payable', '120.00')
            ->assertJsonPath('supplier.purchase_count', 7);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?branch_id=all&search=TMP-01')
            ->assertOk()
            ->assertJsonPath('data.0.outstanding_payable', '120.00')
            ->assertJsonPath('data.0.purchase_count', 7);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?branch_id='.$this->branchOne->id.'&search=TMP-01')
            ->assertOk()
            ->assertJsonPath('data.0.outstanding_payable', '80.00')
            ->assertJsonPath('data.0.purchase_count', 6);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/suppliers?branch_id='.$this->branchTwo->id.'&search=TMP-01')
            ->assertOk()
            ->assertJsonPath('data.0.outstanding_payable', '40.00')
            ->assertJsonPath('data.0.purchase_count', 1);
    }

    private function makeSupplier(string $name, ?string $code = null): Supplier
    {
        return Supplier::create([
            'name' => $name,
            'code' => $code,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePurchase(Supplier $supplier, Branch $branch, array $overrides = []): Purchase
    {
        return Purchase::create(array_merge([
            'branch_id' => $branch->id,
            'user_id' => $this->owner->id,
            'purchased_at' => now(),
            'supplier' => $supplier->name,
            'supplier_id' => $supplier->id,
            'total_amount' => '100.00',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'paid_amount' => '0.00',
            'returned_amount' => '0.00',
            'notes' => null,
            'idempotency_key' => (string) Str::uuid(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function assertAudit(
        string $supplierId,
        string $action,
        ?string $branchId,
        ?array $payload = null,
    ): ActivityLog {
        $query = ActivityLog::query()
            ->where('model_type', Supplier::class)
            ->where('model_id', $supplierId)
            ->where('action', $action)
            ->orderByDesc('created_at');

        if ($payload !== null) {
            $log = $query->get()->first(
                fn (ActivityLog $candidate): bool => $candidate->payload['before'] === $payload['before']
                    && $candidate->payload['after'] === $payload['after']
            );

            $this->assertNotNull($log, "Expected {$action} audit with matching payload.");

            return $log;
        }

        $log = $query->first();

        $this->assertNotNull($log, "Expected {$action} audit row.");
        $this->assertSame($branchId, $log->branch_id);

        return $log;
    }
}
