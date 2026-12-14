<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ForcedPasswordChangeApiTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['Origin' => 'http://localhost:5173']);

        $this->branch = Branch::create(['name' => 'Branch One']);
    }

    public function test_forced_password_user_can_use_allowed_auth_endpoints(): void
    {
        $user = $this->user('cashier', [
            'username' => 'forced-allowed',
            'must_change_password' => true,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'forced-allowed',
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true);

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.must_change_password', true);

        $this->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])
            ->assertNoContent();

        $this->postJson('/api/v1/auth/logout')
            ->assertNoContent();

        $this->assertGuest('web');
    }

    public function test_forced_password_change_clears_flag_increments_version_updates_session_and_audits(): void
    {
        $user = $this->user('cashier', [
            'username' => 'forced-change',
            'must_change_password' => true,
        ]);
        $oldHash = $user->password;

        $this->postJson('/api/v1/auth/login', [
            'username' => 'forced-change',
            'password' => 'password',
        ])->assertOk();

        $this->assertSame(1, (int) session('auth_session_version'));

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertNoContent();

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertTrue(Hash::check('new-password-123', $fresh->password));
        $this->assertNotSame($oldHash, $fresh->password);
        $this->assertFalse($fresh->must_change_password);
        $this->assertSame(2, $fresh->session_version);
        $this->assertSame(2, (int) session('auth_session_version'));

        $log = ActivityLog::query()->where('action', AuditLogger::PASSWORD_CHANGE)->sole();

        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('forced-change', $log->username);
        $this->assertSame('cashier', $log->role);
        $this->assertSame($this->branch->id, $log->branch_id);
        $this->assertSame(User::class, $log->model_type);
        $this->assertSame($user->id, $log->model_id);
        $this->assertSame('Mengubah kata sandi akun sendiri: forced-change', $log->description);
        $this->assertSame(['was_forced' => true], $log->payload);

        $encoded = json_encode([$log->description, $log->payload], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('new-password-123', $encoded);
        $this->assertStringNotContainsString($oldHash, $encoded);
        $this->assertArrayNotHasKey('password', $log->payload);

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.must_change_password', false);

        $this->getJson('/api/v1/products')->assertOk();
    }

    public function test_password_change_rotates_remember_token_and_invalidates_old_cookie(): void
    {
        $user = $this->user('cashier', ['username' => 'remember-password-change']);
        $oldToken = (string) $user->remember_token;

        $login = $this->postJson('/api/v1/auth/login', [
            'username' => 'remember-password-change',
            'password' => 'password',
            'remember' => true,
        ])->assertOk();

        $recallerName = 'remember_web_'.sha1(SessionGuard::class);
        $cookie = $login->getCookie($recallerName);
        $this->assertNotNull($cookie);

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertNoContent();

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(2, $fresh->session_version);
        $this->assertNotSame($oldToken, $fresh->remember_token);
        $this->assertNotNull($fresh->remember_token);

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->withCredentials()
            ->withCookie($recallerName, (string) $cookie->getValue())
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_password_change_rejects_new_password_same_as_current(): void
    {
        $user = $this->user('cashier', [
            'username' => 'same-password',
            'must_change_password' => true,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'same-password',
            'password' => 'password',
        ])->assertOk();

        $response = $this->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonValidationErrors('password')
            ->assertJsonPath(
                'errors.password.0',
                'Kata sandi baru tidak boleh sama dengan kata sandi saat ini.'
            );

        $this->assertCount(1, $response->json('errors.password'));

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertTrue(Hash::check('password', $fresh->password));
        $this->assertTrue($fresh->must_change_password);
        $this->assertSame(1, $fresh->session_version);
        $this->assertSame(
            0,
            ActivityLog::query()->where('action', AuditLogger::PASSWORD_CHANGE)->count()
        );
    }

    public function test_forced_password_user_is_blocked_from_business_endpoints_and_broadcasting(): void
    {
        $user = $this->user('owner', [
            'username' => 'forced-owner',
            'branch_id' => $this->branch->id,
            'must_change_password' => true,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'forced-owner',
            'password' => 'password',
        ])->assertOk();

        $endpoints = [
            ['get', '/api/v1/dashboard'],
            ['get', '/api/v1/products'],
            ['get', '/api/v1/branches'],
        ];

        foreach ($endpoints as [$method, $uri]) {
            $this->json($method, $uri)
                ->assertStatus(403)
                ->assertJsonPath('message', 'Anda harus mengganti kata sandi terlebih dahulu.')
                ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
        }

        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
            'broadcasting.connections.pusher.options.cluster' => 'mt1',
        ]);
        require base_path('routes/channels.php');

        $this->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-owners',
        ])
            ->assertForbidden()
            ->assertJsonPath('message', 'Anda harus mengganti kata sandi terlebih dahulu.')
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        $this->putJson('/api/v1/auth/password', [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertNoContent();

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertFalse($fresh->must_change_password);
        $this->assertSame(2, $fresh->session_version);

        $this->getJson('/api/v1/dashboard')->assertOk();
        $this->getJson('/api/v1/products')->assertOk();
        $this->getJson('/api/v1/branches')->assertOk();

        $this->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-owners',
        ])->assertOk();
    }

    public function test_stale_session_version_is_rejected_and_logged_out(): void
    {
        $user = $this->user('cashier', ['username' => 'stale-version']);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'stale-version',
            'password' => 'password',
        ])->assertOk();

        $this->assertSame(1, (int) session('auth_session_version'));

        $user->forceFill(['session_version' => 2])->save();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Sesi Anda telah berakhir. Silakan masuk kembali.');

        $this->assertGuest('web');
    }

    public function test_acting_as_without_auth_session_version_still_succeeds(): void
    {
        $user = $this->user('cashier');

        $this->actingAs($user)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);
    }

    public function test_manager_password_reset_invalidates_target_old_session_and_fresh_login_works(): void
    {
        $manager = $this->user('manager', ['username' => 'manager-reset'])->refresh();
        $target = $this->user('cashier', ['username' => 'target-reset']);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'target-reset',
            'password' => 'password',
        ])->assertOk();

        $this->assertSame(1, (int) session('auth_session_version'));

        $this->actingAs($manager)
            ->postJson("/api/v1/users/{$target->id}/reset-password", [
                'password' => 'reset-password-123',
                'password_confirmation' => 'reset-password-123',
            ])->assertOk();

        $freshTarget = $target->fresh();
        $this->assertNotNull($freshTarget);
        $this->assertTrue($freshTarget->must_change_password);
        $this->assertSame(2, $freshTarget->session_version);

        $this->actingAs($freshTarget)
            ->withSession(['auth_session_version' => 1])
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Sesi Anda telah berakhir. Silakan masuk kembali.');

        $this->assertGuest('web');
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->postJson('/api/v1/auth/login', [
            'username' => 'target-reset',
            'password' => 'reset-password-123',
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $target->id)
            ->assertJsonPath('user.must_change_password', true);

        $this->assertSame(2, (int) session('auth_session_version'));
    }

    public function test_password_change_deletes_other_database_sessions_and_keeps_current_session(): void
    {
        config(['session.driver' => 'database']);

        $user = $this->user('cashier', [
            'username' => 'db-session-user',
            'must_change_password' => true,
        ])->refresh();

        $this->withSession(['auth_session_version' => 1]);
        $currentSessionId = session()->getId();
        $otherSessionId = (string) Str::uuid();

        foreach ([$currentSessionId, $otherSessionId] as $sessionId) {
            DB::table('sessions')->insert([
                'id' => $sessionId,
                'user_id' => $user->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'test-agent',
                'payload' => base64_encode('test-session'),
                'last_activity' => now()->timestamp,
            ]);
        }

        $this->withCredentials()
            ->withCookie(config('session.cookie'), $currentSessionId)
            ->actingAs($user)
            ->putJson('/api/v1/auth/password', [
                'current_password' => 'password',
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ])
            ->assertNoContent();

        $this->assertDatabaseMissing('sessions', ['id' => $otherSessionId]);
        $this->assertDatabaseHas('sessions', ['id' => $currentSessionId]);
        $this->assertSame(2, $user->fresh()?->session_version);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function user(string $role, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => $role,
            'branch_id' => $this->branch->id,
        ], $overrides));
    }
}
