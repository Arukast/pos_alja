<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\ProductCategory;
use App\Models\StockLedger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class StockLedgerApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    private Material $materialA;

    private Material $materialB;

    private StockLedger $ownLedger;

    private StockLedger $foreignLedger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Cabang Satu');
        $this->branchOne->update(['code' => 'B1']);

        $this->branchTwo = $this->branch('Cabang Dua');
        $this->branchTwo->update(['code' => 'B2']);

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);

        $this->materialA = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $this->category->id,
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 15000,
        ]);

        $this->materialB = Material::create([
            'name' => 'Kertas HVS',
            'product_category_id' => $this->category->id,
            'unit' => 'lembar',
            'cost' => 500,
            'price' => 1000,
        ]);

        $this->ownLedger = $this->ledger([
            'branch_id' => $this->branchOne->id,
            'material_id' => $this->materialA->id,
            'type' => 'purchase',
            'reason' => 'Pembelian bahan baku',
            'user_id' => $this->manager->id,
            'logged_at' => now()->subDay()->toDateTimeString(),
            'initial_stock' => 0,
            'added_stock' => 10,
            'used_stock' => 0,
            'wasted_stock' => 0,
            'remaining_stock' => 10,
            'notes' => 'Stok cabang satu',
        ]);

        $this->foreignLedger = $this->ledger([
            'branch_id' => $this->branchTwo->id,
            'material_id' => $this->materialB->id,
            'type' => 'usage',
            'reason' => 'Foreign secret',
            'user_id' => $this->manager->id,
            'logged_at' => now()->toDateTimeString(),
            'initial_stock' => 5,
            'added_stock' => 0,
            'used_stock' => 2,
            'wasted_stock' => 0,
            'remaining_stock' => 3,
            'notes' => 'Catatan cabang dua',
        ]);
    }

    public function test_guest_gets_401_on_ledger_index_and_export(): void
    {
        $this->getJson('/api/v1/stock-ledgers')->assertUnauthorized();
        $this->getJson('/api/v1/stock-ledgers/export?format=csv')->assertUnauthorized();
    }

    public function test_cashier_designer_production_get_403_on_ledger_index_and_export(): void
    {
        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/stock-ledgers')
                ->assertForbidden();

            $this->actingAs($actor)
                ->getJson('/api/v1/stock-ledgers/export?format=csv')
                ->assertForbidden();
        }
    }

    public function test_branchless_manager_gets_403_on_ledger_index_and_export(): void
    {
        $branchless = $this->user('manager', null);

        $this->actingAs($branchless)
            ->getJson('/api/v1/stock-ledgers')
            ->assertForbidden();

        $this->actingAs($branchless)
            ->getJson('/api/v1/stock-ledgers/export?format=csv')
            ->assertForbidden();
    }

    public function test_manager_foreign_branch_id_is_ignored_on_index_but_403_on_export(): void
    {
        $foreign = $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->ownLedger->id);

        $this->assertNotSame($this->foreignLedger->id, $foreign->json('data.0.id'));

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers?branch_id=all')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->ownLedger->id);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers/export?format=csv&branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers/export?format=csv&branch_id=all')
            ->assertForbidden();

        $omitted = $this->actingAs($this->manager)
            ->get('/api/v1/stock-ledgers/export?format=csv')
            ->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $omitted->headers->get('Content-Type'));
        $content = $omitted->streamedContent();
        $this->assertStringContainsString('Pembelian bahan baku', $content);
        $this->assertStringNotContainsString('Foreign secret', $content);

        $ownBranch = $this->actingAs($this->manager)
            ->get('/api/v1/stock-ledgers/export?format=csv&branch_id='.$this->branchOne->id)
            ->assertOk();
        $this->assertStringContainsString('Pembelian bahan baku', $ownBranch->streamedContent());

        $this->actingAs($this->user('manager', null))
            ->getJson('/api/v1/stock-ledgers/export?format=csv')
            ->assertForbidden();
    }

    public function test_owner_index_filters_and_rejects_malformed_unknown_branch(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id=all')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->ownLedger->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id='.(string) Str::uuid())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id=all&sort=logged_at')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->ownLedger->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?branch_id=all&sort=logged_at&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->foreignLedger->id);

        $materialMatched = Material::create([
            'name' => 'Special Foil 99',
            'product_category_id' => $this->category->id,
            'unit' => 'm2',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $materialLedger = $this->ledger([
            'branch_id' => $this->branchOne->id,
            'material_id' => $materialMatched->id,
            'type' => 'purchase',
            'reason' => 'Pembelian rutin',
            'user_id' => $this->manager->id,
            'logged_at' => now()->subDays(20)->toDateTimeString(),
            'initial_stock' => 0,
            'added_stock' => 4,
            'used_stock' => 0,
            'wasted_stock' => 0,
            'remaining_stock' => 4,
            'notes' => 'Tidak cocok',
        ]);

        $reasonLedger = $this->ledger([
            'branch_id' => $this->branchOne->id,
            'material_id' => $this->materialA->id,
            'type' => 'purchase_void',
            'reason' => 'Restok Khusus 99',
            'user_id' => $this->manager->id,
            'logged_at' => now()->subDays(10)->setTime(8, 0)->toDateTimeString(),
            'initial_stock' => 10,
            'added_stock' => 0,
            'used_stock' => 2,
            'wasted_stock' => 0,
            'remaining_stock' => 8,
            'notes' => 'Tidak cocok',
        ]);

        $notesLedger = $this->ledger([
            'branch_id' => $this->branchOne->id,
            'material_id' => $this->materialA->id,
            'type' => 'opname',
            'reason' => 'Opname rutin',
            'user_id' => $this->manager->id,
            'logged_at' => now()->subDays(5)->setTime(9, 30)->toDateTimeString(),
            'initial_stock' => 8,
            'added_stock' => 0,
            'used_stock' => 0,
            'wasted_stock' => 0,
            'remaining_stock' => 8,
            'notes' => 'Catatan Uji 99',
        ]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?material_id='.$materialMatched->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $materialLedger->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?type=purchase_void')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reasonLedger->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?type=opname')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $notesLedger->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?type=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $targetDate = now()->subDays(5)->toDateString();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?from='.$targetDate.'&to='.$targetDate)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $notesLedger->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?from='.$targetDate.'&to='.now()->subDays(10)->toDateString())
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?search=special%20foil%2099')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $materialLedger->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?search=restok%20khusus%2099')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reasonLedger->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?search=catatan%20uji%2099')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $notesLedger->id);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers?search=Foreign')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers?per_page=abc')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_export_xlsx_and_csv_neutralize_formulas_and_audit_once_per_export(): void
    {
        $this->getJson('/api/v1/stock-ledgers/export?format=csv')->assertUnauthorized();

        $this->ownLedger->update([
            'notes' => '=HYPERLINK("http://evil")',
            'reason' => '=SUM(A1)',
        ]);

        $beforeOwnerAll = ActivityLog::query()->pluck('id')->all();

        $csvResponse = $this->actingAs($this->owner)
            ->get('/api/v1/stock-ledgers/export?format=csv&branch_id=all')
            ->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $csvResponse->headers->get('Content-Type'));
        $this->assertSame(
            'attachment; filename="buku-stok-all.csv"',
            $csvResponse->headers->get('Content-Disposition')
        );

        $csv = $csvResponse->streamedContent();

        foreach ([
            'Tanggal',
            'Cabang',
            'Bahan',
            'Satuan',
            'Tipe',
            'Alasan',
            'Pengguna',
            'Stok Awal',
            'Masuk',
            'Keluar',
            'Terbuang',
            'Tersisa',
            'Catatan',
        ] as $header) {
            $this->assertStringContainsString($header, $csv);
        }

        $this->assertStringContainsString("'=HYPERLINK(", $csv);
        $this->assertStringContainsString("'=SUM(", $csv);
        $this->assertStringContainsString('0.00,10.00,0.00,0.00,10.00', $csv);
        $this->assertStringNotContainsString("'0.00", $csv);
        $this->assertStringNotContainsString("'10.00", $csv);

        $ownerAllLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerAll)->get();
        $this->assertCount(1, $ownerAllLogs);
        $ownerAllLog = $ownerAllLogs->firstOrFail();
        $this->assertSame('EXPORT', $ownerAllLog->action);
        $this->assertSame($this->owner->id, $ownerAllLog->user_id);
        $this->assertSame('stock-ledgers', $ownerAllLog->payload['report_type'] ?? null);
        $this->assertSame('csv', $ownerAllLog->payload['format'] ?? null);
        $this->assertNull($ownerAllLog->branch_id);
        $this->assertSame('all', $ownerAllLog->payload['branch_id'] ?? null);

        $beforeOwnerXlsx = ActivityLog::query()->pluck('id')->all();

        $xlsxResponse = $this->actingAs($this->owner)
            ->get('/api/v1/stock-ledgers/export?format=xlsx&branch_id=all')
            ->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsxResponse->headers->get('Content-Type')
        );
        $this->assertSame(
            'attachment; filename="buku-stok-all.xlsx"',
            $xlsxResponse->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('PK', $xlsxResponse->streamedContent());

        $ownerXlsxLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerXlsx)->get();
        $this->assertCount(1, $ownerXlsxLogs);
        $this->assertSame('xlsx', $ownerXlsxLogs->firstOrFail()->payload['format'] ?? null);

        $beforeOwnerBranch = ActivityLog::query()->pluck('id')->all();

        $branchResponse = $this->actingAs($this->owner)
            ->get('/api/v1/stock-ledgers/export?format=csv&branch_id='.$this->branchOne->id)
            ->assertOk();

        $this->assertSame(
            'attachment; filename="buku-stok-b1.csv"',
            $branchResponse->headers->get('Content-Disposition')
        );

        $branchCsv = $branchResponse->streamedContent();
        $this->assertStringContainsString('Vinyl Roll', $branchCsv);
        $this->assertStringNotContainsString('Foreign secret', $branchCsv);
        $this->assertStringNotContainsString('Kertas HVS', $branchCsv);

        $ownerBranchLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerBranch)->get();
        $this->assertCount(1, $ownerBranchLogs);
        $ownerBranchLog = $ownerBranchLogs->firstOrFail();
        $this->assertSame('EXPORT', $ownerBranchLog->action);
        $this->assertSame($this->branchOne->id, $ownerBranchLog->branch_id);
        $this->assertSame($this->branchOne->id, $ownerBranchLog->payload['branch_id'] ?? null);
        $this->assertSame('stock-ledgers', $ownerBranchLog->payload['report_type'] ?? null);

        $beforeManager = ActivityLog::query()->pluck('id')->all();

        $managerResponse = $this->actingAs($this->manager)
            ->get('/api/v1/stock-ledgers/export?format=csv')
            ->assertOk();

        $this->assertSame(
            'attachment; filename="buku-stok-b1.csv"',
            $managerResponse->headers->get('Content-Disposition')
        );
        $this->assertStringNotContainsString('Foreign secret', $managerResponse->streamedContent());

        $managerLogs = ActivityLog::query()->whereNotIn('id', $beforeManager)->get();
        $this->assertCount(1, $managerLogs);
        $managerLog = $managerLogs->firstOrFail();
        $this->assertSame('EXPORT', $managerLog->action);
        $this->assertSame('manager', $managerLog->role);
        $this->assertSame($this->branchOne->id, $managerLog->branch_id);
        $this->assertSame($this->branchOne->id, $managerLog->payload['branch_id'] ?? null);
        $this->assertSame('stock-ledgers', $managerLog->payload['report_type'] ?? null);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers/export?branch_id=all')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/stock-ledgers/export?format=pdf&branch_id=all')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/stock-ledgers/export?format=csv')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/stock-ledgers/export?format=csv&branch_id='.$this->branchTwo->id)
            ->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function ledger(array $attributes): StockLedger
    {
        return StockLedger::create($attributes);
    }
}
