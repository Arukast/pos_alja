<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Material;
use App\Models\ProductCategory;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class PurchaseFilterExportApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $managerWithoutBranch;

    private User $cashier;

    private User $designer;

    private User $production;

    private Material $materialA;

    private Material $materialB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Cabang Satu');
        $this->branchOne->update(['code' => 'B1']);
        $this->branchTwo = $this->branch('Cabang Dua');
        $this->branchTwo->update(['code' => 'B2']);

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->managerWithoutBranch = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $this->materialA = Material::create([
            'name' => 'Material A',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'lembar',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $this->materialB = Material::create([
            'name' => 'Material B',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'unit' => 'kg',
            'cost' => 2000,
            'price' => 4000,
        ]);
    }

    public function test_list_filters_status_payment_overdue_supplier_material_date_search_and_pagination(): void
    {
        $supplierA = Supplier::create(['name' => 'Alpha Paper', 'is_active' => true]);
        $supplierB = Supplier::create(['name' => 'Beta Ink', 'is_active' => true]);

        $p1 = $this->makePurchase($this->branchOne, $this->manager, [
            'purchased_at' => '2026-12-01 10:00:00',
            'supplier_id' => $supplierA->id,
            'supplier' => 'Alpha Paper',
            'invoice_number' => 'INV-001',
            'notes' => 'Restock Glossy',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '100000.00',
            'paid_amount' => '0.00',
            'due_date' => now()->subDay()->toDateString(),
        ]);
        $this->addItem($p1, $this->materialA);

        $p2 = $this->makePurchase($this->branchOne, $this->manager, [
            'purchased_at' => '2026-12-05 10:00:00',
            'supplier_id' => $supplierB->id,
            'supplier' => 'Beta Ink',
            'invoice_number' => 'INV-002',
            'notes' => 'Urgent order',
            'payment_method' => 'Tempo',
            'payment_status' => 'partial',
            'total_amount' => '200000.00',
            'paid_amount' => '50000.00',
            'due_date' => now()->addDays(5)->toDateString(),
        ]);
        $this->addItem($p2, $this->materialB);

        $p3 = $this->makePurchase($this->branchOne, $this->manager, [
            'purchased_at' => '2026-12-10 10:00:00',
            'supplier_id' => $supplierA->id,
            'supplier' => 'Alpha Paper',
            'invoice_number' => 'INV-003',
            'notes' => 'Paid cash',
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
            'total_amount' => '50000.00',
            'paid_amount' => '50000.00',
            'due_date' => null,
        ]);
        $this->addItem($p3, $this->materialA);

        $p4 = $this->makePurchase($this->branchOne, $this->manager, [
            'purchased_at' => '2026-12-08 10:00:00',
            'supplier_id' => null,
            'supplier' => 'Void Co',
            'invoice_number' => 'INV-004',
            'notes' => 'Cancelled',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '75000.00',
            'paid_amount' => '0.00',
            'due_date' => now()->subDays(2)->toDateString(),
            'voided_at' => now(),
        ]);
        $this->addItem($p4, $this->materialA);

        $p5 = $this->makePurchase($this->branchTwo, $this->owner, [
            'purchased_at' => '2026-12-02 10:00:00',
            'supplier_id' => null,
            'supplier' => 'Foreign Supplier',
            'invoice_number' => 'INV-005',
            'notes' => 'Foreign row',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '120000.00',
            'paid_amount' => '0.00',
            'due_date' => now()->subDay()->toDateString(),
        ]);
        $this->addItem($p5, $this->materialA);

        $all = $this->actingAs($this->owner)->getJson('/api/v1/purchases')->assertOk();
        $this->assertCount(5, $all->json('data'));

        $active = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?status=active')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$p1->id, $p2->id, $p3->id, $p5->id],
            collect($active->json('data'))->pluck('id')->all()
        );

        $voided = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?status=voided')
            ->assertOk();
        $this->assertSame([$p4->id], collect($voided->json('data'))->pluck('id')->all());

        $paid = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?payment_status=paid')
            ->assertOk();
        $this->assertSame([$p3->id], collect($paid->json('data'))->pluck('id')->all());

        $partial = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?payment_status=partial')
            ->assertOk();
        $this->assertSame([$p2->id], collect($partial->json('data'))->pluck('id')->all());

        $unpaid = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?payment_status=unpaid')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$p1->id, $p4->id, $p5->id],
            collect($unpaid->json('data'))->pluck('id')->all()
        );

        $overdue = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?payment_status=overdue')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$p1->id, $p5->id],
            collect($overdue->json('data'))->pluck('id')->all()
        );

        $managerOverdue = $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?payment_status=overdue')
            ->assertOk();
        $this->assertSame([$p1->id], collect($managerOverdue->json('data'))->pluck('id')->all());

        $bySupplier = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?supplier_id='.$supplierA->id)
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$p1->id, $p3->id],
            collect($bySupplier->json('data'))->pluck('id')->all()
        );

        $byMaterial = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?material_id='.$this->materialA->id)
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$p1->id, $p3->id, $p4->id, $p5->id],
            collect($byMaterial->json('data'))->pluck('id')->all()
        );

        $byMaterialB = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?material_id='.$this->materialB->id)
            ->assertOk();
        $this->assertSame([$p2->id], collect($byMaterialB->json('data'))->pluck('id')->all());

        $byMethod = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?payment_method=Tempo')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$p1->id, $p2->id, $p4->id, $p5->id],
            collect($byMethod->json('data'))->pluck('id')->all()
        );

        $byDate = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?from=2026-12-05&to=2026-12-08')
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            [$p2->id, $p4->id],
            collect($byDate->json('data'))->pluck('id')->all()
        );

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?from=2026-12-10&to=2026-12-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');

        foreach (['ALPHA', 'inv-002', 'URGENT', 'glossy'] as $term) {
            $response = $this->actingAs($this->owner)
                ->getJson('/api/v1/purchases?search='.urlencode($term))
                ->assertOk();
            $expected = match ($term) {
                'ALPHA' => [$p1->id, $p3->id],
                'inv-002' => [$p2->id],
                'URGENT' => [$p2->id],
                'glossy' => [$p1->id],
            };
            $this->assertEqualsCanonicalizing($expected, collect($response->json('data'))->pluck('id')->all());
        }

        $combined = $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?status=active&payment_status=overdue&search=alpha')
            ->assertOk();
        $this->assertSame([$p1->id], collect($combined->json('data'))->pluck('id')->all());

        $paginated = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 5)
            ->assertJsonCount(1, 'data');

        $this->assertNotNull($paginated->json('summary'));

        foreach (['0', '101', 'abc'] as $invalidPerPage) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/purchases?per_page='.$invalidPerPage)
                ->assertStatus(422)
                ->assertJsonValidationErrors('per_page');
        }

        foreach (['purchased_at', 'supplier', 'total_amount', 'notes', 'due_date', 'payment_status', 'created_at'] as $column) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/purchases?sort='.$column.'&direction=asc')
                ->assertOk();
        }

        $sortedDesc = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?sort=total_amount&direction=desc')
            ->assertOk();
        $this->assertSame($p2->id, $sortedDesc->json('data.0.id'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?sort=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?payment_status=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_status');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?status=bogus')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?payment_method=Cheque')
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_method');
    }

    public function test_legacy_branch_scoping_is_preserved_for_purchase_list(): void
    {
        $this->makePurchase($this->branchOne, $this->manager, ['supplier' => 'Own Branch']);
        $this->makePurchase($this->branchTwo, $this->owner, ['supplier' => 'Foreign Branch']);

        $this->getJson('/api/v1/purchases')->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)->getJson('/api/v1/purchases')->assertForbidden();
        }

        $this->actingAs($this->managerWithoutBranch)
            ->getJson('/api/v1/purchases')
            ->assertForbidden();

        $managerForeign = $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?branch_id='.$this->branchTwo->id)
            ->assertOk();
        $this->assertSame(['Own Branch'], collect($managerForeign->json('data'))->pluck('supplier')->all());

        $managerAll = $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?branch_id=all')
            ->assertOk();
        $this->assertSame(['Own Branch'], collect($managerAll->json('data'))->pluck('supplier')->all());

        $managerMalformed = $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->assertNotNull($managerMalformed->json('errors.branch_id'));

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?branch_id=not-a-uuid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?branch_id='.(string) Str::uuid())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $ownerAll = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?branch_id=all')
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta', 'summary']);
        $this->assertCount(2, $ownerAll->json('data'));

        $ownerSingle = $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases?branch_id='.$this->branchTwo->id)
            ->assertOk();
        $this->assertSame(['Foreign Branch'], collect($ownerSingle->json('data'))->pluck('supplier')->all());
    }

    public function test_summary_totals_are_net_of_returns_and_exclude_voided(): void
    {
        $this->makePurchase($this->branchOne, $this->manager, [
            'supplier' => 'Payable One',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '100000.00',
            'returned_amount' => '10000.00',
            'paid_amount' => '0.00',
            'due_date' => now()->subDays(3)->toDateString(),
        ]);

        $this->makePurchase($this->branchOne, $this->manager, [
            'supplier' => 'Payable Two',
            'payment_method' => 'Tempo',
            'payment_status' => 'partial',
            'total_amount' => '200000.00',
            'returned_amount' => '0.00',
            'paid_amount' => '50000.00',
            'due_date' => now()->addDays(10)->toDateString(),
        ]);

        $this->makePurchase($this->branchOne, $this->manager, [
            'supplier' => 'Clamped Paid',
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
            'total_amount' => '50000.00',
            'returned_amount' => '5000.00',
            'paid_amount' => '50000.00',
            'due_date' => null,
        ]);

        $this->makePurchase($this->branchOne, $this->manager, [
            'supplier' => 'Voided Row',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '300000.00',
            'returned_amount' => '0.00',
            'paid_amount' => '0.00',
            'due_date' => now()->subDays(5)->toDateString(),
            'voided_at' => now(),
        ]);

        $this->makePurchase($this->branchOne, $this->manager, [
            'supplier' => 'Due Today',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '80000.00',
            'returned_amount' => '0.00',
            'paid_amount' => '0.00',
            'due_date' => now()->toDateString(),
        ]);

        $this->makePurchase($this->branchOne, $this->manager, [
            'supplier' => 'No Due Date',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '20000.00',
            'returned_amount' => '0.00',
            'paid_amount' => '0.00',
            'due_date' => null,
        ]);

        $default = $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases')
            ->assertOk()
            ->assertJsonPath('summary.total_spend', '435000.00')
            ->assertJsonPath('summary.total_paid', '100000.00')
            ->assertJsonPath('summary.total_payable', '340000.00')
            ->assertJsonPath('summary.overdue_count', 1);

        $this->assertIsArray($default->json('summary'));
        $this->assertCount(6, $default->json('data'));

        $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?status=active')
            ->assertOk()
            ->assertJsonPath('summary.total_spend', '435000.00')
            ->assertJsonPath('summary.total_paid', '100000.00')
            ->assertJsonPath('summary.total_payable', '340000.00')
            ->assertJsonPath('summary.overdue_count', 1)
            ->assertJsonCount(5, 'data');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?payment_method=Tempo')
            ->assertOk()
            ->assertJsonPath('summary.total_spend', '390000.00')
            ->assertJsonPath('summary.total_paid', '50000.00')
            ->assertJsonPath('summary.total_payable', '340000.00')
            ->assertJsonPath('summary.overdue_count', 1);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?payment_status=overdue')
            ->assertOk()
            ->assertJsonPath('summary.total_spend', '90000.00')
            ->assertJsonPath('summary.total_paid', '0.00')
            ->assertJsonPath('summary.total_payable', '90000.00')
            ->assertJsonPath('summary.overdue_count', 1);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?status=voided')
            ->assertOk()
            ->assertJsonPath('summary.total_spend', '0.00')
            ->assertJsonPath('summary.total_paid', '0.00')
            ->assertJsonPath('summary.total_payable', '0.00')
            ->assertJsonPath('summary.overdue_count', 0)
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases?search=zzz')
            ->assertOk()
            ->assertJsonPath('summary.total_spend', '0.00')
            ->assertJsonPath('summary.total_paid', '0.00')
            ->assertJsonPath('summary.total_payable', '0.00')
            ->assertJsonPath('summary.overdue_count', 0);
    }

    public function test_export_xlsx_csv_neutralizes_formulas_and_audits_and_enforces_branch(): void
    {
        $this->makePurchase($this->branchOne, $this->manager, [
            'supplier' => '=HYPERLINK("http://evil")',
            'notes' => '+SUM(A1:A2)',
            'invoice_number' => 'INV-B1',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '100000.00',
            'paid_amount' => '0.00',
        ]);
        $this->makePurchase($this->branchOne, $this->manager, [
            'supplier' => 'Normal Supplier',
            'notes' => 'Ordinary notes',
            'invoice_number' => 'INV-B1-2',
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
            'total_amount' => '50000.00',
            'paid_amount' => '50000.00',
        ]);
        $this->makePurchase($this->branchTwo, $this->owner, [
            'supplier' => 'Foreign Row',
            'notes' => 'Foreign notes',
            'invoice_number' => 'INV-B2',
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'total_amount' => '75000.00',
            'paid_amount' => '0.00',
        ]);

        $this->getJson('/api/v1/purchases/export?format=csv')->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/purchases/export?format=csv')
                ->assertForbidden();
        }

        $this->actingAs($this->managerWithoutBranch)
            ->getJson('/api/v1/purchases/export?format=csv')
            ->assertForbidden();

        foreach (['all', $this->branchTwo->id] as $branchId) {
            $this->actingAs($this->manager)
                ->getJson('/api/v1/purchases/export?format=csv&branch_id='.$branchId)
                ->assertForbidden();
        }

        $beforeOwnerAll = ActivityLog::query()->pluck('id')->all();

        $csvResponse = $this->actingAs($this->owner)
            ->get('/api/v1/purchases/export?format=csv&branch_id=all')
            ->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $csvResponse->headers->get('Content-Type'));
        $this->assertSame(
            'attachment; filename="pembelian-all.csv"',
            $csvResponse->headers->get('Content-Disposition')
        );

        $csv = $csvResponse->streamedContent();

        foreach ([
            'Tanggal',
            'Cabang',
            'Pemasok',
            'No. Invoice',
            'Metode',
            'Status Bayar',
            'Jatuh Tempo',
            'Total',
            'Retur',
            'Dibayar',
            'Sisa',
            'Status',
            'Catatan',
        ] as $header) {
            $this->assertStringContainsString($header, $csv);
        }

        $this->assertStringContainsString("'=HYPERLINK(", $csv);
        $this->assertStringContainsString("'+SUM(A1:A2)", $csv);
        $this->assertStringContainsString('Foreign Row', $csv);
        $this->assertStringContainsString('100000.00', $csv);

        $ownerAllLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerAll)->get();
        $this->assertCount(1, $ownerAllLogs);
        $ownerAllLog = $ownerAllLogs->firstOrFail();
        $this->assertSame('EXPORT', $ownerAllLog->action);
        $this->assertSame($this->owner->id, $ownerAllLog->user_id);
        $this->assertNull($ownerAllLog->branch_id);
        $this->assertSame('purchases', $ownerAllLog->payload['report_type'] ?? null);
        $this->assertSame('csv', $ownerAllLog->payload['format'] ?? null);
        $this->assertSame('all', $ownerAllLog->payload['branch_id'] ?? null);
        $this->assertIsArray($ownerAllLog->payload['filters'] ?? null);

        $beforeOwnerXlsx = ActivityLog::query()->pluck('id')->all();

        $xlsxResponse = $this->actingAs($this->owner)
            ->get('/api/v1/purchases/export?format=xlsx&branch_id=all')
            ->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsxResponse->headers->get('Content-Type')
        );
        $this->assertSame(
            'attachment; filename="pembelian-all.xlsx"',
            $xlsxResponse->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('PK', $xlsxResponse->streamedContent());

        $ownerXlsxLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerXlsx)->get();
        $this->assertCount(1, $ownerXlsxLogs);
        $this->assertSame('xlsx', $ownerXlsxLogs->firstOrFail()->payload['format'] ?? null);

        $beforeOwnerBranch = ActivityLog::query()->pluck('id')->all();

        $branchResponse = $this->actingAs($this->owner)
            ->get('/api/v1/purchases/export?format=csv&branch_id='.$this->branchOne->id)
            ->assertOk();

        $this->assertSame(
            'attachment; filename="pembelian-b1.csv"',
            $branchResponse->headers->get('Content-Disposition')
        );
        $branchCsv = $branchResponse->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK(", $branchCsv);
        $this->assertStringNotContainsString('Foreign Row', $branchCsv);

        $ownerBranchLogs = ActivityLog::query()->whereNotIn('id', $beforeOwnerBranch)->get();
        $this->assertCount(1, $ownerBranchLogs);
        $ownerBranchLog = $ownerBranchLogs->firstOrFail();
        $this->assertSame('EXPORT', $ownerBranchLog->action);
        $this->assertSame($this->branchOne->id, $ownerBranchLog->branch_id);
        $this->assertSame('purchases', $ownerBranchLog->payload['report_type'] ?? null);
        $this->assertSame($this->branchOne->id, $ownerBranchLog->payload['branch_id'] ?? null);

        $beforeManager = ActivityLog::query()->pluck('id')->all();

        $managerResponse = $this->actingAs($this->manager)
            ->get('/api/v1/purchases/export?format=csv')
            ->assertOk();

        $this->assertSame(
            'attachment; filename="pembelian-b1.csv"',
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
        $this->assertSame('purchases', $managerLog->payload['report_type'] ?? null);
        $this->assertSame($this->branchOne->id, $managerLog->payload['branch_id'] ?? null);

        $beforeSearch = ActivityLog::query()->pluck('id')->all();

        $searchResponse = $this->actingAs($this->owner)
            ->get('/api/v1/purchases/export?format=csv&branch_id=all&search=foreign')
            ->assertOk();

        $searchCsv = $searchResponse->streamedContent();
        $this->assertStringContainsString('Foreign Row', $searchCsv);
        $this->assertStringNotContainsString('HYPERLINK', $searchCsv);

        $searchLogs = ActivityLog::query()->whereNotIn('id', $beforeSearch)->get();
        $this->assertCount(1, $searchLogs);
        $this->assertSame('foreign', $searchLogs->firstOrFail()->payload['filters']['search'] ?? null);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases/export?branch_id=all')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/purchases/export?format=pdf&branch_id=all')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');

        foreach (['not-a-uuid', (string) Str::uuid()] as $branchId) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/purchases/export?format=csv&branch_id='.$branchId)
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');

            $this->actingAs($this->manager)
                ->getJson('/api/v1/purchases/export?format=csv&branch_id='.$branchId)
                ->assertStatus(422)
                ->assertJsonValidationErrors('branch_id');
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePurchase(Branch $branch, User $user, array $overrides = []): Purchase
    {
        return Purchase::create(array_merge([
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'purchased_at' => now()->subDays(5),
            'supplier' => 'Supplier '.Str::random(4),
            'supplier_id' => null,
            'invoice_number' => null,
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
            'paid_amount' => '100.00',
            'returned_amount' => '0.00',
            'due_date' => null,
            'voided_at' => null,
            'total_amount' => '100.00',
            'notes' => null,
            'idempotency_key' => (string) Str::uuid(),
        ], $overrides));
    }

    private function addItem(Purchase $purchase, Material $material): PurchaseItem
    {
        return PurchaseItem::create([
            'purchase_id' => $purchase->id,
            'material_id' => $material->id,
            'quantity' => '1.00',
            'unit_cost' => '100.00',
            'subtotal' => '100.00',
        ]);
    }
}
