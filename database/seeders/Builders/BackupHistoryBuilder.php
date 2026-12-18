<?php

declare(strict_types=1);

namespace Database\Seeders\Builders;

use App\Models\Backup;
use App\Models\BackupSetting;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Seeds metadata-only backup history: the BackupSetting singleton plus
 * three Backup rows, with no real backup files written.
 *
 * Filenames mirror BackupService (`pos_alja_` + Ymd_His + random suffix +
 * `.dump`) but with fixed deterministic suffixes so replays by filename
 * are strict no-ops. local_path and remote_path stay null.
 *
 * IMPORTANT: call seed() outside any open DB transaction. It resolves
 * BackupSetting::current(), whose unique-violation catch would hit an
 * aborted transaction on PostgreSQL (see BackupSetting::current()).
 */
final class BackupHistoryBuilder
{
    public function seed(?User $actor, Carbon $anchor): void
    {
        BackupSetting::current();

        $manualStart = $anchor->copy()->subDays(2)->setTime(10, 15, 0);
        $scheduledSuccessStart = $anchor->copy()->subDays(1)->setTime(2, 0, 0);
        $scheduledFailedStart = $anchor->copy()->setTime(1, 30, 0);

        $rows = [
            [
                'trigger' => 'manual',
                'destination' => 'local',
                'status' => 'success',
                'filename' => $this->filename($manualStart, 'a3f9k2'),
                'size_bytes' => 48234496,
                'error' => null,
                'user_id' => $actor?->id,
                'started_at' => $manualStart,
                'finished_at' => $manualStart->copy()->addMinutes(4),
            ],
            [
                'trigger' => 'scheduled',
                'destination' => 'local',
                'status' => 'success',
                'filename' => $this->filename($scheduledSuccessStart, 'b7e1x5'),
                'size_bytes' => 51904512,
                'error' => null,
                'user_id' => null,
                'started_at' => $scheduledSuccessStart,
                'finished_at' => $scheduledSuccessStart->copy()->addMinutes(6),
            ],
            [
                'trigger' => 'scheduled',
                'destination' => 'local',
                'status' => 'failed',
                'filename' => $this->filename($scheduledFailedStart, 'c9d4m8'),
                'size_bytes' => 0,
                'error' => 'pg_dump gagal dijalankan: koneksi ke database terputus.',
                'user_id' => null,
                'started_at' => $scheduledFailedStart,
                'finished_at' => $scheduledFailedStart->copy()->addMinutes(2),
            ],
        ];

        foreach ($rows as $row) {
            /** @var Carbon $startedAt */
            $startedAt = $row['started_at'];
            /** @var Carbon $finishedAt */
            $finishedAt = $row['finished_at'];

            /** @var Backup $backup */
            $backup = Backup::query()->firstOrCreate(
                ['filename' => $row['filename']],
                [
                    'trigger' => $row['trigger'],
                    'destination' => $row['destination'],
                    'status' => $row['status'],
                    'local_path' => null,
                    'remote_path' => null,
                    'size_bytes' => $row['size_bytes'],
                    'error' => $row['error'],
                    'is_pinned' => false,
                    'user_id' => $row['user_id'],
                    'started_at' => $startedAt->toDateTimeString(),
                    'finished_at' => $finishedAt->toDateTimeString(),
                ],
            );

            if ($backup->wasRecentlyCreated) {
                $backup->forceFill([
                    'created_at' => $startedAt->toDateTimeString(),
                    'updated_at' => $startedAt->toDateTimeString(),
                ])->saveQuietly();
            }
        }
    }

    private function filename(Carbon $startedAt, string $suffix): string
    {
        return 'pos_alja_'.$startedAt->format('Ymd_His').'_'.$suffix.'.dump';
    }
}
