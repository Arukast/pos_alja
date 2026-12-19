<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class InventoryValuationApiTest extends TestCase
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

        $this->category = $this->makeCategory('Large Format');
    }

    public function test_guest_wrong_roles_branchless_and_cross_branch(): void
    {
        $this->getJson('/api/v1/inventory/valuation')->assertUnauthorized();
        $this->getJson('/api/v1/inventory/valuation/export?format=csv')->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/inventory/valuation')
                ->assertForbidden();

            $this->actingAs($actor)
                ->getJson('/api/v1/inventory/valuation/export?format=csv')
                ->assertForbidden();
        }

        $branchless = $this->user('manager', null);

        $this->actingAs($branchless)
            ->getJson('/api/v1/inventory/valuation')
            ->assertForbidden();

        $this->actingAs($branchless)
            ->getJson('/api/v1/inventory/valuation/export?format=csv')
            ->assertForbidden();

        foreach (['all', $this->branchTwo->id] as $branchId) {
            $this->actingAs($this->manager)
                ->getJson('/api/v1/inventory/valuation?branch_id='.$branchId)
                ->assertForbidden();

            $this->actingAs($this->manager)
                ->getJson('/api/v1/inventory/valuation/export?format=csv&branch_id='.$branchId)
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->getJson('/api/v1/inventory/valuation')
            ->assertOk();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/inventory/valuation?branch_id='.$this->branchOne->id)
            ->assertOk();

        $this->actingAs($this->manager)
            ->get('/api/v1/inventory/valuation/export?format=csv')
            ->assertOk();

        foreach (['not-a-uuid', (string) Str::uuid()] as $branchId) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/inventory/valuation?branch_id='.$branchId)
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');

            $this->actingAs($this->owner)
                ->getJson('/api/v1/inventory/valuation/export?format=csv&branch_id='.$branchId)
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all')
            ->assertOk();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id='.$this->branchOne->id)
            ->assertOk();
    }

    public function test_valuation_clamps_negative_stock_and_uses_effective_cost_and_filters(): void
    {
        $categoryA = $this->category;
        $categoryB = $this->makeCategory('Kertas');

        $vinyl = $this->makeMaterial('Vinyl Roll', $categoryA, 'm2', 10000);
        $vinylOne = $this->makeStock($vinyl, $this->branchOne, 10, 2, 12000);
        $vinylTwo = $this->makeStock($vinyl, $this->branchTwo, 5, 1);

        $paper = $this->makeMaterial('Kertas HVS', $categoryB, 'lembar', 500);
        $this->makeStock($paper, $this->branchOne, 20, 25);

        $negative = $this->makeMaterial('Vinyl Negatif', $categoryA, 'm2', 1000);
        $this->makeStock($negative, $this->branchOne, -3, 0);

        $other = $this->makeMaterial('Kertas Lain', $categoryB, 'lembar', 2000);
        $this->makeStock($other, $this->branchTwo, 10, 0);

        $deletedMaterial = $this->makeMaterial('Bahan Terhapus', $categoryA, 'm2', 100);
        $this->makeStock($deletedMaterial, $this->branchOne, 5, 0);
        $deletedMaterial->delete();

        $deletedBranch = $this->branch('Cabang Terhapus');
        $branchMaterial = $this->makeMaterial('Bahan Cabang Terhapus', $categoryA, 'm2', 100);
        $this->makeStock($branchMaterial, $deletedBranch, 7, 0);
        $deletedBranch->delete();

        $ownerAll = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all')
            ->assertOk()
            ->assertJsonPath('summary.total_value', '200000.00')
            ->assertJsonPath('summary.total_stock_rows', 5)
            ->assertJsonPath('summary.low_stock_count', 2)
            ->assertJsonPath('summary.negative_stock_count', 1)
            ->assertJsonCount(5, 'items.data');

        $ownerJson = $ownerAll->json();
        $this->assertIsArray($ownerJson);
        $this->assertArrayHasKey('by_branch', $ownerJson);

        $vinylOneRow = $this->rowFor($ownerJson['items']['data'], $vinyl->id, $this->branchOne->id);
        $this->assertSame('12000.00', $vinylOneRow['effective_cost']);
        $this->assertSame('120000.00', $vinylOneRow['total_value']);
        $this->assertSame('10.00', $vinylOneRow['current_stock']);
        $this->assertSame('2.00', $vinylOneRow['min_stock']);
        $this->assertSame('Cabang Satu', $vinylOneRow['branch_name']);
        $this->assertSame('Large Format', $vinylOneRow['category_name']);
        $this->assertSame('m2', $vinylOneRow['unit']);
        $this->assertTrue($vinylOneRow['is_active']);

        $vinylTwoRow = $this->rowFor($ownerJson['items']['data'], $vinyl->id, $this->branchTwo->id);
        $this->assertSame('10000.00', $vinylTwoRow['effective_cost']);
        $this->assertSame('50000.00', $vinylTwoRow['total_value']);

        $paperRow = $this->rowFor($ownerJson['items']['data'], $paper->id, $this->branchOne->id);
        $this->assertSame('500.00', $paperRow['effective_cost']);
        $this->assertSame('10000.00', $paperRow['total_value']);

        $negativeRow = $this->rowFor($ownerJson['items']['data'], $negative->id, $this->branchOne->id);
        $this->assertSame('-3.00', $negativeRow['current_stock']);
        $this->assertSame('1000.00', $negativeRow['effective_cost']);
        $this->assertSame('0.00', $negativeRow['total_value']);

        $responseJson = $ownerAll->json();
        $this->assertIsArray($responseJson);
        $this->assertStringNotContainsString('Bahan Terhapus', (string) json_encode($responseJson));
        $this->assertStringNotContainsString((string) $deletedBranch->id, (string) json_encode($responseJson));

        $categories = collect($ownerJson['by_category'])->keyBy('category_id');
        $this->assertSame('Large Format', $categories[$categoryA->id]['category_name']);
        $this->assertSame(3, $categories[$categoryA->id]['stock_row_count']);
        $this->assertSame('170000.00', $categories[$categoryA->id]['total_value']);
        $this->assertSame('Kertas', $categories[$categoryB->id]['category_name']);
        $this->assertSame(2, $categories[$categoryB->id]['stock_row_count']);
        $this->assertSame('30000.00', $categories[$categoryB->id]['total_value']);

        $branches = collect($ownerJson['by_branch'])->keyBy('branch_id');
        $this->assertSame('Cabang Satu', $branches[$this->branchOne->id]['branch_name']);
        $this->assertSame(3, $branches[$this->branchOne->id]['stock_row_count']);
        $this->assertSame('130000.00', $branches[$this->branchOne->id]['total_value']);
        $this->assertSame('Cabang Dua', $branches[$this->branchTwo->id]['branch_name']);
        $this->assertSame(2, $branches[$this->branchTwo->id]['stock_row_count']);
        $this->assertSame('70000.00', $branches[$this->branchTwo->id]['total_value']);

        $managerResponse = $this->actingAs($this->manager)
            ->getJson('/api/v1/inventory/valuation')
            ->assertOk()
            ->assertJsonPath('summary.total_value', '130000.00')
            ->assertJsonPath('summary.total_stock_rows', 3)
            ->assertJsonPath('summary.low_stock_count', 2)
            ->assertJsonPath('summary.negative_stock_count', 1)
            ->assertJsonCount(3, 'items.data');

        $managerJson = $managerResponse->json();
        $this->assertIsArray($managerJson);
        $this->assertArrayNotHasKey('by_branch', $managerJson);
        $this->assertSame($this->branchOne->id, collect($managerJson['items']['data'])->first()['branch_id']);
        $this->assertTrue(collect($managerJson['items']['data'])->every(
            fn (array $row): bool => $row['branch_id'] === $this->branchOne->id
        ));

        $ownerBranchTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonPath('summary.total_value', '70000.00')
            ->assertJsonPath('summary.total_stock_rows', 2)
            ->assertJsonCount(2, 'items.data')
            ->assertJsonCount(1, 'by_branch');

        $this->assertSame($this->branchTwo->id, $ownerBranchTwo->json('by_branch.0.branch_id'));

        $byCategory = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&category_id='.$categoryB->id)
            ->assertOk()
            ->assertJsonPath('summary.total_value', '30000.00')
            ->assertJsonPath('summary.total_stock_rows', 2)
            ->assertJsonPath('summary.low_stock_count', 1)
            ->assertJsonPath('summary.negative_stock_count', 0)
            ->assertJsonCount(2, 'items.data')
            ->assertJsonCount(1, 'by_category')
            ->assertJsonPath('by_category.0.category_id', $categoryB->id)
            ->assertJsonPath('by_category.0.total_value', '30000.00')
            ->assertJsonCount(2, 'by_branch');

        $filteredBranches = collect($byCategory->json('by_branch'))->keyBy('branch_id');
        $this->assertSame('10000.00', $filteredBranches[$this->branchOne->id]['total_value']);
        $this->assertSame('20000.00', $filteredBranches[$this->branchTwo->id]['total_value']);

        $search = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&search=vinyl')
            ->assertOk()
            ->assertJsonPath('summary.total_value', '170000.00')
            ->assertJsonPath('summary.total_stock_rows', 3)
            ->assertJsonPath('summary.low_stock_count', 1)
            ->assertJsonPath('summary.negative_stock_count', 1)
            ->assertJsonCount(3, 'items.data')
            ->assertJsonCount(1, 'by_category')
            ->assertJsonPath('by_category.0.stock_row_count', 3)
            ->assertJsonPath('by_category.0.total_value', '170000.00')
            ->assertJsonCount(2, 'by_branch');

        $searchBranches = collect($search->json('by_branch'))->keyBy('branch_id');
        $this->assertSame('120000.00', $searchBranches[$this->branchOne->id]['total_value']);
        $this->assertSame('50000.00', $searchBranches[$this->branchTwo->id]['total_value']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&low_stock=1')
            ->assertOk()
            ->assertJsonPath('summary.total_value', '10000.00')
            ->assertJsonPath('summary.total_stock_rows', 2)
            ->assertJsonPath('summary.low_stock_count', 2)
            ->assertJsonPath('summary.negative_stock_count', 1)
            ->assertJsonCount(2, 'items.data')
            ->assertJsonCount(2, 'by_category')
            ->assertJsonCount(1, 'by_branch')
            ->assertJsonPath('by_branch.0.branch_id', $this->branchOne->id)
            ->assertJsonPath('by_branch.0.stock_row_count', 2)
            ->assertJsonPath('by_branch.0.total_value', '10000.00');

        $this->assertSame('12000.00', $vinylOne->cost);
    }

    public function test_pagination_sorting_and_validation(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $material = $this->makeMaterial(
                sprintf('Material %02d', $i),
                $this->category,
                'm2',
                $i * 100
            );
            $this->makeStock($material, $this->branchOne, $i, 0);
        }

        $default = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all')
            ->assertOk()
            ->assertJsonPath('summary.total_value', '552500.00')
            ->assertJsonPath('summary.total_stock_rows', 25)
            ->assertJsonPath('summary.low_stock_count', 0)
            ->assertJsonPath('summary.negative_stock_count', 0)
            ->assertJsonPath('items.meta.current_page', 1)
            ->assertJsonPath('items.meta.last_page', 2)
            ->assertJsonPath('items.meta.per_page', 20)
            ->assertJsonPath('items.meta.total', 25)
            ->assertJsonCount(20, 'items.data')
            ->assertJsonPath('items.links.prev', null)
            ->assertJsonStructure([
                'summary' => ['total_value', 'total_stock_rows', 'low_stock_count', 'negative_stock_count'],
                'by_category',
                'by_branch',
                'items' => [
                    'data',
                    'links' => ['first', 'last', 'prev', 'next'],
                    'meta' => ['current_page', 'last_page', 'per_page', 'total'],
                ],
            ]);

        $this->assertNotNull($default->json('items.links.first'));
        $this->assertNotNull($default->json('items.links.last'));
        $this->assertNotNull($default->json('items.links.next'));

        $row = $default->json('items.data.0');
        $this->assertIsArray($row);
        $this->assertSame([
            'material_id',
            'material_name',
            'unit',
            'category_name',
            'branch_id',
            'branch_name',
            'current_stock',
            'min_stock',
            'is_active',
            'effective_cost',
            'total_value',
        ], array_keys($row));
        $this->assertIsBool($row['is_active']);
        foreach (['current_stock', 'min_stock', 'effective_cost', 'total_value'] as $key) {
            $this->assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', (string) $row[$key]);
        }
        $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', (string) $default->json('summary.total_value'));
        $this->assertSame('Material 01', $default->json('items.data.0.material_name'));

        $pageTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&page=2')
            ->assertOk()
            ->assertJsonPath('items.meta.current_page', 2)
            ->assertJsonCount(5, 'items.data')
            ->assertJsonPath('items.links.next', null);

        $this->assertNotNull($pageTwo->json('items.links.prev'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'items.data')
            ->assertJsonPath('items.meta.per_page', 1)
            ->assertJsonPath('items.meta.total', 25)
            ->assertJsonPath('items.meta.last_page', 25);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=abc')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');

        $nameAsc = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=100&sort=name&direction=asc')
            ->assertOk();

        $nameDesc = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=100&sort=name&direction=desc')
            ->assertOk();

        $this->assertSame('Material 01', $nameAsc->json('items.data.0.material_name'));
        $this->assertSame('Material 02', $nameAsc->json('items.data.1.material_name'));
        $this->assertSame('Material 25', $nameAsc->json('items.data.24.material_name'));
        $this->assertSame('Material 25', $nameDesc->json('items.data.0.material_name'));
        $this->assertSame('Material 01', $nameDesc->json('items.data.24.material_name'));

        $stockAsc = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=100&sort=current_stock&direction=asc')
            ->assertOk();

        $this->assertSame('1.00', $stockAsc->json('items.data.0.current_stock'));
        $this->assertSame('2.00', $stockAsc->json('items.data.1.current_stock'));
        $this->assertSame('3.00', $stockAsc->json('items.data.2.current_stock'));
        $this->assertSame('10.00', $stockAsc->json('items.data.9.current_stock'));
        $this->assertSame('11.00', $stockAsc->json('items.data.10.current_stock'));
        $this->assertSame('25.00', $stockAsc->json('items.data.24.current_stock'));

        $stockDesc = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=100&sort=current_stock&direction=desc')
            ->assertOk();

        $this->assertSame('25.00', $stockDesc->json('items.data.0.current_stock'));
        $this->assertSame('1.00', $stockDesc->json('items.data.24.current_stock'));

        $costAsc = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=100&sort=effective_cost&direction=asc')
            ->assertOk();

        $costDesc = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=100&sort=effective_cost&direction=desc')
            ->assertOk();

        $this->assertSame('100.00', $costAsc->json('items.data.0.effective_cost'));
        $this->assertSame('2500.00', $costAsc->json('items.data.24.effective_cost'));
        $this->assertSame('2500.00', $costDesc->json('items.data.0.effective_cost'));
        $this->assertSame('100.00', $costDesc->json('items.data.24.effective_cost'));

        $valueAsc = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=100&sort=total_value&direction=asc')
            ->assertOk();

        $valueDesc = $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&per_page=100&sort=total_value&direction=desc')
            ->assertOk();

        $this->assertSame('100.00', $valueAsc->json('items.data.0.total_value'));
        $this->assertSame('400.00', $valueAsc->json('items.data.1.total_value'));
        $this->assertSame('62500.00', $valueAsc->json('items.data.24.total_value'));
        $this->assertSame('62500.00', $valueDesc->json('items.data.0.total_value'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&sort=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation?branch_id=all&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_export_xlsx_csv_neutralizes_formulas_and_writes_one_audit_row(): void
    {
        $formulaMaterial = $this->makeMaterial(
            '=HYPERLINK("http://evil")',
            $this->category,
            'm2',
            1000
        );
        $this->makeStock($formulaMaterial, $this->branchOne, 10, 2);

        $foreignMaterial = $this->makeMaterial('Foreign Row', $this->category, 'm2', 500);
        $this->makeStock($foreignMaterial, $this->branchTwo, 4, 0);

        $this->getJson('/api/v1/inventory/valuation/export?format=csv')->assertUnauthorized();
        $this->actingAs($this->cashier)
            ->getJson('/api/v1/inventory/valuation/export?format=csv')
            ->assertForbidden();

        $beforeOwnerAll = ActivityLog::query()->pluck('id')->all();

        $csvResponse = $this->actingAs($this->owner)
            ->get('/api/v1/inventory/valuation/export?format=csv&branch_id=all')
            ->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $csvResponse->headers->get('Content-Type'));
        $this->assertSame(
            'attachment; filename="valuasi-stok-all.csv"',
            $csvResponse->headers->get('Content-Disposition')
        );

        $csv = $csvResponse->streamedContent();

        foreach ([
            'Bahan',
            'Kategori',
            'Cabang',
            'Satuan',
            'Stok',
            'Stok Minimum',
            'Aktif',
            'Biaya Efektif',
            'Nilai Stok',
        ] as $header) {
            $this->assertStringContainsString($header, $csv);
        }

        $this->assertStringContainsString("'=HYPERLINK(", $csv);
        $this->assertStringContainsString('Foreign Row', $csv);
        $this->assertStringContainsString('10.00', $csv);
        $this->assertStringContainsString('10000.00', $csv);

        $ownerAllLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerAll)->get();
        $this->assertCount(1, $ownerAllLogs);
        $ownerAllLog = $ownerAllLogs->firstOrFail();
        $this->assertSame('EXPORT', $ownerAllLog->action);
        $this->assertSame($this->owner->id, $ownerAllLog->user_id);
        $this->assertNull($ownerAllLog->branch_id);
        $this->assertSame('inventory-valuation', $ownerAllLog->payload['report_type'] ?? null);
        $this->assertSame('csv', $ownerAllLog->payload['format'] ?? null);
        $this->assertSame('all', $ownerAllLog->payload['branch_id'] ?? null);
        $this->assertIsArray($ownerAllLog->payload['filters'] ?? null);

        $beforeOwnerXlsx = ActivityLog::query()->pluck('id')->all();

        $xlsxResponse = $this->actingAs($this->owner)
            ->get('/api/v1/inventory/valuation/export?format=xlsx&branch_id=all')
            ->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsxResponse->headers->get('Content-Type')
        );
        $this->assertSame(
            'attachment; filename="valuasi-stok-all.xlsx"',
            $xlsxResponse->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('PK', $xlsxResponse->streamedContent());

        $ownerXlsxLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerXlsx)->get();
        $this->assertCount(1, $ownerXlsxLogs);
        $this->assertSame('xlsx', $ownerXlsxLogs->firstOrFail()->payload['format'] ?? null);

        $beforeOwnerBranch = ActivityLog::query()->pluck('id')->all();

        $branchResponse = $this->actingAs($this->owner)
            ->get('/api/v1/inventory/valuation/export?format=csv&branch_id='.$this->branchOne->id)
            ->assertOk();

        $this->assertSame(
            'attachment; filename="valuasi-stok-b1.csv"',
            $branchResponse->headers->get('Content-Disposition')
        );
        $branchCsv = $branchResponse->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK(", $branchCsv);
        $this->assertStringNotContainsString('Foreign Row', $branchCsv);

        $ownerBranchLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerBranch)->get();
        $this->assertCount(1, $ownerBranchLogs);
        $ownerBranchLog = $ownerBranchLogs->firstOrFail();
        $this->assertSame('EXPORT', $ownerBranchLog->action);
        $this->assertSame($this->owner->id, $ownerBranchLog->user_id);
        $this->assertSame($this->branchOne->id, $ownerBranchLog->branch_id);
        $this->assertSame('inventory-valuation', $ownerBranchLog->payload['report_type'] ?? null);
        $this->assertSame($this->branchOne->id, $ownerBranchLog->payload['branch_id'] ?? null);

        $beforeManager = ActivityLog::query()->pluck('id')->all();

        $managerResponse = $this->actingAs($this->manager)
            ->get('/api/v1/inventory/valuation/export?format=csv')
            ->assertOk();

        $this->assertSame(
            'attachment; filename="valuasi-stok-b1.csv"',
            $managerResponse->headers->get('Content-Disposition')
        );
        $managerCsv = $managerResponse->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK(", $managerCsv);
        $this->assertStringNotContainsString('Foreign Row', $managerCsv);

        $managerLogs = ActivityLog::query()->whereNotIn('id', $beforeManager)->get();
        $this->assertCount(1, $managerLogs);
        $managerLog = $managerLogs->firstOrFail();
        $this->assertSame('EXPORT', $managerLog->action);
        $this->assertSame($this->manager->id, $managerLog->user_id);
        $this->assertSame('manager', $managerLog->role);
        $this->assertSame($this->branchOne->id, $managerLog->branch_id);
        $this->assertSame('inventory-valuation', $managerLog->payload['report_type'] ?? null);
        $this->assertSame($this->branchOne->id, $managerLog->payload['branch_id'] ?? null);

        $beforeSearch = ActivityLog::query()->pluck('id')->all();

        $searchResponse = $this->actingAs($this->owner)
            ->get('/api/v1/inventory/valuation/export?format=csv&branch_id=all&search=foreign')
            ->assertOk();

        $searchCsv = $searchResponse->streamedContent();
        $this->assertStringContainsString('Foreign Row', $searchCsv);
        $this->assertStringNotContainsString('HYPERLINK', $searchCsv);

        $searchLogs = ActivityLog::query()->whereNotIn('id', $beforeSearch)->get();
        $this->assertCount(1, $searchLogs);
        $this->assertSame('foreign', $searchLogs->firstOrFail()->payload['filters']['search'] ?? null);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/inventory/valuation/export?format=csv&branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/inventory/valuation/export?format=csv&branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation/export?branch_id=all')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/inventory/valuation/export?format=pdf&branch_id=all')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');
    }

    private function makeCategory(string $name): ProductCategory
    {
        return ProductCategory::create([
            'name' => $name,
            'calculation_archetype' => 'surface_area',
        ]);
    }

    private function makeMaterial(
        string $name,
        ProductCategory $category,
        string $unit,
        int|float|string $cost,
        bool $isActive = true
    ): Material {
        return Material::create([
            'name' => $name,
            'product_category_id' => $category->id,
            'unit' => $unit,
            'cost' => $cost,
            'price' => $cost * 2,
            'is_active' => $isActive,
        ]);
    }

    private function makeStock(
        Material $material,
        Branch $branch,
        int|float|string $currentStock,
        int|float|string $minStock = 0,
        int|float|string|null $cost = null
    ): MaterialBranchStock {
        return MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $branch->id,
            'current_stock' => $currentStock,
            'min_stock' => $minStock,
            'cost' => $cost,
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function rowFor(array $rows, string $materialId, string $branchId): array
    {
        foreach ($rows as $row) {
            if (($row['material_id'] ?? null) === $materialId && ($row['branch_id'] ?? null) === $branchId) {
                return $row;
            }
        }

        $this->fail("No valuation row found for material {$materialId} in branch {$branchId}.");
    }
}
