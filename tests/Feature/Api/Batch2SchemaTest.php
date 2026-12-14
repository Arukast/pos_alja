<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Backup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Batch2SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_table_has_security_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('users', [
            'must_change_password',
            'last_login_at',
            'session_version',
        ]));

        $columns = collect(Schema::getColumns('users'))->keyBy('name');

        $this->assertFalse((bool) $columns->get('must_change_password')['nullable']);
        $this->assertTrue((bool) $columns->get('last_login_at')['nullable']);
        $this->assertFalse((bool) $columns->get('session_version')['nullable']);
    }

    public function test_user_factory_defaults_and_model_casts(): void
    {
        $defaults = User::factory()->create();
        $defaults->refresh();

        $this->assertFalse($defaults->must_change_password);
        $this->assertSame(1, $defaults->session_version);
        $this->assertNull($defaults->last_login_at);

        $loginAt = Carbon::parse('2026-12-15 08:30:00');
        $custom = User::factory()->create([
            'must_change_password' => true,
            'session_version' => 3,
            'last_login_at' => $loginAt,
        ]);
        $custom->refresh();

        $this->assertTrue($custom->must_change_password);
        $this->assertSame(3, $custom->session_version);
        $this->assertInstanceOf(Carbon::class, $custom->last_login_at);
        $this->assertTrue($custom->last_login_at->equalTo($loginAt));
    }

    public function test_activity_logs_table_has_request_meta_columns_and_indexes(): void
    {
        $this->assertTrue(Schema::hasColumns('activity_logs', [
            'ip_address',
            'user_agent',
        ]));

        $columns = collect(Schema::getColumns('activity_logs'))->keyBy('name');

        $this->assertTrue((bool) $columns->get('ip_address')['nullable']);
        $this->assertTrue((bool) $columns->get('user_agent')['nullable']);

        $indexNames = collect(Schema::getIndexes('activity_logs'))->pluck('name')->all();

        foreach ([
            'activity_logs_branch_id_index',
            'activity_logs_action_index',
            'activity_logs_model_type_index',
        ] as $indexName) {
            $this->assertContains($indexName, $indexNames, "Expected index {$indexName} on activity_logs.");
        }
    }

    public function test_activity_log_accepts_request_meta_fields_and_keeps_payload_cast(): void
    {
        $log = ActivityLog::create([
            'username' => 'owner',
            'role' => 'owner',
            'action' => 'LOGIN',
            'description' => 'Masuk ke sistem: owner',
            'model_type' => User::class,
            'payload' => ['attempted_username' => 'owner'],
            'ip_address' => '203.0.113.10',
            'user_agent' => 'Feature-Test/1.0',
        ]);
        $log->refresh();

        $this->assertSame('203.0.113.10', $log->ip_address);
        $this->assertSame('Feature-Test/1.0', $log->user_agent);
        $this->assertSame(['attempted_username' => 'owner'], $log->payload);
    }

    public function test_backups_table_has_verification_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('backups', [
            'sha256',
            'verified_at',
        ]));

        $columns = collect(Schema::getColumns('backups'))->keyBy('name');

        $this->assertTrue((bool) $columns->get('sha256')['nullable']);
        $this->assertTrue((bool) $columns->get('verified_at')['nullable']);
    }

    public function test_backup_accepts_verification_fields_and_casts_verified_at(): void
    {
        $verifiedAt = Carbon::parse('2026-12-15 02:05:00');
        $backup = Backup::create([
            'trigger' => 'manual',
            'destination' => 'local',
            'status' => 'success',
            'sha256' => str_repeat('a', 64),
            'verified_at' => $verifiedAt,
        ]);
        $backup->refresh();

        $this->assertSame(str_repeat('a', 64), $backup->sha256);
        $this->assertInstanceOf(Carbon::class, $backup->verified_at);
        $this->assertTrue($backup->verified_at->equalTo($verifiedAt));
    }

    public function test_backup_config_exposes_batch_two_keys_with_defaults(): void
    {
        $this->assertSame(30, config('backup.stale_minutes'));
        $this->assertTrue(config('backup.verify_dump'));
        $this->assertSame('pg_restore', config('backup.pg_restore_binary'));
    }

    public function test_batch_two_migrations_are_reversible(): void
    {
        $usersMigration = require database_path('migrations/2026_12_15_000001_add_security_columns_to_users_table.php');
        $activityLogsMigration = require database_path('migrations/2026_12_15_000002_add_request_meta_and_indexes_to_activity_logs_table.php');
        $backupsMigration = require database_path('migrations/2026_12_15_000003_add_verification_columns_to_backups_table.php');

        $usersMigration->down();
        $this->assertFalse(Schema::hasColumns('users', [
            'must_change_password',
            'last_login_at',
            'session_version',
        ]));
        $usersMigration->up();
        $this->assertTrue(Schema::hasColumns('users', [
            'must_change_password',
            'last_login_at',
            'session_version',
        ]));

        $activityLogsMigration->down();
        $this->assertFalse(Schema::hasColumns('activity_logs', [
            'ip_address',
            'user_agent',
        ]));
        $this->assertFalse(Schema::hasIndex('activity_logs', 'activity_logs_branch_id_index'));
        $this->assertFalse(Schema::hasIndex('activity_logs', 'activity_logs_action_index'));
        $this->assertFalse(Schema::hasIndex('activity_logs', 'activity_logs_model_type_index'));
        $activityLogsMigration->up();
        $this->assertTrue(Schema::hasColumns('activity_logs', [
            'ip_address',
            'user_agent',
        ]));
        $this->assertTrue(Schema::hasIndex('activity_logs', 'activity_logs_branch_id_index'));
        $this->assertTrue(Schema::hasIndex('activity_logs', 'activity_logs_action_index'));
        $this->assertTrue(Schema::hasIndex('activity_logs', 'activity_logs_model_type_index'));

        $backupsMigration->down();
        $this->assertFalse(Schema::hasColumns('backups', [
            'sha256',
            'verified_at',
        ]));
        $backupsMigration->up();
        $this->assertTrue(Schema::hasColumns('backups', [
            'sha256',
            'verified_at',
        ]));
    }
}
