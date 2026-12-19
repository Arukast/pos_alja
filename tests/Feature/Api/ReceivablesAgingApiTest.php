<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class ReceivablesAgingApiTest extends TestCase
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

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00'));

        $this->branchOne = Branch::create([
            'name' => 'Branch One',
            'code' => 'B1',
        ]);
        $this->branchTwo = Branch::create([
            'name' => 'Branch Two',
            'code' => 'B2',
        ]);

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->managerWithoutBranch = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = $this->createCustomer('Budi Pelanggan', '081234567890', 'Reguler');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_guest_wrong_roles_and_branch_scope_are_enforced(): void
    {
        $branchTwoCustomer = $this->createCustomer('Cabang Dua', '087700001111', 'Reguler');
        $this->invoice('INV-SCOPE-1', $this->branchOne, $this->customer, '2026-12-16');
        $this->invoice('INV-SCOPE-2', $this->branchTwo, $branchTwoCustomer, '2026-12-16');

        $url = '/api/v1/reports/receivables-aging';

        $this->getJson($url)->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production, $this->managerWithoutBranch] as $actor) {
            $this->actingAs($actor)
                ->getJson($url)
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('invoices.meta.total', 1);

        $this->actingAs($this->manager)
            ->getJson("{$url}?branch_id={$this->branchOne->id}")
            ->assertOk()
            ->assertJsonPath('invoices.meta.total', 1);

        $this->actingAs($this->manager)
            ->getJson("{$url}?branch_id=all")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("{$url}?branch_id={$this->branchTwo->id}")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("{$url}?branch_id=not-a-uuid")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->manager)
            ->getJson("{$url}?branch_id=".(string) Str::uuid())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->getJson("{$url}?branch_id=all")
            ->assertOk()
            ->assertJsonPath('invoices.meta.total', 2);

        $this->actingAs($this->owner)
            ->getJson("{$url}?branch_id={$this->branchOne->id}")
            ->assertOk()
            ->assertJsonPath('invoices.meta.total', 1);

        $this->actingAs($this->owner)
            ->getJson("{$url}?branch_id={$this->branchTwo->id}")
            ->assertOk()
            ->assertJsonPath('invoices.data.0.branch_payment_info', null);

        $this->actingAs($this->owner)
            ->getJson("{$url}?branch_id=not-a-uuid")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->getJson("{$url}?branch_id=".(string) Str::uuid())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);
    }

    public function test_filters_sorting_and_per_page_validation_return_unprocessable(): void
    {
        foreach ([
            ['bucket=bad', 'bucket'],
            ['overdue_only=maybe', 'overdue_only'],
            ['customer_id=not-a-uuid', 'customer_id'],
            ['per_page=0', 'per_page'],
            ['per_page=101', 'per_page'],
            ['sort=invoice_number', 'sort'],
            ['direction=sideways', 'direction'],
        ] as [$query, $field]) {
            $this->aging($this->owner, [], $query)
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }
    }

    public function test_scope_exclusions_buckets_summary_and_row_shape(): void
    {
        $this->branchOne->update([
            'settings' => ['receipt_payment_info' => 'Transfer BCA 123 a.n. Toko'],
        ]);

        $otherCustomer = $this->createCustomer('Other Customer', '089900001111', 'Reseller');

        $this->invoice('INV-BUCKET-FUTURE', $this->branchOne, $otherCustomer, '2026-12-20', '80.00', 0, null, '100.00', '5.00', true);
        $this->invoice('INV-BUCKET-0', $this->branchOne, $this->customer, '2026-12-16', '10.00', 0, '2026-12-15', '100.00', '15.00');
        $this->invoice('INV-BUCKET-7', $this->branchOne, $this->customer, '2026-12-09', '20.00', 1, '2026-12-16', '40.00', '20.00');
        $this->invoice('INV-BUCKET-8', $this->branchOne, $this->customer, '2026-12-08', '30.00', 0, null);
        $this->invoice('INV-BUCKET-30', $this->branchOne, $this->customer, '2026-11-16', '40.00', 1, '2026-12-17');
        $this->invoice('INV-BUCKET-31', $this->branchOne, $this->customer, '2026-11-15', '50.00', 0, null);
        $this->invoice('INV-BUCKET-60', $this->branchOne, $this->customer, '2026-10-17', '60.00', 1, null);
        $this->invoice('INV-BUCKET-61', $this->branchOne, $this->customer, '2026-10-16', '70.00', 0, '2026-12-15');

        $paid = $this->invoice('INV-EXCLUDED-PAID', $this->branchOne, $this->customer, '2026-12-16', '999.00', 2, null);
        $cancelled = $this->invoice('INV-EXCLUDED-CANCELLED', $this->branchOne, $this->customer, '2026-12-16', '888.00', 3, null);
        $zero = $this->invoice('INV-EXCLUDED-ZERO', $this->branchOne, $this->customer, '2026-12-16', '0.00', 0, null);
        $dpZero = $this->invoice('INV-EXCLUDED-DP-ZERO', $this->branchOne, $this->customer, '2026-12-16', '0.00', 1, null);

        $response = $this->aging($this->manager, [
            'branch_id' => $this->branchOne->id,
            'per_page' => 100,
        ])->assertOk()
            ->assertJsonPath('as_of', '2026-12-16')
            ->assertJsonPath('summary.total_receivable', '360.00')
            ->assertJsonPath('summary.invoice_count', 8)
            ->assertJsonPath('summary.overdue_count', 2)
            ->assertJsonPath('summary.overdue_total', '80.00')
            ->assertJsonPath('invoices.meta.total', 8);

        $this->assertSame([
            '0_7' => ['count' => 3, 'total' => '110.00'],
            '8_30' => ['count' => 2, 'total' => '70.00'],
            '31_60' => ['count' => 2, 'total' => '110.00'],
            'over_60' => ['count' => 1, 'total' => '70.00'],
        ], $response->json('summary.buckets'));

        $rows = collect($response->json('invoices.data'))->keyBy('invoice_number');

        $this->assertSame([
            'id',
            'invoice_number',
            'branch_id',
            'branch_name',
            'customer_id',
            'customer_name',
            'customer_phone',
            'created_date',
            'deadline',
            'age_days',
            'bucket',
            'is_overdue',
            'status',
            'grand_total',
            'dp_amount',
            'accounts_receivable',
            'follow_up',
            'branch_payment_info',
        ], array_keys($rows['INV-BUCKET-0']));

        $this->assertSame('Branch One', $rows['INV-BUCKET-0']['branch_name']);
        $this->assertSame($this->customer->id, $rows['INV-BUCKET-0']['customer_id']);
        $this->assertSame('Budi Pelanggan', $rows['INV-BUCKET-0']['customer_name']);
        $this->assertSame('081234567890', $rows['INV-BUCKET-0']['customer_phone']);
        $this->assertSame('2026-12-16', $rows['INV-BUCKET-0']['created_date']);
        $this->assertSame('2026-12-15', $rows['INV-BUCKET-0']['deadline']);
        $this->assertSame(0, $rows['INV-BUCKET-0']['age_days']);
        $this->assertSame('0_7', $rows['INV-BUCKET-0']['bucket']);
        $this->assertTrue($rows['INV-BUCKET-0']['is_overdue']);
        $this->assertSame(0, $rows['INV-BUCKET-0']['status']);
        $this->assertSame('100.00', $rows['INV-BUCKET-0']['grand_total']);
        $this->assertSame('15.00', $rows['INV-BUCKET-0']['dp_amount']);
        $this->assertSame('10.00', $rows['INV-BUCKET-0']['accounts_receivable']);
        $this->assertFalse($rows['INV-BUCKET-0']['follow_up']);
        $this->assertSame('Transfer BCA 123 a.n. Toko', $rows['INV-BUCKET-0']['branch_payment_info']);

        $expectedBuckets = [
            'INV-BUCKET-FUTURE' => [0, '0_7', false, true],
            'INV-BUCKET-0' => [0, '0_7', true, false],
            'INV-BUCKET-7' => [7, '0_7', false, false],
            'INV-BUCKET-8' => [8, '8_30', false, false],
            'INV-BUCKET-30' => [30, '8_30', false, false],
            'INV-BUCKET-31' => [31, '31_60', false, false],
            'INV-BUCKET-60' => [60, '31_60', false, false],
            'INV-BUCKET-61' => [61, 'over_60', true, false],
        ];

        foreach ($expectedBuckets as $number => [$age, $bucket, $overdue, $followUp]) {
            $this->assertSame($age, $rows[$number]['age_days'], $number);
            $this->assertSame($bucket, $rows[$number]['bucket'], $number);
            $this->assertSame($overdue, $rows[$number]['is_overdue'], $number);
            $this->assertSame($followUp, $rows[$number]['follow_up'], $number);
        }

        $this->assertTrue($rows['INV-BUCKET-FUTURE']['follow_up']);
        $this->assertNull($rows['INV-BUCKET-FUTURE']['deadline']);
        $this->assertSame('Other Customer', $rows['INV-BUCKET-FUTURE']['customer_name']);
        $this->assertSame(1, $rows['INV-BUCKET-7']['status']);
        $this->assertFalse($rows['INV-BUCKET-8']['is_overdue']);
        $this->assertNull($rows['INV-BUCKET-8']['deadline']);
        $this->assertSame('20.00', $rows['INV-BUCKET-7']['dp_amount']);
        $this->assertSame('40.00', $rows['INV-BUCKET-7']['grand_total']);
        $this->assertSame('20.00', $rows['INV-BUCKET-7']['accounts_receivable']);

        foreach ([$paid, $cancelled, $zero, $dpZero] as $excluded) {
            $this->assertFalse($rows->has($excluded->invoice_number));
        }
    }

    public function test_summary_and_by_customer_follow_locked_filter_semantics(): void
    {
        $siti = $this->createCustomer('Siti Reseller', '081200002222', 'Reseller');
        $otherBranchCustomer = $this->createCustomer('Cabang Dua', '087700003333', 'Reguler');

        $this->invoice('INV-SUM-A1', $this->branchOne, $this->customer, '2026-12-16', '100.00', 0, '2026-12-15');
        $this->invoice('INV-SUM-A2', $this->branchOne, $this->customer, '2026-10-01', '200.00', 1, null);
        $this->invoice('INV-SUM-B1', $this->branchOne, $siti, '2026-11-20', '50.00', 0, '2026-12-15');
        $this->invoice('INV-SUM-C1', $this->branchTwo, $otherBranchCustomer, '2026-12-16', '400.00', 0, null);

        $base = $this->aging($this->manager)->assertOk()
            ->assertJsonPath('summary.total_receivable', '350.00')
            ->assertJsonPath('summary.invoice_count', 3)
            ->assertJsonPath('summary.overdue_count', 2)
            ->assertJsonPath('summary.overdue_total', '150.00')
            ->assertJsonPath('invoices.meta.total', 3);

        $this->assertSame([
            '0_7' => ['count' => 1, 'total' => '100.00'],
            '8_30' => ['count' => 1, 'total' => '50.00'],
            '31_60' => ['count' => 0, 'total' => '0.00'],
            'over_60' => ['count' => 1, 'total' => '200.00'],
        ], $base->json('summary.buckets'));

        $baseCustomers = collect($base->json('by_customer'));
        $this->assertSame([$this->customer->id, $siti->id], $baseCustomers->pluck('customer_id')->all());
        $this->assertSame([
            'customer_id' => $this->customer->id,
            'customer_name' => 'Budi Pelanggan',
            'customer_phone' => '081234567890',
            'customer_type' => 'Reguler',
            'invoice_count' => 2,
            'overdue_count' => 1,
            'total_receivable' => '300.00',
            'oldest_invoice_date' => '2026-10-01',
        ], $baseCustomers->firstWhere('customer_id', $this->customer->id));

        $this->assertSame([
            'customer_id' => $siti->id,
            'customer_name' => 'Siti Reseller',
            'customer_phone' => '081200002222',
            'customer_type' => 'Reseller',
            'invoice_count' => 1,
            'overdue_count' => 1,
            'total_receivable' => '50.00',
            'oldest_invoice_date' => '2026-11-20',
        ], $baseCustomers->firstWhere('customer_id', $siti->id));

        $bucket = $this->aging($this->manager, ['bucket' => '0_7'])->assertOk()
            ->assertJsonPath('summary.total_receivable', '350.00')
            ->assertJsonPath('summary.invoice_count', 3)
            ->assertJsonPath('invoices.meta.total', 1);

        $this->assertSame($base->json('summary'), $bucket->json('summary'));
        $this->assertSame([$this->customer->id, $siti->id], collect($bucket->json('by_customer'))->pluck('customer_id')->all());
        $this->assertSame(['INV-SUM-A1'], array_column($bucket->json('invoices.data'), 'invoice_number'));

        $byCustomer = $this->aging($this->manager, ['customer_id' => $this->customer->id])->assertOk()
            ->assertJsonPath('summary.total_receivable', '300.00')
            ->assertJsonPath('summary.invoice_count', 2)
            ->assertJsonPath('summary.overdue_count', 1)
            ->assertJsonPath('summary.overdue_total', '100.00')
            ->assertJsonPath('invoices.meta.total', 2);

        $this->assertSame([
            '0_7' => ['count' => 1, 'total' => '100.00'],
            '8_30' => ['count' => 0, 'total' => '0.00'],
            '31_60' => ['count' => 0, 'total' => '0.00'],
            'over_60' => ['count' => 1, 'total' => '200.00'],
        ], $byCustomer->json('summary.buckets'));
        $this->assertSame([$this->customer->id, $siti->id], collect($byCustomer->json('by_customer'))->pluck('customer_id')->all());
        $this->assertSame(['INV-SUM-A2', 'INV-SUM-A1'], array_column($byCustomer->json('invoices.data'), 'invoice_number'));

        $overdue = $this->aging($this->manager, ['overdue_only' => '1'])->assertOk()
            ->assertJsonPath('summary.total_receivable', '150.00')
            ->assertJsonPath('summary.invoice_count', 2)
            ->assertJsonPath('summary.overdue_count', 2)
            ->assertJsonPath('summary.overdue_total', '150.00')
            ->assertJsonPath('invoices.meta.total', 2);

        $this->assertSame([
            '0_7' => ['count' => 1, 'total' => '100.00'],
            '8_30' => ['count' => 1, 'total' => '50.00'],
            '31_60' => ['count' => 0, 'total' => '0.00'],
            'over_60' => ['count' => 0, 'total' => '0.00'],
        ], $overdue->json('summary.buckets'));
        $this->assertSame(
            ['100.00', '50.00'],
            collect($overdue->json('by_customer'))->pluck('total_receivable')->all()
        );

        $search = $this->aging($this->manager, ['search' => 'siti'])->assertOk()
            ->assertJsonPath('summary.total_receivable', '50.00')
            ->assertJsonPath('summary.invoice_count', 1)
            ->assertJsonPath('invoices.meta.total', 1);
        $this->assertSame(['Siti Reseller'], collect($search->json('by_customer'))->pluck('customer_name')->all());
        $this->assertSame(['INV-SUM-B1'], array_column($search->json('invoices.data'), 'invoice_number'));

        $all = $this->aging($this->owner, ['branch_id' => 'all'])->assertOk()
            ->assertJsonPath('summary.total_receivable', '750.00')
            ->assertJsonPath('summary.invoice_count', 4)
            ->assertJsonPath('invoices.meta.total', 4);
        $this->assertContains(
            $otherBranchCustomer->id,
            collect($all->json('by_customer'))->pluck('customer_id')->all()
        );
    }

    public function test_by_customer_returns_top_20_ordered_with_deterministic_ties(): void
    {
        $kembarA = $this->createCustomer('Kembar', '081100000001', 'Reguler');
        $kembarB = $this->createCustomer('Kembar', '081100000002', 'Reguler');

        $this->invoice('INV-TOP-KA', $this->branchOne, $kembarA, '2026-11-05', '50.00');
        $this->invoice('INV-TOP-KB', $this->branchOne, $kembarB, '2026-12-16', '50.00', 0, '2026-12-15');

        $pelanggan = [];

        foreach (range(1, 19) as $index) {
            $name = sprintf('Pelanggan %02d', $index);
            $customer = $this->createCustomer($name, sprintf('08220000%04d', $index), 'Reguler');
            $pelanggan[$name] = $customer;
            $this->invoice('INV-TOP-'.sprintf('%02d', $index), $this->branchOne, $customer, '2026-12-16', '10.00');
        }

        $response = $this->aging($this->manager, ['per_page' => 100])->assertOk()
            ->assertJsonPath('invoices.meta.total', 21);

        $byCustomer = $response->json('by_customer');
        $this->assertCount(20, $byCustomer);

        $expectedNames = ['Kembar', 'Kembar', ...array_map(
            static fn (int $index): string => sprintf('Pelanggan %02d', $index),
            range(1, 18)
        )];
        $this->assertSame($expectedNames, array_column($byCustomer, 'customer_name'));
        $this->assertNotContains('Pelanggan 19', array_column($byCustomer, 'customer_name'));

        $kembarIds = [$kembarA->id, $kembarB->id];
        sort($kembarIds);
        $this->assertSame($kembarIds, [$byCustomer[0]['customer_id'], $byCustomer[1]['customer_id']]);
        $this->assertSame('50.00', $byCustomer[0]['total_receivable']);
        $this->assertSame('50.00', $byCustomer[1]['total_receivable']);

        $rowA = collect($byCustomer)->firstWhere('customer_id', $kembarA->id);
        $rowB = collect($byCustomer)->firstWhere('customer_id', $kembarB->id);
        $this->assertSame('2026-11-05', $rowA['oldest_invoice_date']);
        $this->assertSame(0, $rowA['overdue_count']);
        $this->assertSame(1, $rowB['overdue_count']);
        $this->assertSame('10.00', $byCustomer[19]['total_receivable']);
        $this->assertSame($pelanggan['Pelanggan 18']->id, $byCustomer[19]['customer_id']);
    }

    public function test_invoice_filters_search_case_insensitive_and_archived_customer_resolution(): void
    {
        $siti = $this->createCustomer('Siti Aminah', '081211112222', 'Reguler');

        $this->invoice('INV-FLT-A1', $this->branchOne, $this->customer, '2026-12-16', '100.00', 0, '2026-12-15');
        $this->invoice('INV-FLT-A2', $this->branchOne, $this->customer, '2026-10-01', '200.00', 0, null);
        $this->invoice('INV-FLT-B1', $this->branchOne, $siti, '2026-11-20', '50.00', 0, '2026-12-15');

        $siti->delete();

        $bucket = $this->aging($this->manager, ['bucket' => 'over_60'])->assertOk();
        $this->assertSame(['INV-FLT-A2'], array_column($bucket->json('invoices.data'), 'invoice_number'));

        $overdue = $this->aging($this->manager, ['overdue_only' => '1'])->assertOk();
        $this->assertSame(['INV-FLT-B1', 'INV-FLT-A1'], array_column($overdue->json('invoices.data'), 'invoice_number'));
        $archivedRow = collect($overdue->json('invoices.data'))->firstWhere('invoice_number', 'INV-FLT-B1');
        $this->assertSame('Siti Aminah', $archivedRow['customer_name']);

        $notOverdue = $this->aging($this->manager, ['overdue_only' => '0'])->assertOk();
        $this->assertSame(3, $notOverdue->json('invoices.meta.total'));

        $customerFilter = $this->aging($this->manager, ['customer_id' => $this->customer->id])->assertOk();
        $this->assertSame(['INV-FLT-A2', 'INV-FLT-A1'], array_column($customerFilter->json('invoices.data'), 'invoice_number'));

        $invoiceSearch = $this->aging($this->manager, ['search' => 'inv-flt-b1'])->assertOk();
        $this->assertSame(['INV-FLT-B1'], array_column($invoiceSearch->json('invoices.data'), 'invoice_number'));
        $this->assertSame('Siti Aminah', $invoiceSearch->json('invoices.data.0.customer_name'));

        $customerSearch = $this->aging($this->manager, ['search' => 'SITI'])->assertOk();
        $this->assertSame(['INV-FLT-B1'], array_column($customerSearch->json('invoices.data'), 'invoice_number'));

        $combined = $this->aging($this->manager, [
            'bucket' => '0_7',
            'customer_id' => $this->customer->id,
            'search' => 'budi',
        ])->assertOk();
        $this->assertSame(['INV-FLT-A1'], array_column($combined->json('invoices.data'), 'invoice_number'));
    }

    public function test_sorting_supports_each_column_and_direction_with_null_deadlines_last(): void
    {
        $s1 = $this->invoice('INV-SORT-1', $this->branchOne, $this->customer, '2026-12-01', '50.00', 0, null, '500.00');
        $s2 = $this->invoice('INV-SORT-2', $this->branchOne, $this->customer, '2026-12-05', '150.00', 0, '2026-12-10', '200.00');
        $s3 = $this->invoice('INV-SORT-3', $this->branchOne, $this->customer, '2026-12-10', '75.00', 0, '2026-12-14', '800.00');
        $s4 = $this->invoice('INV-SORT-4', $this->branchOne, $this->customer, '2026-12-10', '75.00', 0, null, '800.00');

        $tieAsc = strcmp($s3->id, $s4->id) < 0 ? ['INV-SORT-3', 'INV-SORT-4'] : ['INV-SORT-4', 'INV-SORT-3'];
        $tieDesc = strcmp($s3->id, $s4->id) > 0 ? ['INV-SORT-3', 'INV-SORT-4'] : ['INV-SORT-4', 'INV-SORT-3'];

        $default = $this->aging($this->manager)->assertOk();
        $this->assertSame(
            ['INV-SORT-1', 'INV-SORT-2', ...$tieAsc],
            array_column($default->json('invoices.data'), 'invoice_number')
        );

        $cases = [
            ['sort' => 'created_date', 'direction' => 'asc', 'expected' => ['INV-SORT-1', 'INV-SORT-2', ...$tieAsc]],
            ['sort' => 'created_date', 'direction' => 'desc', 'expected' => [...$tieDesc, 'INV-SORT-2', 'INV-SORT-1']],
            ['sort' => 'accounts_receivable', 'direction' => 'asc', 'expected' => ['INV-SORT-1', ...$tieAsc, 'INV-SORT-2']],
            ['sort' => 'accounts_receivable', 'direction' => 'desc', 'expected' => ['INV-SORT-2', ...$tieDesc, 'INV-SORT-1']],
            ['sort' => 'grand_total', 'direction' => 'asc', 'expected' => ['INV-SORT-2', 'INV-SORT-1', ...$tieAsc]],
            ['sort' => 'grand_total', 'direction' => 'desc', 'expected' => [...$tieDesc, 'INV-SORT-1', 'INV-SORT-2']],
        ];

        foreach ($cases as $case) {
            $response = $this->aging($this->manager, [
                'sort' => $case['sort'],
                'direction' => $case['direction'],
            ])->assertOk();

            $this->assertSame(
                $case['expected'],
                array_column($response->json('invoices.data'), 'invoice_number'),
                "{$case['sort']} {$case['direction']}"
            );
        }

        $deadlineAsc = $this->aging($this->manager, ['sort' => 'deadline', 'direction' => 'asc'])->assertOk();
        $nullIdsAsc = [$s1->id, $s4->id];
        sort($nullIdsAsc);
        $expectedDeadlineAsc = ['INV-SORT-2', 'INV-SORT-3'];
        foreach ($nullIdsAsc as $id) {
            $expectedDeadlineAsc[] = $id === $s1->id ? 'INV-SORT-1' : 'INV-SORT-4';
        }
        $this->assertSame($expectedDeadlineAsc, array_column($deadlineAsc->json('invoices.data'), 'invoice_number'));

        $deadlineDesc = $this->aging($this->manager, ['sort' => 'deadline', 'direction' => 'desc'])->assertOk();
        $nullIdsDesc = [$s1->id, $s4->id];
        rsort($nullIdsDesc);
        $expectedDeadlineDesc = ['INV-SORT-3', 'INV-SORT-2'];
        foreach ($nullIdsDesc as $id) {
            $expectedDeadlineDesc[] = $id === $s1->id ? 'INV-SORT-1' : 'INV-SORT-4';
        }
        $this->assertSame($expectedDeadlineDesc, array_column($deadlineDesc->json('invoices.data'), 'invoice_number'));
    }

    public function test_pagination_returns_meta_links_and_per_page(): void
    {
        foreach (range(1, 5) as $index) {
            $this->invoice(
                'INV-PG-'.$index,
                $this->branchOne,
                $this->customer,
                sprintf('2026-12-%02d', 9 + $index),
                '100.00'
            );
        }

        $pageTwo = $this->aging($this->manager, ['per_page' => 2, 'page' => 2])->assertOk()
            ->assertJsonPath('invoices.meta.current_page', 2)
            ->assertJsonPath('invoices.meta.per_page', 2)
            ->assertJsonPath('invoices.meta.last_page', 3)
            ->assertJsonPath('invoices.meta.total', 5)
            ->assertJsonCount(2, 'invoices.data');

        $this->assertSame(['INV-PG-3', 'INV-PG-4'], array_column($pageTwo->json('invoices.data'), 'invoice_number'));

        $links = $pageTwo->json('invoices.links');
        $this->assertSame(['first', 'last', 'prev', 'next'], array_keys($links));
        $this->assertStringContainsString('page=1', (string) $links['first']);
        $this->assertStringContainsString('page=3', (string) $links['last']);
        $this->assertStringContainsString('page=1', (string) $links['prev']);
        $this->assertStringContainsString('page=3', (string) $links['next']);
        $this->assertStringContainsString('per_page=2', (string) $links['next']);

        $filteredLinks = $this->aging($this->manager, [
            'per_page' => 2,
            'page' => 1,
            'bucket' => '0_7',
        ])->assertOk();
        $this->assertStringContainsString('bucket=0_7', (string) $filteredLinks->json('invoices.links.next'));
        $this->assertStringContainsString('per_page=2', (string) $filteredLinks->json('invoices.links.next'));

        $defaultPerPage = $this->aging($this->manager)->assertOk()
            ->assertJsonPath('invoices.meta.per_page', 20);
        $this->assertCount(5, $defaultPerPage->json('invoices.data'));
    }

    public function test_export_without_dates_honors_filters_and_records_audit_metadata(): void
    {
        $siti = $this->createCustomer('Siti Reseller', '081200002222', 'Reseller');

        $this->invoice('INV-AGING-A1', $this->branchOne, $this->customer, '2026-12-16', '100.00', 0, '2026-12-15', '100.00', '0.00', true);
        $this->invoice('INV-AGING-A2', $this->branchOne, $this->customer, '2026-10-01', '200.00');
        $this->invoice('INV-AGING-B1', $this->branchOne, $siti, '2026-11-20', '50.00', 0, '2026-12-15');

        $unfiltered = $this->actingAs($this->owner)
            ->get('/api/v1/reports/receivables-aging/export?format=xlsx&branch_id=all')
            ->assertOk();
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $unfiltered->headers->get('Content-Type')
        );
        $this->assertSame(
            'attachment; filename="laporan-receivables-aging-all-2026-12-16.xlsx"',
            $unfiltered->headers->get('Content-Disposition')
        );
        $content = $unfiltered->streamedContent();
        $this->assertStringStartsWith('PK', $content);

        $rows = $this->readXlsx($content);
        $this->assertSame(['Laporan', 'Aging Piutang Pelanggan'], $rows[0]);
        $this->assertContains(['Periode', 'Per tanggal 2026-12-16'], $rows);

        $summary = $this->summaryValues($rows);
        $this->assertNumericEquals(350, $summary['Total Piutang'] ?? null);
        $this->assertNumericEquals(3, $summary['Jumlah Invoice'] ?? null);
        $this->assertNumericEquals(2, $summary['Lewat Tenggat'] ?? null);
        $this->assertNumericEquals(150, $summary['Total Lewat Tenggat'] ?? null);

        $bucketSection = $this->sectionRows($rows, 'Ringkasan Umur Piutang');
        $this->assertSame(['Kelompok Umur', 'Jumlah Invoice', 'Total Piutang'], $bucketSection['headers']);
        $zeroSeven = $this->findRow($bucketSection['rows'], [0 => '0-7 Hari']);
        $this->assertNumericEquals(1, $zeroSeven[1]);
        $this->assertNumericEquals(100, $zeroSeven[2]);
        $overSixty = $this->findRow($bucketSection['rows'], [0 => '> 60 Hari']);
        $this->assertNumericEquals(1, $overSixty[1]);
        $this->assertNumericEquals(200, $overSixty[2]);

        $debtorSection = $this->sectionRows($rows, 'Pelanggan Teratas');
        $this->assertSame(
            ['Pelanggan', 'Telepon', 'Tipe', 'Jumlah Invoice', 'Lewat Tenggat', 'Total Piutang', 'Invoice Tertua'],
            $debtorSection['headers']
        );
        $this->assertCount(2, $debtorSection['rows']);
        $this->assertSame('Budi Pelanggan', $debtorSection['rows'][0][0]);
        $this->assertNumericEquals(300, $debtorSection['rows'][0][5]);
        $this->assertSame('Siti Reseller', $debtorSection['rows'][1][0]);
        $this->assertNumericEquals(50, $debtorSection['rows'][1][5]);

        $invoiceSection = $this->sectionRows($rows, 'Daftar Invoice Belum Lunas');
        $this->assertSame(
            ['Tanggal', 'Invoice', 'Cabang', 'Pelanggan', 'Jatuh Tempo', 'Umur (Hari)', 'Kelompok Umur', 'Status', 'Total', 'DP', 'Sisa Piutang'],
            $invoiceSection['headers']
        );
        $this->assertCount(3, $invoiceSection['rows']);
        $detailRow = $this->findRow($invoiceSection['rows'], [1 => 'INV-AGING-A1']);
        $this->assertSame('2026-12-16', $detailRow[0]);
        $this->assertSame('Branch One', $detailRow[2]);
        $this->assertSame('Budi Pelanggan', $detailRow[3]);
        $this->assertSame('2026-12-15', $detailRow[4]);
        $this->assertNumericEquals(0, $detailRow[5]);
        $this->assertSame('Belum Lunas', $detailRow[7]);
        $this->assertNumericEquals(100, $detailRow[8]);
        $this->assertNumericEquals(0, $detailRow[9]);
        $this->assertNumericEquals(100, $detailRow[10]);

        $unfilteredAudit = $this->exportAudit($this->owner, static fn (ActivityLog $log): bool => ($log->payload['filters'] ?? null) === []);
        $this->assertNotNull($unfilteredAudit);
        $this->assertSame('owner', $unfilteredAudit->role);
        $this->assertNull($unfilteredAudit->branch_id);
        $this->assertSame('receivables-aging', $unfilteredAudit->payload['report_type'] ?? null);
        $this->assertSame('xlsx', $unfilteredAudit->payload['format'] ?? null);
        $this->assertSame('all', $unfilteredAudit->payload['branch_id'] ?? null);
        $this->assertSame('2026-12-16', $unfilteredAudit->payload['as_of'] ?? null);
        $this->assertArrayNotHasKey('start_date', $unfilteredAudit->payload);
        $this->assertArrayNotHasKey('end_date', $unfilteredAudit->payload);
        $this->assertTrue(
            ! array_key_exists('period', $unfilteredAudit->payload)
            || $unfilteredAudit->payload['period'] === null
        );
        $this->assertSame(
            'Mengekspor Aging Piutang Pelanggan (XLSX) untuk Semua Cabang per tanggal 2026-12-16.',
            $unfilteredAudit->description
        );

        $filtered = $this->actingAs($this->owner)
            ->get('/api/v1/reports/receivables-aging/export?format=xlsx&branch_id='.$this->branchOne->id
                .'&bucket=0_7&overdue_only=1&customer_id='.$this->customer->id.'&search=inv-aging-a1')
            ->assertOk();
        $this->assertSame(
            'attachment; filename="laporan-receivables-aging-b1-2026-12-16.xlsx"',
            $filtered->headers->get('Content-Disposition')
        );

        $filteredRows = $this->readXlsx((string) $filtered->streamedContent());
        $filteredSummary = $this->summaryValues($filteredRows);
        $this->assertNumericEquals(100, $filteredSummary['Total Piutang'] ?? null);
        $this->assertNumericEquals(1, $filteredSummary['Jumlah Invoice'] ?? null);
        $this->assertNumericEquals(1, $filteredSummary['Lewat Tenggat'] ?? null);
        $this->assertNumericEquals(100, $filteredSummary['Total Lewat Tenggat'] ?? null);

        $filteredInvoices = $this->sectionRows($filteredRows, 'Daftar Invoice Belum Lunas');
        $this->assertCount(1, $filteredInvoices['rows']);
        $this->assertSame('INV-AGING-A1', $filteredInvoices['rows'][0][1]);

        $filteredDebtors = $this->sectionRows($filteredRows, 'Pelanggan Teratas');
        $this->assertCount(1, $filteredDebtors['rows']);
        $this->assertSame('Budi Pelanggan', $filteredDebtors['rows'][0][0]);
        $this->assertNumericEquals(100, $filteredDebtors['rows'][0][5]);

        $expectedFilters = [
            'bucket' => '0_7',
            'overdue_only' => true,
            'customer_id' => $this->customer->id,
            'search' => 'inv-aging-a1',
        ];
        $filteredAudit = $this->exportAudit(
            $this->owner,
            static fn (ActivityLog $log): bool => ($log->payload['filters'] ?? null) === $expectedFilters
        );
        $this->assertNotNull($filteredAudit);
        $this->assertSame($this->branchOne->id, $filteredAudit->payload['branch_id'] ?? null);
        $this->assertSame($this->branchOne->id, $filteredAudit->branch_id);
        $this->assertSame('2026-12-16', $filteredAudit->payload['as_of'] ?? null);
        $this->assertSame($expectedFilters, $filteredAudit->payload['filters'] ?? null);
        $this->assertStringContainsString(
            'Mengekspor Aging Piutang Pelanggan (XLSX) untuk Branch One per tanggal 2026-12-16',
            $filteredAudit->description
        );
        $this->assertStringContainsString('filter bucket 0_7, lewat tenggat', $filteredAudit->description);
        $this->assertStringContainsString('pelanggan '.$this->customer->id, $filteredAudit->description);
        $this->assertStringContainsString('pencarian inv-aging-a1', $filteredAudit->description);

        $pdf = $this->actingAs($this->owner)
            ->get('/api/v1/reports/receivables-aging/export?format=pdf&branch_id='.$this->branchOne->id)
            ->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertSame(
            'attachment; filename="laporan-receivables-aging-b1-2026-12-16.pdf"',
            $pdf->headers->get('Content-Disposition')
        );
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
    }

    public function test_export_enforces_roles_and_manager_branch_scope_and_keeps_date_requirement_for_existing_types(): void
    {
        $this->invoice('INV-EXPORT-SCOPE', $this->branchOne, $this->customer, '2026-12-16', '100.00');

        $baseUrl = '/api/v1/reports/receivables-aging/export?format=xlsx';

        $this->getJson($baseUrl)->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production, $this->managerWithoutBranch] as $actor) {
            $this->actingAs($actor)->getJson($baseUrl)->assertForbidden();
        }

        $managerOwn = $this->actingAs($this->manager)
            ->get($baseUrl)
            ->assertOk();
        $this->assertSame(
            'attachment; filename="laporan-receivables-aging-b1-2026-12-16.xlsx"',
            $managerOwn->headers->get('Content-Disposition')
        );

        $managerAudit = $this->exportAudit($this->manager, static fn (ActivityLog $log): bool => true);
        $this->assertNotNull($managerAudit);
        $this->assertSame('manager', $managerAudit->role);
        $this->assertSame($this->branchOne->id, $managerAudit->branch_id);
        $this->assertSame($this->branchOne->id, $managerAudit->payload['branch_id'] ?? null);

        $this->actingAs($this->manager)
            ->getJson($baseUrl.'&branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson($baseUrl.'&branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson($baseUrl.'&branch_id=not-a-uuid')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/reports/gross-revenue/export?format=xlsx')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_date']);
    }

    private function createCustomer(string $name, string $phone, string $type): Customer
    {
        return Customer::create([
            'name' => $name,
            'phone' => $phone,
            'type' => $type,
        ]);
    }

    private function invoice(
        string $number,
        Branch $branch,
        Customer $customer,
        string $createdDate,
        string $receivable = '100.00',
        int $status = 0,
        ?string $deadline = null,
        ?string $grandTotal = null,
        string $dpAmount = '0.00',
        bool $followUp = false
    ): Invoice {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => $createdDate,
            'customer_id' => $customer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => $dpAmount,
            'accounts_receivable' => $receivable,
            'grand_total' => $grandTotal ?? $receivable,
            'total_cost' => 0,
            'total_profit' => 0,
            'deadline' => $deadline,
            'pickup_status' => 0,
            'source' => 0,
            'follow_up' => $followUp,
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function aging(User $actor, array $query = [], ?string $rawQuery = null): TestResponse
    {
        $url = '/api/v1/reports/receivables-aging';

        if ($rawQuery !== null) {
            $url .= '?'.$rawQuery;
        } elseif ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        return $this->actingAs($actor)->getJson($url);
    }

    /**
     * @param  callable(ActivityLog): bool  $callback
     */
    private function exportAudit(User $actor, callable $callback): ?ActivityLog
    {
        return ActivityLog::query()
            ->where('action', 'EXPORT')
            ->where('user_id', $actor->id)
            ->get()
            ->first($callback);
    }

    /**
     * @return list<list<mixed>>
     */
    private function readXlsx(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'receivables_aging_export_');

        if ($path === false) {
            $this->fail('Unable to create a temporary file for the XLSX export.');
        }

        try {
            file_put_contents($path, $content);

            $reader = new XlsxReader;
            $reader->open($path);

            $rows = [];

            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }

                break;
            }

            $reader->close();
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        return $rows;
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summaryValues(array $rows): array
    {
        $start = null;

        foreach ($rows as $index => $row) {
            if ($row === ['Ringkasan', 'Nilai']) {
                $start = $index + 1;
                break;
            }
        }

        $this->assertNotNull($start, 'Summary header row not found.');

        $values = [];

        for ($index = $start; $index < count($rows); $index++) {
            if (count($rows[$index]) !== 2) {
                break;
            }

            $values[(string) $rows[$index][0]] = $rows[$index][1];
        }

        return $values;
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @return array{headers: list<mixed>, rows: list<list<mixed>>}
     */
    private function sectionRows(array $rows, string $title): array
    {
        foreach ($rows as $index => $row) {
            if ($row !== [$title]) {
                continue;
            }

            $headers = $rows[$index + 1] ?? [];
            $sectionRows = [];

            for ($rowIndex = $index + 2; $rowIndex < count($rows); $rowIndex++) {
                if (count($rows[$rowIndex]) !== count($headers)) {
                    break;
                }

                $sectionRows[] = $rows[$rowIndex];
            }

            return [
                'headers' => $headers,
                'rows' => $sectionRows,
            ];
        }

        $this->fail("Section [{$title}] not found.");
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @param  array<int, mixed>  $expected
     * @return list<mixed>
     */
    private function findRow(array $rows, array $expected): array
    {
        foreach ($rows as $row) {
            $matches = true;

            foreach ($expected as $index => $value) {
                if (($row[$index] ?? null) !== $value) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return $row;
            }
        }

        $this->fail('Expected row not found: '.json_encode($expected));
    }

    private function assertNumericEquals(int|float $expected, mixed $actual): void
    {
        $this->assertTrue(
            is_int($actual) || is_float($actual),
            'Expected a numeric cell, got '.get_debug_type($actual).'.'
        );
        $this->assertEqualsWithDelta((float) $expected, (float) $actual, 0.0001);
    }
}
