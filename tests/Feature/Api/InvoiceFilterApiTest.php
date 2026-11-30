<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

/**
 * Pengujian filter daftar invoice: status batal, belum lunas, dan tindak lanjut.
 */
class InvoiceFilterApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);
    }

    public function test_status_three_is_allowed_and_returns_cancelled_rows(): void
    {
        $cancelled = $this->invoice($this->branchOne, ['invoice_number' => 'INV-CANCELLED', 'status' => 3]);
        $unpaid = $this->invoice($this->branchOne, ['invoice_number' => 'INV-UNPAID', 'status' => 0]);
        $paid = $this->invoice($this->branchOne, ['invoice_number' => 'INV-PAID', 'status' => 2]);

        $response = $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?status=3')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $cancelled->id)
            ->assertJsonPath('data.0.status', 3)
            ->assertJsonPath('meta.total', 1);

        $this->assertNotContains($unpaid->id, collect($response->json('data'))->pluck('id')->all());
        $this->assertNotContains($paid->id, collect($response->json('data'))->pluck('id')->all());
    }

    public function test_unpaid_filter_returns_only_status_zero_and_one(): void
    {
        $unpaid = $this->invoice($this->branchOne, ['invoice_number' => 'INV-0', 'status' => 0]);
        $downPayment = $this->invoice($this->branchOne, ['invoice_number' => 'INV-1', 'status' => 1]);
        $paid = $this->invoice($this->branchOne, ['invoice_number' => 'INV-2', 'status' => 2]);
        $cancelled = $this->invoice($this->branchOne, ['invoice_number' => 'INV-3', 'status' => 3]);

        $response = $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?unpaid=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$unpaid->id, $downPayment->id], $ids);
        $this->assertNotContains($paid->id, $ids);
        $this->assertNotContains($cancelled->id, $ids);

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?unpaid=2')
            ->assertStatus(422)
            ->assertJsonValidationErrors('unpaid');
    }

    public function test_follow_up_filter_returns_only_follow_up_rows(): void
    {
        $flagged = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-FOLLOW',
            'status' => 0,
            'follow_up' => true,
            'follow_up_note' => 'Hubungi pelanggan',
        ]);
        $notFlagged = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-NO-FOLLOW',
            'status' => 0,
        ]);

        $response = $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?follow_up=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $flagged->id)
            ->assertJsonPath('data.0.follow_up', true)
            ->assertJsonPath('meta.total', 1);

        $this->assertNotContains($notFlagged->id, collect($response->json('data'))->pluck('id')->all());

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?follow_up=maybe')
            ->assertStatus(422)
            ->assertJsonValidationErrors('follow_up');
    }

    public function test_combined_filters_intersect(): void
    {
        $match = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-MATCH',
            'status' => 0,
            'follow_up' => true,
        ]);
        $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-DP-FOLLOW',
            'status' => 1,
            'follow_up' => true,
        ]);
        $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-NO-FOLLOW',
            'status' => 0,
        ]);
        $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-PAID-FOLLOW',
            'status' => 2,
            'follow_up' => true,
        ]);

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?status=0&unpaid=1&follow_up=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->id)
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?status=2&unpaid=1')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);
    }

    public function test_pagination_meta_matches_filtered_total_and_cashier_stays_branch_scoped(): void
    {
        $branchOneIds = [];

        for ($index = 1; $index <= 23; $index++) {
            $branchOneIds[] = $this->invoice($this->branchOne, [
                'invoice_number' => sprintf('INV-SCOPE-B1-%02d', $index),
                'status' => $index % 2,
            ])->id;
        }

        for ($index = 1; $index <= 5; $index++) {
            $this->invoice($this->branchTwo, [
                'invoice_number' => sprintf('INV-SCOPE-B2-%02d', $index),
                'status' => 0,
            ]);
        }

        $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-SCOPE-PAID',
            'status' => 2,
        ]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?unpaid=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 28)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonCount(20, 'data');

        $cashierPage = $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?unpaid=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 23)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonCount(20, 'data');

        $this->assertEmpty(array_diff(
            collect($cashierPage->json('data'))->pluck('id')->all(),
            $branchOneIds
        ));

        $cashierPageTwo = $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?unpaid=1&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 23)
            ->assertJsonCount(3, 'data');

        $this->assertEmpty(array_diff(
            collect($cashierPageTwo->json('data'))->pluck('id')->all(),
            $branchOneIds
        ));
    }

    public function test_manager_cannot_widen_branch_scope_by_passing_all(): void
    {
        $ownBranch = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-MANAGER-OWN',
            'status' => 0,
        ]);
        $otherBranch = $this->invoice($this->branchTwo, [
            'invoice_number' => 'INV-MANAGER-OTHER',
            'status' => 0,
        ]);

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/invoices?branch_id=all&unpaid=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $ownBranch->id);

        $this->assertNotContains($otherBranch->id, collect($response->json('data'))->pluck('id')->all());
    }

    /**
     * Membuat entitas invoice uji untuk cabang tertentu.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(Branch $branch, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'invoice_number' => 'INV-'.strtoupper(bin2hex(random_bytes(4))),
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => 0,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 100000,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ], $overrides));
    }
}
