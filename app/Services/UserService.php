<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly LastActiveOwnerGuard $lastActiveOwnerGuard
    ) {}

    /**
     * Create a user and log activity.
     */
    public function createUser(array $data, User $actor): User
    {
        return DB::transaction(function () use ($data, $actor) {
            $user = User::create([
                'name' => $data['name'],
                'username' => $data['username'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'role' => $data['role'],
                'branch_id' => $data['branch_id'] ?? null,
                'password' => Hash::make($data['password']),
            ]);

            $payload = $user->toArray();
            unset($payload['password'], $payload['remember_token']);

            $this->audit->record(
                $actor,
                'CREATE',
                "Membuat pengguna: {$user->username} ({$user->role})",
                $user,
                $payload,
                branchId: $user->branch_id,
            );

            return $user;
        });
    }

    /**
     * Update a user and log activity.
     */
    public function updateUser(User $user, array $data, User $actor): User
    {
        return DB::transaction(function () use ($user, $data, $actor) {
            $oldData = $user->toArray();
            unset($oldData['password'], $oldData['remember_token']);

            $updateData = [
                'name' => $data['name'],
                'username' => $data['username'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'role' => $data['role'],
                'branch_id' => $data['branch_id'] ?? null,
            ];

            $passwordChanged = ! empty($data['password']);

            if ($passwordChanged) {
                $updateData['password'] = Hash::make($data['password']);
                $updateData['session_version'] = ((int) $user->session_version) + 1;
            }

            if ($user->role === 'owner' && ($data['role'] ?? $user->role) !== 'owner') {
                $this->lastActiveOwnerGuard->ensureNotLastActiveOwner($user, 'role');
            }

            $user->update($updateData);

            if ($passwordChanged) {
                $user->forceFill(['remember_token' => Str::random(60)])->save();
                $this->deleteDatabaseSessions((string) $user->id);
            }

            $newData = $user->fresh()->toArray();
            unset($newData['password'], $newData['remember_token']);

            $payload = [
                'before' => $oldData,
                'after' => $newData,
            ];

            if ($passwordChanged) {
                $payload['password_changed'] = true;
            }

            $this->audit->record(
                $actor,
                'UPDATE',
                "Memperbarui pengguna: {$user->username} ({$user->role})",
                $user,
                $payload,
                branchId: $user->branch_id,
            );

            return $user;
        });
    }

    /**
     * Reset a user's password and revoke their active sessions.
     */
    public function resetPassword(User $target, string $newPassword, User $actor): User
    {
        if ($actor->is($target)) {
            throw ValidationException::withMessages([
                'password' => 'Gunakan menu Profil untuk mengubah kata sandi Anda sendiri.',
            ]);
        }

        return DB::transaction(function () use ($target, $newPassword, $actor): User {
            $locked = User::query()
                ->whereKey($target->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $locked->update([
                'password' => Hash::make($newPassword),
                'must_change_password' => true,
                'session_version' => ((int) $locked->session_version) + 1,
            ]);
            $locked->forceFill(['remember_token' => Str::random(60)])->save();

            $this->deleteDatabaseSessions((string) $locked->id);

            $this->audit->record(
                $actor,
                AuditLogger::PASSWORD_RESET,
                "Mereset kata sandi pengguna: {$locked->username}",
                $locked,
                [
                    'target_user_id' => $locked->id,
                    'must_change_password' => true,
                ],
                branchId: $locked->branch_id,
            );

            return $locked->refresh();
        });
    }

    /**
     * Revoke all active sessions for a user.
     */
    public function revokeSessions(User $target, User $actor): User
    {
        if ($actor->is($target)) {
            throw ValidationException::withMessages([
                'user' => 'Gunakan tombol keluar untuk mengakhiri sesi Anda sendiri.',
            ]);
        }

        return DB::transaction(function () use ($target, $actor): User {
            $locked = User::query()
                ->whereKey($target->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $locked->update([
                'session_version' => ((int) $locked->session_version) + 1,
            ]);
            $locked->forceFill(['remember_token' => Str::random(60)])->save();

            $this->deleteDatabaseSessions((string) $locked->id);

            $this->audit->record(
                $actor,
                AuditLogger::SESSION_REVOKE,
                "Mengeluarkan paksa semua sesi pengguna: {$locked->username}",
                $locked,
                [
                    'target_user_id' => $locked->id,
                ],
                branchId: $locked->branch_id,
            );

            return $locked->refresh();
        });
    }

    private function deleteDatabaseSessions(string $userId): void
    {
        if (config('session.driver') === 'database') {
            DB::table('sessions')->where('user_id', $userId)->delete();
        }
    }

    /**
     * Toggle a user's active status and log activity.
     */
    public function toggleUserStatus(User $user, User $actor): User
    {
        if ($actor->is($user)) {
            throw ValidationException::withMessages([
                'is_active' => 'Anda tidak dapat menonaktifkan akun Anda sendiri dari Manajemen Pengguna. Gunakan menu Profil.',
            ]);
        }

        return DB::transaction(function () use ($user, $actor): User {
            $oldStatus = $user->is_active;

            if ($oldStatus) {
                $this->lastActiveOwnerGuard->ensureNotLastActiveOwner($user);
            }

            $user->update(['is_active' => ! $oldStatus]);

            $this->audit->record(
                $actor,
                'UPDATE',
                "Mengubah status aktif pengguna: {$user->username} menjadi ".($user->is_active ? 'aktif' : 'nonaktif'),
                $user,
                [
                    'before' => ['is_active' => $oldStatus],
                    'after' => ['is_active' => $user->is_active],
                ],
                branchId: $user->branch_id,
            );

            return $user;
        });
    }

    /**
     * Delete a user and log activity.
     */
    public function deleteUser(User $user, User $actor): void
    {
        if ($actor->is($user)) {
            throw ValidationException::withMessages([
                'user' => 'Anda tidak dapat menghapus akun Anda sendiri dari Manajemen Pengguna. Gunakan menu Profil.',
            ]);
        }

        DB::transaction(function () use ($user, $actor) {
            $this->lastActiveOwnerGuard->ensureNotLastActiveOwner($user, 'user');

            $payload = $user->toArray();
            unset($payload['password'], $payload['remember_token']);

            $this->audit->record(
                $actor,
                'DELETE',
                "Menghapus pengguna: {$user->username} ({$user->role})",
                $user,
                $payload,
                branchId: $user->branch_id,
            );

            $user->delete();
        });
    }

    /**
     * Restore a deleted user and log activity.
     */
    public function restoreUser(User $user, User $actor): void
    {
        DB::transaction(function () use ($user, $actor) {
            $user->restore();
            $user->update(['is_active' => true]);

            $payload = $user->toArray();
            unset($payload['password'], $payload['remember_token']);

            $this->audit->record(
                $actor,
                'RESTORE',
                "Memulihkan pengguna: {$user->username} ({$user->role})",
                $user,
                $payload,
                branchId: $user->branch_id,
            );
        });
    }
}
