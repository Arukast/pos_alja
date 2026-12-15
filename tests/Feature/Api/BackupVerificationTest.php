<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Backup;
use App\Models\BackupSetting;
use App\Models\User;
use App\Modules\Audit\Jobs\RunBackup;
use App\Services\Backup\BackupDispatcher;
use App\Services\Backup\DatabaseDumper;
use App\Services\BackupService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Throwable;

final class BackupVerificationTest extends TestCase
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

    private string $tempDirectory;

    private string $backupTempDirectory;

    private FakeVerificationDumper $dumper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-26 10:15:30', 'Asia/Jakarta'));

        Storage::fake(self::LOCAL_DISK);
        Storage::fake(self::REMOTE_DISK);
        config(['filesystems.disks.'.self::REMOTE_DISK => array_merge(
            ['driver' => 'local'],
            self::REMOTE_CONFIG,
        )]);

        $this->tempDirectory = storage_path('framework/testing/backup-verification-'.Str::uuid());
        $this->backupTempDirectory = $this->tempDirectory.'/dumps';
        config(['backup.tmp_directory' => $this->backupTempDirectory]);

        $this->dumper = new FakeVerificationDumper;
        $this->app->instance(DatabaseDumper::class, $this->dumper);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    public function test_local_success_stores_checksum_and_verified_at_and_resource_exposes_both(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'branch_id' => null]);
        $this->settings(['remote_enabled' => false]);

        $backup = $this->makeBackup([
            'trigger' => 'manual',
            'destination' => 'local',
            'user_id' => $owner->id,
        ]);

        $backup = $this->runBackup($backup);

        $expectedSha = hash('sha256', 'fake-dump');

        $this->assertSame('success', $backup->status);
        $this->assertSame($expectedSha, $backup->sha256);
        $this->assertNotNull($backup->verified_at);
        $this->assertSame(
            [Storage::disk(self::LOCAL_DISK)->path((string) $backup->local_path)],
            $this->dumper->verifiedPaths,
        );

        $response = $this->actingAs($owner)
            ->getJson('/api/v1/backups')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sha256', $expectedSha)
            ->assertJsonPath('data.0.id', $backup->id);

        $this->assertNotNull($response->json('data.0.verified_at'));
    }

    public function test_both_success_verifies_once_and_stores_checksum_and_verified_at(): void
    {
        $this->settings(['remote_enabled' => true]);

        $backup = $this->makeBackup(['destination' => 'both']);

        $backup = $this->runBackup($backup);

        $expectedSha = hash('sha256', 'fake-dump');

        $this->assertSame('success', $backup->status);
        $this->assertSame($expectedSha, $backup->sha256);
        $this->assertNotNull($backup->verified_at);
        $this->assertCount(1, $this->dumper->paths);
        $this->assertCount(1, $this->dumper->verifiedPaths);
        Storage::disk(self::LOCAL_DISK)->assertExists((string) $backup->local_path);
        Storage::disk(self::REMOTE_DISK)->assertExists((string) $backup->remote_path);
        $this->assertSame('fake-dump', Storage::disk(self::REMOTE_DISK)->get((string) $backup->remote_path));
    }

    public function test_remote_only_success_verifies_the_temp_dump_and_stores_checksum_and_verified_at(): void
    {
        $this->settings(['remote_enabled' => true]);

        $backup = $this->makeBackup(['destination' => 'remote']);

        $backup = $this->runBackup($backup);

        $expectedSha = hash('sha256', 'fake-dump');

        $this->assertSame('success', $backup->status);
        $this->assertNull($backup->local_path);
        $this->assertNotNull($backup->remote_path);
        $this->assertSame($expectedSha, $backup->sha256);
        $this->assertNotNull($backup->verified_at);
        $this->assertCount(1, $this->dumper->paths);
        $this->assertCount(1, $this->dumper->verifiedPaths);
        $this->assertStringStartsWith($this->backupTempDirectory.'/', $this->dumper->verifiedPaths[0]);
        $this->assertSame([], $this->tempFiles());
        Storage::disk(self::REMOTE_DISK)->assertExists((string) $backup->remote_path);
    }

    public function test_local_verification_failure_cleans_up_and_marks_failed_with_one_audit_row(): void
    {
        $this->dumper->verifyError = new RuntimeException('Verifikasi berkas backup gagal.');
        $backup = $this->makeBackup(['destination' => 'local']);

        $backup = $this->runBackup($backup);

        $this->assertSame('failed', $backup->status);
        $this->assertSame('Verifikasi berkas backup gagal.', $backup->error);
        $this->assertNull($backup->local_path);
        $this->assertNull($backup->remote_path);
        $this->assertNull($backup->size_bytes);
        $this->assertNull($backup->sha256);
        $this->assertNull($backup->verified_at);
        $this->assertSame([], Storage::disk(self::LOCAL_DISK)->allFiles());
        $this->assertSame([], $this->tempFiles());
        $this->assertArrayNotHasKey('pending_local', $backup->meta);
        $this->assertArrayNotHasKey('pending_temp', $backup->meta);
        $this->assertDatabaseCount('activity_logs', 1);

        $log = ActivityLog::query()->where('action', 'BACKUP')->sole();

        $this->assertSame('failed', $log->payload['status']);
        $this->assertSame('Verifikasi berkas backup gagal.', $log->payload['error']);
    }

    public function test_remote_only_verification_failure_cleans_temp_and_marks_failed_with_one_audit_row(): void
    {
        $this->settings(['remote_enabled' => true]);
        $this->dumper->verifyError = new RuntimeException('Verifikasi berkas backup gagal.');

        $backup = $this->makeBackup(['destination' => 'remote']);

        $backup = $this->runBackup($backup);

        $this->assertSame('failed', $backup->status);
        $this->assertSame('Verifikasi berkas backup gagal.', $backup->error);
        $this->assertNull($backup->local_path);
        $this->assertNull($backup->remote_path);
        $this->assertNull($backup->size_bytes);
        $this->assertNull($backup->sha256);
        $this->assertNull($backup->verified_at);
        $this->assertCount(1, $this->dumper->verifiedPaths);
        $this->assertSame([], $this->tempFiles());
        $this->assertSame([], Storage::disk(self::REMOTE_DISK)->allFiles());
        $this->assertArrayNotHasKey('pending_temp', $backup->meta);
        $this->assertDatabaseCount('activity_logs', 1);

        $log = ActivityLog::query()->where('action', 'BACKUP')->sole();

        $this->assertSame('failed', $log->payload['status']);
        $this->assertSame('Verifikasi berkas backup gagal.', $log->payload['error']);
    }

    public function test_local_checksum_failure_is_handled_as_a_failed_backup(): void
    {
        $this->dumper->deleteOnVerify = true;
        $backup = $this->makeBackup(['destination' => 'local']);

        $backup = $this->runBackup($backup);

        $this->assertSame('failed', $backup->status);
        $this->assertSame('Gagal menghitung checksum SHA-256 berkas backup.', $backup->error);
        $this->assertNull($backup->local_path);
        $this->assertNull($backup->size_bytes);
        $this->assertNull($backup->sha256);
        $this->assertNull($backup->verified_at);
        $this->assertSame([], Storage::disk(self::LOCAL_DISK)->allFiles());
        $this->assertDatabaseCount('activity_logs', 1);
    }

    public function test_remote_upload_failure_after_local_success_keeps_partial_checksum_and_verified_at(): void
    {
        $this->settings(['remote_enabled' => true]);
        $this->breakRemoteDisk();

        $backup = $this->makeBackup(['destination' => 'both']);

        $backup = $this->runBackup($backup);

        $expectedSha = hash('sha256', 'fake-dump');

        $this->assertSame('partial', $backup->status);
        $this->assertNotNull($backup->local_path);
        $this->assertNull($backup->remote_path);
        $this->assertNotNull($backup->error);
        $this->assertSame($expectedSha, $backup->sha256);
        $this->assertNotNull($backup->verified_at);
        $this->assertCount(1, $this->dumper->verifiedPaths);
        Storage::disk(self::LOCAL_DISK)->assertExists((string) $backup->local_path);
        $this->assertSame('fake-dump', Storage::disk(self::LOCAL_DISK)->get((string) $backup->local_path));
        $this->assertDatabaseCount('activity_logs', 1);

        $log = ActivityLog::query()->where('action', 'BACKUP')->sole();

        $this->assertSame('partial', $log->payload['status']);
    }

    public function test_failure_clears_stored_checksum_and_verified_at_and_keeps_one_audit_row(): void
    {
        $backup = $this->makeBackup([
            'status' => 'running',
            'started_at' => now(),
            'sha256' => hash('sha256', 'stale-dump'),
            'verified_at' => now(),
        ]);

        $service = app(BackupService::class);
        $service->fail($backup->id, new RuntimeException('worker failed'));

        $backup->refresh();

        $this->assertSame('failed', $backup->status);
        $this->assertNull($backup->sha256);
        $this->assertNull($backup->verified_at);
        $this->assertSame('worker failed', $backup->error);
        $this->assertDatabaseCount('activity_logs', 1);

        $service->fail($backup->id, new RuntimeException('a second failure'));

        $backup->refresh();

        $this->assertSame('worker failed', $backup->error);
        $this->assertDatabaseCount('activity_logs', 1);
    }

    public function test_dispatch_failure_leaves_checksum_and_verified_at_null(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'branch_id' => null]);
        $this->settings(['remote_enabled' => false]);
        $this->app->instance(BackupDispatcher::class, new class implements BackupDispatcher
        {
            public function dispatch(string $backupId): void
            {
                throw new RuntimeException('Queue tidak tersedia.');
            }
        });

        $this->actingAs($owner)
            ->postJson('/api/v1/backups')
            ->assertStatus(500);

        $backup = Backup::query()->sole();

        $this->assertSame('failed', $backup->status);
        $this->assertNull($backup->sha256);
        $this->assertNull($backup->verified_at);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function settings(array $overrides = []): BackupSetting
    {
        $settings = BackupSetting::current();
        $settings->forceFill($overrides)->save();

        return $settings;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeBackup(array $attributes = []): Backup
    {
        return Backup::query()->create(array_merge([
            'trigger' => 'manual',
            'destination' => 'local',
            'status' => 'queued',
            'filename' => 'pending',
        ], $attributes));
    }

    private function runBackup(Backup $backup): Backup
    {
        RunBackup::dispatchSync($backup->id);

        return $backup->refresh();
    }

    /**
     * Point the remote disk at a regular file so every write fails.
     */
    private function breakRemoteDisk(): void
    {
        $root = $this->tempDirectory.'/broken-remote-root';

        File::ensureDirectoryExists($this->tempDirectory);
        file_put_contents($root, 'not-a-directory');

        config(['filesystems.disks.'.self::REMOTE_DISK => array_merge(self::REMOTE_CONFIG, [
            'driver' => 'local',
            'root' => $root,
            'throw' => true,
            'lazy_root_creation' => true,
        ])]);

        Storage::forgetDisk(self::REMOTE_DISK);
    }

    /**
     * @return list<string>
     */
    private function tempFiles(): array
    {
        if (! File::isDirectory($this->backupTempDirectory)) {
            return [];
        }

        return array_map(
            static fn ($file): string => $file->getPathname(),
            File::allFiles($this->backupTempDirectory),
        );
    }
}

final class FakeVerificationDumper implements DatabaseDumper
{
    public ?Throwable $verifyError = null;

    public bool $deleteOnVerify = false;

    /** @var list<string> */
    public array $paths = [];

    /** @var list<string> */
    public array $verifiedPaths = [];

    public function dump(string $absolutePath): void
    {
        $this->paths[] = $absolutePath;

        if (file_put_contents($absolutePath, 'fake-dump') === false) {
            throw new RuntimeException('The fake dumper could not write '.$absolutePath);
        }
    }

    public function verify(string $absolutePath): void
    {
        $this->verifiedPaths[] = $absolutePath;

        if ($this->deleteOnVerify) {
            unlink($absolutePath);
        }

        if ($this->verifyError !== null) {
            throw $this->verifyError;
        }
    }
}
