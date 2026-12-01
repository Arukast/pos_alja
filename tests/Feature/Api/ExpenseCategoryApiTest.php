<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\User;
use App\Support\ExpenseCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ExpenseCategoryApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $production;

    private User $designer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
    }

    public function test_cashier_can_record_any_canonical_category(): void
    {
        foreach (ExpenseCategory::VALUES as $category) {
            $this->actingAs($this->cashier)
                ->postJson('/api/v1/expenses', $this->payload([
                    'category' => $category,
                ]))
                ->assertCreated()
                ->assertJsonPath('expense.category', $category);

            $this->assertDatabaseHas('expenses', [
                'branch_id' => $this->branchOne->id,
                'category' => $category,
            ]);
        }
    }

    public function test_petty_cash_category_is_rejected_for_every_role(): void
    {
        foreach ([$this->cashier, $this->manager] as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/expenses', $this->payload([
                    'category' => 'Petty Cash',
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('category');
        }

        $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Petty Cash',
                'branch_id' => $this->branchOne->id,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('category');

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_cashier_missing_category_is_rejected(): void
    {
        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('category');

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_cashier_payment_method_is_restricted_to_cash(): void
    {
        foreach (['Transfer', 'QRIS'] as $method) {
            $this->actingAs($this->cashier)
                ->postJson('/api/v1/expenses', $this->payload([
                    'category' => 'Supplies',
                    'payment_method' => $method,
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('payment_method');
        }

        foreach ([null, 'Cash'] as $method) {
            $payload = $this->payload(['category' => 'Supplies']);
            if ($method !== null) {
                $payload['payment_method'] = $method;
            }

            $this->actingAs($this->cashier)
                ->postJson('/api/v1/expenses', $payload)
                ->assertCreated()
                ->assertJsonPath('expense.payment_method', 'Cash');
        }
    }

    public function test_owner_and_manager_accept_transfer_and_qris(): void
    {
        foreach (['Transfer', 'QRIS'] as $method) {
            foreach ([$this->manager, $this->owner] as $user) {
                $this->actingAs($user)
                    ->postJson('/api/v1/expenses', $this->payload([
                        'category' => 'Supplies',
                        'payment_method' => $method,
                        'branch_id' => $user->role === 'owner' ? $this->branchOne->id : null,
                    ]))
                    ->assertCreated()
                    ->assertJsonPath('expense.payment_method', $method);
            }
        }
    }

    public function test_owner_and_manager_can_use_any_listed_category(): void
    {
        foreach (ExpenseCategory::VALUES as $category) {
            $this->actingAs($this->manager)
                ->postJson('/api/v1/expenses', $this->payload([
                    'category' => $category,
                ]))
                ->assertCreated()
                ->assertJsonPath('expense.category', $category);

            $this->actingAs($this->owner)
                ->postJson('/api/v1/expenses', $this->payload([
                    'category' => $category,
                    'branch_id' => $this->branchOne->id,
                ]))
                ->assertCreated()
                ->assertJsonPath('expense.category', $category);
        }
    }

    public function test_owner_missing_category_defaults_to_office(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', $this->payload([
                'branch_id' => $this->branchOne->id,
            ]))
            ->assertCreated()
            ->assertJsonPath('expense.category', 'Office');

        $this->assertDatabaseHas('expenses', [
            'branch_id' => $this->branchOne->id,
            'category' => 'Office',
        ]);
    }

    public function test_category_outside_list_is_rejected(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Bribes',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('category');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Bribes',
                'branch_id' => $this->branchOne->id,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('category');

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_manager_and_cashier_are_forced_to_their_own_branch(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Supplies',
            ]))
            ->assertCreated()
            ->assertJsonPath('expense.branch_id', $this->branchOne->id);

        $this->actingAs($this->cashier)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Supplies',
            ]))
            ->assertCreated()
            ->assertJsonPath('expense.branch_id', $this->branchOne->id);

        $this->assertSame(2, Expense::query()->where('branch_id', $this->branchOne->id)->count());
        $this->assertSame(0, Expense::query()->where('branch_id', $this->branchTwo->id)->count());
    }

    public function test_manager_uppercase_own_branch_uuid_is_accepted(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Supplies',
                'branch_id' => Str::upper($this->branchOne->id),
            ]))
            ->assertCreated()
            ->assertJsonPath('expense.branch_id', $this->branchOne->id);
    }

    public function test_owner_expense_audit_uses_the_supplied_branch(): void
    {
        $response = $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Supplies',
                'branch_id' => $this->branchTwo->id,
            ]))
            ->assertCreated();

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Expense::class)
            ->where('model_id', $response->json('expense.id'))
            ->firstOrFail();

        $this->assertNull($this->owner->branch_id);
        $this->assertSame($this->branchTwo->id, $log->branch_id);
    }

    public function test_owner_must_pass_an_explicit_branch(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Supplies',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_owner_cannot_use_a_soft_deleted_branch(): void
    {
        $deleted = $this->branch('Deleted Branch');
        $deleted->delete();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Supplies',
                'branch_id' => $deleted->id,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_manager_passing_another_branch_is_forbidden(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/expenses', $this->payload([
                'category' => 'Supplies',
                'branch_id' => $this->branchTwo->id,
            ]))
            ->assertForbidden();

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_guest_cannot_record_an_expense(): void
    {
        $this->postJson('/api/v1/expenses', $this->payload())
            ->assertUnauthorized();
    }

    public function test_production_and_designer_cannot_record_an_expense(): void
    {
        foreach ([$this->production, $this->designer] as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/expenses', $this->payload([
                    'category' => 'Supplies',
                ]))
                ->assertForbidden();
        }

        $this->assertDatabaseCount('expenses', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'amount' => 15000,
            'incurred_at' => now()->toDateString(),
            'description' => 'Pengeluaran',
        ], $overrides);
    }
}
