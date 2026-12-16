<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

/** Feature coverage for the scoped customer CRM summary endpoint. */
final class CustomerSummaryApiTest extends TestCase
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

    /** Guests cannot read customer summaries. */
    public function test_guest_is_unauthenticated(): void
    {
        $customer = $this->makeCustomer();

        $this->getJson("/api/v1/customers/{$customer->id}/summary")->assertUnauthorized();
    }

    /** Owner, manager, cashier, and designer can read summaries while production is forbidden. */
    public function test_allowed_roles_receive_ok_and_production_is_forbidden(): void
    {
        $customer = $this->makeCustomer();
        $this->makeInvoice($customer, $this->branchOne, 2, '100.00', '0.00', '2026-12-01');

        foreach ([$this->owner, $this->manager, $this->cashier, $this->designer] as $actor) {
            $this->actingAs($actor)
                ->getJson("/api/v1/customers/{$customer->id}/summary")
                ->assertOk()
                ->assertJsonPath('customer.id', $customer->id);
        }

        $this->actingAs($this->production)
            ->getJson("/api/v1/customers/{$customer->id}/summary")
            ->assertForbidden();
    }

    /** Branchless non-owner roles are forbidden instead of treated as global. */
    public function test_branchless_non_owner_roles_are_forbidden(): void
    {
        $customer = $this->makeCustomer();

        foreach (['manager', 'cashier', 'designer'] as $role) {
            $actor = $this->user($role, null);

            $this->actingAs($actor)
                ->getJson("/api/v1/customers/{$customer->id}/summary")
                ->assertForbidden();
        }
    }

    /** Summary KPIs scope by branch, exclude cancelled invoices, and recent invoices include all statuses. */
    public function test_summary_totals_scope_branch_and_exclude_cancelled(): void
    {
        $customer = $this->makeCustomer();

        $this->makeInvoice($customer, $this->branchOne, 0, '100000.00', '100000.00', '2026-12-01');
        $this->makeInvoice($customer, $this->branchOne, 1, '200000.00', '50000.00', '2026-12-03', '150000.00');
        $this->makeInvoice($customer, $this->branchOne, 2, '75000.00', '0.00', '2026-12-05');
        $this->makeInvoice($customer, $this->branchOne, 3, '500000.00', '500000.00', '2026-12-10');
        $this->makeInvoice($customer, $this->branchTwo, 2, '40000.00', '0.00', '2026-12-04');
        $this->makeInvoice($customer, $this->branchTwo, 3, '999999.00', '999999.00', '2026-12-12');

        $response = $this->actingAs($this->manager)
            ->getJson("/api/v1/customers/{$customer->id}/summary")
            ->assertOk()
            ->assertJsonPath('summary.invoice_count', 3)
            ->assertJsonPath('summary.cancelled_count', 1)
            ->assertJsonPath('summary.total_spent', '375000.00')
            ->assertJsonPath('summary.total_paid', '225000.00')
            ->assertJsonPath('summary.outstanding_receivable', '150000.00')
            ->assertJsonPath('summary.last_order_date', '2026-12-05')
            ->assertJsonPath('recent_invoices.meta.total', 4)
            ->assertJsonCount(4, 'recent_invoices.data');

        $this->assertSame(
            [3, 2, 1, 0],
            array_column($response->json('recent_invoices.data'), 'status')
        );

        foreach ([$this->cashier, $this->designer] as $actor) {
            $this->actingAs($actor)
                ->getJson("/api/v1/customers/{$customer->id}/summary")
                ->assertOk()
                ->assertJsonPath('summary.invoice_count', 3)
                ->assertJsonPath('summary.cancelled_count', 1)
                ->assertJsonPath('summary.total_spent', '375000.00')
                ->assertJsonPath('summary.total_paid', '225000.00')
                ->assertJsonPath('summary.outstanding_receivable', '150000.00')
                ->assertJsonCount(4, 'recent_invoices.data');
        }

        $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$customer->id}/summary")
            ->assertOk()
            ->assertJsonPath('summary.invoice_count', 4)
            ->assertJsonPath('summary.cancelled_count', 2)
            ->assertJsonPath('summary.total_spent', '415000.00')
            ->assertJsonPath('summary.total_paid', '265000.00')
            ->assertJsonPath('summary.outstanding_receivable', '150000.00')
            ->assertJsonPath('summary.last_order_date', '2026-12-05')
            ->assertJsonCount(6, 'recent_invoices.data');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$customer->id}/summary?branch_id=all")
            ->assertOk()
            ->assertJsonPath('summary.invoice_count', 4)
            ->assertJsonPath('summary.total_spent', '415000.00')
            ->assertJsonPath('summary.total_paid', '265000.00')
            ->assertJsonCount(6, 'recent_invoices.data');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$customer->id}/summary?branch_id={$this->branchOne->id}")
            ->assertOk()
            ->assertJsonPath('summary.invoice_count', 3)
            ->assertJsonPath('summary.cancelled_count', 1)
            ->assertJsonPath('summary.total_spent', '375000.00')
            ->assertJsonPath('summary.total_paid', '225000.00')
            ->assertJsonPath('summary.outstanding_receivable', '150000.00')
            ->assertJsonCount(4, 'recent_invoices.data');
    }

    /** Branch query validation returns 403 for disallowed scope and 422 for malformed or unknown branches. */
    public function test_branch_query_authorization_and_validation(): void
    {
        $customer = $this->makeCustomer();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/customers/{$customer->id}/summary?branch_id=all")
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/customers/{$customer->id}/summary?branch_id={$this->branchTwo->id}")
            ->assertForbidden();

        $unknown = (string) Str::uuid();

        foreach (['bukan-uuid', $unknown] as $branchId) {
            $this->actingAs($this->owner)
                ->getJson("/api/v1/customers/{$customer->id}/summary?branch_id={$branchId}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['branch_id']);

            $this->actingAs($this->manager)
                ->getJson("/api/v1/customers/{$customer->id}/summary?branch_id={$branchId}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['branch_id']);
        }
    }

    /** Recent invoices paginate ten per page and validate the page parameter. */
    public function test_recent_invoices_paginate_ten_per_page_and_validate_page(): void
    {
        $customer = $this->makeCustomer();
        $invoices = [];

        foreach (range(1, 12) as $number) {
            $invoices[] = $this->makeInvoice(
                $customer,
                $this->branchOne,
                2,
                '100.00',
                '0.00',
                sprintf('2026-11-%02d', $number)
            );
        }

        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$customer->id}/summary")
            ->assertOk()
            ->assertJsonPath('recent_invoices.meta.per_page', 10)
            ->assertJsonPath('recent_invoices.meta.total', 12)
            ->assertJsonPath('recent_invoices.meta.current_page', 1)
            ->assertJsonCount(10, 'recent_invoices.data');

        $this->assertSame($invoices[11]->id, $response->json('recent_invoices.data.0.id'));

        $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$customer->id}/summary?page=2")
            ->assertOk()
            ->assertJsonPath('recent_invoices.meta.current_page', 2)
            ->assertJsonCount(2, 'recent_invoices.data');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$customer->id}/summary?page=0")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['page']);
    }

    /** Designer and cashier never receive cost or profit keys while owner does. */
    public function test_recent_invoices_redact_cost_and_profit_by_role(): void
    {
        $customer = $this->makeCustomer();
        $this->makeInvoice($customer, $this->branchOne, 2, '120000.00', '0.00', '2026-12-02');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$customer->id}/summary")
            ->assertOk()
            ->assertJsonPath('recent_invoices.data.0.total_cost', '30000.00')
            ->assertJsonPath('recent_invoices.data.0.total_profit', '20000.00');

        foreach ([$this->cashier, $this->designer] as $actor) {
            $this->actingAs($actor)
                ->getJson("/api/v1/customers/{$customer->id}/summary")
                ->assertOk()
                ->assertJsonMissingPath('recent_invoices.data.0.total_cost')
                ->assertJsonMissingPath('recent_invoices.data.0.total_profit');
        }
    }

    /** Owner can summarize an archived customer; non-owners receive 404 for archived rows. */
    public function test_archived_customer_lookup_is_owner_only(): void
    {
        $customer = $this->makeCustomer();
        $this->makeInvoice($customer, $this->branchOne, 2, '120000.00', '0.00', '2026-12-02');
        $customer->delete();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$customer->id}/summary")
            ->assertOk()
            ->assertJsonPath('customer.id', $customer->id)
            ->assertJsonPath('customer.is_archived', true)
            ->assertJsonPath('summary.invoice_count', 1)
            ->assertJsonPath('recent_invoices.data.0.customer.name', $customer->name);

        foreach ([$this->manager, $this->cashier, $this->designer] as $actor) {
            $this->actingAs($actor)
                ->getJson("/api/v1/customers/{$customer->id}/summary")
                ->assertNotFound();
        }
    }

    /** Unknown customer IDs return 404 for any allowed role. */
    public function test_unknown_customer_returns_not_found(): void
    {
        $unknown = (string) Str::uuid();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/customers/{$unknown}/summary")
            ->assertNotFound();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/customers/{$unknown}/summary")
            ->assertNotFound();
    }

    private function makeCustomer(): Customer
    {
        return Customer::create([
            'name' => 'Pelanggan Ringkasan',
            'phone' => '0812000000',
            'email' => null,
            'address' => null,
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
            'type' => 'Reguler',
        ]);
    }

    private function makeInvoice(
        Customer $customer,
        Branch $branch,
        int $status,
        string $grandTotal,
        string $receivable,
        string $createdDate,
        string $dpAmount = '0.00'
    ): Invoice {
        return Invoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(12)),
            'branch_id' => $branch->id,
            'created_date' => $createdDate,
            'customer_id' => $customer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => $dpAmount,
            'accounts_receivable' => $receivable,
            'grand_total' => $grandTotal,
            'total_cost' => '30000.00',
            'total_profit' => '20000.00',
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }
}
