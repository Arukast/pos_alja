<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Backup;
use App\Models\BackupSetting;
use App\Models\Branch;
use App\Models\User;
use App\Services\Backup\BackupRetention;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class BackupOpsApiTest extends TestCase
{
    use RefreshDatabase;

    private const LOCAL_DISK = 'backups-local';

    private const REMOTE_DISK = 'backups-s3';

    private const REMOTE_CONFIG = [
        'bucket' => 'test-bucket',
        'endpoint' => 'https://example.r2.cloudflarestorage.com',
        'key' => 'test-key',
        'secret' => 'test-secret',
    ];

    private const DELETE_REJECTION = 'Hanya backup gagal atau kosong yang belum disematkan yang dapat dihapus.';

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private User $branchlessManager;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->owner = User::factory()->create(['role' => 'owner', 'branch_id' => null]);
        $this->manager = User::factory()->create(['role' => 'manager', 'branch_id' => $branch->id]);
        $this->cashier = User::factory()->create(['role' => 'cashier', 'branch_id' => $branch->id]);
        $this->designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);
        $this->production = User::factory()->create(['role' => 'production', 'branch_id' => $branch->id]);
        $this->branchlessManager = User::factory()->create(['role' => 'manager', 'branch_id' => null]);

        config([
            'backup.disks.local' => self::LOCAL_DISK,
            'backup.disks.remote' => self::REMOTE_DISK,
            'backup.stale_minutes' => 30,
            'filesystems.disks.'.self::REMOTE_DISK => [],
        ]);

        Storage::fake(self::LOCAL_DISK);
        Storage::fake(self::REMOTE_DISK);
    }

    public function test_guest_cannot_prune_backups(): void
    {
        $this->postJson('/api/v1/backups/prune')->assertUnauthorized();

        $this->assertDatabaseMissing('activity_logs', ['action' => 'PRUNE']);
    }

    public function test_non_owner_cannot_prune_backups(): void
    {
        foreach ($this->nonOwners() as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/backups/prune')
                ->assertForbidden();
        }

        $this->assertDatabaseMissing('activity_logs', ['action' => 'PRUNE']);
    }

    public function test_owner_prunes_local_and_remote_files_with_configured_windows_and_writes_one_audit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'Asia/Jakarta'));
        $this->configureRemote();
        $this->settings();
        $this->seedOldDumpFiles();

        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/backups/prune')
            ->assertOk()
            ->assertJsonPath('message', 'Retensi backup berhasil diterapkan.')
            ->assertJsonPath('pruned.local', 1)
            ->assertJsonPath('pruned.remote', 1)
            ->assertJsonPath('settings.local_daily_days', 7)
            ->assertJsonPath('settings.remote_yearly_years', 1);

        $this->assertStringContainsString('"errors":{}', $response->getContent());
        $this->assertFalse(Storage::disk(self::LOCAL_DISK)->exists('2025/05/01/old.dump'));
        $this->assertTrue(Storage::disk(self::LOCAL_DISK)->exists('2026/11/26/keep.dump'));
        $this->assertFalse(Storage::disk(self::REMOTE_DISK)->exists('2025/05/01/remote-old.dump'));
        $this->assertTrue(Storage::disk(self::REMOTE_DISK)->exists('2026/11/26/remote-keep.dump'));

        $log = ActivityLog::query()->where('action', 'PRUNE')->sole();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertNull($log->branch_id);
        $this->assertSame('Menerapkan retensi backup sekarang.', $log->description);
        $this->assertSame(['local' => 1, 'remote' => 1], $log->payload['pruned']);
        $this->assertSame([], $log->payload['errors']);
    }

    public function test_owner_prune_returns_409_when_an_active_backup_is_running(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'Asia/Jakarta'));
        $this->settings();
        $this->seedOldDumpFiles();
        $this->backup([
            'status' => 'queued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/backups/prune')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Backup lain sedang berjalan.');

        $this->assertTrue(Storage::disk(self::LOCAL_DISK)->exists('2025/05/01/old.dump'));
        $this->assertDatabaseMissing('activity_logs', ['action' => 'PRUNE']);
    }

    public function test_owner_prune_skips_remote_when_r2_is_unconfigured(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'Asia/Jakarta'));
        $this->settings();
        $this->seedOldDumpFiles();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/backups/prune')
            ->assertOk()
            ->assertJsonPath('message', 'Retensi backup berhasil diterapkan.')
            ->assertJsonPath('pruned.local', 1)
            ->assertJsonPath('pruned.remote', 0)
            ->assertJsonPath('settings.remote_configured', false);

        $this->assertFalse(Storage::disk(self::LOCAL_DISK)->exists('2025/05/01/old.dump'));
        $this->assertTrue(Storage::disk(self::REMOTE_DISK)->exists('2025/05/01/remote-old.dump'));

        $log = ActivityLog::query()->where('action', 'PRUNE')->sole();

        $this->assertSame(['local' => 1, 'remote' => 0], $log->payload['pruned']);
        $this->assertSame([], $log->payload['errors']);
    }

    public function test_owner_prune_keeps_local_count_when_remote_prune_fails(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'Asia/Jakarta'));
        $this->configureRemote();
        $this->settings();
        $this->seedOldDumpFiles();

        $this->app->instance(BackupRetention::class, new class extends BackupRetention
        {
            public function prune(string $disk, array $windows, ?CarbonInterface $now = null): int
            {
                if ($disk === (string) config('backup.disks.remote')) {
                    throw new RuntimeException('R2 tidak tersedia.');
                }

                return parent::prune($disk, $windows, $now);
            }
        });

        Log::spy();

        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/backups/prune')
            ->assertOk()
            ->assertJsonPath('message', 'Retensi selesai sebagian. Periksa pesan kesalahan.')
            ->assertJsonPath('pruned.local', 1)
            ->assertJsonPath('pruned.remote', 0)
            ->assertJsonPath('errors.remote', 'R2 tidak tersedia.')
            ->assertJsonPath('settings.remote_configured', true);

        $this->assertArrayNotHasKey('local', $response->json('errors'));
        $this->assertFalse(Storage::disk(self::LOCAL_DISK)->exists('2025/05/01/old.dump'));
        $this->assertTrue(Storage::disk(self::REMOTE_DISK)->exists('2025/05/01/remote-old.dump'));

        $log = ActivityLog::query()->where('action', 'PRUNE')->sole();

        $this->assertSame(['local' => 1, 'remote' => 0], $log->payload['pruned']);
        $this->assertSame(['remote' => 'R2 tidak tersedia.'], $log->payload['errors']);

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context = []): bool {
                $encoded = json_encode($context) ?: '';

                return ($context['user_id'] ?? null) === $this->owner->id
                    && array_key_exists('branch_id', $context)
                    && ($context['destination'] ?? null) === 'remote'
                    && ! str_contains($encoded, self::REMOTE_CONFIG['key'])
                    && ! str_contains($encoded, self::REMOTE_CONFIG['secret']);
            });
    }

    public function test_owner_prune_keeps_remote_count_when_local_prune_fails(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'Asia/Jakarta'));
        $this->configureRemote();
        $this->settings();
        $this->seedOldDumpFiles();

        $this->app->instance(BackupRetention::class, new class extends BackupRetention
        {
            public function prune(string $disk, array $windows, ?CarbonInterface $now = null): int
            {
                if ($disk === (string) config('backup.disks.local')) {
                    throw new RuntimeException('Disk lokal tidak tersedia.');
                }

                return parent::prune($disk, $windows, $now);
            }
        });

        $this->actingAs($this->owner)
            ->postJson('/api/v1/backups/prune')
            ->assertOk()
            ->assertJsonPath('message', 'Retensi selesai sebagian. Periksa pesan kesalahan.')
            ->assertJsonPath('pruned.local', 0)
            ->assertJsonPath('pruned.remote', 1)
            ->assertJsonPath('errors.local', 'Disk lokal tidak tersedia.');

        $this->assertTrue(Storage::disk(self::LOCAL_DISK)->exists('2025/05/01/old.dump'));
        $this->assertFalse(Storage::disk(self::REMOTE_DISK)->exists('2025/05/01/remote-old.dump'));

        $log = ActivityLog::query()->where('action', 'PRUNE')->sole();

        $this->assertSame(['local' => 0, 'remote' => 1], $log->payload['pruned']);
        $this->assertSame(['local' => 'Disk lokal tidak tersedia.'], $log->payload['errors']);
    }

    public function test_guest_cannot_test_r2_connection(): void
    {
        $this->postJson('/api/v1/backup-settings/test-r2')->assertUnauthorized();
    }

    public function test_non_owner_cannot_test_r2_connection(): void
    {
        foreach ($this->nonOwners() as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/backup-settings/test-r2')
                ->assertForbidden();
        }

        $this->assertDatabaseCount('backup_settings', 0);
    }

    public function test_test_r2_returns_422_when_credentials_are_unconfigured(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/backup-settings/test-r2')
            ->assertStatus(422)
            ->assertExactJson([
                'message' => 'Kredensial R2 belum dikonfigurasi pada server.',
            ]);
    }

    public function test_owner_can_test_configured_r2_connection_and_healthcheck_file_is_removed(): void
    {
        $this->configureRemote();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/backup-settings/test-r2')
            ->assertOk()
            ->assertExactJson([
                'ok' => true,
                'message' => 'Koneksi R2 berhasil.',
            ]);

        $this->assertSame([], Storage::disk(self::REMOTE_DISK)->allFiles());
    }

    public function test_test_r2_put_failure_returns_422_logs_actor_and_branch_and_leaks_no_secrets(): void
    {
        $this->configureRemote();
        $this->useFailingRemoteDisk('put');
        Log::spy();

        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/backup-settings/test-r2')
            ->assertStatus(422)
            ->assertExactJson([
                'ok' => false,
                'message' => 'Koneksi R2 gagal. Periksa kredensial dan izin bucket.',
            ]);

        $content = $response->getContent();
        $this->assertStringNotContainsString(self::REMOTE_CONFIG['key'], $content);
        $this->assertStringNotContainsString(self::REMOTE_CONFIG['secret'], $content);
        $this->assertStringNotContainsString(self::REMOTE_CONFIG['bucket'], $content);
        $this->assertStringNotContainsString(self::REMOTE_CONFIG['endpoint'], $content);

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context = []): bool {
                $encoded = json_encode($context) ?: '';

                return ($context['user_id'] ?? null) === $this->owner->id
                    && array_key_exists('branch_id', $context)
                    && ($context['branch_id'] ?? null) === $this->owner->branch_id
                    && str_contains((string) ($context['error'] ?? ''), 'R2 tidak tersedia.')
                    && ! str_contains($encoded, self::REMOTE_CONFIG['key'])
                    && ! str_contains($encoded, self::REMOTE_CONFIG['secret']);
            });
    }

    public function test_test_r2_read_failure_returns_422(): void
    {
        $this->configureRemote();
        $this->useFailingRemoteDisk('get');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/backup-settings/test-r2')
            ->assertStatus(422)
            ->assertExactJson([
                'ok' => false,
                'message' => 'Koneksi R2 gagal. Periksa kredensial dan izin bucket.',
            ]);
    }

    public function test_test_r2_delete_failure_returns_422(): void
    {
        $this->configureRemote();
        $this->useFailingRemoteDisk('delete');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/backup-settings/test-r2')
            ->assertStatus(422)
            ->assertExactJson([
                'ok' => false,
                'message' => 'Koneksi R2 gagal. Periksa kredensial dan izin bucket.',
            ]);
    }

    public function test_guest_cannot_delete_a_backup(): void
    {
        $backup = $this->backup();

        $this->deleteJson('/api/v1/backups/'.$backup->id)->assertUnauthorized();

        $this->assertDatabaseHas('backups', ['id' => $backup->id]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'DELETE']);
    }

    public function test_non_owner_cannot_delete_a_backup(): void
    {
        $backup = $this->backup();

        foreach ($this->nonOwners() as $user) {
            $this->actingAs($user)
                ->deleteJson('/api/v1/backups/'.$backup->id)
                ->assertForbidden();
        }

        $this->assertDatabaseHas('backups', ['id' => $backup->id]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'DELETE']);
    }

    public function test_owner_deletes_failed_empty_unpinned_backup_and_writes_delete_audit(): void
    {
        $backup = $this->backup([
            'status' => 'failed',
            'trigger' => 'manual',
            'destination' => 'local',
            'filename' => 'pos_alja_failed.dump',
            'local_path' => null,
            'remote_path' => null,
            'error' => 'pg_dump gagal.',
        ]);

        $this->actingAs($this->owner)
            ->deleteJson('/api/v1/backups/'.$backup->id)
            ->assertNoContent();

        $this->assertDatabaseMissing('backups', ['id' => $backup->id]);

        $log = ActivityLog::query()->where('action', 'DELETE')->sole();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertNull($log->branch_id);
        $this->assertSame(Backup::class, $log->model_type);
        $this->assertSame($backup->id, $log->model_id);
        $this->assertSame('Menghapus backup: pos_alja_failed.dump', $log->description);
        $this->assertSame([
            'backup_id' => $backup->id,
            'trigger' => 'manual',
            'destination' => 'local',
            'status' => 'failed',
            'filename' => 'pos_alja_failed.dump',
            'error' => 'pg_dump gagal.',
        ], $log->payload);
    }

    public function test_owner_cannot_delete_a_pinned_backup(): void
    {
        $backup = $this->backup(['is_pinned' => true]);

        $this->actingAs($this->owner)
            ->deleteJson('/api/v1/backups/'.$backup->id)
            ->assertStatus(422)
            ->assertJsonPath('errors.backup.0', self::DELETE_REJECTION);

        $this->assertDatabaseHas('backups', ['id' => $backup->id]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'DELETE']);
    }

    public function test_owner_cannot_delete_queued_or_running_backups(): void
    {
        foreach (['queued', 'running'] as $status) {
            $backup = $this->backup(['status' => $status]);

            $this->actingAs($this->owner)
                ->deleteJson('/api/v1/backups/'.$backup->id)
                ->assertStatus(422)
                ->assertJsonPath('errors.backup.0', self::DELETE_REJECTION);

            $this->assertDatabaseHas('backups', ['id' => $backup->id]);
        }

        $this->assertDatabaseMissing('activity_logs', ['action' => 'DELETE']);
    }

    public function test_owner_cannot_delete_backup_with_existing_local_file(): void
    {
        Storage::disk(self::LOCAL_DISK)->put('2026/11/26/still-here.dump', 'dump');

        $backup = $this->backup([
            'status' => 'failed',
            'local_path' => '2026/11/26/still-here.dump',
            'remote_path' => null,
        ]);

        $this->actingAs($this->owner)
            ->deleteJson('/api/v1/backups/'.$backup->id)
            ->assertStatus(422)
            ->assertJsonPath('errors.backup.0', self::DELETE_REJECTION);

        $this->assertDatabaseHas('backups', ['id' => $backup->id]);
        $this->assertTrue(Storage::disk(self::LOCAL_DISK)->exists('2026/11/26/still-here.dump'));
        $this->assertDatabaseMissing('activity_logs', ['action' => 'DELETE']);
    }

    public function test_owner_cannot_delete_backup_with_remote_path(): void
    {
        $backup = $this->backup([
            'status' => 'failed',
            'local_path' => null,
            'remote_path' => '2026/11/26/remote.dump',
        ]);

        $this->actingAs($this->owner)
            ->deleteJson('/api/v1/backups/'.$backup->id)
            ->assertStatus(422)
            ->assertJsonPath('errors.backup.0', self::DELETE_REJECTION);

        $this->assertDatabaseHas('backups', ['id' => $backup->id]);
        $this->assertDatabaseMissing('activity_logs', ['action' => 'DELETE']);
    }

    public function test_owner_can_delete_failed_backup_when_local_file_is_missing(): void
    {
        $backup = $this->backup([
            'status' => 'failed',
            'filename' => null,
            'local_path' => '2026/11/26/missing.dump',
            'remote_path' => null,
        ]);

        $this->actingAs($this->owner)
            ->deleteJson('/api/v1/backups/'.$backup->id)
            ->assertNoContent();

        $this->assertDatabaseMissing('backups', ['id' => $backup->id]);

        $log = ActivityLog::query()->where('action', 'DELETE')->sole();

        $this->assertSame('Menghapus backup: -', $log->description);
        $this->assertNull($log->payload['filename']);
    }

    public function test_unknown_backup_delete_returns_404(): void
    {
        $this->actingAs($this->owner)
            ->deleteJson('/api/v1/backups/'.Str::uuid())
            ->assertNotFound();

        $this->assertDatabaseMissing('activity_logs', ['action' => 'DELETE']);
    }

    /**
     * @return list<User>
     */
    private function nonOwners(): array
    {
        return [
            $this->manager,
            $this->cashier,
            $this->designer,
            $this->production,
            $this->branchlessManager,
        ];
    }

    private function configureRemote(): void
    {
        config([
            'filesystems.disks.'.self::REMOTE_DISK => array_merge(
                ['driver' => 'local'],
                self::REMOTE_CONFIG,
            ),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function settings(array $overrides = []): BackupSetting
    {
        $settings = BackupSetting::current();
        $settings->forceFill(array_merge([
            'local_enabled' => true,
            'remote_enabled' => true,
            'local_daily_days' => 7,
            'local_weekly_weeks' => 4,
            'local_monthly_months' => 6,
            'local_yearly_years' => 1,
            'remote_daily_days' => 7,
            'remote_weekly_weeks' => 4,
            'remote_monthly_months' => 6,
            'remote_yearly_years' => 1,
        ], $overrides))->save();

        return $settings;
    }

    private function seedOldDumpFiles(): void
    {
        Storage::disk(self::LOCAL_DISK)->put('2026/11/26/keep.dump', 'dump');
        Storage::disk(self::LOCAL_DISK)->put('2025/05/01/old.dump', 'dump');
        Storage::disk(self::REMOTE_DISK)->put('2026/11/26/remote-keep.dump', 'dump');
        Storage::disk(self::REMOTE_DISK)->put('2025/05/01/remote-old.dump', 'dump');
    }

    private function useFailingRemoteDisk(string $method): void
    {
        $disk = Storage::disk(self::REMOTE_DISK);
        $driver = $disk->getDriver();
        $adapter = $disk->getAdapter();

        $failing = match ($method) {
            'put' => new class($driver, $adapter) extends FilesystemAdapter
            {
                public function put($path, $contents, $options = [])
                {
                    throw new RuntimeException('R2 tidak tersedia.');
                }
            },
            'get' => new class($driver, $adapter) extends FilesystemAdapter
            {
                public function get($path)
                {
                    throw new RuntimeException('R2 tidak tersedia.');
                }
            },
            'delete' => new class($driver, $adapter) extends FilesystemAdapter
            {
                public function delete($paths)
                {
                    throw new RuntimeException('R2 tidak tersedia.');
                }
            },
            default => throw new RuntimeException('Unknown failure method.'),
        };

        Storage::set(self::REMOTE_DISK, $failing);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function backup(array $overrides = []): Backup
    {
        return Backup::query()->forceCreate(array_merge([
            'trigger' => 'manual',
            'destination' => 'local',
            'status' => 'failed',
            'filename' => 'pos_alja.dump',
            'local_path' => null,
            'remote_path' => null,
            'size_bytes' => null,
            'error' => null,
            'is_pinned' => false,
            'user_id' => $this->owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }
}
