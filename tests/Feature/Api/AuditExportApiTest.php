<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\User;
use App\Modules\Audit\Support\AuditLogExporter;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class AuditExportApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const EXPORT_ROW_CAP = 50000;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $managerOne;

    private User $cashierOne;

    private User $designerTwo;

    private ActivityLog $ownLog;

    private ActivityLog $ownSystemLog;

    private ActivityLog $foreignLog;

    private ActivityLog $globalLog;

    private string $ownModelId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = Branch::create(['name' => 'Branch One', 'code' => 'B1']);
        $this->branchTwo = Branch::create(['name' => 'Branch Two', 'code' => 'B2']);
        $this->owner = $this->user('owner', null);
        $this->managerOne = $this->user('manager', $this->branchOne);
        $this->cashierOne = $this->user('cashier', $this->branchOne);
        $this->designerTwo = $this->user('designer', $this->branchTwo);

        $this->ownModelId = (string) Str::uuid();

        $this->ownLog = $this->createLog([
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->managerOne->id,
            'username' => 'alice',
            'role' => 'manager',
            'action' => 'CREATE',
            'description' => 'Created invoice',
            'model_type' => Invoice::class,
            'model_id' => $this->ownModelId,
            'payload' => ['invoice_number' => 'INV-1'],
            'ip_address' => '203.0.113.1',
            'user_agent' => 'Agent A',
            'created_at' => '2026-12-10 09:00:00',
        ]);

        $this->ownSystemLog = $this->createLog([
            'branch_id' => $this->branchOne->id,
            'user_id' => null,
            'username' => 'system',
            'role' => 'system',
            'action' => 'BACKUP',
            'description' => 'Backup selesai',
            'model_type' => null,
            'model_id' => null,
            'payload' => [],
            'ip_address' => null,
            'user_agent' => null,
            'created_at' => '2026-12-10 10:00:00',
        ]);

        $this->foreignLog = $this->createLog([
            'branch_id' => $this->branchTwo->id,
            'user_id' => $this->designerTwo->id,
            'username' => 'carol',
            'role' => 'designer',
            'action' => 'DELETE',
            'description' => 'Deleted order',
            'model_type' => Product::class,
            'payload' => ['before' => ['name' => 'X']],
            'ip_address' => '203.0.113.3',
            'user_agent' => 'Agent C',
            'created_at' => '2026-12-11 09:00:00',
        ]);

        $this->globalLog = $this->createLog([
            'branch_id' => null,
            'user_id' => $this->owner->id,
            'username' => 'owner',
            'role' => 'owner',
            'action' => 'LOGIN',
            'description' => 'Owner logged in',
            'model_type' => User::class,
            'model_id' => $this->owner->id,
            'payload' => ['remember' => true],
            'ip_address' => null,
            'user_agent' => null,
            'created_at' => '2026-12-12 08:00:00',
        ]);
    }

    public function test_export_requires_authentication_and_privileged_role(): void
    {
        $this->getJson('/api/v1/audit-logs/export?format=csv')->assertUnauthorized();

        foreach (['cashier', 'designer', 'production'] as $role) {
            $user = $this->user($role, $this->branchOne);

            $this->actingAs($user)
                ->getJson('/api/v1/audit-logs/export?format=csv')
                ->assertForbidden();
        }

        $branchlessManager = $this->user('manager', null);

        $this->actingAs($branchlessManager)
            ->getJson('/api/v1/audit-logs/export?format=csv')
            ->assertForbidden();
    }

    public function test_manager_cannot_export_all_branches_or_a_foreign_branch(): void
    {
        $this->actingAs($this->managerOne)
            ->getJson('/api/v1/audit-logs/export?format=csv&branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->managerOne)
            ->getJson('/api/v1/audit-logs/export?format=csv&branch_id='.$this->branchTwo->id)
            ->assertForbidden();
    }

    public function test_malformed_and_unknown_branch_filters_return_validation_errors(): void
    {
        foreach ([$this->managerOne, $this->owner] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/audit-logs/export?format=csv&branch_id=not-a-uuid')
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');

            $this->actingAs($actor)
                ->getJson('/api/v1/audit-logs/export?format=csv&branch_id='.Str::uuid())
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');
        }
    }

    public function test_export_validates_format_and_filters(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs/export')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs/export?format=pdf')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs/export?format=csv&role=superadmin')
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs/export?format=csv&user_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs/export?format=csv&from=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors('from');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs/export?format=csv&from=2026-12-12&to=2026-12-11')
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/audit-logs/export?format=csv&per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_manager_csv_export_contains_only_own_branch_rows_and_records_export_audit(): void
    {
        $today = now()->format('Y-m-d');

        $response = $this->actingAs($this->managerOne)
            ->get('/api/v1/audit-logs/export?format=csv')
            ->assertOk();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame(
            'attachment; filename="jejak-audit-b1-'.$today.'.csv"',
            $response->headers->get('Content-Disposition')
        );

        $content = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);

        $rows = $this->readCsv($content);
        $this->assertSame(
            ['Waktu', 'Cabang', 'Pengguna', 'Peran', 'Aksi', 'Entitas', 'Deskripsi', 'IP'],
            $rows[0]
        );

        $data = array_slice($rows, 1);
        $this->assertCount(2, $data);

        $this->assertSame([
            '2026-12-10 10:00:00',
            'Branch One',
            'Sistem',
            'system',
            'BACKUP',
            "'-",
            'Backup selesai',
            "'-",
        ], $data[0]);

        $this->assertSame([
            '2026-12-10 09:00:00',
            'Branch One',
            'alice',
            'manager',
            'CREATE',
            'Invoice ('.$this->ownModelId.')',
            'Created invoice',
            '203.0.113.1',
        ], $data[1]);

        $descriptions = array_column($data, 6);
        $this->assertNotContains($this->foreignLog->description, $descriptions);
        $this->assertNotContains($this->globalLog->description, $descriptions);

        $exportLog = ActivityLog::query()
            ->where('action', AuditLogger::EXPORT)
            ->where('user_id', $this->managerOne->id)
            ->first();

        $this->assertNotNull($exportLog);
        $this->assertSame($this->branchOne->id, $exportLog->branch_id);
        $this->assertSame('csv', $exportLog->payload['format'] ?? null);
        $this->assertSame($this->branchOne->id, $exportLog->payload['branch_id'] ?? null);
        $this->assertNull($exportLog->model_type);
        $this->assertNull($exportLog->model_id);
        $this->assertSame('Mengekspor jejak audit (CSV).', $exportLog->description);
        $this->assertNotContains($exportLog->description, $descriptions);
    }

    public function test_owner_global_csv_export_includes_global_rows_and_global_scope_filename(): void
    {
        $today = now()->format('Y-m-d');

        $response = $this->actingAs($this->owner)
            ->get('/api/v1/audit-logs/export?format=csv')
            ->assertOk();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame(
            'attachment; filename="jejak-audit-all-'.$today.'.csv"',
            $response->headers->get('Content-Disposition')
        );

        $rows = $this->readCsv($response->streamedContent());
        $data = array_slice($rows, 1);
        $this->assertCount(4, $data);

        $byDescription = [];
        foreach ($data as $row) {
            $byDescription[$row[6]] = $row;
        }

        $this->assertSame([
            '2026-12-12 08:00:00',
            'Global',
            'owner',
            'owner',
            'LOGIN',
            'User ('.$this->owner->id.')',
            'Owner logged in',
            "'-",
        ], $byDescription['Owner logged in']);

        $this->assertSame('Branch Two', $byDescription['Deleted order'][1]);
        $this->assertSame('Branch One', $byDescription['Backup selesai'][1]);

        $exportLog = ActivityLog::query()
            ->where('action', AuditLogger::EXPORT)
            ->where('user_id', $this->owner->id)
            ->first();

        $this->assertNotNull($exportLog);
        $this->assertNull($exportLog->branch_id);
        $this->assertSame('csv', $exportLog->payload['format'] ?? null);
        $this->assertArrayHasKey('branch_id', $exportLog->payload);
        $this->assertNull($exportLog->payload['branch_id']);
    }

    public function test_owner_branch_id_all_export_is_global_scope(): void
    {
        $today = now()->format('Y-m-d');

        $response = $this->actingAs($this->owner)
            ->get('/api/v1/audit-logs/export?format=csv&branch_id=all')
            ->assertOk();

        $this->assertSame(
            'attachment; filename="jejak-audit-all-'.$today.'.csv"',
            $response->headers->get('Content-Disposition')
        );

        $rows = $this->readCsv($response->streamedContent());
        $descriptions = array_column(array_slice($rows, 1), 6);
        $this->assertContains('Owner logged in', $descriptions);

        $exportLog = ActivityLog::query()
            ->where('action', AuditLogger::EXPORT)
            ->where('user_id', $this->owner->id)
            ->first();

        $this->assertNotNull($exportLog);
        $this->assertNull($exportLog->branch_id);
        $this->assertArrayHasKey('branch_id', $exportLog->payload);
        $this->assertNull($exportLog->payload['branch_id']);
    }

    public function test_owner_branch_uuid_export_scopes_rows_filename_and_audit_row(): void
    {
        $today = now()->format('Y-m-d');

        $response = $this->actingAs($this->owner)
            ->get('/api/v1/audit-logs/export?format=csv&branch_id='.$this->branchTwo->id)
            ->assertOk();

        $this->assertSame(
            'attachment; filename="jejak-audit-b2-'.$today.'.csv"',
            $response->headers->get('Content-Disposition')
        );

        $rows = $this->readCsv($response->streamedContent());
        $data = array_slice($rows, 1);
        $this->assertCount(1, $data);
        $this->assertSame([
            '2026-12-11 09:00:00',
            'Branch Two',
            'carol',
            'designer',
            'DELETE',
            'Product ('.$this->foreignLog->model_id.')',
            'Deleted order',
            '203.0.113.3',
        ], $data[0]);

        $exportLog = ActivityLog::query()
            ->where('action', AuditLogger::EXPORT)
            ->where('user_id', $this->owner->id)
            ->first();

        $this->assertNotNull($exportLog);
        $this->assertSame($this->branchTwo->id, $exportLog->branch_id);
        $this->assertSame('csv', $exportLog->payload['format'] ?? null);
        $this->assertSame($this->branchTwo->id, $exportLog->payload['branch_id'] ?? null);
    }

    public function test_csv_export_neutralizes_formula_injection_prefixes(): void
    {
        $dangerousDescriptions = [
            '=SUM(A1:A2)',
            '+SUM(A1:A2)',
            '-1+2',
            '@SUM(A1:A2)',
            "\t=1+1",
            "\r=1+1",
        ];

        foreach ($dangerousDescriptions as $index => $description) {
            $this->createLog([
                'branch_id' => $this->branchOne->id,
                'user_id' => $this->managerOne->id,
                'username' => 'alice',
                'role' => 'manager',
                'action' => 'CREATE',
                'description' => $description,
                'model_type' => Invoice::class,
                'created_at' => sprintf('2026-12-10 11:%02d:00', $index),
            ]);
        }

        $response = $this->actingAs($this->managerOne)
            ->get('/api/v1/audit-logs/export?format=csv')
            ->assertOk();

        $rows = $this->readCsv($response->streamedContent());
        $descriptions = array_column(array_slice($rows, 1), 6);

        foreach ($dangerousDescriptions as $description) {
            $neutralized = "'".$description;
            $this->assertTrue(
                in_array($neutralized, $descriptions, true),
                'Missing neutralized description: '.json_encode($description, JSON_THROW_ON_ERROR)
            );
            $this->assertFalse(in_array($description, $descriptions, true));
        }
    }

    public function test_xlsx_export_streams_spreadsheet_with_headers_and_neutralized_cells(): void
    {
        $this->createLog([
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->managerOne->id,
            'username' => 'alice',
            'role' => 'manager',
            'action' => 'CREATE',
            'description' => '=SUM(A1:A2)',
            'model_type' => Invoice::class,
            'created_at' => '2026-12-10 11:00:00',
        ]);

        $today = now()->format('Y-m-d');

        $response = $this->actingAs($this->managerOne)
            ->get('/api/v1/audit-logs/export?format=xlsx')
            ->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type')
        );
        $this->assertSame(
            'attachment; filename="jejak-audit-b1-'.$today.'.xlsx"',
            $response->headers->get('Content-Disposition')
        );

        $content = $response->streamedContent();
        $this->assertNotSame('', $content);
        $this->assertStringStartsWith('PK', $content);

        $rows = $this->readXlsx($content);
        $this->assertSame(
            ['Waktu', 'Cabang', 'Pengguna', 'Peran', 'Aksi', 'Entitas', 'Deskripsi', 'IP'],
            $rows[0]
        );

        $descriptions = array_column(array_slice($rows, 1), 6);
        $this->assertContains("'=SUM(A1:A2)", $descriptions);
        $this->assertNotContains('=SUM(A1:A2)', $descriptions);
    }

    public function test_exporter_caps_data_rows_at_max_rows_when_more_matching_logs_exist(): void
    {
        $this->seedBulkLogs(self::EXPORT_ROW_CAP + 1);

        $response = app(AuditLogExporter::class)->stream(
            ActivityLog::query()
                ->with('branch')
                ->orderByDesc('created_at')
                ->orderByDesc('id'),
            'csv',
            'audit-cap.csv',
        );

        ob_start();
        $response->sendContent();
        $content = ob_get_clean();
        $this->assertIsString($content);

        $this->assertSame(
            self::EXPORT_ROW_CAP,
            $this->countCsvDataRows($content)
        );
    }

    public function test_export_does_not_include_sensitive_payload_data(): void
    {
        $this->createLog([
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->managerOne->id,
            'username' => 'alice',
            'role' => 'manager',
            'action' => 'UPDATE',
            'description' => 'Normal activity',
            'model_type' => Invoice::class,
            'payload' => [
                'password' => 'SecretPass123!',
                'remember_token' => 'remember-token-xyz',
                'secret' => 'api-token-abc',
            ],
            'created_at' => '2026-12-10 11:00:00',
        ]);

        $response = $this->actingAs($this->managerOne)
            ->get('/api/v1/audit-logs/export?format=csv')
            ->assertOk();

        $content = $response->streamedContent();

        $this->assertStringNotContainsString('SecretPass123!', $content);
        $this->assertStringNotContainsString('remember-token-xyz', $content);
        $this->assertStringNotContainsString('api-token-abc', $content);
        $this->assertStringNotContainsString('remember_token', $content);
        $this->assertStringNotContainsString('user_agent', $content);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createLog(array $attributes): ActivityLog
    {
        $createdAt = (string) ($attributes['created_at'] ?? now()->format('Y-m-d H:i:s'));

        return ActivityLog::forceCreate(array_merge([
            'user_id' => null,
            'model_id' => (string) Str::uuid(),
            'payload' => [],
            'ip_address' => null,
            'user_agent' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ], $attributes));
    }

    private function seedBulkLogs(int $count): void
    {
        $timestamp = '2026-12-13 00:00:00';
        $batch = [];

        for ($index = 1; $index <= $count; $index++) {
            $batch[] = [
                'id' => sprintf('00000000-0000-4000-8000-%012d', $index),
                'username' => 'bulk',
                'role' => 'manager',
                'action' => 'CREATE',
                'description' => 'Bulk log '.$index,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];

            if (count($batch) === 100) {
                DB::table('activity_logs')->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table('activity_logs')->insert($batch);
        }
    }

    private function countCsvDataRows(string $content): int
    {
        $path = tempnam(sys_get_temp_dir(), 'audit_csv_count_');
        $this->assertIsString($path);
        file_put_contents($path, $content);

        $handle = fopen($path, 'rb');
        $this->assertIsResource($handle);

        $rows = 0;

        try {
            while (fgetcsv($handle, null, ',', '"', '') !== false) {
                $rows++;
            }
        } finally {
            fclose($handle);
            @unlink($path);
        }

        return $rows - 1;
    }

    /**
     * @return list<list<string>>
     */
    private function readCsv(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'audit_csv_test_');
        $this->assertIsString($path);
        file_put_contents($path, $content);

        $rows = [];
        $reader = new CsvReader;

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(
                        static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
                        $row->toArray(),
                    );
                }
            }
        } finally {
            $reader->close();
            @unlink($path);
        }

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private function readXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'audit_xlsx_test_');
        $this->assertIsString($path);
        file_put_contents($path, $content);

        $rows = [];
        $reader = new XlsxReader;

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(
                        static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
                        $row->toArray(),
                    );
                }
            }
        } finally {
            $reader->close();
            @unlink($path);
        }

        return $rows;
    }
}
