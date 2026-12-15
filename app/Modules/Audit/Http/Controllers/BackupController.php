<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Models\BackupSetting;
use App\Models\User;
use App\Modules\Audit\Actions\PruneBackups;
use App\Modules\Audit\Http\Requests\ListBackupsRequest;
use App\Modules\Audit\Http\Requests\PinBackupRequest;
use App\Modules\Audit\Http\Resources\BackupResource;
use App\Modules\Audit\Http\Resources\BackupSettingResource;
use App\Services\AuditLogger;
use App\Services\Backup\BackupDispatcher;
use App\Services\BackupService;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class BackupController extends Controller
{
    public function index(ListBackupsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $status = $request->filled('status') ? $request->string('status')->toString() : null;
        $trigger = $request->filled('trigger') ? $request->string('trigger')->toString() : null;
        $hasIsPinned = $request->filled('is_pinned');
        $isPinned = $request->boolean('is_pinned');
        $perPage = (int) ($request->validated('per_page') ?? 20);

        $sort = Sorting::resolve(
            $request->only(['sort', 'direction']),
            $actor->role,
            ['created_at', 'trigger', 'status', 'destination', 'size_bytes']
        );

        $query = Backup::query()
            ->with('user')
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($trigger !== null, fn (Builder $query) => $query->where('trigger', $trigger))
            ->when($hasIsPinned, fn (Builder $query) => $query->where('is_pinned', $isPinned));

        if ($sort === null) {
            $query->orderByDesc('created_at');
        } else {
            Sorting::apply($query, $sort);
        }

        return BackupResource::collection(
            $query->paginate($perPage)->withQueryString(),
        );
    }

    public function store(
        Request $request,
        BackupService $service,
        BackupDispatcher $dispatcher,
    ): JsonResponse {
        Gate::authorize('create', Backup::class);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $settings = BackupSetting::current();

        $result = DB::transaction(function () use ($settings, $actor, $service): Backup|JsonResponse {
            $lockedSettings = BackupSetting::query()
                ->whereKey($settings->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($service->hasActiveBackup()) {
                return response()->json([
                    'message' => 'Backup lain sedang berjalan.',
                ], 409);
            }

            if ($lockedSettings->remote_enabled && ! $lockedSettings->remoteConfigured()) {
                return response()->json([
                    'message' => 'Backup remote belum dikonfigurasi.',
                ], 422);
            }

            return Backup::query()->create([
                'trigger' => 'manual',
                'destination' => $lockedSettings->remote_enabled ? 'both' : 'local',
                'status' => 'queued',
                'user_id' => $actor->id,
            ]);
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $backup = $result;

        try {
            $dispatcher->dispatch($backup->id);
        } catch (Throwable $e) {
            Log::error('Manual backup dispatch failed.', [
                'backup_id' => $backup->id,
                'trigger' => $backup->trigger,
                'destination' => $backup->destination,
                'user_id' => $actor->id,
                'error' => $e->getMessage(),
            ]);

            $service->fail($backup->id, $e);

            return response()->json([
                'message' => 'Backup gagal dimulai.',
            ], 500);
        }

        return response()->json([
            'message' => 'Backup dimulai.',
            'backup' => new BackupResource($backup->loadMissing('user')),
        ], 202);
    }

    public function download(
        Request $request,
        Backup $backup,
        AuditLogger $audit,
    ): StreamedResponse|JsonResponse {
        Gate::authorize('download', $backup);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $source = null;
        $disk = null;
        $path = null;

        foreach (['local' => 'local_path', 'remote' => 'remote_path'] as $candidate => $column) {
            $candidatePath = $backup->{$column};

            if (
                is_string($candidatePath)
                && $candidatePath !== ''
                && Storage::disk((string) config('backup.disks.'.$candidate))->exists($candidatePath)
            ) {
                $source = $candidate;
                $disk = (string) config('backup.disks.'.$candidate);
                $path = $candidatePath;

                break;
            }
        }

        if ($source === null || $disk === null || $path === null) {
            return response()->json([
                'message' => 'Berkas backup tidak ditemukan.',
            ], 410);
        }

        $audit->record(
            $actor,
            'DOWNLOAD',
            $source === 'local'
                ? 'Mengunduh berkas backup dari penyimpanan lokal.'
                : 'Mengunduh berkas backup dari penyimpanan R2.',
            $backup,
            [
                'backup_id' => $backup->id,
                'filename' => $backup->filename,
                'source' => $source,
            ],
        );

        $filename = $backup->filename;

        return Storage::disk($disk)->download(
            $path,
            is_string($filename) ? $filename : null,
        );
    }

    public function prune(
        Request $request,
        BackupService $service,
        PruneBackups $action,
    ): JsonResponse {
        Gate::authorize('prune', Backup::class);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        if ($service->hasActiveBackup()) {
            return response()->json([
                'message' => 'Backup lain sedang berjalan.',
            ], 409);
        }

        $settings = BackupSetting::current();
        $result = $action->execute($actor, $settings);

        return response()->json([
            'message' => $result['errors'] === []
                ? 'Retensi backup berhasil diterapkan.'
                : 'Retensi selesai sebagian. Periksa pesan kesalahan.',
            'pruned' => $result['pruned'],
            'errors' => (object) $result['errors'],
            'settings' => new BackupSettingResource($settings),
        ]);
    }

    public function destroy(
        Request $request,
        Backup $backup,
        AuditLogger $audit,
    ): Response {
        Gate::authorize('delete', $backup);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        DB::transaction(function () use ($backup, $actor, $audit): void {
            $locked = Backup::query()
                ->whereKey($backup->id)
                ->lockForUpdate()
                ->firstOrFail();

            $localPath = $locked->local_path;
            $localExists = is_string($localPath)
                && $localPath !== ''
                && Storage::disk((string) config('backup.disks.local'))->exists($localPath);

            if (
                (bool) $locked->is_pinned
                || in_array($locked->status, ['queued', 'running'], true)
                || $localExists
                || $locked->remote_path !== null
            ) {
                throw ValidationException::withMessages([
                    'backup' => 'Hanya backup gagal atau kosong yang belum disematkan yang dapat dihapus.',
                ]);
            }

            $audit->record(
                $actor,
                AuditLogger::DELETE,
                'Menghapus backup: '.($locked->filename ?? '-'),
                $locked,
                [
                    'backup_id' => $locked->id,
                    'trigger' => $locked->trigger,
                    'destination' => $locked->destination,
                    'status' => $locked->status,
                    'filename' => $locked->filename,
                    'error' => $locked->error,
                ],
            );

            $locked->delete();
        });

        return response()->noContent();
    }

    public function pin(
        PinBackupRequest $request,
        Backup $backup,
        AuditLogger $audit,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $pinned = (bool) $request->validated('pinned');

        $backup = DB::transaction(function () use ($backup, $pinned, $actor, $audit): Backup {
            $locked = Backup::query()
                ->whereKey($backup->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($pinned && ! $this->canPin($locked)) {
                throw ValidationException::withMessages([
                    'pinned' => 'Hanya backup yang berhasil dan berkasnya masih tersedia yang dapat disematkan.',
                ]);
            }

            $before = (bool) $locked->is_pinned;

            $locked->forceFill(['is_pinned' => $pinned])->save();

            $audit->record(
                $actor,
                $pinned ? 'PIN' : 'UNPIN',
                ($pinned ? 'Menyematkan' : 'Melepas sematan').' backup: '.((string) ($locked->filename ?? '-')),
                $locked,
                [
                    'backup_id' => $locked->id,
                    'is_pinned_before' => $before,
                    'is_pinned_after' => $pinned,
                ],
            );

            return $locked;
        });

        return response()->json([
            'backup' => new BackupResource($backup->loadMissing('user')),
        ]);
    }

    private function canPin(Backup $backup): bool
    {
        if (! in_array($backup->status, ['success', 'partial'], true)) {
            return false;
        }

        $localPath = $backup->local_path;

        if (
            is_string($localPath)
            && $localPath !== ''
            && Storage::disk((string) config('backup.disks.local'))->exists($localPath)
        ) {
            return true;
        }

        $remotePath = $backup->remote_path;

        return is_string($remotePath) && $remotePath !== '';
    }
}
