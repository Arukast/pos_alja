<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthLifecycleApiTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['Origin' => 'http://localhost:5173']);

        $this->branch = Branch::create(['name' => 'Branch One']);
    }

    public function test_login_success_updates_last_login_and_records_audit_with_request_metadata(): void
    {
        $user = $this->user('cashier', ['username' => 'login-success']);
        $this->assertNull($user->last_login_at);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
            ->withHeader('User-Agent', 'Lifecycle Agent/1.0')
            ->postJson('/api/v1/auth/login', [
                'username' => 'login-success',
                'password' => 'password',
                'remember' => true,
            ])
            ->assertOk();

        $fresh = $user->fresh();
        $this->assertNotNull($fresh);
        $this->assertNotNull($fresh->last_login_at);
        $this->assertTrue($fresh->last_login_at->greaterThanOrEqualTo(now()->subMinute()));

        $log = ActivityLog::query()->where('action', AuditLogger::LOGIN)->sole();

        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('login-success', $log->username);
        $this->assertSame('cashier', $log->role);
        $this->assertSame($this->branch->id, $log->branch_id);
        $this->assertSame(User::class, $log->model_type);
        $this->assertSame($user->id, $log->model_id);
        $this->assertSame('Masuk ke sistem: login-success', $log->description);
        $this->assertSame(['remember' => true], $log->payload);
        $this->assertSame('203.0.113.5', $log->ip_address);
        $this->assertSame('Lifecycle Agent/1.0', $log->user_agent);
        $this->assertNoSecrets($log, ['password']);
    }

    public function test_login_rejects_bad_password_and_records_invalid_credentials(): void
    {
        $user = $this->user('cashier', ['username' => 'bad-pass']);

        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'bad-pass',
            'password' => 'wrong-password',
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonValidationErrors('username')
            ->assertJsonPath('errors.username.0', trans('auth.failed'));

        $this->assertGuest();

        $log = ActivityLog::query()->where('action', AuditLogger::LOGIN_FAILED)->sole();

        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('bad-pass', $log->username);
        $this->assertSame('cashier', $log->role);
        $this->assertSame($this->branch->id, $log->branch_id);
        $this->assertSame(User::class, $log->model_type);
        $this->assertSame($user->id, $log->model_id);
        $this->assertSame('Gagal masuk ke sistem: bad-pass', $log->description);
        $this->assertSame([
            'attempted_username' => 'bad-pass',
            'reason' => 'invalid_credentials',
        ], $log->payload);
        $this->assertNoSecrets($log, ['wrong-password']);
    }

    public function test_login_rejects_unknown_username_and_records_invalid_credentials_without_actor(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'username' => 'missing-user',
            'password' => 'wrong-password',
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonValidationErrors('username')
            ->assertJsonPath('errors.username.0', trans('auth.failed'));

        $this->assertGuest();

        $log = ActivityLog::query()->where('action', AuditLogger::LOGIN_FAILED)->sole();

        $this->assertNull($log->user_id);
        $this->assertSame('system', $log->username);
        $this->assertSame('system', $log->role);
        $this->assertNull($log->branch_id);
        $this->assertNull($log->model_type);
        $this->assertNull($log->model_id);
        $this->assertSame('Gagal masuk ke sistem: missing-user', $log->description);
        $this->assertSame([
            'attempted_username' => 'missing-user',
            'reason' => 'invalid_credentials',
        ], $log->payload);
        $this->assertNoSecrets($log, ['wrong-password']);
    }

    public function test_login_rejects_inactive_user_and_records_inactive_account(): void
    {
        $user = $this->user('cashier', [
            'username' => 'inactive-user',
            'is_active' => false,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'inactive-user',
            'password' => 'password',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username')
            ->assertJsonPath('errors.username.0', trans('auth.failed'));

        $this->assertGuest();

        $log = ActivityLog::query()->where('action', AuditLogger::LOGIN_FAILED)->sole();

        $this->assertSame($user->id, $log->user_id);
        $this->assertSame($this->branch->id, $log->branch_id);
        $this->assertSame('Gagal masuk ke sistem: inactive-user', $log->description);
        $this->assertSame([
            'attempted_username' => 'inactive-user',
            'reason' => 'inactive_account',
        ], $log->payload);
        $this->assertNoSecrets($log, ['password']);
    }

    public function test_login_rejects_inactive_branch_and_records_inactive_branch(): void
    {
        $user = $this->user('cashier', ['username' => 'inactive-branch']);
        $this->branch->update(['is_active' => false]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'inactive-branch',
            'password' => 'password',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username')
            ->assertJsonPath('errors.username.0', trans('auth.failed'));

        $this->assertGuest();

        $log = ActivityLog::query()->where('action', AuditLogger::LOGIN_FAILED)->sole();

        $this->assertSame($user->id, $log->user_id);
        $this->assertSame($this->branch->id, $log->branch_id);
        $this->assertSame('Gagal masuk ke sistem: inactive-branch', $log->description);
        $this->assertSame([
            'attempted_username' => 'inactive-branch',
            'reason' => 'inactive_branch',
        ], $log->payload);
        $this->assertNoSecrets($log, ['password']);
    }

    public function test_login_rejects_trashed_branch_and_records_inactive_branch(): void
    {
        $branch = Branch::create(['name' => 'Trashed Branch']);
        $user = $this->user('cashier', [
            'username' => 'trashed-branch',
            'branch_id' => $branch->id,
        ]);
        $branch->delete();

        $this->postJson('/api/v1/auth/login', [
            'username' => 'trashed-branch',
            'password' => 'password',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.username.0', trans('auth.failed'));

        $log = ActivityLog::query()->where('action', AuditLogger::LOGIN_FAILED)->sole();

        $this->assertSame($user->id, $log->user_id);
        $this->assertSame($branch->id, $log->branch_id);
        $this->assertSame([
            'attempted_username' => 'trashed-branch',
            'reason' => 'inactive_branch',
        ], $log->payload);
        $this->assertNoSecrets($log, ['password']);
    }

    public function test_login_lockout_returns_429_and_records_rate_limited(): void
    {
        $this->user('cashier', ['username' => 'throttled']);
        RateLimiter::clear(Str::transliterate('throttled|127.0.0.1'));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'username' => 'throttled',
                'password' => 'wrong-password',
            ])->assertStatus(422);
        }

        $this->postJson('/api/v1/auth/login', [
            'username' => 'throttled',
            'password' => 'wrong-password',
        ])->assertStatus(429);

        $logs = ActivityLog::query()
            ->where('action', AuditLogger::LOGIN_FAILED)
            ->get();

        $this->assertCount(6, $logs);
        $this->assertSame(
            5,
            $logs->filter(fn (ActivityLog $log): bool => ($log->payload['reason'] ?? null) === 'invalid_credentials')->count()
        );

        $rateLimited = $logs->first(
            fn (ActivityLog $log): bool => ($log->payload['reason'] ?? null) === 'rate_limited'
        );

        $this->assertNotNull($rateLimited);
        $this->assertNull($rateLimited->user_id);
        $this->assertNull($rateLimited->branch_id);
        $this->assertSame('Gagal masuk ke sistem: throttled', $rateLimited->description);
        $this->assertSame([
            'attempted_username' => 'throttled',
            'reason' => 'rate_limited',
        ], $rateLimited->payload);
        $this->assertNoSecrets($rateLimited, ['wrong-password']);
    }

    public function test_remember_cookie_reauthentication_stores_session_version(): void
    {
        $user = $this->user('cashier', ['username' => 'remember-reauth']);

        $login = $this->postJson('/api/v1/auth/login', [
            'username' => 'remember-reauth',
            'password' => 'password',
            'remember' => true,
        ])->assertOk();

        $recallerName = Auth::guard('web')->getRecallerName();
        $cookie = $login->getCookie($recallerName);
        $this->assertNotNull($cookie);

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->withCredentials()
            ->withCookie($recallerName, (string) $cookie->getValue())
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $this->assertSame(1, (int) session('auth_session_version'));
    }

    public function test_logout_records_audit_and_clears_authentication(): void
    {
        $user = $this->user('cashier', ['username' => 'logout-user']);

        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.6'])
            ->withHeader('User-Agent', 'Logout Agent/1.0')
            ->postJson('/api/v1/auth/logout')
            ->assertNoContent();

        $this->assertGuest('web');

        $log = ActivityLog::query()->where('action', AuditLogger::LOGOUT)->sole();

        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('logout-user', $log->username);
        $this->assertSame('cashier', $log->role);
        $this->assertSame($this->branch->id, $log->branch_id);
        $this->assertSame(User::class, $log->model_type);
        $this->assertSame($user->id, $log->model_id);
        $this->assertSame('Keluar dari sistem: logout-user', $log->description);
        $this->assertSame([], $log->payload);
        $this->assertSame('203.0.113.6', $log->ip_address);
        $this->assertSame('Logout Agent/1.0', $log->user_agent);
        $this->assertNoSecrets($log, ['password']);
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

    /**
     * @param  list<string>  $secrets
     */
    private function assertNoSecrets(ActivityLog $log, array $secrets): void
    {
        $payload = $log->payload;

        $this->assertArrayNotHasKey('password', $payload);
        $this->assertArrayNotHasKey('current_password', $payload);
        $this->assertArrayNotHasKey('password_confirmation', $payload);

        $encoded = json_encode([
            'description' => $log->description,
            'payload' => $payload,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertIsString($encoded);

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
    }
}
