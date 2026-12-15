<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Backup;
use App\Models\BackupSetting;
use App\Models\Branch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class DashboardBackupAlertTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Branch One');
        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branch);
        $this->cashier = $this->user('cashier', $this->branch);
        $this->designer = $this->user('designer', $this->branch);
        $this->production = $this->user('production', $this->branch);

        config([
            'backup.schedule.local.enabled' => true,
            'backup.schedule.remote.enabled' => false,
            'backup.stale_minutes' => 30,
        ]);
    }

    public function test_owner_dashboard_alerts_when_the_latest_backup_failed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));
        $createdAt = CarbonImmutable::parse('2026-12-15 09:55:00', 'Asia/Jakarta');

        $backup = $this->backup([
            'status' => 'failed',
            'trigger' => 'scheduled',
            'error' => 'pg_dump gagal.',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        $response = $this->ownerDashboard();
        $alert = $response->json('backup_alert');

        $this->assertSame([
            'backup_id' => $backup->id,
            'status' => 'failed',
            'trigger' => 'scheduled',
            'created_at' => $backup->fresh()?->created_at?->toIso8601String(),
            'stale' => false,
            'error' => 'pg_dump gagal.',
        ], $alert);
    }

    public function test_owner_dashboard_alerts_when_the_latest_backup_is_partial(): void
    {
        $backup = $this->backup([
            'status' => 'partial',
            'trigger' => 'manual',
            'error' => 'Backup remote belum dikonfigurasi.',
        ]);

        $alert = $this->ownerDashboard()->json('backup_alert');

        $this->assertSame('partial', $alert['status']);
        $this->assertSame('manual', $alert['trigger']);
        $this->assertFalse($alert['stale']);
        $this->assertSame($backup->id, $alert['backup_id']);
        $this->assertSame('Backup remote belum dikonfigurasi.', $alert['error']);
    }

    public function test_owner_dashboard_has_no_alert_for_fresh_queued_or_running_backups(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));

        $backup = $this->backup([
            'status' => 'queued',
            'started_at' => null,
            'created_at' => now()->subMinutes(5),
            'updated_at' => now()->subMinutes(5),
        ]);

        $this->assertNull($this->ownerDashboard()->json('backup_alert'));

        $backup->forceFill([
            'status' => 'running',
            'started_at' => now()->subMinutes(4),
        ])->save();

        $this->assertNull($this->ownerDashboard()->json('backup_alert'));
    }

    public function test_owner_dashboard_alerts_for_stale_queued_or_running_backups(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));

        $backup = $this->backup([
            'status' => 'queued',
            'started_at' => null,
            'created_at' => now()->subMinutes(31),
            'updated_at' => now()->subMinutes(31),
        ]);

        $alert = $this->ownerDashboard()->json('backup_alert');

        $this->assertSame($backup->id, $alert['backup_id']);
        $this->assertSame('queued', $alert['status']);
        $this->assertTrue($alert['stale']);

        $backup->forceFill([
            'status' => 'running',
            'started_at' => now()->subMinutes(31),
        ])->save();

        $alert = $this->ownerDashboard()->json('backup_alert');

        $this->assertSame($backup->id, $alert['backup_id']);
        $this->assertSame('running', $alert['status']);
        $this->assertTrue($alert['stale']);
    }

    public function test_stale_check_uses_started_at_over_created_at_when_present(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));

        $backup = $this->backup([
            'status' => 'running',
            'created_at' => now()->subMinutes(1),
            'updated_at' => now()->subMinutes(1),
            'started_at' => now()->subMinutes(31),
        ]);

        $alert = $this->ownerDashboard()->json('backup_alert');

        $this->assertSame($backup->id, $alert['backup_id']);
        $this->assertTrue($alert['stale']);

        $backup->forceFill([
            'created_at' => now()->subMinutes(60),
            'started_at' => now()->subMinutes(1),
        ])->save();

        $this->assertNull($this->ownerDashboard()->json('backup_alert'));
    }

    public function test_owner_dashboard_has_no_alert_after_a_successful_backup(): void
    {
        $this->backup(['status' => 'success']);

        $this->assertNull($this->ownerDashboard()->json('backup_alert'));
    }

    public function test_owner_dashboard_has_no_alert_when_no_backups_exist(): void
    {
        $this->assertNull($this->ownerDashboard()->json('backup_alert'));
    }

    public function test_owner_dashboard_has_no_alert_when_config_defaults_disable_both_schedules(): void
    {
        config([
            'backup.schedule.local.enabled' => false,
            'backup.schedule.remote.enabled' => false,
        ]);

        $this->backup(['status' => 'failed', 'error' => 'pg_dump gagal.']);

        $this->assertNull($this->ownerDashboard()->json('backup_alert'));
    }

    public function test_owner_dashboard_has_no_alert_when_settings_disable_both_schedules(): void
    {
        config([
            'backup.schedule.local.enabled' => true,
            'backup.schedule.remote.enabled' => true,
        ]);

        $settings = BackupSetting::current();
        $settings->forceFill([
            'local_enabled' => false,
            'remote_enabled' => false,
        ])->save();

        $this->backup(['status' => 'failed', 'error' => 'pg_dump gagal.']);

        $this->assertNull($this->ownerDashboard()->json('backup_alert'));
    }

    public function test_owner_dashboard_uses_settings_schedule_flags_over_config_defaults(): void
    {
        config([
            'backup.schedule.local.enabled' => false,
            'backup.schedule.remote.enabled' => false,
        ]);

        $settings = BackupSetting::current();
        $settings->forceFill([
            'local_enabled' => true,
            'remote_enabled' => false,
        ])->save();

        $backup = $this->backup(['status' => 'failed', 'error' => 'pg_dump gagal.']);

        $alert = $this->ownerDashboard()->json('backup_alert');

        $this->assertSame($backup->id, $alert['backup_id']);
    }

    public function test_owner_dashboard_has_no_alert_when_latest_success_is_newer_than_older_failure(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));

        $this->backup([
            'status' => 'failed',
            'error' => 'pg_dump gagal.',
            'created_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
        ]);
        $this->backup([
            'status' => 'success',
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $this->assertNull($this->ownerDashboard()->json('backup_alert'));
    }

    public function test_owner_dashboard_alerts_for_latest_failure_after_older_success(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'Asia/Jakarta'));

        $this->backup([
            'status' => 'success',
            'created_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
        ]);
        $failed = $this->backup([
            'status' => 'failed',
            'error' => 'pg_dump gagal.',
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $alert = $this->ownerDashboard()->json('backup_alert');

        $this->assertSame($failed->id, $alert['backup_id']);
        $this->assertSame('failed', $alert['status']);
        $this->assertFalse($alert['stale']);
    }

    public function test_non_owner_dashboards_omit_backup_alert_key(): void
    {
        $this->backup(['status' => 'failed', 'error' => 'pg_dump gagal.']);

        foreach ([
            'manager' => $this->manager,
            'cashier' => $this->cashier,
            'designer' => $this->designer,
            'production' => $this->production,
        ] as $role => $user) {
            $response = $this->actingAs($user)
                ->getJson('/api/v1/dashboard')
                ->assertOk();

            $this->assertArrayNotHasKey('backup_alert', $response->json(), "Expected {$role} dashboard to omit backup_alert.");
            $response->assertJsonMissingPath('backup_alert');
        }
    }

    public function test_production_dashboard_remains_money_free_and_omits_backup_alert(): void
    {
        $this->backup(['status' => 'failed', 'error' => 'pg_dump gagal.']);

        $response = $this->actingAs($this->production)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonMissingPath('finance')
            ->assertJsonMissingPath('backup_alert');

        $forbiddenKeys = [
            'finance',
            'revenue',
            'cash_collected',
            'total_cost',
            'net_profit',
            'expenses',
            'receivables',
            'price',
            'cost',
            'profit',
            'grand_total',
            'subtotal',
            'discount',
            'unit_price',
            'unit_cost',
            'accounts_receivable',
            'total_profit',
            'dp_amount',
            'priority_fee',
            'selling_price',
            'base_cost',
            'backup_alert',
        ];

        $this->assertNoForbiddenKeys($response->json(), $forbiddenKeys);
    }

    private function ownerDashboard(): TestResponse
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard')
            ->assertOk();

        $this->assertArrayHasKey('backup_alert', $response->json());

        return $response;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function backup(array $overrides = []): Backup
    {
        return Backup::query()->forceCreate(array_merge([
            'trigger' => 'scheduled',
            'destination' => 'local',
            'status' => 'success',
            'filename' => 'pos_alja.dump',
            'local_path' => null,
            'remote_path' => null,
            'is_pinned' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $forbiddenKeys
     */
    private function assertNoForbiddenKeys(array $data, array $forbiddenKeys): void
    {
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, $forbiddenKeys, "Unexpected money or alert key [{$key}].");
            }

            if (is_array($value)) {
                $this->assertNoForbiddenKeys($value, $forbiddenKeys);
            }
        }
    }
}
