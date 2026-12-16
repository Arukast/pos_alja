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
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class PickupPartialApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $cashier;

    private Customer $customer;

    private Invoice $invoice;

    private Invoice $otherInvoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->cashier = $this->user('cashier', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $this->invoice = $this->invoice($this->branchOne, 'INV-B1-001');
        $this->otherInvoice = $this->invoice($this->branchTwo, 'INV-B2-001');
    }

    public function test_full_pickup_without_order_ids_keeps_full_pickup_behavior(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $first = $this->order($this->invoice, 'job-a.pdf', 2);
        $second = $this->order($this->invoice, 'job-b.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertOk()
            ->assertJsonPath('invoice.pickup_status', 1);

        $freshInvoice = $this->invoice->fresh();

        $this->assertSame(1, (int) $freshInvoice->pickup_status);
        $this->assertNotNull($freshInvoice->pickup_date);

        foreach ([$first, $second] as $order) {
            $freshOrder = $order->fresh();

            $this->assertSame(1, (int) $freshOrder->pickup_status);
            $this->assertNotNull($freshOrder->pickup_date);
        }

        $log = ActivityLog::query()
            ->where('action', 'PICKUP')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertFalse($log->payload['partial']);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $log->payload['order_ids']);
    }

    public function test_partial_pickup_marks_only_selected_orders_and_sets_partial_status(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $selected = $this->order($this->invoice, 'job-a.pdf', 2);
        $remaining = $this->order($this->invoice, 'job-b.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$selected->id],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.pickup_status', 2)
            ->assertJsonPath('invoice.pickup_date', null);

        $freshInvoice = $this->invoice->fresh();

        $this->assertSame(2, (int) $freshInvoice->pickup_status);
        $this->assertNull($freshInvoice->pickup_date);

        $freshSelected = $selected->fresh();
        $freshRemaining = $remaining->fresh();

        $this->assertSame(1, (int) $freshSelected->pickup_status);
        $this->assertNotNull($freshSelected->pickup_date);
        $this->assertSame(0, (int) $freshRemaining->pickup_status);
        $this->assertNull($freshRemaining->pickup_date);
    }

    public function test_picking_final_remaining_item_marks_invoice_picked_up(): void
    {
        $this->invoice->update([
            'status' => 2,
            'accounts_receivable' => 0,
            'pickup_status' => 2,
            'pickup_date' => null,
        ]);

        $alreadyPicked = $this->order($this->invoice, 'job-a.pdf', 2);
        $alreadyPicked->update([
            'pickup_status' => 1,
            'pickup_date' => now()->subHour()->toDateTimeString(),
        ]);
        $remaining = $this->order($this->invoice, 'job-b.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$remaining->id],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.pickup_status', 1);

        $freshInvoice = $this->invoice->fresh();

        $this->assertSame(1, (int) $freshInvoice->pickup_status);
        $this->assertNotNull($freshInvoice->pickup_date);

        $this->assertSame(1, (int) $alreadyPicked->fresh()->pickup_status);
        $this->assertSame(1, (int) $remaining->fresh()->pickup_status);
        $this->assertNotNull($remaining->fresh()->pickup_date);
    }

    public function test_partial_pickup_is_rejected_for_unpaid_and_down_payment_invoices(): void
    {
        foreach ([0, 1] as $status) {
            $invoice = $this->invoice($this->branchOne, 'INV-STATUS-'.$status);
            $invoice->update([
                'status' => $status,
                'dp_amount' => $status === 1 ? 50000 : 0,
                'accounts_receivable' => $status === 1 ? 50000 : 100000,
            ]);
            $order = $this->order($invoice, 'job-'.$status.'.pdf', 2);

            $this->actingAs($this->cashier)
                ->postJson("/api/v1/invoices/{$invoice->id}/pickup", [
                    'order_ids' => [$order->id],
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.invoice.0', 'Hanya invoice yang sudah lunas yang dapat diambil.');

            $this->assertSame(0, (int) $invoice->fresh()->pickup_status);
            $this->assertSame(0, (int) $order->fresh()->pickup_status);
        }
    }

    public function test_partial_pickup_rejects_an_uncompleted_order(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $completed = $this->order($this->invoice, 'job-a.pdf', 2);
        $processing = $this->order($this->invoice, 'job-b.pdf', 1);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$processing->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Hanya item yang sudah selesai diproduksi yang dapat diambil.');

        $this->assertSame(0, (int) $this->invoice->fresh()->pickup_status);
        $this->assertSame(0, (int) $completed->fresh()->pickup_status);
        $this->assertSame(0, (int) $processing->fresh()->pickup_status);
    }

    public function test_partial_pickup_rejects_an_already_picked_order(): void
    {
        $this->invoice->update([
            'status' => 2,
            'accounts_receivable' => 0,
            'pickup_status' => 2,
            'pickup_date' => null,
        ]);

        $picked = $this->order($this->invoice, 'job-a.pdf', 2);
        $picked->update([
            'pickup_status' => 1,
            'pickup_date' => now()->subHour()->toDateTimeString(),
        ]);
        $this->order($this->invoice, 'job-b.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$picked->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Item pesanan sudah diambil sebelumnya.');

        $this->assertSame(2, (int) $this->invoice->fresh()->pickup_status);
    }

    public function test_partial_pickup_rejects_an_order_from_another_invoice(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $foreignInvoice = $this->invoice($this->branchOne, 'INV-FOREIGN-001');
        $foreignInvoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->order($this->invoice, 'job-a.pdf', 2);
        $foreignOrder = $this->order($foreignInvoice, 'foreign.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$foreignOrder->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Item pesanan tidak ditemukan pada invoice ini.');

        $this->assertSame(0, (int) $foreignOrder->fresh()->pickup_status);
    }

    public function test_pickup_rejects_a_cancelled_invoice(): void
    {
        $this->invoice->update([
            'status' => 3,
            'accounts_receivable' => 0,
            'cancelled_at' => now(),
            'cancel_reason' => 'Cancelled',
        ]);

        $order = $this->order($this->invoice, 'job-a.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$order->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Invoice sudah dibatalkan.');
    }

    public function test_pickup_rejects_an_already_picked_invoice(): void
    {
        $this->invoice->update([
            'status' => 2,
            'accounts_receivable' => 0,
            'pickup_status' => 1,
            'pickup_date' => now()->subDay(),
        ]);

        $order = $this->order($this->invoice, 'job-a.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$order->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Invoice sudah ditandai diambil.');
    }

    public function test_pickup_rejects_invoice_without_orders_and_full_pickup_with_uncompleted_order(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.invoice.0',
                'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.'
            );

        $secondInvoice = $this->invoice($this->branchOne, 'INV-INCOMPLETE');
        $secondInvoice->update(['status' => 2, 'accounts_receivable' => 0]);
        $this->order($secondInvoice, 'job-a.pdf', 2);
        $this->order($secondInvoice, 'job-b.pdf', 1);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$secondInvoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.invoice.0',
                'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.'
            );

        $this->assertSame(0, (int) $secondInvoice->fresh()->pickup_status);
    }

    public function test_order_ids_validation_rejects_empty_non_uuid_and_duplicate_values(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);
        $order = $this->order($this->invoice, 'job-a.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('order_ids');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => ['not-a-uuid'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('order_ids.0');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$order->id, $order->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('order_ids.1');

        $this->assertSame(0, (int) $this->invoice->fresh()->pickup_status);
    }

    public function test_guest_cannot_pick_up(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertUnauthorized();
    }

    public function test_non_cashier_roles_cannot_pick_up_partially(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);
        $order = $this->order($this->invoice, 'job-a.pdf', 2);

        foreach (['owner', 'manager', 'designer', 'production'] as $role) {
            $user = $this->user($role, $role === 'owner' ? null : $this->branchOne);

            $this->actingAs($user)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                    'order_ids' => [$order->id],
                ])
                ->assertForbidden();
        }

        $this->assertSame(0, (int) $order->fresh()->pickup_status);
    }

    public function test_cashier_cannot_pick_up_another_branch_invoice_partially(): void
    {
        $this->otherInvoice->update(['status' => 2, 'accounts_receivable' => 0]);
        $order = $this->order($this->otherInvoice, 'job-b.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->otherInvoice->id}/pickup", [
                'order_ids' => [$order->id],
            ])
            ->assertForbidden();

        $this->assertSame(0, (int) $this->otherInvoice->fresh()->pickup_status);
    }

    public function test_branchless_cashier_cannot_pick_up(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);
        $order = $this->order($this->invoice, 'job-a.pdf', 2);
        $branchlessCashier = $this->user('cashier', null);

        $this->actingAs($branchlessCashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$order->id],
            ])
            ->assertForbidden();

        $this->assertSame(0, (int) $order->fresh()->pickup_status);
    }

    public function test_partial_pickup_writes_audit_and_broadcasts_after_commit(): void
    {
        Event::fake([OrderUpdated::class]);

        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $selected = $this->order($this->invoice, 'job-a.pdf', 2);
        $remaining = $this->order($this->invoice, 'job-b.pdf', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup", [
                'order_ids' => [$selected->id],
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'PICKUP')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame($this->cashier->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertTrue($log->payload['partial']);
        $this->assertSame(0, $log->payload['pickup_status_before']);
        $this->assertSame(2, $log->payload['pickup_status_after']);
        $this->assertArrayHasKey('pickup_date_before', $log->payload);
        $this->assertArrayHasKey('pickup_date', $log->payload);
        $this->assertEqualsCanonicalizing([$selected->id], $log->payload['order_ids']);
        $this->assertNotContains($remaining->id, $log->payload['order_ids']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event) => $event->branchId === $this->branchOne->id
        );
    }

    public function test_pickup_status_filters_support_pending_and_explicit_statuses(): void
    {
        $this->invoice->update(['pickup_status' => 0]);

        $picked = $this->invoice($this->branchOne, 'INV-FILTER-1');
        $picked->update(['pickup_status' => 1, 'pickup_date' => now()->subDay()]);

        $partial = $this->invoice($this->branchOne, 'INV-FILTER-2');
        $partial->update(['pickup_status' => 2]);

        $pendingIds = array_column(
            $this->actingAs($this->cashier)
                ->getJson('/api/v1/invoices?pickup_status=pending')
                ->assertOk()
                ->json('data'),
            'id'
        );

        $this->assertEqualsCanonicalizing([$this->invoice->id, $partial->id], $pendingIds);
        $this->assertNotContains($picked->id, $pendingIds);

        foreach ([0 => $this->invoice->id, 1 => $picked->id, 2 => $partial->id] as $filter => $expectedId) {
            $ids = array_column(
                $this->actingAs($this->cashier)
                    ->getJson("/api/v1/invoices?pickup_status={$filter}")
                    ->assertOk()
                    ->json('data'),
                'id'
            );

            $this->assertSame([$expectedId], $ids);
        }

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?pickup_status=3')
            ->assertStatus(422)
            ->assertJsonValidationErrors('pickup_status');
    }

    private function invoice(Branch $branch, string $number): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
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
