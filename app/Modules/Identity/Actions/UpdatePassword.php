<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class UpdatePassword
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{password: string}  $data
     */
    public function execute(User $user, array $data): User
    {
        $updated = DB::transaction(function () use ($user, $data): User {
            $locked = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $wasForced = (bool) $locked->must_change_password;

            $locked->update([
                'password' => Hash::make($data['password']),
                'must_change_password' => false,
                'session_version' => ((int) $locked->session_version) + 1,
            ]);
            $locked->forceFill(['remember_token' => Str::random(60)])->save();

            if (config('session.driver') === 'database') {
                DB::table('sessions')
                    ->where('user_id', $locked->id)
                    ->where('id', '!=', session()->getId())
                    ->delete();
            }

            $this->audit->record(
                $locked,
                AuditLogger::PASSWORD_CHANGE,
                "Mengubah kata sandi akun sendiri: {$locked->username}",
                $locked,
                ['was_forced' => $wasForced],
                branchId: $locked->branch_id,
            );

            return $locked->refresh();
        });

        $user->refresh();

        return $updated;
    }
}
