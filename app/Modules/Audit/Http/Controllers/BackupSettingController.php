<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\BackupSetting;
use App\Models\User;
use App\Modules\Audit\Http\Requests\UpdateBackupSettingsRequest;
use App\Modules\Audit\Http\Resources\BackupSettingResource;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class BackupSettingController extends Controller
{
    public function show(): JsonResponse
    {
        Gate::authorize('view', BackupSetting::class);

        return response()->json([
            'settings' => new BackupSettingResource(BackupSetting::current()),
        ]);
    }

    public function testR2(Request $request): JsonResponse
    {
        Gate::authorize('update', BackupSetting::class);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $settings = BackupSetting::current();

        if (! $settings->remoteConfigured()) {
            return response()->json([
                'message' => 'Kredensial R2 belum dikonfigurasi pada server.',
            ], 422);
        }

        $disk = Storage::disk((string) config('backup.disks.remote'));
        $path = '.healthcheck-'.(string) Str::uuid().'.txt';
        $content = 'ok-'.(string) Str::uuid();

        try {
            try {
                $disk->put($path, $content);

                if ($disk->get($path) !== $content) {
                    throw new RuntimeException('R2 healthcheck content mismatch.');
                }
            } finally {
                $disk->delete($path);
            }

            return response()->json([
                'ok' => true,
                'message' => 'Koneksi R2 berhasil.',
            ]);
        } catch (Throwable $e) {
            Log::error('R2 connection test failed.', [
                'user_id' => $actor->id,
                'branch_id' => $actor->branch_id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Koneksi R2 gagal. Periksa kredensial dan izin bucket.',
            ], 422);
        }
    }

    public function update(
        UpdateBackupSettingsRequest $request,
        AuditLogger $audit,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $validated = $request->validated();

        // Outside the transaction: current() may create the row and catches a unique violation.
        $initial = BackupSetting::current();

        $settings = DB::transaction(function () use ($initial, $validated, $actor, $audit): BackupSetting {
            $locked = BackupSetting::query()
                ->whereKey($initial->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $before = $locked->only(array_keys($validated));

            $locked->update($validated);
            $locked->refresh();

            $audit->record(
                $actor,
                'UPDATE',
                'Memperbarui pengaturan backup.',
                $locked,
                [
                    'before' => $before,
                    'after' => $locked->only(array_keys($validated)),
                ],
            );

            return $locked;
        });

        return response()->json([
            'settings' => new BackupSettingResource($settings),
        ]);
    }
}
