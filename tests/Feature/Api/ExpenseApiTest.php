<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\User;
use App\Modules\Sales\Queries\ExpenseList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ExpenseApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->expense($this->branchOne, 'Paper', 25000, now()->toDateString());
        $this->expense($this->branchTwo, 'Ink', 40000, now()->toDateString());
    }

    public function test_report_expenses_section_paginates_while_expense_list_shape_is_unchanged(): void
    {
        $today = now()->toDateString();
        $paper = Expense::query()->where('branch_id', $this->branchOne->id)->firstOrFail();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}&expenses_page=1&expenses_per_page=1")
            ->assertOk()
            ->assertJsonPath('expenses_total', '25000.00')
            ->assertJsonPath('expenses.data.0.id', $paper->id)
            ->assertJsonPath('expenses.meta.total', 1)
            ->assertJsonPath('expenses.meta.per_page', 1);

        $this->actingAs($this->owner)
            ->getJson("/api/v1/reports/expenses?branch_id={$this->branchOne->id}&start_date={$today}&end_date={$today}&expenses_page=2&expenses_per_page=1")
            ->assertOk()
            ->assertJsonPath('expenses_total', '25000.00')
            ->assertJsonPath('expenses.data', []);

        $list = $this->actingAs($this->cashier)->getJson('/api/v1/expenses')->assertOk();
        $this->assertContains('Paper', collect($list->json('data'))->pluck('description')->all());
    }

    public function test_cashier_sees_only_own_branch_expenses(): void
    {
        $response = $this->actingAs($this->cashier)
            ->getJson('/api/v1/expenses?sort=incurred_at&direction=desc')
            ->assertOk();

        $descriptions = collect($response->json('data'))->pluck('description')->all();

        $this->assertContains('Paper', $descriptions);
        $this->assertNotContains('Ink', $descriptions);
    }

    public function test_cashier_sees_another_cashier_expenses_in_the_same_branch(): void
    {
        $secondCashier = $this->user('cashier', $this->branchOne);

        $this->actingAs($secondCashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 15000,
                'category' => 'Supplies',
                'payment_method' => 'Cash',
                'description' => 'Other cashier supplies',
                'incurred_at' => now()->toDateString(),
            ])
            ->assertCreated();

        $response = $this->actingAs($this->cashier)
            ->getJson('/api/v1/expenses')
            ->assertOk();

        $descriptions = collect($response->json('data'))->pluck('description')->all();

        $this->assertContains('Other cashier supplies', $descriptions);
        $this->assertNotContains('Ink', $descriptions);
    }

    public function test_manager_sees_only_own_branch_expenses(): void
    {
        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/expenses')
            ->assertOk();

        $descriptions = collect($response->json('data'))->pluck('description')->all();

        $this->assertContains('Paper', $descriptions);
        $this->assertNotContains('Ink', $descriptions);
    }

    public function test_owner_sees_all_branch_expenses(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses')
            ->assertOk();

        $descriptions = collect($response->json('data'))->pluck('description')->all();

        $this->assertContains('Paper', $descriptions);
        $this->assertContains('Ink', $descriptions);
    }

    public function test_guest_cannot_list_expenses(): void
    {
        $this->getJson('/api/v1/expenses')->assertUnauthorized();
    }

    public function test_production_cannot_read_expenses(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/expenses')
            ->assertForbidden();
    }

    public function test_branchless_cashier_cannot_list_expenses(): void
    {
        $this->actingAs($this->user('cashier', null))
            ->getJson('/api/v1/expenses')
            ->assertForbidden();

        $this->actingAs($this->user('manager', null))
            ->getJson('/api/v1/expenses')
            ->assertForbidden();
    }

    public function test_expense_date_filter_and_pagination_shape(): void
    {
        $this->expense($this->branchOne, 'Yesterday', 10000, now()->subDay()->toDateString());

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta'])
            ->assertJsonMissing(['description' => 'Yesterday']);
    }

    public function test_cashier_can_record_an_expense(): void
    {
        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 12500,
                'incurred_at' => now()->toDateString(),
                'description' => 'Cleaning supplies',
                'category' => 'Supplies',
            ])
            ->assertCreated()
            ->assertJsonPath('expense.amount', '12500.00')
            ->assertJsonPath('expense.cashier_name', $this->cashier->name);

        $this->assertDatabaseHas('expenses', [
            'branch_id' => $this->branchOne->id,
            'amount' => 12500,
            'description' => 'Cleaning supplies',
        ]);
    }

    public function test_cashier_expense_writes_create_audit_with_money_string(): void
    {
        $date = now()->toDateString();

        $response = $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 25000,
                'incurred_at' => $date,
                'description' => 'Cleaning supplies',
                'category' => 'Supplies',
            ])
            ->assertCreated();

        $expenseId = (string) $response->json('expense.id');

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Expense::class)
            ->where('model_id', $expenseId)
            ->firstOrFail();

        $this->assertSame($this->cashier->id, $log->user_id);
        $this->assertSame($this->cashier->username, $log->username);
        $this->assertSame('cashier', $log->role);
        $this->assertSame($this->branchOne->id, $log->branch_id);

        $this->assertSame('25000.00', $log->payload['amount']);
        $this->assertSame('Cash', $log->payload['payment_method']);
        $this->assertSame('Supplies', $log->payload['category']);
        $this->assertSame($date, $log->payload['incurred_at']);
        $this->assertSame('Cleaning supplies', $log->payload['description']);

        $this->assertSame(1, ActivityLog::query()
            ->where('model_type', Expense::class)
            ->where('model_id', $expenseId)
            ->count());
    }

    public function test_unauthorized_and_invalid_expense_writes_do_not_write_audit(): void
    {
        $date = now()->toDateString();

        $this->postJson('/api/v1/expenses', [
            'amount' => 10000,
            'incurred_at' => $date,
        ])->assertUnauthorized();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', [
                'amount' => 10000,
                'incurred_at' => $date,
            ])
            ->assertUnprocessable();

        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 0,
                'incurred_at' => $date,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_production_and_designer_cannot_record_an_expense(): void
    {
        $designer = $this->user('designer', $this->branchOne);

        foreach ([$this->production, $designer] as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/expenses', [
                    'amount' => 10000,
                    'incurred_at' => now()->toDateString(),
                    'category' => 'Supplies',
                ])
                ->assertForbidden();
        }
    }

    public function test_expense_amount_must_be_positive(): void
    {
        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 0,
                'incurred_at' => now()->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');
    }

    public function test_expense_list_rejects_malformed_and_inverted_date_filters(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?from=bad')
            ->assertStatus(422)
            ->assertJsonValidationErrors('from');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?from='.now()->subDays(2)->toDateString().'&to='.now()->subDays(3)->toDateString())
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');
    }

    public function test_expense_list_accepts_to_without_from(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?to='.now()->toDateString())
            ->assertOk()
            ->assertJsonFragment(['description' => 'Paper']);
    }

    public function test_expense_list_rejects_per_page_above_one_hundred(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?per_page=101')
            ->assertStatus(422)
            ->assertJsonValidationErrors('per_page');
    }

    public function test_expense_list_branch_filter_denials_and_unknown_branch(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/expenses?branch_id=all')
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson('/api/v1/expenses?branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?branch_id='.Str::uuid())
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_owner_can_request_five_expenses_per_page(): void
    {
        for ($index = 1; $index <= 4; $index++) {
            $this->expense($this->branchOne, "Extra {$index}", 10000, now()->toDateString());
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?per_page=5')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonCount(5, 'data');
    }

    public function test_expense_amount_and_incurred_at_bounds(): void
    {
        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 10000000000000,
                'incurred_at' => now()->toDateString(),
                'category' => 'Supplies',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 10000,
                'incurred_at' => now()->addDay()->toDateString(),
                'category' => 'Supplies',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('incurred_at');
    }

    public function test_expense_list_rejects_unknown_sort_column(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_expense_list_rejects_invalid_direction(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?sort=description&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_expense_list_sorts_by_allowed_column_in_both_directions(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?sort=description')
            ->assertOk()
            ->assertJsonPath('data.0.description', 'Ink');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?sort=description&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.description', 'Paper');
    }

    public function test_expense_amount_sort_is_restricted_for_roles_that_cannot_see_it(): void
    {
        try {
            app(ExpenseList::class)->paginate($this->production, ['sort' => 'amount']);
            $this->fail('A production user must not be able to sort by expense amount.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('sort', $exception->errors());
        }

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/expenses?sort=amount')
            ->assertOk();
    }

    public function test_expense_list_is_paginated_at_twenty_per_page(): void
    {
        for ($index = 1; $index <= 21; $index++) {
            $this->expense($this->branchOne, sprintf('Expense %02d', $index), 10000, now()->toDateString());
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 22)
            ->assertJsonCount(20, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?branch_id='.$this->branchOne->id.'&page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_voided_expense_remains_in_the_list(): void
    {
        $expense = $this->expense($this->branchOne, 'Voided', 25000, now()->toDateString());
        $expense->voided_at = now();
        $expense->save();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonFragment(['id' => $expense->id, 'description' => 'Voided']);
    }

    public function test_expense_resource_has_payment_method_and_void_fields_without_type(): void
    {
        $response = $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 12500,
                'incurred_at' => now()->toDateString(),
                'category' => 'Salary',
                'payment_method' => 'Cash',
            ])
            ->assertCreated();

        $this->assertArrayNotHasKey('type', $response->json('expense'));
        $this->assertSame('Cash', $response->json('expense.payment_method'));
        $this->assertNull($response->json('expense.voided_at'));
        $this->assertNull($response->json('expense.void_reason'));
    }

    public function test_expense_list_rejects_type_sort_and_allows_payment_method_sort(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/expenses?sort=type')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->actingAs($this->manager)
            ->getJson('/api/v1/expenses?sort=payment_method&direction=asc')
            ->assertOk();
    }

    public function test_incurred_at_is_returned_as_date_only(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', [
                'amount' => 10000,
                'incurred_at' => '2026-05-12 17:45:00',
                'category' => 'Rent',
                'branch_id' => $this->branchOne->id,
            ])
            ->assertCreated()
            ->assertJsonPath('expense.incurred_at', '2026-05-12');
    }

    public function test_expense_list_filters_by_category_and_payment_method_and_combines_both(): void
    {
        $this->createExpense($this->branchOne, 'Supplies Transfer', 12000, 'Supplies', 'Transfer');
        $this->createExpense($this->branchOne, 'Marketing Cash', 13000, 'Marketing', 'Cash');
        $this->createExpense($this->branchOne, 'Marketing Transfer', 14000, 'Marketing', 'Transfer');

        $categoryDescriptions = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/expenses?category=Supplies&branch_id='.$this->branchOne->id)
                ->assertOk()
                ->json('data')
        )->pluck('description')->all();

        $this->assertContains('Paper', $categoryDescriptions);
        $this->assertContains('Supplies Transfer', $categoryDescriptions);
        $this->assertNotContains('Marketing Cash', $categoryDescriptions);
        $this->assertNotContains('Marketing Transfer', $categoryDescriptions);

        $methodDescriptions = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/expenses?payment_method=Transfer&branch_id='.$this->branchOne->id)
                ->assertOk()
                ->json('data')
        )->pluck('description')->all();

        $this->assertContains('Supplies Transfer', $methodDescriptions);
        $this->assertContains('Marketing Transfer', $methodDescriptions);
        $this->assertNotContains('Paper', $methodDescriptions);
        $this->assertNotContains('Marketing Cash', $methodDescriptions);

        $combinedDescriptions = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/expenses?category=Supplies&payment_method=Transfer&branch_id='.$this->branchOne->id)
                ->assertOk()
                ->json('data')
        )->pluck('description')->all();

        $this->assertSame(['Supplies Transfer'], $combinedDescriptions);
    }

    public function test_expense_list_filters_respect_branch_scope(): void
    {
        $this->createExpense($this->branchOne, 'Branch One Supplies Transfer', 16000, 'Supplies', 'Transfer');
        $this->createExpense($this->branchTwo, 'Branch Two Supplies Transfer', 15000, 'Supplies', 'Transfer');

        $managerDescriptions = collect(
            $this->actingAs($this->manager)
                ->getJson('/api/v1/expenses?category=Supplies&payment_method=Transfer')
                ->assertOk()
                ->json('data')
        )->pluck('description')->all();

        $this->assertSame(['Branch One Supplies Transfer'], $managerDescriptions);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/expenses?category=Supplies&branch_id='.$this->branchTwo->id)
            ->assertForbidden();

        $ownerBranchOne = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/expenses?category=Supplies&payment_method=Transfer&branch_id='.$this->branchOne->id)
                ->assertOk()
                ->json('data')
        )->pluck('description')->all();

        $this->assertSame(['Branch One Supplies Transfer'], $ownerBranchOne);

        $ownerBranchTwo = collect(
            $this->actingAs($this->owner)
                ->getJson('/api/v1/expenses?category=Supplies&payment_method=Transfer&branch_id='.$this->branchTwo->id)
                ->assertOk()
                ->json('data')
        )->pluck('description')->all();

        $this->assertSame(['Branch Two Supplies Transfer'], $ownerBranchTwo);
    }

    public function test_expense_list_rejects_invalid_category_and_payment_method_filters(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?category=Invalid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('category');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/expenses?payment_method=Crypto')
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_method');
    }

    public function test_expense_filters_require_authorized_roles_and_valid_branch_scope(): void
    {
        $this->getJson('/api/v1/expenses?category=Supplies')
            ->assertUnauthorized();

        $this->actingAs($this->production)
            ->getJson('/api/v1/expenses?payment_method=Cash')
            ->assertForbidden();

        $this->actingAs($this->user('cashier', null))
            ->getJson('/api/v1/expenses?category=Supplies')
            ->assertForbidden();
    }

    private function createExpense(
        Branch $branch,
        string $description,
        int $amount,
        string $category,
        string $paymentMethod
    ): Expense {
        return Expense::create([
            'branch_id' => $branch->id,
            'incurred_at' => now()->toDateString(),
            'amount' => $amount,
            'description' => $description,
            'cashier_name' => 'Cashier Account',
            'category' => $category,
            'payment_method' => $paymentMethod,
        ]);
    }

    private function expense(Branch $branch, string $description, int $amount, string $date): Expense
    {
        return Expense::create([
            'branch_id' => $branch->id,
            'incurred_at' => $date,
            'amount' => $amount,
            'description' => $description,
            'cashier_name' => 'Cashier Account',
            'category' => 'Supplies',
        ]);
    }
}
