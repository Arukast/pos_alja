<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Backup;
use App\Models\BackupSetting;
use App\Services\Backup\BackupDispatcher;
use App\Services\BackupService;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class BackupTick extends Command
{
    protected $signature = 'backup:tick';

    protected $description = 'Dispatch scheduled backups that are due.';

    public function handle(BackupService $service, BackupDispatcher $dispatcher): int
    {
        $settings = BackupSetting::current();

        $due = DB::transaction(function () use ($settings, $service): ?array {
            $locked = BackupSetting::query()
                ->whereKey($settings->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($service->hasActiveBackup()) {
                return null;
            }

            $today = today()->toDateString();
            $localDue = $this->isDue($locked, 'local', $today);
            $remoteDue = $this->isDue($locked, 'remote', $today);

            if (! $localDue && ! $remoteDue) {
                return null;
            }

            $destination = match (true) {
                $localDue && $remoteDue => 'both',
                $localDue => 'local',
                default => 'remote',
            };

            $backup = Backup::query()->create([
                'trigger' => 'scheduled',
                'destination' => $destination,
                'status' => 'queued',
            ]);

            return [
                'backup' => $backup,
                'local' => $localDue,
                'remote' => $remoteDue,
                'today' => $today,
            ];
        });

        if ($due === null) {
            return self::SUCCESS;
        }

        $backup = $due['backup'];

        try {
            $dispatcher->dispatch($backup->id);
        } catch (Throwable $e) {
            Log::error('Scheduled backup dispatch failed.', [
                'backup_id' => $backup->id,
                'trigger' => $backup->trigger,
                'destination' => $backup->destination,
                'user_id' => null,
                'branch_id' => null,
                'error' => $e->getMessage(),
            ]);

            $service->fail($backup->id, $e);

            return self::SUCCESS;
        }

        DB::transaction(function () use ($settings, $due): void {
            $locked = BackupSetting::query()
                ->whereKey($settings->id)
                ->lockForUpdate()
                ->firstOrFail();

            $updates = [];

            if ($due['local']) {
                $updates['last_local_date'] = $due['today'];
            }

            if ($due['remote']) {
                $updates['last_remote_date'] = $due['today'];
            }

            $locked->forceFill($updates)->save();
        });

        return self::SUCCESS;
    }

    private function isDue(BackupSetting $settings, string $destination, string $today): bool
    {
        if (! (bool) $settings->getAttribute($destination.'_enabled')) {
            return false;
        }

        $due = now()->copy()->setTimeFromTimeString((string) $settings->getAttribute($destination.'_time'));

        if (now()->lt($due)) {
            return false;
        }

        $lastDate = $settings->getAttribute('last_'.$destination.'_date');

        return ! ($lastDate instanceof CarbonInterface && $lastDate->toDateString() === $today);
    }
}
