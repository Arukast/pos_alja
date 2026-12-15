<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Backup;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BackupListFilterApiTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->owner = User::factory()->create(['role' => 'owner', 'branch_id' => null]);
        $this->manager = User::factory()->create(['role' => 'manager', 'branch_id' => $branch->id]);

        Storage::fake('backups-local');
        Storage::fake('backups-s3');
    }

    public function test_guest_cannot_list_filtered_backups_or_start_a_backup(): void
    {
        $this->getJson('/api/v1/backups?status=success')->assertUnauthorized();
        $this->getJson('/api/v1/backups?sort=size_bytes&direction=desc')->assertUnauthorized();
        $this->postJson('/api/v1/backups')->assertUnauthorized();
    }

    public function test_non_owner_cannot_list_filtered_backups_or_start_a_backup(): void
    {
        foreach ([
            '/api/v1/backups?status=success',
            '/api/v1/backups?trigger=scheduled',
            '/api/v1/backups?is_pinned=1',
            '/api/v1/backups?sort=size_bytes&direction=desc',
        ] as $url) {
            $this->actingAs($this->manager)->getJson($url)->assertForbidden();
        }

        $this->actingAs($this->manager)->postJson('/api/v1/backups')->assertForbidden();
    }

    public function test_owner_filters_backups_by_status_trigger_and_is_pinned(): void
    {
        $queued = $this->backup([
            'trigger' => 'manual',
            'status' => 'queued',
            'is_pinned' => true,
            'size_bytes' => 100,
        ]);
        $running = $this->backup([
            'trigger' => 'manual',
            'status' => 'running',
            'is_pinned' => false,
            'size_bytes' => 200,
        ]);
        $success = $this->backup([
            'trigger' => 'scheduled',
            'status' => 'success',
            'is_pinned' => false,
            'size_bytes' => 300,
        ]);
        $partial = $this->backup([
            'trigger' => 'scheduled',
            'status' => 'partial',
            'is_pinned' => true,
            'size_bytes' => 400,
        ]);
        $failed = $this->backup([
            'trigger' => 'scheduled',
            'status' => 'failed',
            'is_pinned' => false,
            'size_bytes' => 500,
        ]);

        foreach ([
            'queued' => $queued,
            'running' => $running,
            'success' => $success,
            'partial' => $partial,
            'failed' => $failed,
        ] as $status => $backup) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/backups?status='.$status)
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $backup->id);
        }

        $manual = $this->actingAs($this->owner)
            ->getJson('/api/v1/backups?trigger=manual')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [$queued->id, $running->id],
            collect($manual->json('data'))->pluck('id')->all(),
        );

        $scheduled = $this->actingAs($this->owner)
            ->getJson('/api/v1/backups?trigger=scheduled')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->assertEqualsCanonicalizing(
            [$success->id, $partial->id, $failed->id],
            collect($scheduled->json('data'))->pluck('id')->all(),
        );

        foreach ([
            ['1', true],
            ['true', true],
            ['0', false],
            ['false', false],
        ] as [$value, $pinned]) {
            $response = $this->actingAs($this->owner)
                ->getJson('/api/v1/backups?is_pinned='.$value)
                ->assertOk();

            $expected = $pinned
                ? [$queued->id, $partial->id]
                : [$running->id, $success->id, $failed->id];

            $this->assertEqualsCanonicalizing(
                $expected,
                collect($response->json('data'))->pluck('id')->all(),
            );
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/backups?status=partial&trigger=scheduled&is_pinned=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $partial->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/backups?status=success&is_pinned=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_invalid_backup_list_filters_return_422(): void
    {
        foreach ([
            'status=unknown' => 'status',
            'trigger=unknown' => 'trigger',
            'is_pinned=maybe' => 'is_pinned',
            'per_page=0' => 'per_page',
            'per_page=51' => 'per_page',
        ] as $query => $errorKey) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/backups?'.$query)
                ->assertStatus(422)
                ->assertJsonValidationErrors($errorKey);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/backups?per_page=50')
            ->assertOk();
    }

    public function test_owner_sorts_backups_by_size_bytes_in_both_directions(): void
    {
        $small = $this->backup([
            'size_bytes' => 100,
            'created_at' => now()->subMinutes(1),
            'updated_at' => now()->subMinutes(1),
        ]);
        $large = $this->backup([
            'size_bytes' => 300,
            'created_at' => now()->subMinutes(2),
            'updated_at' => now()->subMinutes(2),
        ]);
        $medium = $this->backup([
            'size_bytes' => 200,
            'created_at' => now()->subMinutes(3),
            'updated_at' => now()->subMinutes(3),
        ]);

        $ascending = $this->actingAs($this->owner)
            ->getJson('/api/v1/backups?sort=size_bytes&direction=asc')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->assertSame(
            [$small->id, $medium->id, $large->id],
            collect($ascending->json('data'))->pluck('id')->all(),
        );

        $descending = $this->actingAs($this->owner)
            ->getJson('/api/v1/backups?sort=size_bytes&direction=desc')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->assertSame(
            [$large->id, $medium->id, $small->id],
            collect($descending->json('data'))->pluck('id')->all(),
        );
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
            'size_bytes' => 9,
            'is_pinned' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }
}
