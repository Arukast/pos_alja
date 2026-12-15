<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class UserApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');
    }

    public function test_owner_can_list_all_users(): void
    {
        $owner = $this->user('owner', null);
        $cashier = $this->user('cashier', $this->branchOne);
        $otherManager = $this->user('manager', $this->branchTwo);
        $otherOwner = $this->user('owner', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta'])
            ->assertJsonFragment(['id' => $cashier->id])
            ->assertJsonFragment(['id' => $otherManager->id])
            ->assertJsonFragment(['id' => $otherOwner->id]);
    }

    public function test_manager_sees_only_branch_staff_even_when_sorting(): void
    {
        $manager = $this->user('manager', $this->branchOne);
        $cashier = $this->user('cashier', $this->branchOne);
        $designer = $this->user('designer', $this->branchOne);
        $production = $this->user('production', $this->branchOne);
        $otherBranchCashier = $this->user('cashier', $this->branchTwo);
        $otherManager = $this->user('manager', $this->branchOne);
        $owner = $this->user('owner', null);

        $response = $this->actingAs($manager)
            ->getJson('/api/v1/users?sort=created_at&direction=desc')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing(
            [$cashier->id, $designer->id, $production->id],
            $ids
        );
        $this->assertNotContains($otherBranchCashier->id, $ids);
        $this->assertNotContains($otherManager->id, $ids);
        $this->assertNotContains($owner->id, $ids);
    }

    public function test_manager_can_view_own_branch_staff(): void
    {
        $manager = $this->user('manager', $this->branchOne);
        $cashier = $this->user('cashier', $this->branchOne);

        $this->actingAs($manager)
            ->getJson("/api/v1/users/{$cashier->id}")
            ->assertOk()
            ->assertJsonPath('user.id', $cashier->id)
            ->assertJsonPath('user.branch.id', $this->branchOne->id);
    }

    public function test_manager_cannot_view_other_branch_or_privileged_users(): void
    {
        $manager = $this->user('manager', $this->branchOne);
        $otherBranchCashier = $this->user('cashier', $this->branchTwo);
        $owner = $this->user('owner', null);
        $peerManager = $this->user('manager', $this->branchOne);

        $this->actingAs($manager)
            ->getJson("/api/v1/users/{$otherBranchCashier->id}")
            ->assertForbidden();

        $this->actingAs($manager)
            ->getJson("/api/v1/users/{$owner->id}")
            ->assertForbidden();

        $this->actingAs($manager)
            ->getJson("/api/v1/users/{$peerManager->id}")
            ->assertForbidden();
    }

    public function test_branchless_manager_cannot_list_or_create_users(): void
    {
        $manager = $this->user('manager', null);

        $this->actingAs($manager)->getJson('/api/v1/users')->assertForbidden();

        $this->actingAs($manager)
            ->postJson('/api/v1/users', [
                'name' => 'Branchless Staff',
                'username' => 'branchless.staff',
                'email' => 'branchless.staff@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'cashier',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['username' => 'branchless.staff']);
    }

    public function test_cashier_cannot_list_or_view_users(): void
    {
        $cashier = $this->user('cashier', $this->branchOne);
        $peer = $this->user('designer', $this->branchOne);

        $this->actingAs($cashier)->getJson('/api/v1/users')->assertForbidden();
        $this->actingAs($cashier)->getJson("/api/v1/users/{$peer->id}")->assertForbidden();
    }

    public function test_user_search_matches_name_or_username(): void
    {
        $owner = $this->user('owner', null, ['name' => 'Search Owner']);
        $target = $this->user('cashier', $this->branchOne, [
            'name' => 'Ayu Lestari',
            'username' => 'ayu.cashier',
        ]);
        $this->user('designer', $this->branchOne, ['name' => 'Bima']);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=Ayu')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=ayu.cashier')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id);
    }

    public function test_user_search_is_case_insensitive(): void
    {
        $owner = $this->user('owner', null);
        $alice = $this->user('cashier', $this->branchOne, [
            'name' => 'Alice',
            'username' => 'alice',
        ]);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=ALICE')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $alice->id);
    }

    public function test_user_search_matches_email_and_phone(): void
    {
        $owner = $this->user('owner', null);
        $target = $this->user('cashier', $this->branchOne, [
            'name' => 'Email Phone Target',
            'username' => 'email.phone.target',
            'email' => 'email.phone@example.com',
            'phone' => '081234509876',
        ]);
        $this->user('designer', $this->branchOne, ['phone' => '089999999999']);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=EMAIL.PHONE@EXAMPLE.COM')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=2345098')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id);
    }

    public function test_user_list_exposes_password_change_state_and_last_login_without_sensitive_fields(): void
    {
        $owner = $this->user('owner', null);
        $target = $this->user('cashier', $this->branchOne, [
            'username' => 'resource.target',
            'must_change_password' => true,
            'last_login_at' => '2026-12-13 11:22:33',
        ]);

        $response = $this->actingAs($owner)
            ->getJson('/api/v1/users?search=resource.target')
            ->assertOk()
            ->assertJsonPath('data.0.id', $target->id)
            ->assertJsonPath('data.0.must_change_password', true);

        $this->assertNotNull($response->json('data.0.last_login_at'));

        $item = $response->json('data.0');
        $this->assertIsArray($item);

        foreach ([
            'password',
            'password_hash',
            'remember_token',
            'session_version',
            'token',
            'access_token',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $item);
        }
    }

    public function test_include_deleted_users_are_returned_only_on_request(): void
    {
        $owner = $this->user('owner', null);
        $deactivated = $this->user('cashier', $this->branchOne);
        $deactivated->delete();

        $this->actingAs($owner)
            ->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonMissing(['id' => $deactivated->id]);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?include_deleted=1')
            ->assertOk()
            ->assertJsonFragment(['id' => $deactivated->id]);
    }

    public function test_users_are_paginated_at_twenty_per_page(): void
    {
        $owner = $this->user('owner', null);

        for ($index = 1; $index <= 21; $index++) {
            $this->user('cashier', $this->branchOne, ['name' => "Cashier {$index}"]);
        }

        $this->actingAs($owner)
            ->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 22)
            ->assertJsonCount(20, 'data');
    }

    public function test_list_rejects_unknown_sort_column(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_list_rejects_invalid_direction(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?sort=name&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_list_sorts_by_allowed_column_in_both_directions(): void
    {
        $owner = $this->user('owner', null);
        $this->user('cashier', $this->branchOne, ['name' => 'Aaa Sortable Cashier']);
        $this->user('cashier', $this->branchOne, ['name' => 'Zzz Sortable Cashier']);

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=Sortable&sort=name')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Aaa Sortable Cashier');

        $this->actingAs($owner)
            ->getJson('/api/v1/users?search=Sortable&sort=name&direction=desc')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Zzz Sortable Cashier');
    }

    public function test_owner_can_create_update_and_delete_users(): void
    {
        $owner = $this->user('owner', null);

        $created = $this->actingAs($owner)
            ->postJson('/api/v1/users', [
                'name' => 'New Cashier',
                'username' => 'new.cashier',
                'email' => 'new.cashier@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'cashier',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertCreated()
            ->assertJsonPath('user.username', 'new.cashier')
            ->assertJsonPath('user.is_active', true);

        $userId = $created->json('user.id');

        $this->actingAs($owner)
            ->putJson("/api/v1/users/{$userId}", [
                'name' => 'Updated Cashier',
                'username' => 'new.cashier',
                'email' => 'new.cashier@example.com',
                'role' => 'cashier',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Updated Cashier');

        $this->actingAs($owner)
            ->deleteJson("/api/v1/users/{$userId}")
            ->assertNoContent();

        $this->assertSoftDeleted('users', ['id' => $userId]);

        $this->actingAs($owner)
            ->postJson("/api/v1/users/{$userId}/restore")
            ->assertOk()
            ->assertJsonPath('user.deleted_at', null);
    }

    public function test_user_resource_exposes_active_flag_and_ignores_client_is_active_on_update(): void
    {
        $owner = $this->user('owner', null);
        $inactive = $this->user('cashier', $this->branchOne, ['is_active' => false]);

        $this->actingAs($owner)->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonFragment(['id' => $inactive->id, 'is_active' => false]);

        $this->actingAs($owner)->putJson("/api/v1/users/{$inactive->id}", [
            'name' => 'Still Inactive',
            'username' => $inactive->username,
            'email' => $inactive->email,
            'role' => 'cashier',
            'branch_id' => $this->branchOne->id,
            'is_active' => true,
        ])->assertOk()->assertJsonPath('user.is_active', false);
    }

    public function test_restore_sets_user_active(): void
    {
        $owner = $this->user('owner', null);
        $removed = $this->user('cashier', $this->branchOne, ['is_active' => false]);
        $removed->delete();

        $this->actingAs($owner)->postJson("/api/v1/users/{$removed->id}/restore")
            ->assertOk()
            ->assertJsonPath('user.is_active', true);
    }

    public function test_user_branch_assignment_requires_an_active_branch(): void
    {
        $owner = $this->user('owner', null);
        $inactive = $this->branch('Inactive');
        $inactive->update(['is_active' => false]);
        $otherInactive = $this->branch('Other Inactive');
        $otherInactive->update(['is_active' => false]);

        $this->actingAs($owner)->postJson('/api/v1/users', [
            'name' => 'Inactive Branch User',
            'username' => 'inactive.branch',
            'email' => 'inactive.branch@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'cashier',
            'branch_id' => $inactive->id,
        ])->assertStatus(422)->assertJsonValidationErrors('branch_id');

        $cashier = $this->user('cashier', $this->branchOne);

        $this->actingAs($owner)->putJson("/api/v1/users/{$cashier->id}", [
            'name' => $cashier->name,
            'username' => $cashier->username,
            'email' => $cashier->email,
            'role' => 'cashier',
            'branch_id' => $otherInactive->id,
        ])->assertStatus(422)->assertJsonValidationErrors('branch_id');

        $trashed = $this->branch('Trashed');
        $trashed->delete();

        $this->actingAs($owner)->putJson("/api/v1/users/{$cashier->id}", [
            'name' => $cashier->name,
            'username' => $cashier->username,
            'email' => $cashier->email,
            'role' => 'cashier',
            'branch_id' => $trashed->id,
        ])->assertStatus(422)->assertJsonValidationErrors('branch_id');

        $this->actingAs($owner)->postJson('/api/v1/users', [
            'name' => 'Trashed Branch User',
            'username' => 'trashed.branch',
            'email' => 'trashed.branch@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'cashier',
            'branch_id' => $trashed->id,
        ])->assertStatus(422)->assertJsonValidationErrors('branch_id');

        $onInactive = $this->user('cashier', $inactive);

        $this->actingAs($owner)->putJson("/api/v1/users/{$onInactive->id}", [
            'name' => 'Edited On Inactive',
            'username' => $onInactive->username,
            'email' => $onInactive->email,
            'role' => 'cashier',
            'branch_id' => $inactive->id,
        ])->assertOk()->assertJsonPath('user.branch.id', $inactive->id);
    }

    public function test_manager_can_create_branch_staff_but_not_privileged_or_cross_branch_users(): void
    {
        $manager = $this->user('manager', $this->branchOne);

        $this->actingAs($manager)
            ->postJson('/api/v1/users', [
                'name' => 'Branch Cashier',
                'username' => 'branch.cashier',
                'email' => 'branch.cashier@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'cashier',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertCreated();

        $this->actingAs($manager)
            ->postJson('/api/v1/users', [
                'name' => 'Sneaky Owner',
                'username' => 'sneaky.owner',
                'email' => 'sneaky.owner@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'owner',
                'branch_id' => null,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->actingAs($manager)
            ->postJson('/api/v1/users', [
                'name' => 'Other Branch',
                'username' => 'other.branch',
                'email' => 'other.branch@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'cashier',
                'branch_id' => $this->branchTwo->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_manager_cannot_update_or_delete_other_branch_users(): void
    {
        $manager = $this->user('manager', $this->branchOne);
        $otherCashier = $this->user('cashier', $this->branchTwo);

        $this->actingAs($manager)
            ->putJson("/api/v1/users/{$otherCashier->id}", [
                'name' => 'Nope',
                'username' => $otherCashier->username,
                'email' => $otherCashier->email,
                'role' => 'cashier',
                'branch_id' => $this->branchTwo->id,
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->deleteJson("/api/v1/users/{$otherCashier->id}")
            ->assertForbidden();
    }

    public function test_manager_cannot_delete_or_restore_own_branch_staff(): void
    {
        $manager = $this->user('manager', $this->branchOne);
        $cashier = $this->user('cashier', $this->branchOne);

        $this->actingAs($manager)
            ->deleteJson("/api/v1/users/{$cashier->id}")
            ->assertForbidden();

        $this->assertNotSoftDeleted('users', ['id' => $cashier->id]);

        $cashier->delete();

        $this->actingAs($manager)
            ->postJson("/api/v1/users/{$cashier->id}/restore")
            ->assertForbidden();

        $this->assertSoftDeleted('users', ['id' => $cashier->id]);
    }

    public function test_guest_cannot_delete_user(): void
    {
        $cashier = $this->user('cashier', $this->branchOne);

        $this->deleteJson("/api/v1/users/{$cashier->id}")->assertUnauthorized();

        $this->assertNotSoftDeleted('users', ['id' => $cashier->id]);
    }

    public function test_guest_cannot_restore_user(): void
    {
        $cashier = $this->user('cashier', $this->branchOne);
        $cashier->delete();

        $this->postJson("/api/v1/users/{$cashier->id}/restore")->assertUnauthorized();

        $this->assertSoftDeleted('users', ['id' => $cashier->id]);
    }

    public function test_audit_payload_does_not_include_passwords(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)->postJson('/api/v1/users', [
            'name' => 'Audited User',
            'username' => 'audited.user',
            'email' => 'audited.user@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'cashier',
            'branch_id' => $this->branchOne->id,
        ])->assertCreated();

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->latest()
            ->firstOrFail();

        $this->assertArrayNotHasKey('password', $log->payload ?? []);
    }

    public function test_owner_cannot_delete_own_account(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->deleteJson("/api/v1/users/{$owner->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'user' => 'Anda tidak dapat menghapus akun Anda sendiri dari Manajemen Pengguna. Gunakan menu Profil.',
            ]);

        $this->assertNotSoftDeleted('users', ['id' => $owner->id]);
    }

    public function test_owner_promoted_from_manager_loses_branch(): void
    {
        $owner = $this->user('owner', null);
        $manager = $this->user('manager', $this->branchOne);

        $this->actingAs($owner)
            ->putJson("/api/v1/users/{$manager->id}", [
                'name' => $manager->name,
                'username' => $manager->username,
                'email' => $manager->email,
                'role' => 'owner',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertOk()
            ->assertJsonPath('user.role', 'owner')
            ->assertJsonPath('user.branch', null);

        $this->assertNull($manager->fresh()?->branch_id);
    }

    public function test_mixed_case_email_is_lowercased(): void
    {
        $owner = $this->user('owner', null);

        $created = $this->actingAs($owner)
            ->postJson('/api/v1/users', [
                'name' => 'Mixed Case User',
                'username' => 'mixed.case',
                'email' => '  Mixed.Case@Example.COM  ',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'cashier',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertCreated()
            ->assertJsonPath('user.email', 'mixed.case@example.com');

        $userId = $created->json('user.id');

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'email' => 'mixed.case@example.com',
        ]);

        $this->actingAs($owner)
            ->putJson("/api/v1/users/{$userId}", [
                'name' => 'Mixed Case User',
                'username' => 'mixed.case',
                'email' => '  UPPER.Updated@Example.COM ',
                'role' => 'cashier',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertOk()
            ->assertJsonPath('user.email', 'upper.updated@example.com');

        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'email' => 'upper.updated@example.com',
        ]);
    }

    public function test_manager_include_deleted_is_ignored(): void
    {
        $manager = $this->user('manager', $this->branchOne);
        $active = $this->user('cashier', $this->branchOne);
        $deleted = $this->user('cashier', $this->branchOne);
        $deleted->delete();

        $this->actingAs($manager)
            ->getJson('/api/v1/users?include_deleted=1')
            ->assertOk()
            ->assertJsonFragment(['id' => $active->id])
            ->assertJsonMissing(['id' => $deleted->id]);
    }

    private function user(string $role, ?Branch $branch, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'branch_id' => $branch?->id,
        ], $overrides));
    }
}
