<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private ActivityLog $createLog;

    private ActivityLog $paymentLog;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->owner = User::factory()->create(['role' => 'owner', 'branch_id' => null]);
        $this->manager = User::factory()->create(['role' => 'manager', 'branch_id' => $branch->id]);

        $this->createLog = ActivityLog::create([
            'branch_id' => $branch->id,
            'user_id' => $this->manager->id,
            'username' => 'manager',
            'role' => 'manager',
            'action' => 'CREATE',
            'description' => 'Created an invoice',
            'model_type' => 'App\\Models\\Invoice',
            'model_id' => (string) Str::uuid(),
            'payload' => ['invoice_number' => 'INV-1'],
        ]);

        $this->paymentLog = ActivityLog::create([
            'branch_id' => $branch->id,
            'user_id' => $this->manager->id,
            'username' => 'manager',
            'role' => 'manager',
            'action' => 'UPDATE',
            'description' => 'Registered a payment',
            'model_type' => 'App\\Models\\Payment',
            'model_id' => (string) Str::uuid(),
            'payload' => ['amount' => '50000.00'],
        ]);
    }

    public function test_owner_can_list_search_and_sort_audit_logs(): void
    {
        $list = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [[
                    'id',
                    'branch',
                    'user',
                    'username',
                    'role',
                    'action',
                    'description',
                    'model_type',
                    'model_id',
                    'created_at',
                    'ip_address',
                    'has_payload',
                ]],
                'links',
                'meta',
            ])
            ->assertJsonCount(2, 'data');

        $this->assertArrayNotHasKey('payload', $list->json('data.0'));
        $this->assertArrayNotHasKey('user_agent', $list->json('data.0'));
        $this->assertTrue($list->json('data.0.has_payload'));

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?search=payment')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame($this->paymentLog->id, $response->json('data.0.id'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?sort=action&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'CREATE');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?sort=action&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'UPDATE');
    }

    public function test_audit_log_search_is_case_insensitive(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?search=MANAGER')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?search=REGISTERED')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame($this->paymentLog->id, $response->json('data.0.id'));
    }

    public function test_audit_log_list_bare_sort_defaults_to_ascending(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?sort=action')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'CREATE');
    }

    public function test_audit_log_list_rejects_invalid_sort_params(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?sort=action&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_audit_log_list_defaults_to_twenty_rows(): void
    {
        foreach (range(1, 19) as $offset) {
            ActivityLog::create([
                'branch_id' => $this->manager->branch_id,
                'user_id' => $this->manager->id,
                'username' => 'manager',
                'role' => 'manager',
                'action' => 'CREATE',
                'description' => 'Extra log '.$offset,
                'model_type' => 'App\\Models\\Invoice',
                'model_id' => (string) Str::uuid(),
                'payload' => [],
            ]);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs')
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.total', 21);
    }

    public function test_branch_filter_scopes_owner_results_and_rejects_unknown_branch(): void
    {
        $secondBranch = Branch::create([
            'name' => 'Branch Two',
            'code' => Str::upper(Str::random(6)),
        ]);

        $secondBranchLog = ActivityLog::create([
            'branch_id' => $secondBranch->id,
            'user_id' => $this->manager->id,
            'username' => 'manager',
            'role' => 'manager',
            'action' => 'DELETE',
            'description' => 'Deleted an invoice',
            'model_type' => 'App\\Models\\Invoice',
            'model_id' => (string) Str::uuid(),
            'payload' => [],
        ]);

        $globalLog = ActivityLog::create([
            'branch_id' => null,
            'user_id' => $this->owner->id,
            'username' => 'owner',
            'role' => 'owner',
            'action' => 'UPDATE',
            'description' => 'Updated global settings',
            'model_type' => 'App\\Models\\Setting',
            'model_id' => (string) Str::uuid(),
            'payload' => [],
        ]);

        $all = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?branch_id=all')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->createLog->id, $this->paymentLog->id, $secondBranchLog->id, $globalLog->id],
            collect($all->json('data'))->pluck('id')->all()
        );

        $branchOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?branch_id='.$this->createLog->branch_id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->createLog->id, $this->paymentLog->id],
            collect($branchOne->json('data'))->pluck('id')->all()
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?branch_id='.Str::uuid())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/audit-logs?branch_id=all')
            ->assertForbidden();
    }

    public function test_owner_can_view_audit_detail(): void
    {
        $this->actingAs($this->owner)
            ->getJson("/api/v1/audit-logs/{$this->createLog->id}")
            ->assertOk()
            ->assertJsonPath('activity_log.id', $this->createLog->id)
            ->assertJsonPath('activity_log.payload.invoice_number', 'INV-1');
    }

    public function test_non_privileged_roles_cannot_read_audit_logs(): void
    {
        foreach (['cashier', 'designer', 'production'] as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'branch_id' => $this->manager->branch_id,
            ]);

            $this->actingAs($user)
                ->getJson('/api/v1/audit-logs')
                ->assertForbidden();

            $this->actingAs($user)
                ->getJson('/api/v1/audit-logs?sort=action&direction=desc')
                ->assertForbidden();

            $this->actingAs($user)
                ->getJson("/api/v1/audit-logs/{$this->createLog->id}")
                ->assertForbidden();
        }
    }

    public function test_guest_cannot_read_audit_logs(): void
    {
        $this->getJson('/api/v1/audit-logs')
            ->assertUnauthorized();

        $this->getJson("/api/v1/audit-logs/{$this->createLog->id}")
            ->assertUnauthorized();
    }

    public function test_unknown_audit_log_returns_not_found(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs/'.Str::uuid())
            ->assertNotFound();
    }
}
