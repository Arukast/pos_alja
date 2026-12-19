<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class CashierShiftApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const ALREADY_OPEN_MESSAGE = 'Shift kasir untuk cabang ini sudah dibuka.';

    private const ALREADY_CLOSED_MESSAGE = 'Shift kasir sudah ditutup.';

    private const OWNER_BRANCH_REQUIRED_MESSAGE = 'Pilih cabang untuk melihat shift kasir aktif.';

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $otherManager;

    private User $branchlessManager;

    private User $cashier;

    private User $otherCashier;

    private User $branchlessCashier;

    private User $designer;

    private User $production;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->otherManager = $this->user('manager', $this->branchTwo);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->otherCashier = $this->user('cashier', $this->branchTwo);
        $this->branchlessCashier = $this->user('cashier', null);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Shift Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_guest_is_unauthorized_on_all_cashier_shift_routes(): void
    {
        $shift = $this->shift($this->branchOne, $this->cashier);

        $this->getJson('/api/v1/cashier-shifts')->assertUnauthorized();
        $this->getJson('/api/v1/cashier-shifts/current')->assertUnauthorized();
        $this->postJson('/api/v1/cashier-shifts/open', [
            'opening_cash' => 100000,
        ])->assertUnauthorized();
        $this->postJson("/api/v1/cashier-shifts/{$shift->id}/close", [
            'counted_cash' => 100000,
        ])->assertUnauthorized();

        $this->assertSame('open', $shift->fresh()->status);
    }

    public function test_designer_and_production_are_forbidden_on_all_cashier_shift_routes(): void
    {
        $shift = $this->shift($this->branchOne, $this->cashier);

        foreach ([$this->designer, $this->production] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/cashier-shifts')
                ->assertForbidden();
            $this->actingAs($actor)
                ->getJson('/api/v1/cashier-shifts/current')
                ->assertForbidden();
            $this->actingAs($actor)
                ->postJson('/api/v1/cashier-shifts/open', ['opening_cash' => 0])
                ->assertForbidden();
            $this->actingAs($actor)
                ->postJson("/api/v1/cashier-shifts/{$shift->id}/close", ['counted_cash' => 0])
                ->assertForbidden();
        }

        $this->assertSame('open', $shift->fresh()->status);
        $this->assertSame(1, CashierShift::query()->count());
    }

    public function test_branchless_manager_and_cashier_are_forbidden(): void
    {
        $shift = $this->shift($this->branchOne, $this->cashier);

        $this->actingAs($this->branchlessManager)
            ->getJson('/api/v1/cashier-shifts')
            ->assertForbidden();
        $this->actingAs($this->branchlessManager)
            ->getJson('/api/v1/cashier-shifts/current')
            ->assertForbidden();
        $this->actingAs($this->branchlessManager)
            ->postJson("/api/v1/cashier-shifts/{$shift->id}/close", ['counted_cash' => 100000])
            ->assertForbidden();

        $this->actingAs($this->branchlessCashier)
            ->getJson('/api/v1/cashier-shifts')
            ->assertForbidden();
        $this->actingAs($this->branchlessCashier)
            ->getJson('/api/v1/cashier-shifts/current')
            ->assertForbidden();
        $this->actingAs($this->branchlessCashier)
            ->postJson('/api/v1/cashier-shifts/open', ['opening_cash' => 100000])
            ->assertForbidden();
        $this->actingAs($this->branchlessCashier)
            ->postJson("/api/v1/cashier-shifts/{$shift->id}/close", ['counted_cash' => 100000])
            ->assertForbidden();

        $this->assertSame(1, CashierShift::query()->count());
        $this->assertSame('open', $shift->fresh()->status);
    }

    public function test_cashier_opens_own_branch_shift_with_audit_and_broadcast(): void
    {
        Event::fake([OrderUpdated::class]);
        Carbon::setTestNow('2026-12-15 08:00:00');

        $response = $this->actingAs($this->cashier)
            ->postJson('/api/v1/cashier-shifts/open', [
                'opening_cash' => 200000,
            ])
            ->assertCreated()
            ->assertJsonPath('shift.branch.id', $this->branchOne->id)
            ->assertJsonPath('shift.branch.name', 'Branch One')
            ->assertJsonPath('shift.cashier.id', $this->cashier->id)
            ->assertJsonPath('shift.cashier.name', $this->cashier->name)
            ->assertJsonPath('shift.closed_by', null)
            ->assertJsonPath('shift.status', 'open')
            ->assertJsonPath('shift.closed_at', null)
            ->assertJsonPath('shift.opening_cash', '200000.00')
            ->assertJsonPath('shift.cash_payments_total', '0.00')
            ->assertJsonPath('shift.transfer_payments_total', '0.00')
            ->assertJsonPath('shift.qris_payments_total', '0.00')
            ->assertJsonPath('shift.cash_expenses_total', '0.00')
            ->assertJsonPath('shift.cash_refunds_total', '0.00')
            ->assertJsonPath('shift.expected_cash', '200000.00')
            ->assertJsonPath('shift.counted_cash', null)
            ->assertJsonPath('shift.variance', null)
            ->assertJsonPath('shift.notes', null);

        $this->assertNotNull($response->json('shift.opened_at'));

        $shiftId = (string) $response->json('shift.id');
        $shift = CashierShift::query()->findOrFail($shiftId);

        $this->assertSame($this->branchOne->id, $shift->branch_id);
        $this->assertSame($this->cashier->id, $shift->cashier_id);
        $this->assertSame('open', $shift->status);
        $this->assertTrue($shift->opened_at->equalTo(Carbon::parse('2026-12-15 08:00:00')));
        $this->assertNull($shift->closed_at);
        $this->assertNull($shift->closed_by);
        $this->assertSame('200000.00', $shift->opening_cash);
        $this->assertSame('0.00', $shift->cash_payments_total);
        $this->assertSame('0.00', $shift->transfer_payments_total);
        $this->assertSame('0.00', $shift->qris_payments_total);
        $this->assertSame('0.00', $shift->cash_expenses_total);
        $this->assertSame('0.00', $shift->cash_refunds_total);
        $this->assertSame('0.00', $shift->expected_cash);
        $this->assertNull($shift->counted_cash);
        $this->assertNull($shift->variance);
        $this->assertNull($shift->notes);

        $audit = ActivityLog::query()
            ->where('action', 'CASHIER_SHIFT_OPEN')
            ->where('model_type', CashierShift::class)
            ->where('model_id', $shiftId)
            ->sole();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->cashier->id, $audit->user_id);
        $this->assertSame($shiftId, $audit->payload['shift_id']);
        $this->assertSame('200000.00', $audit->payload['opening_cash']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_manager_and_owner_cannot_open_shift(): void
    {
        foreach ([$this->manager, $this->otherManager, $this->owner] as $actor) {
            $this->actingAs($actor)
                ->postJson('/api/v1/cashier-shifts/open', [
                    'opening_cash' => 100000,
                ])
                ->assertForbidden();
        }

        $this->assertSame(0, CashierShift::query()->count());
    }

    public function test_second_open_same_branch_conflicts_with_409_and_keeps_first_shift(): void
    {
        Carbon::setTestNow('2026-12-15 08:00:00');

        $firstId = (string) $this->actingAs($this->cashier)
            ->postJson('/api/v1/cashier-shifts/open', ['opening_cash' => 100000])
            ->assertCreated()
            ->json('shift.id');

        $this->actingAs($this->cashier)
            ->postJson('/api/v1/cashier-shifts/open', ['opening_cash' => 50000])
            ->assertStatus(409)
            ->assertJsonPath('message', self::ALREADY_OPEN_MESSAGE);

        $this->assertSame(1, CashierShift::query()->count());
        $this->assertSame(
            1,
            CashierShift::query()
                ->where('branch_id', $this->branchOne->id)
                ->where('status', 'open')
                ->count()
        );

        $first = CashierShift::query()->findOrFail($firstId);
        $this->assertSame('open', $first->status);
        $this->assertSame('100000.00', $first->opening_cash);
    }

    public function test_owner_current_requires_specific_branch_and_returns_shift_or_null(): void
    {
        $shift = $this->shift($this->branchOne, $this->cashier, [
            'opened_at' => Carbon::parse('2026-12-15 08:00:00'),
            'opening_cash' => '100000.00',
        ]);

        $deletedBranch = $this->branch('Deleted Branch');
        $deletedBranchId = $deletedBranch->id;
        $deletedBranch->delete();

        foreach ([
            '/api/v1/cashier-shifts/current',
            '/api/v1/cashier-shifts/current?branch_id=all',
            '/api/v1/cashier-shifts/current?branch_id=not-a-uuid',
            '/api/v1/cashier-shifts/current?branch_id='.$deletedBranchId,
        ] as $url) {
            $this->actingAs($this->owner)
                ->getJson($url)
                ->assertStatus(422)
                ->assertJsonPath('errors.branch_id.0', self::OWNER_BRANCH_REQUIRED_MESSAGE);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/cashier-shifts/current?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('shift.id', $shift->id)
            ->assertJsonPath('shift.branch.id', $this->branchOne->id);

        $empty = $this->actingAs($this->owner)
            ->getJson('/api/v1/cashier-shifts/current?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonPath('shift', null);

        $this->assertArrayHasKey('shift', $empty->json());
    }

    public function test_cashier_and_manager_current_resolve_own_branch_with_live_totals(): void
    {
        Carbon::setTestNow('2026-12-15 09:00:00');

        $shift = $this->shift($this->branchOne, $this->cashier, [
            'opened_at' => Carbon::parse('2026-12-15 08:00:00'),
            'opening_cash' => '100000.00',
        ]);
        $invoice = $this->invoice($this->branchOne, 'INV-SHIFT-CURRENT');
        $this->payment($invoice, 25000.0, 'Cash');

        foreach ([$this->cashier, $this->manager] as $actor) {
            $this->actingAs($actor)
                ->getJson('/api/v1/cashier-shifts/current?branch_id='.$this->branchTwo->id)
                ->assertOk()
                ->assertJsonPath('shift.id', $shift->id)
                ->assertJsonPath('shift.branch.id', $this->branchOne->id)
                ->assertJsonPath('shift.cash_payments_total', '25000.00')
                ->assertJsonPath('shift.expected_cash', '125000.00')
                ->assertJsonPath('shift.counted_cash', null)
                ->assertJsonPath('shift.variance', null);
        }

        $this->actingAs($this->otherManager)
            ->getJson('/api/v1/cashier-shifts/current')
            ->assertOk()
            ->assertJsonPath('shift', null);
    }

    public function test_open_and_close_validation_rejects_invalid_payloads(): void
    {
        $openCases = [
            [[], 'opening_cash'],
            [['opening_cash' => -1], 'opening_cash'],
            [['opening_cash' => 'abc'], 'opening_cash'],
            [['opening_cash' => 1000000000000], 'opening_cash'],
        ];

        foreach ($openCases as [$payload, $field]) {
            $this->actingAs($this->cashier)
                ->postJson('/api/v1/cashier-shifts/open', $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertSame(0, CashierShift::query()->count());

        $shift = $this->shift($this->branchOne, $this->cashier);

        $closeCases = [
            [[], 'counted_cash'],
            [['counted_cash' => -0.01], 'counted_cash'],
            [['counted_cash' => 'abc'], 'counted_cash'],
            [['counted_cash' => 1000000000000], 'counted_cash'],
            [['counted_cash' => 0, 'notes' => str_repeat('n', 1001)], 'notes'],
        ];

        foreach ($closeCases as [$payload, $field]) {
            $this->actingAs($this->cashier)
                ->postJson("/api/v1/cashier-shifts/{$shift->id}/close", $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $fresh = $shift->fresh();
        $this->assertSame('open', $fresh->status);
        $this->assertNull($fresh->closed_at);
        $this->assertNull($fresh->counted_cash);
        $this->assertNull($fresh->variance);
    }

    public function test_list_filter_validation_and_branch_filter_denials(): void
    {
        $invalidQueries = [
            'status=invalid' => 'status',
            'from=bad' => 'from',
            'to=bad' => 'to',
            'from=2026-12-15&to=2026-12-14' => 'to',
            'per_page=0' => 'per_page',
            'per_page=101' => 'per_page',
            'branch_id=not-a-uuid' => 'branch_id',
            'branch_id='.Str::uuid() => 'branch_id',
        ];

        foreach ($invalidQueries as $query => $field) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/cashier-shifts?'.$query)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->actingAs($this->manager)
            ->getJson('/api/v1/cashier-shifts?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/cashier-shifts?branch_id='.$this->branchTwo->id)
            ->assertForbidden();
    }

    public function test_live_summary_and_close_math_snapshots_audit_and_broadcast(): void
    {
        Event::fake([OrderUpdated::class]);
        Carbon::setTestNow('2026-12-15 08:00:00');

        $shiftId = (string) $this->actingAs($this->cashier)
            ->postJson('/api/v1/cashier-shifts/open', ['opening_cash' => 100000])
            ->assertCreated()
            ->json('shift.id');

        Carbon::setTestNow('2026-12-15 12:00:00');

        $invoice = $this->invoice($this->branchOne, 'INV-SHIFT-MATH');
        $this->payment($invoice, 40000.0, 'Cash', null, 50000.0);
        $this->payment($invoice, 25000.0, 'Transfer');
        $this->payment($invoice, 15000.0, 'QRIS');
        $this->expense($this->branchOne, 10000.0, 'Cash');
        $this->expense($this->branchOne, 5000.0, 'Cash', null, ['voided_at' => now()]);
        $this->expense($this->branchOne, 3000.0, 'Transfer');
        $this->refund($invoice, 7000.0, 'Cash');
        $this->refund($invoice, 2000.0, 'Transfer');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/cashier-shifts/current')
            ->assertOk()
            ->assertJsonPath('shift.id', $shiftId)
            ->assertJsonPath('shift.opening_cash', '100000.00')
            ->assertJsonPath('shift.cash_payments_total', '40000.00')
            ->assertJsonPath('shift.transfer_payments_total', '25000.00')
            ->assertJsonPath('shift.qris_payments_total', '15000.00')
            ->assertJsonPath('shift.cash_expenses_total', '10000.00')
            ->assertJsonPath('shift.cash_refunds_total', '7000.00')
            ->assertJsonPath('shift.expected_cash', '123000.00')
            ->assertJsonPath('shift.counted_cash', null)
            ->assertJsonPath('shift.variance', null);

        Carbon::setTestNow('2026-12-15 21:00:00');

        $response = $this->actingAs($this->cashier)
            ->postJson("/api/v1/cashier-shifts/{$shiftId}/close", [
                'counted_cash' => 113000,
                'notes' => 'Kurang catat',
            ])
            ->assertOk()
            ->assertJsonPath('shift.id', $shiftId)
            ->assertJsonPath('shift.status', 'closed')
            ->assertJsonPath('shift.closed_by.id', $this->cashier->id)
            ->assertJsonPath('shift.closed_by.name', $this->cashier->name)
            ->assertJsonPath('shift.opening_cash', '100000.00')
            ->assertJsonPath('shift.cash_payments_total', '40000.00')
            ->assertJsonPath('shift.transfer_payments_total', '25000.00')
            ->assertJsonPath('shift.qris_payments_total', '15000.00')
            ->assertJsonPath('shift.cash_expenses_total', '10000.00')
            ->assertJsonPath('shift.cash_refunds_total', '7000.00')
            ->assertJsonPath('shift.expected_cash', '123000.00')
            ->assertJsonPath('shift.counted_cash', '113000.00')
            ->assertJsonPath('shift.variance', '-10000.00')
            ->assertJsonPath('shift.notes', 'Kurang catat');

        $this->assertNotNull($response->json('shift.closed_at'));

        $fresh = CashierShift::query()->findOrFail($shiftId);
        $this->assertSame('closed', $fresh->status);
        $this->assertTrue($fresh->closed_at->equalTo(Carbon::parse('2026-12-15 21:00:00')));
        $this->assertSame($this->cashier->id, $fresh->closed_by);
        $this->assertSame('40000.00', $fresh->cash_payments_total);
        $this->assertSame('25000.00', $fresh->transfer_payments_total);
        $this->assertSame('15000.00', $fresh->qris_payments_total);
        $this->assertSame('10000.00', $fresh->cash_expenses_total);
        $this->assertSame('7000.00', $fresh->cash_refunds_total);
        $this->assertSame('123000.00', $fresh->expected_cash);
        $this->assertSame('113000.00', $fresh->counted_cash);
        $this->assertSame('-10000.00', $fresh->variance);
        $this->assertSame('Kurang catat', $fresh->notes);

        $audit = ActivityLog::query()
            ->where('action', 'CASHIER_SHIFT_CLOSE')
            ->where('model_type', CashierShift::class)
            ->where('model_id', $shiftId)
            ->sole();

        $this->assertSame($this->branchOne->id, $audit->branch_id);
        $this->assertSame($this->cashier->id, $audit->user_id);
        $this->assertSame('40000.00', $audit->payload['cash_payments_total']);
        $this->assertSame('25000.00', $audit->payload['transfer_payments_total']);
        $this->assertSame('15000.00', $audit->payload['qris_payments_total']);
        $this->assertSame('10000.00', $audit->payload['cash_expenses_total']);
        $this->assertSame('7000.00', $audit->payload['cash_refunds_total']);
        $this->assertSame('123000.00', $audit->payload['expected_cash']);
        $this->assertSame('113000.00', $audit->payload['counted_cash']);
        $this->assertSame('-10000.00', $audit->payload['variance']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );

        Carbon::setTestNow('2026-12-15 21:05:00');
        $this->payment($invoice, 9999.0, 'Cash');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/cashier-shifts/current')
            ->assertOk()
            ->assertJsonPath('shift', null);

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/cashier-shifts')
            ->assertOk()
            ->assertJsonPath('data.0.id', $shiftId)
            ->assertJsonPath('data.0.cash_payments_total', '40000.00');
    }

    public function test_positive_variance_and_owner_can_close_any_branch(): void
    {
        Event::fake([OrderUpdated::class]);
        Carbon::setTestNow('2026-12-15 08:00:00');

        $shiftId = (string) $this->actingAs($this->otherCashier)
            ->postJson('/api/v1/cashier-shifts/open', ['opening_cash' => 50000])
            ->assertCreated()
            ->json('shift.id');

        Carbon::setTestNow('2026-12-15 12:00:00');
        $invoice = $this->invoice($this->branchTwo, 'INV-SHIFT-OVERAGE');
        $this->payment($invoice, 10000.0, 'Cash');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/cashier-shifts/{$shiftId}/close", [
                'counted_cash' => 65000,
            ])
            ->assertOk()
            ->assertJsonPath('shift.branch.id', $this->branchTwo->id)
            ->assertJsonPath('shift.cashier.id', $this->otherCashier->id)
            ->assertJsonPath('shift.closed_by.id', $this->owner->id)
            ->assertJsonPath('shift.expected_cash', '60000.00')
            ->assertJsonPath('shift.counted_cash', '65000.00')
            ->assertJsonPath('shift.variance', '5000.00')
            ->assertJsonPath('shift.notes', null);

        $audit = ActivityLog::query()
            ->where('action', 'CASHIER_SHIFT_CLOSE')
            ->where('model_type', CashierShift::class)
            ->where('model_id', $shiftId)
            ->sole();

        $this->assertSame($this->branchTwo->id, $audit->branch_id);
        $this->assertSame($this->owner->id, $audit->user_id);
        $this->assertSame('60000.00', $audit->payload['expected_cash']);
        $this->assertSame('5000.00', $audit->payload['variance']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchTwo->id
        );
    }

    public function test_manager_closes_own_branch_and_cross_branch_close_is_forbidden(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');

        $branchOneShift = $this->shift($this->branchOne, $this->cashier, [
            'opened_at' => Carbon::parse('2026-12-15 08:00:00'),
            'opening_cash' => '100000.00',
        ]);
        $branchTwoShift = $this->shift($this->branchTwo, $this->otherCashier, [
            'opened_at' => Carbon::parse('2026-12-15 08:00:00'),
            'opening_cash' => '50000.00',
        ]);

        foreach ([$this->otherCashier, $this->otherManager] as $actor) {
            $this->actingAs($actor)
                ->postJson("/api/v1/cashier-shifts/{$branchOneShift->id}/close", [
                    'counted_cash' => 100000,
                ])
                ->assertForbidden();
        }

        $this->assertSame('open', $branchOneShift->fresh()->status);

        $this->actingAs($this->manager)
            ->postJson("/api/v1/cashier-shifts/{$branchOneShift->id}/close", [
                'counted_cash' => 100000,
                'notes' => 'Tutup manajer',
            ])
            ->assertOk()
            ->assertJsonPath('shift.status', 'closed')
            ->assertJsonPath('shift.closed_by.id', $this->manager->id)
            ->assertJsonPath('shift.variance', '0.00');

        $this->assertSame('open', $branchTwoShift->fresh()->status);
    }

    public function test_second_close_returns_422_and_preserves_first_snapshot(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');

        $shift = $this->shift($this->branchOne, $this->cashier, [
            'opened_at' => Carbon::parse('2026-12-15 08:00:00'),
            'opening_cash' => '100000.00',
        ]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/cashier-shifts/{$shift->id}/close", [
                'counted_cash' => 95000,
                'notes' => 'Tutup pertama',
            ])
            ->assertOk()
            ->assertJsonPath('shift.variance', '-5000.00');

        $closedAt = $shift->fresh()->closed_at;

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/cashier-shifts/{$shift->id}/close", [
                'counted_cash' => 100000,
                'notes' => 'Tutup kedua',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::ALREADY_CLOSED_MESSAGE);

        $fresh = $shift->fresh();
        $this->assertSame('closed', $fresh->status);
        $this->assertSame('95000.00', $fresh->counted_cash);
        $this->assertSame('-5000.00', $fresh->variance);
        $this->assertSame('Tutup pertama', $fresh->notes);
        $this->assertTrue($fresh->closed_at->equalTo($closedAt));
        $this->assertSame(1, ActivityLog::query()->where('action', 'CASHIER_SHIFT_CLOSE')->count());
    }

    public function test_list_filters_branch_scoping_ordering_pagination_and_money_strings(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');

        $b1Open = $this->shift($this->branchOne, $this->cashier, [
            'status' => 'open',
            'opened_at' => Carbon::parse('2026-12-15 08:00:00'),
            'opening_cash' => '100000.00',
        ]);
        $b1ClosedA = $this->shift($this->branchOne, $this->cashier, [
            'status' => 'closed',
            'opened_at' => Carbon::parse('2026-12-14 08:00:00'),
            'closed_at' => Carbon::parse('2026-12-14 20:00:00'),
            'closed_by' => $this->manager->id,
            'opening_cash' => '100000.00',
            'expected_cash' => '120000.00',
            'counted_cash' => '120000.00',
            'variance' => '0.00',
            'notes' => 'Shift lancar',
        ]);
        $b1ClosedB = $this->shift($this->branchOne, $this->cashier, [
            'status' => 'closed',
            'opened_at' => Carbon::parse('2026-12-12 08:00:00'),
            'closed_at' => Carbon::parse('2026-12-12 20:00:00'),
            'opening_cash' => '50000.00',
        ]);
        $b2Closed = $this->shift($this->branchTwo, $this->otherCashier, [
            'status' => 'closed',
            'opened_at' => Carbon::parse('2026-12-13 08:00:00'),
            'closed_at' => Carbon::parse('2026-12-13 20:00:00'),
            'opening_cash' => '75000.00',
        ]);
        $b2Open = $this->shift($this->branchTwo, $this->otherCashier, [
            'status' => 'open',
            'opened_at' => Carbon::parse('2026-12-15 09:00:00'),
            'opening_cash' => '75000.00',
        ]);

        $ownerResponse = $this->actingAs($this->owner)
            ->getJson('/api/v1/cashier-shifts')
            ->assertOk();

        $this->assertSame(
            [$b2Open->id, $b1Open->id, $b1ClosedA->id, $b2Closed->id, $b1ClosedB->id],
            collect($ownerResponse->json('data'))->pluck('id')->all()
        );

        $closedRow = collect($ownerResponse->json('data'))->firstWhere('id', $b1ClosedA->id);
        $this->assertNotNull($closedRow);
        $this->assertSame('closed', $closedRow['status']);
        $this->assertSame(['id' => $this->branchOne->id, 'name' => 'Branch One'], $closedRow['branch']);
        $this->assertSame(['id' => $this->cashier->id, 'name' => $this->cashier->name], $closedRow['cashier']);
        $this->assertSame(['id' => $this->manager->id, 'name' => $this->manager->name], $closedRow['closed_by']);
        $this->assertNotNull($closedRow['opened_at']);
        $this->assertNotNull($closedRow['closed_at']);
        $this->assertSame('100000.00', $closedRow['opening_cash']);
        $this->assertSame('120000.00', $closedRow['expected_cash']);
        $this->assertSame('120000.00', $closedRow['counted_cash']);
        $this->assertSame('0.00', $closedRow['variance']);
        $this->assertSame('Shift lancar', $closedRow['notes']);

        foreach ([
            'opening_cash',
            'cash_payments_total',
            'transfer_payments_total',
            'qris_payments_total',
            'cash_expenses_total',
            'cash_refunds_total',
            'expected_cash',
            'counted_cash',
            'variance',
        ] as $moneyKey) {
            $this->assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', (string) $closedRow[$moneyKey]);
        }

        $openRow = collect($ownerResponse->json('data'))->firstWhere('id', $b1Open->id);
        $this->assertNotNull($openRow);
        $this->assertSame('open', $openRow['status']);
        $this->assertSame('0.00', $openRow['cash_payments_total']);
        $this->assertSame('100000.00', $openRow['expected_cash']);
        $this->assertNull($openRow['counted_cash']);
        $this->assertNull($openRow['variance']);
        $this->assertNull($openRow['closed_by']);

        $this->assertSame(
            [$b2Open->id, $b1Open->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/cashier-shifts?status=open')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$b1ClosedA->id, $b2Closed->id, $b1ClosedB->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/cashier-shifts?status=closed')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$b1Open->id, $b1ClosedA->id, $b1ClosedB->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/cashier-shifts?branch_id='.$this->branchOne->id)
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$b2Open->id, $b2Closed->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/cashier-shifts?branch_id='.$this->branchTwo->id)
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$b2Open->id, $b1Open->id, $b1ClosedA->id, $b2Closed->id, $b1ClosedB->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/cashier-shifts?branch_id=all')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );
        $this->assertSame(
            [$b1ClosedA->id, $b2Closed->id],
            collect($this->actingAs($this->owner)
                ->getJson('/api/v1/cashier-shifts?from=2026-12-13&to=2026-12-14')
                ->assertOk()
                ->json('data'))->pluck('id')->all()
        );

        foreach ([$this->manager, $this->cashier] as $actor) {
            $ids = collect($this->actingAs($actor)
                ->getJson('/api/v1/cashier-shifts')
                ->assertOk()
                ->json('data'))->pluck('id')->all();

            $this->assertSame([$b1Open->id, $b1ClosedA->id, $b1ClosedB->id], $ids);
        }

        $this->actingAs($this->manager)
            ->getJson('/api/v1/cashier-shifts?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $b1Open->id)
            ->assertJsonPath('data.1.id', $b1ClosedA->id);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/cashier-shifts?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $b1ClosedB->id);
    }

    public function test_summary_window_excludes_out_of_window_and_other_branch_transactions(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:00');

        $shift = $this->shift($this->branchOne, $this->cashier, [
            'status' => 'open',
            'opened_at' => Carbon::parse('2026-12-15 08:00:00'),
            'opening_cash' => '50000.00',
        ]);
        $invoice = $this->invoice($this->branchOne, 'INV-SHIFT-WINDOW');
        $branchTwoInvoice = $this->invoice($this->branchTwo, 'INV-SHIFT-WINDOW-B2');

        $this->payment($invoice, 250.0, 'Cash', Carbon::parse('2026-12-15 08:00:00'));
        $this->payment($invoice, 10000.0, 'Cash', Carbon::parse('2026-12-15 09:00:00'));
        $this->payment($invoice, 500.0, 'Cash', Carbon::parse('2026-12-15 10:00:00'));
        $this->expense($this->branchOne, 2000.0, 'Cash', Carbon::parse('2026-12-15 09:30:00'));
        $this->refund($invoice, 1000.0, 'Cash', Carbon::parse('2026-12-15 09:45:00'));

        $this->payment($invoice, 9000.0, 'Cash', Carbon::parse('2026-12-15 07:59:59'));
        $this->payment($invoice, 8000.0, 'Cash', Carbon::parse('2026-12-15 10:00:01'));
        $this->expense($this->branchOne, 3000.0, 'Cash', Carbon::parse('2026-12-15 07:00:00'));
        $this->expense($this->branchOne, 4000.0, 'Cash', Carbon::parse('2026-12-15 11:00:00'));
        $this->refund($invoice, 1500.0, 'Cash', Carbon::parse('2026-12-15 07:30:00'));
        $this->refund($invoice, 2500.0, 'Cash', Carbon::parse('2026-12-15 11:00:00'));

        $this->payment($branchTwoInvoice, 7777.0, 'Cash', Carbon::parse('2026-12-15 09:15:00'));
        $this->expense($this->branchTwo, 666.0, 'Cash', Carbon::parse('2026-12-15 09:15:00'));
        $this->refund($branchTwoInvoice, 555.0, 'Cash', Carbon::parse('2026-12-15 09:15:00'));

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/cashier-shifts/current')
            ->assertOk()
            ->assertJsonPath('shift.id', $shift->id)
            ->assertJsonPath('shift.cash_payments_total', '10750.00')
            ->assertJsonPath('shift.cash_expenses_total', '2000.00')
            ->assertJsonPath('shift.cash_refunds_total', '1000.00')
            ->assertJsonPath('shift.expected_cash', '57750.00');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/cashier-shifts/{$shift->id}/close", [
                'counted_cash' => 57750,
            ])
            ->assertOk()
            ->assertJsonPath('shift.cash_payments_total', '10750.00')
            ->assertJsonPath('shift.cash_expenses_total', '2000.00')
            ->assertJsonPath('shift.cash_refunds_total', '1000.00')
            ->assertJsonPath('shift.expected_cash', '57750.00')
            ->assertJsonPath('shift.variance', '0.00');
    }

    private function shift(Branch $branch, User $cashier, array $overrides = []): CashierShift
    {
        return CashierShift::create(array_merge([
            'branch_id' => $branch->id,
            'cashier_id' => $cashier->id,
            'status' => 'open',
            'opened_at' => now(),
            'opening_cash' => '100000.00',
        ], $overrides));
    }

    private function invoice(Branch $branch, string $number): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => 2,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 0,
            'grand_total' => 200000,
            'total_cost' => 60000,
            'total_profit' => 140000,
            'deadline' => now()->addDays(3)->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    private function payment(
        Invoice $invoice,
        float $amount,
        string $method = 'Cash',
        ?Carbon $createdAt = null,
        ?float $cashReceived = null
    ): Payment {
        $payment = Payment::create([
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => $amount,
            'cash_received' => $cashReceived ?? $amount,
            'payment_method' => $method,
            'type' => 'settlement',
            'cashier_name' => $this->cashier->name,
        ]);

        if ($createdAt !== null) {
            $timestamp = $createdAt->toDateTimeString();
            DB::table('payments')
                ->where('id', $payment->id)
                ->update(['created_at' => $timestamp, 'updated_at' => $timestamp]);
            $payment->refresh();
        }

        return $payment;
    }

    private function expense(
        Branch $branch,
        float $amount,
        string $method = 'Cash',
        ?Carbon $createdAt = null,
        array $overrides = []
    ): Expense {
        $expense = Expense::create(array_merge([
            'branch_id' => $branch->id,
            'incurred_at' => ($createdAt ?? now())->toDateString(),
            'amount' => $amount,
            'description' => 'Shift test expense',
            'cashier_name' => $this->cashier->name,
            'category' => 'Supplies',
            'payment_method' => $method,
        ], $overrides));

        if ($createdAt !== null) {
            $timestamp = $createdAt->toDateTimeString();
            DB::table('expenses')
                ->where('id', $expense->id)
                ->update(['created_at' => $timestamp, 'updated_at' => $timestamp]);
            $expense->refresh();
        }

        return $expense;
    }

    private function refund(
        Invoice $invoice,
        float $amount,
        string $method = 'Cash',
        ?Carbon $refundedAt = null
    ): InvoiceRefund {
        return InvoiceRefund::create([
            'invoice_id' => $invoice->id,
            'branch_id' => $invoice->branch_id,
            'user_id' => $this->cashier->id,
            'amount' => $amount,
            'refund_method' => $method,
            'refunded_at' => $refundedAt ?? now(),
            'reason' => 'Shift test refund',
        ]);
    }
}
