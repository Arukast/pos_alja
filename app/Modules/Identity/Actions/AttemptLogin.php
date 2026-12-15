<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AttemptLogin
{
    private const DUMMY_HASH = '$2y$12$ne./1kPCkI1WLo44tzQ4u.rvJ9DI4ALuVDHFF3Fd3zlicMT0jBvdi';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{username: string, password: string, remember?: bool}  $credentials
     */
    public function execute(array $credentials): User
    {
        $username = $credentials['username'];

        $this->ensureIsNotRateLimited($username);

        $user = User::query()
            ->where('username', $username)
            ->first();

        if ($user === null) {
            // Equalize bcrypt work so a missing username does not answer faster.
            Hash::check($credentials['password'], self::DUMMY_HASH);
            $this->fail(null, $username, 'invalid_credentials');
        }

        if (! Hash::check($credentials['password'], $user->password)) {
            $this->fail($user, $username, 'invalid_credentials');
        }

        if (! $user->is_active) {
            $this->fail($user, $username, 'inactive_account');
        }

        if ($user->role !== 'owner' && $user->branch_id !== null) {
            $branch = $user->branch()->first();

            if ($branch === null || ! $branch->is_active) {
                $this->fail($user, $username, 'inactive_branch');
            }
        }

        RateLimiter::clear($this->throttleKey($username));

        $remember = (bool) ($credentials['remember'] ?? false);

        $user->forceFill(['last_login_at' => now()])->save();

        $this->audit->record(
            $user,
            AuditLogger::LOGIN,
            "Masuk ke sistem: {$user->username}",
            $user,
            ['remember' => $remember],
            branchId: $user->branch_id,
        );

        Auth::login($user, $remember);

        return $user;
    }

    private function fail(?User $user, string $username, string $reason): never
    {
        RateLimiter::hit($this->throttleKey($username));

        $this->audit->record(
            $user,
            AuditLogger::LOGIN_FAILED,
            "Gagal masuk ke sistem: {$username}",
            $user,
            [
                'attempted_username' => $username,
                'reason' => $reason,
            ],
            branchId: $user?->branch_id,
        );

        throw ValidationException::withMessages([
            'username' => trans('auth.failed'),
        ]);
    }

    private function ensureIsNotRateLimited(string $username): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey($username), 5)) {
            return;
        }

        $this->audit->record(
            null,
            AuditLogger::LOGIN_FAILED,
            "Gagal masuk ke sistem: {$username}",
            null,
            [
                'attempted_username' => $username,
                'reason' => 'rate_limited',
            ],
            branchId: null,
        );

        event(new Lockout(request()));

        $seconds = RateLimiter::availableIn($this->throttleKey($username));

        abort(429, trans('auth.throttle', [
            'seconds' => $seconds,
            'minutes' => ceil($seconds / 60),
        ]));
    }

    private function throttleKey(string $username): string
    {
        return Str::transliterate(Str::lower($username).'|'.request()->ip());
    }
}
