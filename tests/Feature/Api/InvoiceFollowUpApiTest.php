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
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class InvoiceFollowUpApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $otherManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private Invoice $invoice;

    private Invoice $otherInvoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->otherManager = $this->user('manager', $this->branchTwo);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $this->invoice = $this->invoice($this->branchOne, 'INV-B1-001', $customer);
        $this->otherInvoice = $this->invoice($this->branchTwo, 'INV-B2-001', $customer);
    }

    public function test_follow_up_can_be_enabled_with_a_note_and_disabled_again(): void
    {
        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                'follow_up' => true,
                'follow_up_note' => 'Ingatkan pelanggan besok',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.follow_up', true)
            ->assertJsonPath('invoice.follow_up_note', 'Ingatkan pelanggan besok');

        $fresh = $this->invoice->fresh();

        $this->assertTrue($fresh->follow_up);
        $this->assertSame('Ingatkan pelanggan besok', $fresh->follow_up_note);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                'follow_up' => false,
                'follow_up_note' => 'Catatan ini harus dihapus',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.follow_up', false)
            ->assertJsonPath('invoice.follow_up_note', null);

        $fresh = $this->invoice->fresh();

        $this->assertFalse($fresh->follow_up);
        $this->assertNull($fresh->follow_up_note);
    }

    public function test_enabling_without_a_note_preserves_it_and_disabling_clears_it(): void
    {
        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                'follow_up' => true,
                'follow_up_note' => 'Catatan lama',
            ])
            ->assertOk();

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                'follow_up' => true,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.follow_up', true)
            ->assertJsonPath('invoice.follow_up_note', 'Catatan lama');

        $this->assertSame('Catatan lama', $this->invoice->fresh()->follow_up_note);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                'follow_up' => false,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.follow_up', false)
            ->assertJsonPath('invoice.follow_up_note', null);

        $this->assertNull($this->invoice->fresh()->follow_up_note);
    }

    public function test_owner_can_toggle_follow_up_on_any_branch(): void
    {
        $this->actingAs($this->owner)
            ->patchJson("/api/v1/invoices/{$this->otherInvoice->id}/follow-up", [
                'follow_up' => true,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.follow_up', true);

        $this->assertTrue($this->otherInvoice->fresh()->follow_up);
    }

    public function test_manager_can_toggle_follow_up_on_own_branch_only(): void
    {
        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                'follow_up' => true,
            ])
            ->assertOk();

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->otherInvoice->id}/follow-up", [
                'follow_up' => true,
            ])
            ->assertForbidden();

        $this->assertFalse($this->otherInvoice->fresh()->follow_up);
    }

    public function test_other_roles_cannot_toggle_follow_up(): void
    {
        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                    'follow_up' => true,
                ])
                ->assertForbidden();
        }
    }

    public function test_guest_cannot_toggle_follow_up(): void
    {
        $this->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
            'follow_up' => true,
        ])->assertUnauthorized();
    }

    public function test_follow_up_requires_a_boolean_and_limits_the_note(): void
    {
        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('follow_up');

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                'follow_up' => true,
                'follow_up_note' => str_repeat('a', 1001),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('follow_up_note');
    }

    public function test_follow_up_writes_audit_and_broadcasts_without_touching_orders(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order($this->invoice, 'job-a.pdf');
        $before = [
            'status' => $this->invoice->status,
            'grand_total' => $this->invoice->grand_total,
            'accounts_receivable' => $this->invoice->accounts_receivable,
        ];

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$this->invoice->id}/follow-up", [
                'follow_up' => true,
                'follow_up_note' => 'Ingatkan pelanggan besok',
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'FOLLOW_UP')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertFalse($log->payload['before']['follow_up']);
        $this->assertTrue($log->payload['after']['follow_up']);
        $this->assertSame('Ingatkan pelanggan besok', $log->payload['after']['follow_up_note']);

        $fresh = $this->invoice->fresh();
        $this->assertSame($before['status'], $fresh->status);
        $this->assertSame(Decimal::money((float) $before['grand_total']), Decimal::money((float) $fresh->grand_total));
        $this->assertSame(Decimal::money((float) $before['accounts_receivable']), Decimal::money((float) $fresh->accounts_receivable));
        $this->assertSame(0, $order->fresh()->status);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event) => $event->branchId === $this->branchOne->id
        );
    }

    public function test_invoice_resource_exposes_follow_up_and_cancellation_fields(): void
    {
        $this->actingAs($this->owner)->getJson("/api/v1/invoices/{$this->invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.follow_up', false)
            ->assertJsonPath('invoice.follow_up_note', null)
            ->assertJsonPath('invoice.cancelled_at', null)
            ->assertJsonPath('invoice.cancel_reason', null);

        $this->invoice->update([
            'status' => 3,
            'cancelled_at' => now(),
            'cancelled_by' => $this->owner->id,
            'cancel_reason' => 'Pelanggan membatalkan pesanan',
            'follow_up' => true,
            'follow_up_note' => 'Ingatkan pelanggan besok',
        ]);

        $response = $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$this->invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.follow_up', true)
            ->assertJsonPath('invoice.follow_up_note', 'Ingatkan pelanggan besok')
            ->assertJsonPath('invoice.cancel_reason', 'Pelanggan membatalkan pesanan');

        $this->assertNotNull($response->json('invoice.cancelled_at'));
    }

    private function invoice(Branch $branch, string $number, Customer $customer): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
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
        ]);
    }

    private function order(Invoice $invoice, string $fileName): Order
    {
        return Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => $fileName,
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
        ]);
    }
}
