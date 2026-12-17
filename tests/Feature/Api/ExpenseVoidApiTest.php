<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ExpenseVoidApiTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
    }

    public function test_owner_can_void_an_expense_in_any_branch(): void
    {
        $expense = $this->expense($this->branchTwo, 'Salary payment', 25000, 'Transfer');

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => '  Salah input nominal  '])
            ->assertOk()
            ->assertJsonPath('expense.payment_method', 'Transfer');

        $this->assertNotNull($response->json('expense.voided_at'));
        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'voided_by' => $this->owner->id,
            'void_reason' => 'Salah input nominal',
        ]);
    }

    public function test_guest_cannot_void_an_expense(): void
    {
        $expense = $this->expense($this->branchOne, 'Paper', 10000, 'Cash');

        $this->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Salah input'])
            ->assertUnauthorized();
    }

    public function test_cashier_designer_and_production_cannot_void_an_expense(): void
    {
        $expense = $this->expense($this->branchOne, 'Paper', 10000, 'Cash');

        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Salah input'])
                ->assertForbidden();
        }
    }

    public function test_manager_can_void_only_an_expense_in_own_branch(): void
    {
        $own = $this->expense($this->branchOne, 'Paper', 10000, 'Cash');
        $other = $this->expense($this->branchTwo, 'Ink', 20000, 'QRIS');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/expenses/{$own->id}/void", ['reason' => 'Salah input'])
            ->assertOk();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/expenses/{$other->id}/void", ['reason' => 'Salah input'])
            ->assertForbidden();
    }

    public function test_branchless_manager_cannot_void_an_expense(): void
    {
        $branchless = $this->user('manager', null);
        $expense = $this->expense($this->branchOne, 'Paper', 10000, 'Cash');

        $this->actingAs($branchless)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Salah input'])
            ->assertForbidden();
    }

    public function test_reason_is_required_and_between_three_and_255_characters(): void
    {
        $expense = $this->expense($this->branchOne, 'Paper', 10000, 'Cash');

        foreach ([[], ['reason' => ''], ['reason' => 'ab'], ['reason' => str_repeat('x', 256)]] as $payload) {
            $this->actingAs($this->owner)
                ->postJson("/api/v1/expenses/{$expense->id}/void", $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors('reason');
        }
    }

    public function test_second_void_is_rejected_and_does_not_write_a_second_audit(): void
    {
        $expense = $this->expense($this->branchOne, 'Paper', 10000, 'Cash');
        $url = "/api/v1/expenses/{$expense->id}/void";

        $this->actingAs($this->owner)
            ->postJson($url, ['reason' => 'Salah input'])
            ->assertOk();

        $this->actingAs($this->owner)
            ->postJson($url, ['reason' => 'Salah input lagi'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('expense')
            ->assertJsonPath('errors.expense.0', 'Pengeluaran sudah dibatalkan.');

        $this->assertSame(1, ActivityLog::query()->where('action', 'VOID_EXPENSE')->count());
        $this->assertDatabaseHas('expenses', ['id' => $expense->id, 'void_reason' => 'Salah input']);
    }

    public function test_owner_can_void_a_branchless_legacy_expense(): void
    {
        $expense = $this->legacyExpense();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Legacy tanpa cabang'])
            ->assertOk()
            ->assertJsonPath('expense.branch_id', null);

        $this->assertNull(ActivityLog::query()->where('action', 'VOID_EXPENSE')->sole()->branch_id);
    }

    public function test_manager_cannot_void_a_branchless_expense(): void
    {
        $expense = $this->legacyExpense();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Legacy tanpa cabang'])
            ->assertForbidden();
    }

    public function test_void_audit_contains_before_after_money_snapshot(): void
    {
        $expense = $this->expense($this->branchOne, 'Sewa toko', 25000, 'Transfer');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => '  Salah input nominal  '])
            ->assertOk();

        $log = ActivityLog::query()->where('action', 'VOID_EXPENSE')->sole();

        $this->assertNull($log->payload['before']['voided_at']);
        $this->assertSame('25000.00', $log->payload['after']['amount']);
        $this->assertSame('Rent', $log->payload['after']['category']);
        $this->assertSame('Transfer', $log->payload['after']['payment_method']);
        $this->assertSame('Salah input nominal', $log->payload['after']['void_reason']);
        $this->assertSame($expense->branch_id, $log->branch_id);
    }

    public function test_voided_row_stays_in_the_list(): void
    {
        $expense = $this->expense($this->branchOne, 'Paper', 10000, 'Cash');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Salah input'])
            ->assertOk();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/expenses')
            ->assertOk()
            ->assertJsonPath('data.0.id', $expense->id);
    }

    public function test_voided_row_is_excluded_from_aggregates_but_stays_in_expense_detail(): void
    {
        $expense = $this->expense($this->branchOne, 'Sewa toko', 25000, 'Transfer');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Salah input'])
            ->assertOk();

        $report = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?period=daily&branch_id={$this->branchOne->id}")
            ->assertOk();

        $this->assertSame('0.00', $report->json('expenses_total'));

        $detail = collect($report->json('expenses.data'))->firstWhere('id', $expense->id);
        $this->assertNotNull($detail);
        $this->assertSame($this->owner->id, $detail['voided_by']['id']);
        $this->assertSame($this->owner->name, $detail['voided_by']['name']);
        $this->assertNotNull($detail['voided_at']);
        $this->assertSame('Salah input', $detail['void_reason']);

        $netProfit = $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/net-profit?period=daily&branch_id={$this->branchOne->id}")
            ->assertOk();

        $this->assertSame('0.00', $netProfit->json('expenses_total'));
        $this->assertNotContains($expense->id, collect($netProfit->json('expenses.data'))->pluck('id')->all());

        $managerDashboard = $this->actingAs($this->manager)->getJson('/api/v1/dashboard')->assertOk();
        $this->assertSame('0.00', $managerDashboard->json('finance.expenses'));
        $this->assertNotContains($expense->id, collect($managerDashboard->json('expenses'))->pluck('id')->all());

        $cashierDashboard = $this->actingAs($this->cashier)->getJson('/api/v1/dashboard')->assertOk();
        $this->assertSame('0.00', $cashierDashboard->json('stats.expenses_today'));
        $this->assertNotContains($expense->id, collect($cashierDashboard->json('expenses'))->pluck('id')->all());
    }

    public function test_soft_deleted_voiding_user_resolves_in_voided_by_and_keeps_reason(): void
    {
        $expense = $this->expense($this->branchOne, 'Sewa toko', 25000, 'Transfer');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Salah input'])
            ->assertOk();

        $this->owner->delete();

        $detail = collect(
            $this->actingAs($this->manager)
                ->getJson("/api/v1/reports/expenses?period=daily&branch_id={$this->branchOne->id}")
                ->assertOk()
                ->json('expenses.data')
        )->firstWhere('id', $expense->id);

        $this->assertNotNull($detail);
        $this->assertSame($this->owner->id, $detail['voided_by']['id']);
        $this->assertSame($this->owner->name, $detail['voided_by']['name']);
        $this->assertSame('Salah input', $detail['void_reason']);
    }

    public function test_expense_list_resolves_soft_deleted_branch_and_voiding_user(): void
    {
        $expense = $this->expense($this->branchOne, 'Sewa toko', 25000, 'Transfer');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/expenses/{$expense->id}/void", ['reason' => 'Salah input'])
            ->assertOk();

        $this->manager->delete();
        $this->branchOne->delete();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses')
            ->assertOk()
            ->assertJsonPath('data.0.id', $expense->id)
            ->assertJsonPath('data.0.branch.name', 'Branch One')
            ->assertJsonPath('data.0.voided_by.name', $this->manager->name);
    }

    private function expense(Branch $branch, string $description, int $amount, string $paymentMethod): Expense
    {
        return Expense::create([
            'branch_id' => $branch->id,
            'incurred_at' => now()->toDateString(),
            'amount' => $amount,
            'description' => $description,
            'cashier_name' => 'Cashier Account',
            'category' => 'Rent',
            'payment_method' => $paymentMethod,
        ]);
    }

    private function legacyExpense(): Expense
    {
        $id = (string) Str::uuid();

        DB::table('expenses')->insert([
            'id' => $id,
            'branch_id' => null,
            'incurred_at' => now()->toDateString(),
            'amount' => 15000,
            'description' => 'Legacy expense',
            'category' => 'Office',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Expense::query()->findOrFail($id);
    }
}
