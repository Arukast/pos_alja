<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Modules\Sales\Actions\ArchiveCustomer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

/** Feature coverage for archiving and restoring global customers. */
final class CustomerArchiveApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $branchOwner;

    private User $manager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->branchOwner = $this->user('owner', $this->branchOne);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
    }

    /** Guests and non-owner roles cannot archive or restore customers. */
    public function test_guest_and_non_owner_roles_are_denied_archive_and_restore(): void
    {
        $active = $this->makeCustomer('Pelanggan Aktif');
        $archived = $this->makeCustomer('Pelanggan Terarsip');
        $archived->delete();

        $this->deleteJson("/api/v1/customers/{$active->id}")->assertUnauthorized();
        $this->postJson("/api/v1/customers/{$archived->id}/restore")->assertUnauthorized();

        foreach ([
            $this->manager,
            $this->branchlessManager,
            $this->cashier,
            $this->designer,
            $this->production,
        ] as $actor) {
            $this->actingAs($actor)
                ->deleteJson("/api/v1/customers/{$active->id}")
                ->assertForbidden();

            $this->actingAs($actor)
                ->postJson("/api/v1/customers/{$archived->id}/restore")
                ->assertForbidden();
        }

        $this->assertNotSoftDeleted('customers', ['id' => $active->id]);
        $this->assertSoftDeleted('customers', ['id' => $archived->id]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** Unknown and archived customer routes return 404 instead of acting on hidden rows. */
    public function test_unknown_and_archived_customer_bindings_return_404(): void
    {
        $archived = $this->makeCustomer('Pelanggan Terarsip');
        $archived->delete();

        $unknown = (string) Str::uuid();

        $this->actingAs($this->branchOwner)
            ->deleteJson("/api/v1/customers/{$unknown}")
            ->assertNotFound();

        $this->actingAs($this->branchOwner)
            ->deleteJson("/api/v1/customers/{$archived->id}")
            ->assertNotFound();

        $this->actingAs($this->branchOwner)
            ->postJson("/api/v1/customers/{$unknown}/restore")
            ->assertNotFound();

        $this->actingAs($this->branchOwner)
            ->putJson("/api/v1/customers/{$archived->id}", [
                'name' => 'Tidak Boleh Diubah',
                'institutions' => ['Sekolah'],
            ])
            ->assertNotFound();

        $this->assertSoftDeleted('customers', ['id' => $archived->id]);
        $this->assertDatabaseCount('activity_logs', 0);
    }

    /** The owner archives a customer with an exact DELETE audit row and branch context. */
    public function test_owner_archives_customer_with_audit_and_broadcast(): void
    {
        Event::fake([OrderUpdated::class]);

        $customer = $this->makeCustomer('Pelanggan Arsip', [
            'phone' => '0812345678',
            'email' => 'arsip@example.test',
            'address' => 'Jalan Arsip 1',
            'type' => 'Reseller',
        ]);

        $this->actingAs($this->branchOwner)
            ->deleteJson("/api/v1/customers/{$customer->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('customers', ['id' => $customer->id]);

        $log = ActivityLog::query()
            ->where('action', 'DELETE')
            ->where('model_type', Customer::class)
            ->where('model_id', $customer->id)
            ->firstOrFail();

        $this->assertSame($this->branchOwner->id, $log->user_id);
        $this->assertSame($this->branchOwner->username, $log->username);
        $this->assertSame('owner', $log->role);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame('Mengarsipkan pelanggan: Pelanggan Arsip', $log->description);
        $this->assertSame('Pelanggan Arsip', $log->payload['before']['name']);
        $this->assertSame('0812345678', $log->payload['before']['phone']);
        $this->assertSame('arsip@example.test', $log->payload['before']['email']);
        $this->assertSame('Jalan Arsip 1', $log->payload['before']['address']);
        $this->assertSame('Sekolah', $log->payload['before']['institution']);
        $this->assertSame(['Sekolah'], $log->payload['before']['institutions']);
        $this->assertSame('Reseller', $log->payload['before']['type']);
        $this->assertArrayHasKey('after', $log->payload);
        $this->assertNull($log->payload['after']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    /** The archive action broadcasts once for the actor branch after the transaction commits. */
    public function test_archive_action_broadcasts_order_updated_for_actor_branch(): void
    {
        Event::fake([OrderUpdated::class]);

        $customer = $this->makeCustomer('Pelanggan Broadcast');

        app(ArchiveCustomer::class)->execute($customer, $this->branchOwner);

        $this->assertSoftDeleted('customers', ['id' => $customer->id]);
        Event::assertDispatchedTimes(OrderUpdated::class, 1);
        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    /** Unpaid receivables in any branch block archiving while paid or cancelled invoices do not. */
    public function test_unpaid_receivable_blocks_archive_globally_and_other_invoices_do_not(): void
    {
        $message = 'Pelanggan masih memiliki piutang yang belum lunas dan tidak dapat diarsipkan.';

        foreach ([0, 1] as $status) {
            $customer = $this->makeCustomer("Pelanggan Piutang {$status}");
            $this->makeInvoice($customer, $this->branchOne, $status, '50000.00');

            $this->actingAs($this->branchOwner)
                ->deleteJson("/api/v1/customers/{$customer->id}")
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['customer' => $message])
                ->assertJsonPath('errors.customer.0', $message)
                ->assertJsonPath('message', $message);

            $this->assertNotSoftDeleted('customers', ['id' => $customer->id]);
            $this->assertSame(0, ActivityLog::query()->where('model_id', $customer->id)->count());
        }

        $otherBranchCustomer = $this->makeCustomer('Pelanggan Piutang Cabang Lain');
        $this->makeInvoice($otherBranchCustomer, $this->branchTwo, 0, '75000.00');

        $this->actingAs($this->branchOwner)
            ->deleteJson("/api/v1/customers/{$otherBranchCustomer->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer' => $message]);

        $this->assertNotSoftDeleted('customers', ['id' => $otherBranchCustomer->id]);

        $clearCustomer = $this->makeCustomer('Pelanggan Tanpa Piutang');
        $this->makeInvoice($clearCustomer, $this->branchOne, 2, '50000.00');
        $this->makeInvoice($clearCustomer, $this->branchOne, 3, '50000.00');
        $this->makeInvoice($clearCustomer, $this->branchOne, 0, '0.00');
        $this->makeInvoice($clearCustomer, $this->branchOne, 1, '0.00');

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/customers/{$clearCustomer->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('customers', ['id' => $clearCustomer->id]);
    }

    /** Restoring a trashed customer returns the resource and writes one RESTORE audit row. */
    public function test_owner_restores_customer_with_audit_and_repeated_restore_is_silent(): void
    {
        $customer = $this->makeCustomer('Pelanggan Pulih', [
            'phone' => '0811111111',
            'email' => 'pulih@example.test',
            'type' => 'Reseller',
        ]);
        $customer->delete();

        $this->actingAs($this->owner)
            ->postJson("/api/v1/customers/{$customer->id}/restore")
            ->assertOk()
            ->assertJsonPath('customer.id', $customer->id)
            ->assertJsonPath('customer.is_archived', false)
            ->assertJsonPath('customer.deleted_at', null);

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'deleted_at' => null,
        ]);

        $log = ActivityLog::query()
            ->where('action', 'RESTORE')
            ->where('model_type', Customer::class)
            ->where('model_id', $customer->id)
            ->firstOrFail();

        $this->assertSame($this->owner->id, $log->user_id);
        $this->assertNull($log->branch_id);
        $this->assertSame('Memulihkan pelanggan: Pelanggan Pulih', $log->description);
        $this->assertSame('Pelanggan Pulih', $log->payload['after']['name']);
        $this->assertSame('0811111111', $log->payload['after']['phone']);
        $this->assertSame('pulih@example.test', $log->payload['after']['email']);
        $this->assertArrayNotHasKey('before', $log->payload);

        $active = $this->makeCustomer('Pelanggan Tetap Aktif');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/customers/{$active->id}/restore")
            ->assertOk()
            ->assertJsonPath('customer.id', $active->id)
            ->assertJsonPath('customer.is_archived', false);

        $this->assertSame(0, ActivityLog::query()
            ->where('action', 'RESTORE')
            ->where('model_id', $active->id)
            ->count());
    }

    /** Archived customers remain visible on invoices while new invoices reject them. */
    public function test_archived_customer_keeps_invoice_history_and_is_rejected_on_new_invoices(): void
    {
        $customer = $this->makeCustomer('Pelanggan Tercatat');
        $invoice = $this->makeInvoice($customer, $this->branchOne, 2, '0.00');

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/customers/{$customer->id}")
            ->assertNoContent();

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.customer.name', 'Pelanggan Tercatat');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoice->id}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.customer.name', 'Pelanggan Tercatat');

        $archived = $this->makeCustomer('Pelanggan Baru Diarsipkan');
        $archived->delete();

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $archived->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_id']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeCustomer(string $name, array $overrides = []): Customer
    {
        return Customer::create(array_merge([
            'name' => $name,
            'phone' => '0812000000',
            'email' => null,
            'address' => null,
            'institution' => 'Sekolah',
            'institutions' => ['Sekolah'],
            'type' => 'Reguler',
        ], $overrides));
    }

    private function makeInvoice(Customer $customer, Branch $branch, int $status, string $receivable): Invoice
    {
        return Invoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(12)),
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'status' => $status,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => $receivable,
            'grand_total' => '100.00',
            'total_cost' => 0,
            'total_profit' => 0,
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }
}
