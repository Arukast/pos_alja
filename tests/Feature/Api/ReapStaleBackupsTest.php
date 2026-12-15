<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Backup;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReapStaleBackupsTest extends TestCase
{
    use RefreshDatabase;

    private const LOCAL_DISK = 'backups-local';

    private string $tempDirectory;

    private string $backupTempDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'Asia/Jakarta'));

        Storage::fake(self::LOCAL_DISK);

        $this->tempDirectory = storage_path('framework/testing/reap-stale-'.Str::uuid());
        $this->backupTempDirectory = $this->tempDirectory.'/dumps';
        config(['backup.tmp_directory' => $this->backupTempDirectory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    public function test_reaps_stale_queued_and_running_backups_and_cleans_pending_files(): void
    {
        $localQueued = '2026/11/26/queued.dump';
        $localRunning = '2026/11/26/running.dump';

        Storage::disk(self::LOCAL_DISK)->put($localQueued, 'queued-dump');
        Storage::disk(self::LOCAL_DISK)->put($localRunning, 'running-dump');

        File::ensureDirectoryExists($this->backupTempDirectory);
        $queuedTemp = $this->backupTempDirectory.'/queued.tmp';
        $runningTemp = $this->backupTempDirectory.'/running.tmp';
        file_put_contents($queuedTemp, 'queued-temp');
        file_put_contents($runningTemp, 'running-temp');

        $queued = $this->backup([
            'status' => 'queued',
            'started_at' => null,
            'created_at' => now()->subMinutes(31),
            'updated_at' => now()->subMinutes(31),
            'meta' => [
                'pending_local' => $localQueued,
                'pending_temp' => $queuedTemp,
            ],
        ]);

        $running = $this->backup([
            'status' => 'running',
            'started_at' => now()->subMinutes(31),
            'created_at' => now(),
            'updated_at' => now()->subMinutes(31),
            'meta' => [
                'pending_local' => $localRunning,
                'pending_temp' => $runningTemp,
            ],
        ]);

        $this->artisan('backup:reap-stale')->assertSuccessful();

        foreach ([$queued, $running] as $backup) {
            $backup->refresh();

            $this->assertSame('failed', $backup->status);
            $this->assertSame('Backup melewati batas waktu (mungkin worker berhenti).', $backup->error);
            $this->assertNotNull($backup->finished_at);
            $this->assertArrayNotHasKey('pending_local', $backup->meta ?? []);
            $this->assertArrayNotHasKey('pending_temp', $backup->meta ?? []);
            $this->assertNull($backup->local_path);
            $this->assertSame(1, ActivityLog::query()
                ->where('action', 'BACKUP')
                ->where('model_type', Backup::class)
                ->where('model_id', $backup->id)
                ->count());
        }

        $this->assertFalse(Storage::disk(self::LOCAL_DISK)->exists($localQueued));
        $this->assertFalse(Storage::disk(self::LOCAL_DISK)->exists($localRunning));
        $this->assertFileDoesNotExist($queuedTemp);
        $this->assertFileDoesNotExist($runningTemp);
        $this->assertSame(2, ActivityLog::query()->where('action', 'BACKUP')->count());

        $this->artisan('backup:reap-stale')->assertSuccessful();

        $this->assertSame(2, ActivityLog::query()->where('action', 'BACKUP')->count());
    }

    public function test_leaves_fresh_and_final_backups_untouched(): void
    {
        $freshQueued = $this->backup([
            'status' => 'queued',
            'started_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $freshRunning = $this->backup([
            'status' => 'running',
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $finishedAt = now()->subHour();

        $finalSuccess = $this->backup([
            'status' => 'success',
            'started_at' => $finishedAt,
            'finished_at' => $finishedAt,
            'created_at' => now()->subHours(2),
            'updated_at' => $finishedAt,
        ]);
        $finalPartial = $this->backup([
            'status' => 'partial',
            'started_at' => $finishedAt,
            'finished_at' => $finishedAt,
            'created_at' => now()->subHours(2),
            'updated_at' => $finishedAt,
        ]);
        $finalFailed = $this->backup([
            'status' => 'failed',
            'started_at' => $finishedAt,
            'finished_at' => $finishedAt,
            'created_at' => now()->subHours(2),
            'updated_at' => $finishedAt,
        ]);

        $this->artisan('backup:reap-stale')->assertSuccessful();

        $this->assertSame('queued', $freshQueued->fresh()?->status);
        $this->assertSame('running', $freshRunning->fresh()?->status);
        $this->assertSame('success', $finalSuccess->fresh()?->status);
        $this->assertSame('partial', $finalPartial->fresh()?->status);
        $this->assertSame('failed', $finalFailed->fresh()?->status);
        $this->assertNull($freshQueued->fresh()?->error);
        $this->assertNull($freshRunning->fresh()?->error);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_reap_stale_command_is_scheduled_every_fifteen_minutes_without_overlapping(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();

        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => is_string($event->command)
                && str_contains($event->command, 'backup:reap-stale'));

        $this->assertCount(1, $events);

        $event = $events->sole();

        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(5, $event->expiresAt);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function backup(array $overrides = []): Backup
    {
        return Backup::query()->forceCreate(array_merge([
            'trigger' => 'scheduled',
            'destination' => 'local',
            'status' => 'queued',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }
}
