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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

/**
 * Pengujian otorisasi Owner/Manager untuk diskon manual per invoice (FR11 / FR12).
 */
class InvoiceDiscountApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const CANCELLED_MESSAGE = 'Invoice sudah dibatalkan.';

    private const PAID_MESSAGE = 'Diskon hanya dapat diatur pada invoice yang belum lunas.';

    private const OVER_SUBTOTAL_MESSAGE = 'Diskon tidak boleh melebihi subtotal pesanan.';

    private const BELOW_PAID_MESSAGE = 'Total setelah diskon tidak boleh lebih kecil dari pembayaran yang sudah diterima.';

    private const REASON = 'Kesepakatan khusus';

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

    public function test_guest_cannot_apply_a_discount(): void
    {
        $this->patchJson($this->url($this->invoice), [
            'discount' => 10000,
            'reason' => self::REASON,
        ])->assertUnauthorized();
    }

    public function test_non_management_roles_cannot_apply_a_discount(): void
    {
        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->patchJson($this->url($this->invoice), [
                    'discount' => 10000,
                    'reason' => self::REASON,
                ])
                ->assertForbidden();
        }

        $this->assertSame('0.00', Decimal::money($this->invoice->fresh()->discount));
    }

    public function test_manager_is_branch_scoped_while_owner_manages_any_branch(): void
    {
        $this->actingAs($this->otherManager)
            ->patchJson($this->url($this->invoice), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->patchJson($this->url($this->otherInvoice), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertForbidden();

        $this->assertSame('0.00', Decimal::money($this->invoice->fresh()->discount));
        $this->assertSame('0.00', Decimal::money($this->otherInvoice->fresh()->discount));

        $this->actingAs($this->manager)
            ->patchJson($this->url($this->invoice), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertOk();

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->otherInvoice), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertOk();
    }

    public function test_discount_validation_rejects_missing_and_out_of_range_values(): void
    {
        foreach ([[], ['discount' => ''], ['discount' => -1]] as $payload) {
            $this->actingAs($this->owner)
                ->patchJson($this->url($this->invoice), $payload + ['reason' => self::REASON])
                ->assertStatus(422)
                ->assertJsonValidationErrors('discount');
        }

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), ['discount' => 10000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        foreach (['ab', str_repeat('a', 256)] as $reason) {
            $this->actingAs($this->owner)
                ->patchJson($this->url($this->invoice), [
                    'discount' => 10000,
                    'reason' => $reason,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('reason');
        }

        $this->assertSame('0.00', Decimal::money($this->invoice->fresh()->discount));
    }

    public function test_cancelled_and_paid_invoices_are_rejected(): void
    {
        $cancelled = $this->invoice($this->branchOne, 'INV-B1-CANCELLED', 3);
        $paid = $this->invoice($this->branchOne, 'INV-B1-PAID', 2);

        $this->actingAs($this->owner)
            ->patchJson($this->url($cancelled), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::CANCELLED_MESSAGE);

        $this->actingAs($this->owner)
            ->patchJson($this->url($paid), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::PAID_MESSAGE);

        $this->assertSame('0.00', Decimal::money($cancelled->fresh()->discount));
        $this->assertSame('0.00', Decimal::money($paid->fresh()->discount));
    }

    public function test_discount_cannot_exceed_the_items_subtotal(): void
    {
        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'discount' => 100000.01,
                'reason' => self::REASON,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.discount.0', self::OVER_SUBTOTAL_MESSAGE);

        $fresh = $this->invoice->fresh();

        $this->assertSame('0.00', Decimal::money($fresh->discount));
        $this->assertSame('100000.00', Decimal::money($fresh->grand_total));
    }

    public function test_discount_cap_includes_the_priority_fee_and_rejects_one_cent_over(): void
    {
        $invoice = $this->priorityFeeInvoice('INV-B1-FEE-CAP');

        $this->actingAs($this->owner)
            ->patchJson($this->url($invoice), [
                'discount' => 110000.01,
                'reason' => self::REASON,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.discount.0', self::OVER_SUBTOTAL_MESSAGE);

        $this->assertSame('0.00', Decimal::money($invoice->fresh()->discount));

        $this->actingAs($this->owner)
            ->patchJson($this->url($invoice), [
                'discount' => 110000,
                'reason' => self::REASON,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.discount', '110000.00')
            ->assertJsonPath('invoice.grand_total', '0.00')
            ->assertJsonPath('invoice.accounts_receivable', '0.00')
            ->assertJsonPath('invoice.total_profit', '-60000.00');
    }

    public function test_discount_leaves_the_priority_fee_inside_the_grand_total_and_profit(): void
    {
        $invoice = $this->priorityFeeInvoice('INV-B1-FEE-PARTIAL');

        $this->actingAs($this->owner)
            ->patchJson($this->url($invoice), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.discount', '10000.00')
            ->assertJsonPath('invoice.grand_total', '100000.00')
            ->assertJsonPath('invoice.accounts_receivable', '100000.00')
            ->assertJsonPath('invoice.total_profit', '40000.00');

        $fresh = $invoice->fresh();

        $this->assertSame('100000.00', Decimal::money($fresh->grand_total));
        $this->assertSame('40000.00', Decimal::money($fresh->total_profit));
        $this->assertSame('10000.00', Decimal::money($fresh->priority_fee));
    }

    public function test_discount_cannot_drop_the_total_below_the_amount_already_paid(): void
    {
        DB::table('payments')->insert([
            'id' => (string) Str::uuid(),
            'branch_id' => $this->branchOne->id,
            'invoice_id' => $this->invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => 50000,
            'payment_method' => 'Cash',
            'type' => 'settlement',
            'cashier_name' => $this->cashier->name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->invoice->update(['status' => 1, 'dp_amount' => 0, 'accounts_receivable' => 50000]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'discount' => 60000,
                'reason' => self::REASON,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::BELOW_PAID_MESSAGE);

        $fresh = $this->invoice->fresh();

        $this->assertSame('0.00', Decimal::money($fresh->discount));
        $this->assertSame('100000.00', Decimal::money($fresh->grand_total));
        $this->assertSame(1, (int) $fresh->status);
    }

    public function test_applying_a_discount_updates_money_audits_and_broadcasts(): void
    {
        Event::fake([OrderUpdated::class]);

        $this->actingAs($this->manager)
            ->patchJson($this->url($this->invoice), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.discount', '10000.00')
            ->assertJsonPath('invoice.grand_total', '90000.00')
            ->assertJsonPath('invoice.total_profit', '30000.00')
            ->assertJsonPath('invoice.accounts_receivable', '90000.00');

        $fresh = $this->invoice->fresh();

        $this->assertSame('10000.00', Decimal::money($fresh->discount));
        $this->assertSame('90000.00', Decimal::money($fresh->grand_total));
        $this->assertSame('30000.00', Decimal::money($fresh->total_profit));
        $this->assertSame('90000.00', Decimal::money($fresh->accounts_receivable));

        $log = ActivityLog::query()
            ->where('action', 'INVOICE_DISCOUNT')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);

        $this->assertSame('0.00', $log->payload['before']['discount']);
        $this->assertSame('100000.00', $log->payload['before']['grand_total']);
        $this->assertSame('40000.00', $log->payload['before']['total_profit']);
        $this->assertSame('100000.00', $log->payload['before']['accounts_receivable']);
        $this->assertSame('10000.00', $log->payload['after']['discount']);
        $this->assertSame('90000.00', $log->payload['after']['grand_total']);
        $this->assertSame('30000.00', $log->payload['after']['total_profit']);
        $this->assertSame('90000.00', $log->payload['after']['accounts_receivable']);
        $this->assertSame(self::REASON, $log->payload['after']['reason']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event) => $event->branchId === $this->branchOne->id
        );
    }

    public function test_a_full_discount_settles_without_a_payment_and_unlocks_production(): void
    {
        $order = $this->invoice->orders()->firstOrFail();

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'discount' => 100000,
                'reason' => 'Bonus internal',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.discount', '100000.00')
            ->assertJsonPath('invoice.grand_total', '0.00')
            ->assertJsonPath('invoice.accounts_receivable', '0.00')
            ->assertJsonPath('invoice.status', 2);

        $fresh = $this->invoice->fresh();

        $this->assertSame(2, (int) $fresh->status);
        $this->assertNotNull($fresh->payment_date);
        $this->assertSame('0.00', Decimal::money($fresh->accounts_receivable));
        $this->assertSame('-60000.00', Decimal::money($fresh->total_profit));
        $this->assertDatabaseCount('payments', 0);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$order->id}/start")
            ->assertOk()
            ->assertJsonPath('order.status', 1);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.invoice.0',
                'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.'
            );
    }

    public function test_clearing_the_discount_restores_the_subtotal_and_profit(): void
    {
        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'discount' => 10000,
                'reason' => self::REASON,
            ])
            ->assertOk();

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'discount' => 0,
                'reason' => 'Membatalkan diskon',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.discount', '0.00')
            ->assertJsonPath('invoice.grand_total', '100000.00')
            ->assertJsonPath('invoice.total_profit', '40000.00');

        $this->assertSame('0.00', Decimal::money($this->invoice->fresh()->discount));
    }

    private function url(Invoice $invoice): string
    {
        return "/api/v1/invoices/{$invoice->id}/discount";
    }

    private function priorityFeeInvoice(string $number): Invoice
    {
        $invoice = $this->invoice($this->branchOne, $number);
        $invoice->update([
            'priority' => 2,
            'priority_fee_type' => 'percent',
            'priority_fee_value' => 10,
            'priority_fee' => 10000,
            'grand_total' => 110000,
            'accounts_receivable' => 110000,
        ]);

        return $invoice->fresh();
    }

    private function invoice(Branch $branch, string $number, int $status = 0): Invoice
    {
        $invoice = Invoice::create([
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

        Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'job.pdf',
            'ordered_at' => now()->toDateString(),
            'subtotal' => 100000,
            'requires_design' => false,
            'status' => 0,
            'pickup_status' => 0,
        ]);

        return $invoice;
    }
}
