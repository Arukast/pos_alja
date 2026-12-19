<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class CancellationApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const CANCELLED_MESSAGE = 'Invoice sudah dibatalkan.';

    private const MISSING_FAULT_MESSAGE =
        'Pilih pihak penyebab pembatalan untuk invoice yang sudah dibayar.';

    private const DESIGN_GUARD_MESSAGE =
        'Desainer tidak dapat membatalkan invoice yang desainnya sudah disetujui atau sedang dikerjakan desainer lain.';

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $otherManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private Customer $customer;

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

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $this->invoice = $this->invoice($this->branchOne, 'INV-B1-001');
        $this->otherInvoice = $this->invoice($this->branchTwo, 'INV-B2-001');
    }

    public function test_eligible_invoice_is_cancelled_with_all_orders(): void
    {
        $first = $this->order($this->invoice, 'job-a.pdf');
        $second = $this->order($this->invoice, 'job-b.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 3)
            ->assertJsonPath('invoice.cancel_reason', 'Pelanggan membatalkan pesanan');

        $fresh = $this->invoice->fresh();

        $this->assertSame(3, $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertSame($this->owner->id, $fresh->cancelled_by);
        $this->assertSame('Pelanggan membatalkan pesanan', $fresh->cancel_reason);
        $this->assertSame(4, $first->fresh()->status);
        $this->assertSame(4, $second->fresh()->status);
    }

    public function test_already_cancelled_invoice_is_rejected(): void
    {
        $this->invoice->update([
            'status' => 3,
            'cancelled_at' => now(),
            'cancelled_by' => $this->owner->id,
            'cancel_reason' => 'Dibatalkan sebelumnya',
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                'reason' => 'Percobaan kedua',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);
    }

    public function test_paid_and_down_payment_invoices_require_cancel_fault(): void
    {
        foreach ([1, 2] as $status) {
            $invoice = $this->invoice($this->branchOne, "INV-B1-STATUS-{$status}", $status);
            $this->payment($invoice, $status === 1 ? 40000 : 100000);
            $this->order($invoice, "job-status-{$status}.pdf");

            $this->actingAs($this->owner)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.fault.0', self::MISSING_FAULT_MESSAGE);

            $this->assertSame($status, (int) $invoice->fresh()->status);
            $this->assertNull($invoice->fresh()->cancelled_at);
        }
    }

    public function test_invoice_with_a_payment_row_uses_paid_cancellation_path_even_at_status_zero(): void
    {
        $this->payment($this->invoice, 10000);
        $this->order($this->invoice, 'job-paid-row.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.fault.0', self::MISSING_FAULT_MESSAGE);

        $this->assertSame(0, (int) $this->invoice->fresh()->status);
        $this->assertNull($this->invoice->fresh()->cancelled_at);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
                'fault' => 'customer_fault',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 3)
            ->assertJsonPath('invoice.forfeited_amount', '10000.00')
            ->assertJsonPath('invoice.refunded_amount', '0.00');

        $this->assertSame('10000.00', $this->invoice->fresh()->forfeited_amount);
        $this->assertSame('0.00', $this->invoice->fresh()->refunded_amount);
    }

    public function test_owner_can_cancel_unpaid_invoice_with_processed_orders(): void
    {
        foreach ([1, 2, 3, 4] as $status) {
            $invoice = $this->invoice($this->branchOne, "INV-B1-ORDER-{$status}");
            $order = $this->order($invoice, "job-{$status}.pdf");
            $order->update(['status' => $status]);

            $this->actingAs($this->owner)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                ])
                ->assertOk()
                ->assertJsonPath('invoice.status', 3);

            $this->assertSame(4, (int) $order->fresh()->status);
        }
    }

    public function test_owner_can_cancel_any_branch(): void
    {
        $this->order($this->otherInvoice, 'job-branch-two.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$this->otherInvoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 3);
    }

    public function test_manager_can_cancel_own_branch_only(): void
    {
        $this->order($this->invoice, 'job-own.pdf');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertOk();

        $this->actingAs($this->manager)
            ->postJson("/api/v1/invoices/{$this->otherInvoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertForbidden();

        $this->assertSame(0, $this->otherInvoice->fresh()->status);
    }

    public function test_non_management_roles_cannot_cancel(): void
    {
        foreach ([$this->cashier, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                ])
                ->assertForbidden();
        }
    }

    public function test_designer_can_cancel_own_unpaid_unstarted_invoice(): void
    {
        $order = $this->order($this->invoice, 'job-designer.pdf');

        $this->actingAs($this->designer)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 3);

        $this->assertSame(3, (int) $this->invoice->fresh()->status);
        $this->assertSame(4, (int) $order->fresh()->status);

        $log = ActivityLog::query()
            ->where('action', 'CANCEL_INVOICE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame($this->designer->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(3, $log->payload['after']['status']);
    }

    public function test_designer_cannot_cancel_another_designers_invoice(): void
    {
        $otherDesigner = $this->user('designer', $this->branchOne);
        $this->invoice->update(['designer_id' => $otherDesigner->id]);
        $this->order($this->invoice, 'job-other-designer.pdf');

        $this->actingAs($this->designer)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertForbidden();

        $this->assertSame(0, (int) $this->invoice->fresh()->status);
        $this->assertDatabaseMissing('activity_logs', [
            'action' => 'CANCEL_INVOICE',
            'model_id' => $this->invoice->id,
        ]);
    }

    public function test_designer_cancel_rejects_approved_or_claimed_orders(): void
    {
        $otherDesigner = $this->user('designer', $this->branchOne);

        $cases = [
            [['design_approved_at' => now(), 'design_status' => 1], 0],
            [['requires_design' => true, 'design_status' => 2], 0],
            [['designer_id' => $otherDesigner->id], 0],
            [['status' => 1], 1],
            [['is_outsourced' => true, 'outsource_status' => 'at_vendor'], 0],
        ];

        foreach ($cases as $index => [$overrides, $expectedOrderStatus]) {
            $invoice = $this->invoice($this->branchOne, "INV-D-DESIGN-{$index}");
            $this->order($invoice, "job-design-{$index}.pdf", $overrides);

            $this->actingAs($this->designer)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.invoice.0', self::DESIGN_GUARD_MESSAGE);

            $this->assertSame(0, (int) $invoice->fresh()->status);
            $this->assertSame($expectedOrderStatus, (int) $invoice->orders()->firstOrFail()->status);
        }
    }

    public function test_cross_branch_and_branchless_designers_cannot_cancel(): void
    {
        $this->order($this->invoice, 'job-designer.pdf');

        foreach ([
            $this->user('designer', $this->branchTwo),
            $this->user('designer', null),
        ] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                ])
                ->assertForbidden();
        }

        $this->assertSame(0, (int) $this->invoice->fresh()->status);
    }

    public function test_owner_and_manager_still_cancel_approved_and_claimed_drafts(): void
    {
        $otherDesigner = $this->user('designer', $this->branchOne);

        foreach ([$this->owner, $this->manager] as $index => $actor) {
            $invoice = $this->invoice($this->branchOne, "INV-D-APPROVED-{$index}");
            $this->order($invoice, 'job-approved.pdf', [
                'design_status' => 2,
                'design_approved_at' => now(),
                'designer_id' => $otherDesigner->id,
            ]);

            $this->actingAs($actor)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                ])
                ->assertOk()
                ->assertJsonPath('invoice.status', 3);

            $this->assertSame(3, (int) $invoice->fresh()->status);
        }
    }

    public function test_guest_cannot_cancel(): void
    {
        $this->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
            'reason' => 'Pelanggan membatalkan pesanan',
        ])->assertUnauthorized();
    }

    public function test_cancel_writes_audit_and_broadcasts_after_commit(): void
    {
        Event::fake([OrderUpdated::class]);

        $first = $this->order($this->invoice, 'job-a.pdf');
        $second = $this->order($this->invoice, 'job-b.pdf');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'CANCEL_INVOICE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(0, $log->payload['before']['status']);
        $this->assertSame(3, $log->payload['after']['status']);
        $this->assertSame('Pelanggan membatalkan pesanan', $log->payload['after']['cancel_reason']);
        $this->assertNotNull($log->payload['after']['cancelled_at']);
        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            array_column($log->payload['after']['orders'], 'id')
        );

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event) => $event->branchId === $this->branchOne->id
        );
    }

    public function test_cancel_requires_a_valid_reason(): void
    {
        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", ['reason' => 'ab'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/cancel", ['reason' => '   '])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');
    }

    public function test_cancelled_invoice_rejects_payment_edit_and_pickup(): void
    {
        $this->order($this->invoice, 'job-a.pdf');
        $this->invoice->update([
            'status' => 3,
            'cancelled_at' => now(),
            'cancelled_by' => $this->owner->id,
            'cancel_reason' => 'Dibatalkan sebelumnya',
        ]);

        $product = Product::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Banner',
            'price' => 100000,
            'cost' => 60000,
            'requires_material' => false,
            'requires_design' => false,
        ]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 10000,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'payment_method' => 'Cash',
                'cash_received' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$this->invoice->id}/items", [
                'items' => [[
                    'product_id' => $product->id,
                    'quantity' => 1,
                ]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(3, $this->invoice->fresh()->status);
    }

    private function invoice(Branch $branch, string $number, int $status = 0): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => $status,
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(Invoice $invoice, string $fileName, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'invoice_id' => $invoice->id,
            'file_name' => $fileName,
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
        ], $overrides));
    }

    private function payment(Invoice $invoice, float $amount): void
    {
        DB::table('payments')->insert([
            'id' => (string) Str::uuid(),
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'payment_method' => 'Cash',
            'type' => 'down_payment',
            'cashier_name' => 'Kasir',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
