<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Backup;
use App\Services\BackupService;
use Illuminate\Console\Command;
use RuntimeException;

final class ReapStaleBackups extends Command
{
    protected $signature = 'backup:reap-stale';

    protected $description = 'Fail queued or running backups that exceeded the stale threshold.';

    public function handle(BackupService $service): int
    {
        $cutoff = now()->subMinutes((int) config('backup.stale_minutes', 30));

        $staleIds = Backup::query()
            ->whereIn('status', ['queued', 'running'])
            ->whereRaw('COALESCE(started_at, created_at) < ?', [$cutoff])
            ->pluck('id');

        foreach ($staleIds as $id) {
            $service->fail(
                (string) $id,
                new RuntimeException('Backup melewati batas waktu (mungkin worker berhenti).'),
            );
        }

        return self::SUCCESS;
    }
}
