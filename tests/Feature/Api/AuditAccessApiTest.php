<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class AuditAccessApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $branchlessManager;

    private ActivityLog $ownLog;

    private ActivityLog $ownEmptyPayloadLog;

    private ActivityLog $foreignLog;

    private ActivityLog $globalLog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');
        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->branchlessManager = $this->user('manager', null);
        $cashier = $this->user('cashier', $this->branchOne);

        $this->ownLog = $this->createLog(
            $this->branchOne,
            $this->manager,
            'manager',
            'manager',
            'CREATE',
            'Created invoice',
            Invoice::class,
            ['invoice_number' => 'INV-1'],
            '2026-12-10 09:00:00',
        );

        $this->ownEmptyPayloadLog = $this->createLog(
            $this->branchOne,
            $cashier,
            'cashier',
            'cashier',
            'UPDATE',
            'Updated invoice',
            Invoice::class,
            [],
            '2026-12-10 10:00:00',
        );

        $this->foreignLog = $this->createLog(
            $this->branchTwo,
            $this->manager,
            'manager',
            'manager',
            'DELETE',
            'Deleted invoice',
            Invoice::class,
            ['before' => ['name' => 'INV-1']],
            '2026-12-10 11:00:00',
        );

        $this->globalLog = $this->createLog(
            null,
            $this->owner,
            'owner',
            'owner',
            'LOGIN',
            'Logged in',
            User::class,
            ['remember' => true],
            '2026-12-10 12:00:00',
        );
    }

    public function test_guest_cannot_read_audit_logs_and_export_placeholder(): void
    {
        $this->getJson('/api/v1/audit-logs')->assertUnauthorized();
        $this->getJson("/api/v1/audit-logs/{$this->ownLog->id}")->assertUnauthorized();
        $this->getJson('/api/v1/audit-logs/export')->assertUnauthorized();
    }

    public function test_non_privileged_roles_cannot_list_or_show_audit_logs(): void
    {
        foreach (['cashier', 'designer', 'production'] as $role) {
            $user = $this->user($role, $this->branchOne);

            $this->actingAs($user)
                ->getJson('/api/v1/audit-logs')
                ->assertForbidden();

            $this->actingAs($user)
                ->getJson("/api/v1/audit-logs/{$this->ownLog->id}")
                ->assertForbidden();
        }
    }

    public function test_branchless_manager_cannot_list_or_show_audit_logs(): void
    {
        $this->actingAs($this->branchlessManager)
            ->getJson('/api/v1/audit-logs')
            ->assertForbidden();

        $this->actingAs($this->branchlessManager)
            ->getJson("/api/v1/audit-logs/{$this->ownLog->id}")
            ->assertForbidden();
    }

    public function test_manager_lists_only_own_branch_logs(): void
    {
        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/audit-logs')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->ownLog->id, $this->ownEmptyPayloadLog->id],
            collect($response->json('data'))->pluck('id')->all(),
        );

        $this->actingAs($this->manager)
            ->getJson('/api/v1/audit-logs?search=owner')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/audit-logs?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_manager_cannot_request_all_branches_or_a_foreign_branch(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/audit-logs?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/audit-logs?branch_id='.$this->branchTwo->id)
            ->assertForbidden();
    }

    public function test_malformed_and_unknown_branch_filters_return_validation_errors(): void
    {
        foreach ([$this->manager, $this->owner] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/audit-logs?branch_id=not-a-uuid')
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');

            $this->actingAs($actor)
                ->getJson('/api/v1/audit-logs?branch_id='.Str::uuid())
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');
        }
    }

    public function test_manager_can_view_own_branch_audit_detail(): void
    {
        $this->actingAs($this->manager)
            ->getJson("/api/v1/audit-logs/{$this->ownLog->id}")
            ->assertOk()
            ->assertJsonPath('activity_log.id', $this->ownLog->id)
            ->assertJsonPath('activity_log.payload.invoice_number', 'INV-1')
            ->assertJsonPath('activity_log.ip_address', '203.0.113.10')
            ->assertJsonPath('activity_log.user_agent', 'Browser One');
    }

    public function test_manager_cannot_view_global_or_foreign_audit_detail(): void
    {
        $this->actingAs($this->manager)
            ->getJson("/api/v1/audit-logs/{$this->globalLog->id}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/audit-logs/{$this->foreignLog->id}")
            ->assertForbidden();
    }

    public function test_owner_can_list_all_logs_including_global_and_view_detail(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->assertEqualsCanonicalizing(
            [
                $this->ownLog->id,
                $this->ownEmptyPayloadLog->id,
                $this->foreignLog->id,
                $this->globalLog->id,
            ],
            collect($response->json('data'))->pluck('id')->all(),
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?branch_id=all')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/audit-logs/{$this->globalLog->id}")
            ->assertOk()
            ->assertJsonPath('activity_log.id', $this->globalLog->id)
            ->assertJsonPath('activity_log.payload.remember', true);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/audit-logs/{$this->foreignLog->id}")
            ->assertOk()
            ->assertJsonPath('activity_log.id', $this->foreignLog->id);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createLog(
        ?Branch $branch,
        User $actor,
        string $username,
        string $role,
        string $action,
        string $description,
        string $modelType,
        array $payload,
        string $createdAt,
    ): ActivityLog {
        return ActivityLog::forceCreate([
            'branch_id' => $branch?->id,
            'user_id' => $actor->id,
            'username' => $username,
            'role' => $role,
            'action' => $action,
            'description' => $description,
            'model_type' => $modelType,
            'model_id' => (string) Str::uuid(),
            'payload' => $payload,
            'ip_address' => '203.0.113.10',
            'user_agent' => 'Browser One',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
