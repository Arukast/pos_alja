<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class UserSecurityApiTest extends TestCase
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

    public function test_guest_gets_401_on_reset_password_and_revoke_sessions(): void
    {
        $target = $this->user('cashier', $this->branchOne);

        $this->postJson("/api/v1/users/{$target->id}/reset-password", [
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertUnauthorized();

        $this->postJson("/api/v1/users/{$target->id}/revoke-sessions")
            ->assertUnauthorized();

        $this->assertTrue(Hash::check('password', $target->fresh()?->password ?? ''));
        $this->assertSame(1, $target->fresh()?->session_version);
    }

    public function test_roles_without_user_management_permission_get_403(): void
    {
        $target = $this->user('cashier', $this->branchOne);

        $actors = [
            $this->user('cashier', $this->branchOne),
            $this->user('designer', $this->branchOne),
            $this->user('production', $this->branchOne),
            $this->user('manager', null),
        ];

        foreach ($actors as $actor) {
            $this->actingAs($actor)
                ->postJson("/api/v1/users/{$target->id}/reset-password", [
                    'password' => 'new-password-123',
                    'password_confirmation' => 'new-password-123',
                ])
                ->assertForbidden();

            $this->actingAs($actor)
                ->postJson("/api/v1/users/{$target->id}/revoke-sessions")
                ->assertForbidden();
        }

        $this->assertTrue(Hash::check('password', $target->fresh()?->password ?? ''));
        $this->assertSame(1, $target->fresh()?->session_version);
    }

    public function test_manager_cannot_reset_privileged_self_or_foreign_branch_users(): void
    {
        $manager = $this->user('manager', $this->branchOne);
        $owner = $this->user('owner', null);
        $peerManager = $this->user('manager', $this->branchOne);
        $foreignCashier = $this->user('cashier', $this->branchTwo);

        $targets = [$owner, $peerManager, $manager, $foreignCashier];

        foreach ($targets as $target) {
            $this->actingAs($manager)
                ->postJson("/api/v1/users/{$target->id}/reset-password", [
                    'password' => 'new-password-123',
                    'password_confirmation' => 'new-password-123',
                ])
                ->assertForbidden();
        }

        foreach ($targets as $target) {
            $fresh = $target->fresh();
            $this->assertTrue(Hash::check('password', $fresh?->password ?? ''));
            $this->assertSame(1, $fresh?->session_version);
            $this->assertFalse($fresh?->must_change_password);
        }

        $this->assertSame(
            0,
            ActivityLog::query()->where('action', AuditLogger::PASSWORD_RESET)->count()
        );
    }

    public function test_manager_cannot_revoke_privileged_self_or_foreign_branch_users(): void
    {
        $manager = $this->user('manager', $this->branchOne);
        $owner = $this->user('owner', null);
        $peerManager = $this->user('manager', $this->branchOne);
        $foreignCashier = $this->user('cashier', $this->branchTwo);

        $targets = [$owner, $peerManager, $manager, $foreignCashier];

        foreach ($targets as $target) {
            $this->actingAs($manager)
                ->postJson("/api/v1/users/{$target->id}/revoke-sessions")
                ->assertForbidden();
        }

        foreach ($targets as $target) {
            $this->assertSame(1, $target->fresh()?->session_version);
        }

        $this->assertSame(
            0,
            ActivityLog::query()->where('action', AuditLogger::SESSION_REVOKE)->count()
        );
    }

    public function test_owner_cannot_reset_or_revoke_own_account(): void
    {
        $owner = $this->user('owner', null);

        $this->actingAs($owner)
            ->postJson("/api/v1/users/{$owner->id}/reset-password", [
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'password' => 'Gunakan menu Profil untuk mengubah kata sandi Anda sendiri.',
            ]);

        $this->actingAs($owner)
            ->postJson("/api/v1/users/{$owner->id}/revoke-sessions")
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'user' => 'Gunakan tombol keluar untuk mengakhiri sesi Anda sendiri.',
            ]);

        $fresh = $owner->fresh();
        $this->assertTrue(Hash::check('password', $fresh?->password ?? ''));
        $this->assertFalse($fresh?->must_change_password);
        $this->assertSame(1, $fresh?->session_version);
        $this->assertSame(
            0,
            ActivityLog::query()
                ->whereIn('action', [AuditLogger::PASSWORD_RESET, AuditLogger::SESSION_REVOKE])
                ->count()
        );
    }

    public function test_reset_password_validates_new_password(): void
    {
        $owner = $this->user('owner', null);
        $target = $this->user('cashier', $this->branchOne);

        $this->actingAs($owner)
            ->postJson("/api/v1/users/{$target->id}/reset-password", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->actingAs($owner)
            ->postJson("/api/v1/users/{$target->id}/reset-password", [
                'password' => 'short',
                'password_confirmation' => 'short',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->actingAs($owner)
            ->postJson("/api/v1/users/{$target->id}/reset-password", [
                'password' => 'new-password-123',
                'password_confirmation' => 'different-password-123',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $fresh = $target->fresh();
        $this->assertTrue(Hash::check('password', $fresh?->password ?? ''));
        $this->assertFalse($fresh?->must_change_password);
        $this->assertSame(1, $fresh?->session_version);
        $this->assertSame(
            0,
            ActivityLog::query()->where('action', AuditLogger::PASSWORD_RESET)->count()
        );
    }

    public function test_owner_can_reset_password_for_any_non_self_user(): void
    {
        config(['session.driver' => 'database']);

        $owner = $this->user('owner', null);
        $otherOwner = $this->user('owner', null);
        $foreignCashier = $this->user('cashier', $this->branchTwo);
        $ownerSession = $this->createSessionFor($owner);

        foreach ([$otherOwner, $foreignCashier] as $target) {
            $target->refresh();
            $targetSession = $this->createSessionFor($target);
            $oldHash = $target->password;
            $previousVersion = $target->session_version;
            $newPassword = 'new-password-123';

            $response = $this->actingAs($owner)
                ->postJson("/api/v1/users/{$target->id}/reset-password", [
                    'password' => $newPassword,
                    'password_confirmation' => $newPassword,
                ])
                ->assertOk()
                ->assertJsonPath('message', 'Kata sandi pengguna berhasil direset.')
                ->assertJsonPath('user.id', $target->id)
                ->assertJsonPath('user.must_change_password', true);

            $userPayload = $response->json('user');
            $this->assertIsArray($userPayload);
            $this->assertArrayNotHasKey('password', $userPayload);

            $fresh = $target->fresh();
            $this->assertNotNull($fresh);
            $this->assertTrue(Hash::check($newPassword, $fresh->password));
            $this->assertTrue($fresh->must_change_password);
            $this->assertSame($previousVersion + 1, $fresh->session_version);
            $this->assertNoSecretsInData($response->json(), [$newPassword, $oldHash, $fresh->password]);

            $this->assertDatabaseMissing('sessions', ['id' => $targetSession]);
            $this->assertDatabaseHas('sessions', ['id' => $ownerSession]);

            $log = ActivityLog::query()
                ->where('action', AuditLogger::PASSWORD_RESET)
                ->where('model_id', $target->id)
                ->firstOrFail();

            $this->assertSame($target->branch_id, $log->branch_id);
            $this->assertSame(User::class, $log->model_type);
            $this->assertSame("Mereset kata sandi pengguna: {$target->username}", $log->description);
            $this->assertSame([
                'target_user_id' => $target->id,
                'must_change_password' => true,
            ], $log->payload);
            $this->assertNoSensitiveKeys($log->payload);
            $this->assertNoSecretsInData($log->payload, [$newPassword, $oldHash, $fresh->password]);
        }
    }

    public function test_manager_can_reset_own_branch_staff(): void
    {
        config(['session.driver' => 'database']);

        $manager = $this->user('manager', $this->branchOne);
        $staff = [
            $this->user('cashier', $this->branchOne),
            $this->user('designer', $this->branchOne),
            $this->user('production', $this->branchOne),
        ];

        foreach ($staff as $target) {
            $target->refresh();
            $targetSession = $this->createSessionFor($target);
            $previousVersion = $target->session_version;

            $this->actingAs($manager)
                ->postJson("/api/v1/users/{$target->id}/reset-password", [
                    'password' => 'new-password-123',
                    'password_confirmation' => 'new-password-123',
                ])
                ->assertOk()
                ->assertJsonPath('message', 'Kata sandi pengguna berhasil direset.')
                ->assertJsonPath('user.must_change_password', true);

            $fresh = $target->fresh();
            $this->assertNotNull($fresh);
            $this->assertTrue(Hash::check('new-password-123', $fresh->password));
            $this->assertTrue($fresh->must_change_password);
            $this->assertSame($previousVersion + 1, $fresh->session_version);
            $this->assertDatabaseMissing('sessions', ['id' => $targetSession]);

            $log = ActivityLog::query()
                ->where('action', AuditLogger::PASSWORD_RESET)
                ->where('model_id', $target->id)
                ->firstOrFail();

            $this->assertSame($this->branchOne->id, $log->branch_id);
            $this->assertSame($target->branch_id, $log->branch_id);
            $this->assertSame([
                'target_user_id' => $target->id,
                'must_change_password' => true,
            ], $log->payload);
        }
    }

    public function test_owner_can_revoke_sessions_for_any_user(): void
    {
        config(['session.driver' => 'database']);

        $owner = $this->user('owner', null);
        $target = $this->user('manager', $this->branchTwo);
        $target->refresh();
        $targetSession = $this->createSessionFor($target);
        $unrelatedSession = $this->createSessionFor($owner);
        $previousVersion = $target->session_version;

        $this->actingAs($owner)
            ->postJson("/api/v1/users/{$target->id}/revoke-sessions")
            ->assertOk()
            ->assertExactJson(['message' => 'Semua sesi pengguna telah diakhiri.']);

        $fresh = $target->fresh();
        $this->assertSame($previousVersion + 1, $fresh?->session_version);
        $this->assertDatabaseMissing('sessions', ['id' => $targetSession]);
        $this->assertDatabaseHas('sessions', ['id' => $unrelatedSession]);

        $log = ActivityLog::query()
            ->where('action', AuditLogger::SESSION_REVOKE)
            ->where('model_id', $target->id)
            ->firstOrFail();

        $this->assertSame($target->branch_id, $log->branch_id);
        $this->assertSame(User::class, $log->model_type);
        $this->assertSame(
            "Mengeluarkan paksa semua sesi pengguna: {$target->username}",
            $log->description
        );
        $this->assertSame(['target_user_id' => $target->id], $log->payload);
    }

    public function test_manager_can_revoke_own_branch_staff_sessions(): void
    {
        config(['session.driver' => 'database']);

        $manager = $this->user('manager', $this->branchOne);
        $target = $this->user('cashier', $this->branchOne);
        $targetSession = $this->createSessionFor($target);

        $this->actingAs($manager)
            ->postJson("/api/v1/users/{$target->id}/revoke-sessions")
            ->assertOk()
            ->assertExactJson(['message' => 'Semua sesi pengguna telah diakhiri.']);

        $fresh = $target->fresh();
        $this->assertSame(2, $fresh?->session_version);
        $this->assertDatabaseMissing('sessions', ['id' => $targetSession]);

        $log = ActivityLog::query()
            ->where('action', AuditLogger::SESSION_REVOKE)
            ->where('model_id', $target->id)
            ->firstOrFail();

        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(['target_user_id' => $target->id], $log->payload);
    }

    public function test_update_user_with_password_increments_version_revokes_sessions_and_audits_without_password(): void
    {
        config(['session.driver' => 'database']);

        $owner = $this->user('owner', null);
        $target = $this->user('cashier', $this->branchOne);
        $oldHash = $target->password;
        $targetSession = $this->createSessionFor($target);
        $ownerSession = $this->createSessionFor($owner);
        $newPassword = 'updated-password-123';

        $response = $this->actingAs($owner)
            ->putJson("/api/v1/users/{$target->id}", [
                'name' => $target->name,
                'username' => $target->username,
                'email' => $target->email,
                'role' => 'cashier',
                'branch_id' => $this->branchOne->id,
                'password' => $newPassword,
                'password_confirmation' => $newPassword,
            ])
            ->assertOk()
            ->assertJsonPath('user.id', $target->id);

        $fresh = $target->fresh();
        $this->assertNotNull($fresh);
        $this->assertTrue(Hash::check($newPassword, $fresh->password));
        $this->assertSame(2, $fresh->session_version);
        $this->assertDatabaseMissing('sessions', ['id' => $targetSession]);
        $this->assertDatabaseHas('sessions', ['id' => $ownerSession]);

        $userPayload = $response->json('user');
        $this->assertIsArray($userPayload);
        $this->assertArrayNotHasKey('password', $userPayload);
        $this->assertNoSecretsInData($response->json(), [$newPassword, $oldHash, $fresh->password]);

        $log = ActivityLog::query()
            ->where('action', AuditLogger::UPDATE)
            ->where('model_id', $target->id)
            ->firstOrFail();

        $this->assertSame($target->branch_id, $log->branch_id);
        $this->assertTrue($log->payload['password_changed'] ?? false);
        $this->assertNoSensitiveKeys($log->payload);
        $this->assertNoSecretsInData($log->payload, [$newPassword, $oldHash, $fresh->password]);
    }

    public function test_user_resource_exposes_must_change_password_and_iso_last_login_at(): void
    {
        $owner = $this->user('owner', null);
        $target = $this->user('cashier', $this->branchOne);
        $target->forceFill(['last_login_at' => null])->save();

        $this->actingAs($owner)
            ->getJson("/api/v1/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('user.must_change_password', false)
            ->assertJsonPath('user.last_login_at', null);

        $loginAt = now()->startOfSecond();
        $target->forceFill([
            'must_change_password' => true,
            'last_login_at' => $loginAt,
        ])->save();

        $expectedIso = $target->fresh()?->last_login_at?->toIso8601String();
        $this->assertIsString($expectedIso);
        $this->assertStringContainsString('T', $expectedIso);

        $this->actingAs($owner)
            ->getJson("/api/v1/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true)
            ->assertJsonPath('user.last_login_at', $expectedIso);
    }

    public function test_sessions_are_not_deleted_when_session_driver_is_not_database(): void
    {
        config(['session.driver' => 'array']);

        $owner = $this->user('owner', null);
        $target = $this->user('cashier', $this->branchOne);
        $targetSession = $this->createSessionFor($target);

        $this->actingAs($owner)
            ->postJson("/api/v1/users/{$target->id}/revoke-sessions")
            ->assertOk();

        $this->assertSame(2, $target->fresh()?->session_version);
        $this->assertDatabaseHas('sessions', ['id' => $targetSession]);
    }

    private function createSessionFor(User $user): string
    {
        $id = (string) Str::uuid();

        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test-agent',
            'payload' => base64_encode('test-session'),
            'last_activity' => now()->timestamp,
        ]);

        return $id;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function assertNoSensitiveKeys(array $data): void
    {
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains(
                    $key,
                    ['password', 'password_confirmation'],
                    "Payload contains sensitive key {$key}"
                );
            }

            if (is_array($value)) {
                $this->assertNoSensitiveKeys($value);
            }
        }
    }

    /**
     * @param  list<string>  $secrets
     */
    private function assertNoSecretsInData(mixed $data, array $secrets): void
    {
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertIsString($encoded);

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
    }
}
