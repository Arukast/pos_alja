<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class AuditRequestMetaTest extends TestCase
{
    use RefreshDatabase;

    public function test_http_request_records_ip_and_truncated_user_agent(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'branch_id' => null,
        ]);

        $this->actingAs($owner)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
            ->withHeader('User-Agent', str_repeat('A', 600))
            ->postJson('/api/v1/categories', ['name' => 'Meta Category'])
            ->assertCreated();

        $log = ActivityLog::query()
            ->where('action', AuditLogger::CREATE)
            ->where('model_type', ProductCategory::class)
            ->sole();

        $this->assertSame('203.0.113.5', $log->ip_address);
        $this->assertSame(str_repeat('A', 512), $log->user_agent);
        $this->assertSame(512, strlen((string) $log->user_agent));
    }

    public function test_record_without_bound_request_writes_null_request_meta(): void
    {
        $this->app->forgetInstance('request');

        $log = app(AuditLogger::class)->record(null, 'BACKUP', 'Menjalankan backup');

        $this->assertNull($log->ip_address);
        $this->assertNull($log->user_agent);
    }

    public function test_console_command_writes_null_request_meta(): void
    {
        $this->app->forgetInstance('request');

        Artisan::command('audit-meta:probe', function (): void {
            app(AuditLogger::class)->record(null, AuditLogger::PRUNE, 'Menjalankan pembersihan');
        });

        $this->artisan('audit-meta:probe')->assertSuccessful();

        $log = ActivityLog::query()
            ->where('action', AuditLogger::PRUNE)
            ->sole();

        $this->assertNull($log->ip_address);
        $this->assertNull($log->user_agent);
    }
}
