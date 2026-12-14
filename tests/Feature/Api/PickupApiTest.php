<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class PickupApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $cashier;

    private User $otherCashier;

    private Invoice $invoice;

    private Invoice $otherInvoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->otherCashier = $this->user('cashier', $this->branchTwo);

        $customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $this->invoice = $this->invoice($this->branchOne, $customer, 'INV-B1-001');
        $this->otherInvoice = $this->invoice($this->branchTwo, $customer, 'INV-B2-001');
    }

    public function test_custom_pickup_date_is_stored_on_the_invoice_and_all_orders(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $first = $this->order($this->invoice, 'job-a.pdf', 2);
        $second = $this->order($this->invoice, 'job-b.pdf', 2);

        $pickupDate = now()->subHours(3)->startOfSecond()->toDateTimeString();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'pickup_date' => $pickupDate,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.pickup_status', 1);

        $expected = Carbon::parse($pickupDate);

        $this->assertTrue(
            $expected->equalTo(Carbon::parse($this->invoice->fresh()->pickup_date)),
            'The invoice pickup date was not stored.'
        );

        foreach ([$first, $second] as $order) {
            $fresh = $order->fresh();

            $this->assertSame(1, $fresh->pickup_status);
            $this->assertTrue(
                $expected->equalTo(Carbon::parse($fresh->pickup_date)),
                "Order {$order->id} did not receive the invoice pickup date."
            );
        }
    }

    public function test_default_pickup_date_is_now(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->order($this->invoice, 'job-a.pdf', 2);

        $before = now()->subMinute();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertOk()
            ->assertJsonPath('invoice.pickup_status', 1);

        $stored = $this->invoice->fresh()->pickup_date;

        $this->assertNotNull($stored);
        $this->assertTrue(
            Carbon::parse($stored)->between($before, now()->addMinute()),
            'The default pickup date was not close to now().'
        );
    }

    public function test_future_pickup_date_is_rejected(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'pickup_date' => now()->addDay()->toDateTimeString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pickup_date');

        $this->assertSame(0, $this->invoice->fresh()->pickup_status);
    }

    public function test_pickup_date_from_iso_z_client_is_stored_as_jakarta_wall_clock(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->order($this->invoice, 'job-a.pdf', 2);

        // Relative instant so the test does not rot: 07:30 Asia/Jakarta yesterday.
        $clientWallClock = now()->subDay()->setTime(7, 30);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'pickup_date' => $clientWallClock->copy()->utc()->toISOString(),
            ])
            ->assertOk()
            ->assertJsonPath('invoice.pickup_status', 1);

        $stored = $this->invoice->fresh()->pickup_date;

        $this->assertNotNull($stored);
        // Without the action's ->timezone() the stored value would be the UTC hour (00:30).
        $this->assertStringStartsWith($clientWallClock->toDateTimeString(), $stored);
    }

    public function test_down_payment_invoice_cannot_be_picked_up(): void
    {
        $this->invoice->update([
            'status' => 1,
            'dp_amount' => 50000,
            'accounts_receivable' => 50000,
        ]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Hanya invoice yang sudah lunas yang dapat diambil.');

        $this->assertSame(0, $this->invoice->fresh()->pickup_status);
    }

    public function test_unpaid_invoice_cannot_be_picked_up(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Hanya invoice yang sudah lunas yang dapat diambil.');
    }

    public function test_already_picked_up_invoice_is_rejected(): void
    {
        $this->invoice->update([
            'status' => 2,
            'accounts_receivable' => 0,
            'pickup_status' => 1,
            'pickup_date' => now()->subDay(),
        ]);

        $this->order($this->invoice, 'job-a.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonValidationErrors('invoice');
    }

    public function test_pickup_rejects_when_any_order_is_not_completed(): void
    {
        Event::fake([OrderUpdated::class]);

        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->order($this->invoice, 'job-a.pdf', 2);
        $this->order($this->invoice, 'job-b.pdf', 1);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.invoice.0',
                'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.'
            );

        $this->assertSame(0, $this->invoice->fresh()->pickup_status);
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_pickup_rejects_an_invoice_without_orders(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.invoice.0',
                'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.'
            );

        $this->assertSame(0, $this->invoice->fresh()->pickup_status);
    }

    public function test_guest_cannot_pick_up(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertUnauthorized();
    }

    public function test_non_cashier_roles_cannot_pick_up(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        foreach (['owner', 'manager', 'designer', 'production'] as $role) {
            $user = $this->user($role, $role === 'owner' ? null : $this->branchOne);

            $this->actingAs($user)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
                ->assertForbidden();
        }
    }

    public function test_cashier_cannot_pick_up_another_branch_invoice(): void
    {
        $this->otherInvoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->otherInvoice->id}/pickup")
            ->assertForbidden();

        $this->assertSame(0, $this->otherInvoice->fresh()->pickup_status);
    }

    public function test_pickup_writes_audit_with_order_ids_and_broadcasts_after_commit(): void
    {
        Event::fake([OrderUpdated::class]);

        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $first = $this->order($this->invoice, 'job-a.pdf', 2);
        $second = $this->order($this->invoice, 'job-b.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'PICKUP')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame($this->cashier->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(0, $log->payload['pickup_status_before']);
        $this->assertSame(1, $log->payload['pickup_status_after']);
        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            $log->payload['order_ids']
        );

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event) => $event->branchId === $this->branchOne->id
        );
    }

    public function test_failed_pickup_writes_no_audit_and_does_not_broadcast(): void
    {
        Event::fake([OrderUpdated::class]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422);

        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    private function invoice(Branch $branch, Customer $customer, string $number): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
            'designer_id' => null,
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
        ]);
    }

    private function order(Invoice $invoice, string $fileName, int $status = 0): Order
    {
        return Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => $fileName,
            'ordered_at' => now()->toDateString(),
            'status' => $status,
            'pickup_status' => 0,
        ]);
    }
}
