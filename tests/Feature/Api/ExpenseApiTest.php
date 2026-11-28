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

class ExpenseApiTest extends TestCase
{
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

    public function test_cashier_sees_only_own_branch_expenses(): void
    {
        $response = $this->actingAs($this->cashier)
            ->getJson('/api/v1/expenses?sort=incurred_at&direction=desc')
            ->assertOk();

        $descriptions = collect($response->json('data'))->pluck('description')->all();

        $this->assertContains('Paper', $descriptions);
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

    public function test_production_cannot_read_expenses(): void
    {
        $this->actingAs($this->production)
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
                'type' => 'laba',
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
                'type' => 'laba',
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
        $this->assertSame('laba', $log->payload['type']);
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
            'type' => 'laba',
            'incurred_at' => $date,
        ])->assertUnauthorized();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', [
                'amount' => 10000,
                'type' => 'laba',
                'incurred_at' => $date,
            ])
            ->assertForbidden();

        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 0,
                'type' => 'laba',
                'incurred_at' => $date,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_non_cashier_cannot_record_an_expense(): void
    {
        foreach ([$this->owner, $this->manager, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/expenses', [
                    'amount' => 10000,
                    'type' => 'laba',
                    'incurred_at' => now()->toDateString(),
                ])
                ->assertForbidden();
        }
    }

    public function test_expense_amount_must_be_positive(): void
    {
        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', [
                'amount' => 0,
                'type' => 'laba',
                'incurred_at' => now()->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');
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

    private function branch(string $name): Branch
    {
        return Branch::create([
            'name' => $name,
            'code' => Str::upper(Str::random(6)),
        ]);
    }

    private function user(string $role, ?Branch $branch): User
    {
        return User::factory()->create([
            'role' => $role,
            'branch_id' => $branch?->id,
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
            'type' => 'laba',
            'category' => 'Supplies',
        ]);
    }
}
