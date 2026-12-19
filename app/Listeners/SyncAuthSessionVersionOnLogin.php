<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;

final class SyncAuthSessionVersionOnLogin
{
    public function handle(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        if (! app()->bound('request')) {
            return;
        }

        $request = request();

        if (! $request->hasSession()) {
            return;
        }

        $request->session()->put('auth_session_version', (int) $event->user->session_version);
    }
}
