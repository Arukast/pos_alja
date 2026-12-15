<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class AuditFilterApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $managerOne;

    private User $cashierOne;

    private User $designerTwo;

    private ActivityLog $logA;

    private ActivityLog $logB;

    private ActivityLog $logC;

    private ActivityLog $logD;

    private ActivityLog $globalLog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');
        $this->owner = $this->user('owner', null);
        $this->managerOne = $this->user('manager', $this->branchOne);
        $this->cashierOne = $this->user('cashier', $this->branchOne);
        $this->designerTwo = $this->user('designer', $this->branchTwo);

        $this->logA = $this->createLog([
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->managerOne->id,
            'username' => 'alice',
            'role' => 'manager',
            'action' => 'CREATE',
            'description' => 'Created invoice',
            'model_type' => Invoice::class,
            'payload' => ['invoice_number' => 'INV-1'],
            'ip_address' => '203.0.113.1',
            'user_agent' => 'Agent A',
            'created_at' => '2026-12-10 09:00:00',
        ]);

        $this->logB = $this->createLog([
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->cashierOne->id,
            'username' => 'bob',
            'role' => 'cashier',
            'action' => 'UPDATE',
            'description' => 'Registered payment',
            'model_type' => Payment::class,
            'payload' => [],
            'ip_address' => '203.0.113.2',
            'user_agent' => 'Agent B',
            'created_at' => '2026-12-11 15:30:00',
        ]);

        $this->logC = $this->createLog([
            'branch_id' => $this->branchTwo->id,
            'user_id' => $this->designerTwo->id,
            'username' => 'carol',
            'role' => 'designer',
            'action' => 'DELETE',
            'description' => 'Deleted order',
            'model_type' => Product::class,
            'payload' => ['before' => ['name' => 'X']],
            'ip_address' => '203.0.113.3',
            'user_agent' => 'Agent C',
            'created_at' => '2026-12-12 23:59:59',
        ]);

        $this->logD = $this->createLog([
            'branch_id' => $this->branchTwo->id,
            'user_id' => $this->designerTwo->id,
            'username' => 'carol',
            'role' => 'designer',
            'action' => 'EXPORT',
            'description' => 'Exported audit',
            'model_type' => Invoice::class,
            'payload' => ['rows' => 2],
            'ip_address' => '203.0.113.4',
            'user_agent' => 'Agent D',
            'created_at' => '2026-12-13 00:00:00',
        ]);

        $this->globalLog = $this->createLog([
            'branch_id' => null,
            'user_id' => $this->owner->id,
            'username' => 'owner',
            'role' => 'owner',
            'action' => 'LOGIN',
            'description' => 'Owner logged in',
            'model_type' => User::class,
            'payload' => ['remember' => true],
            'ip_address' => '203.0.113.5',
            'user_agent' => 'Agent E',
            'created_at' => '2026-12-14 12:00:00',
        ]);
    }

    public function test_from_and_to_filters_use_inclusive_full_days(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?from=2026-12-11&to=2026-12-12')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->logB->id, $this->logC->id],
            collect($response->json('data'))->pluck('id')->all(),
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?from=2026-12-12&to=2026-12-12')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logC->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?from=2026-12-13&to=2026-12-13')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logD->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?from=2026-12-14&to=2026-12-14')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->globalLog->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?from=2026-12-13')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?to=2026-12-11')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_to_before_from_returns_validation_error(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?from=2026-12-12&to=2026-12-11')
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');
    }

    public function test_action_role_and_user_filters(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?action=UPDATE')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logB->id);

        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?role=designer')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->logC->id, $this->logD->id],
            collect($response->json('data'))->pluck('id')->all(),
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?user_id='.$this->cashierOne->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logB->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?action=DELETE&role=designer&user_id='.$this->designerTwo->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logC->id);
    }

    public function test_model_type_matches_short_name_and_fqcn(): void
    {
        $short = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?model_type=Invoice')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->logA->id, $this->logD->id],
            collect($short->json('data'))->pluck('id')->all(),
        );

        $fqcn = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?model_type='.urlencode(Invoice::class))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->logA->id, $this->logD->id],
            collect($fqcn->json('data'))->pluck('id')->all(),
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?model_type=Payment')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logB->id);
    }

    public function test_search_is_case_insensitive_across_fields(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?search=REGISTERED')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logB->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?search=ALICE')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logA->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?search=EXPORT')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->logD->id);
    }

    public function test_owner_branch_filter_accepts_uuid_and_all(): void
    {
        $branchOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->logA->id, $this->logB->id],
            collect($branchOne->json('data'))->pluck('id')->all(),
        );

        $branchTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$this->logC->id, $this->logD->id],
            collect($branchTwo->json('data'))->pluck('id')->all(),
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?branch_id=all')
            ->assertOk()
            ->assertJsonCount(5, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs')
            ->assertOk()
            ->assertJsonCount(5, 'data');
    }

    public function test_per_page_defaults_to_twenty_and_honors_bounds(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 5);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 5);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?per_page=100')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.per_page', 100);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?per_page=abc')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_invalid_filters_return_validation_errors(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?role=superadmin')
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?user_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?from=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors('from');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?to=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?search='.str_repeat('a', 256))
            ->assertStatus(422)
            ->assertJsonValidationErrors('search');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?action='.str_repeat('A', 65))
            ->assertStatus(422)
            ->assertJsonValidationErrors('action');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs?model_type='.str_repeat('a', 121))
            ->assertStatus(422)
            ->assertJsonValidationErrors('model_type');
    }

    public function test_list_omits_payload_and_includes_metadata(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs')
            ->assertOk();

        $items = collect($response->json('data'))->keyBy('id');

        foreach ($items as $item) {
            $this->assertArrayNotHasKey('payload', $item);
            $this->assertArrayNotHasKey('user_agent', $item);
            $this->assertArrayHasKey('ip_address', $item);
            $this->assertArrayHasKey('has_payload', $item);
            $this->assertIsBool($item['has_payload']);
        }

        $this->assertTrue($items[$this->logA->id]['has_payload']);
        $this->assertSame('203.0.113.1', $items[$this->logA->id]['ip_address']);
        $this->assertFalse($items[$this->logB->id]['has_payload']);
        $this->assertSame('203.0.113.2', $items[$this->logB->id]['ip_address']);
    }

    public function test_detail_includes_payload_and_request_metadata(): void
    {
        $this->actingAs($this->owner)
            ->getJson("/api/v1/audit-logs/{$this->logA->id}")
            ->assertOk()
            ->assertJsonPath('activity_log.payload.invoice_number', 'INV-1')
            ->assertJsonPath('activity_log.has_payload', true)
            ->assertJsonPath('activity_log.ip_address', '203.0.113.1')
            ->assertJsonPath('activity_log.user_agent', 'Agent A');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/audit-logs/{$this->logB->id}")
            ->assertOk()
            ->assertJsonPath('activity_log.payload', [])
            ->assertJsonPath('activity_log.has_payload', false)
            ->assertJsonPath('activity_log.ip_address', '203.0.113.2')
            ->assertJsonPath('activity_log.user_agent', 'Agent B');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createLog(array $attributes): ActivityLog
    {
        $createdAt = (string) $attributes['created_at'];

        return ActivityLog::forceCreate(array_merge([
            'model_id' => (string) Str::uuid(),
            'updated_at' => $createdAt,
        ], $attributes));
    }
}
