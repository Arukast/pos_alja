<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Modules\Sales\Actions\RegisterDownPayment;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class PaymentApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $cashier;

    private User $otherCashier;

    private User $owner;

    private User $designer;

    private Invoice $invoice;

    private Invoice $otherInvoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->otherCashier = $this->user('cashier', $this->branchTwo);
        $this->owner = $this->user('owner', null);
        $this->designer = $this->user('designer', $this->branchOne);

        $customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $this->invoice = $this->invoice($this->branchOne, $customer, 'INV-B1-001');
        $this->otherInvoice = $this->invoice($this->branchTwo, $customer, 'INV-B2-001');
    }

    public function test_cashier_can_register_a_down_payment(): void
    {
        $response = $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 70000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '70000.00')
            ->assertJsonPath('invoice.dp_amount', '70000.00')
            ->assertJsonPath('invoice.accounts_receivable', '30000.00')
            ->assertJsonPath('invoice.status', 1);

        $this->assertDatabaseHas('payments', [
            'invoice_id' => $this->invoice->id,
            'amount' => 70000,
            'type' => 'down_payment',
        ]);
    }

    public function test_down_payment_persists_cash_received_for_cash_and_normalizes_non_cash_to_null(): void
    {
        $response = $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 70000,
                'payment_method' => 'Cash',
                'cash_received' => 80000,
            ])
            ->assertCreated()
            ->assertJsonPath('payment.cash_received', '80000.00')
            ->assertJsonPath('payment.change_amount', '10000.00');

        $this->assertDatabaseHas('payments', [
            'id' => $response->json('payment.id'),
            'cash_received' => 80000,
        ]);

        foreach (['Transfer', 'QRIS'] as $index => $method) {
            $invoice = $this->invoice(
                $this->branchOne,
                $this->invoice->customer,
                sprintf('INV-B1-NONCASH-%d', $index)
            );

            $this->actingAs($this->cashier)
                ->postJson("/api/v1/invoices/{$invoice->id}/down-payments", [
                    'amount' => 70000,
                    'payment_method' => $method,
                    'cash_received' => 99999,
                ])
                ->assertCreated()
                ->assertJsonStructure(['payment' => ['cash_received', 'change_amount']])
                ->assertJsonPath('payment.cash_received', null)
                ->assertJsonPath('payment.change_amount', null);

            $this->assertDatabaseHas('payments', [
                'invoice_id' => $invoice->id,
                'payment_method' => $method,
                'cash_received' => null,
            ]);
        }
    }

    public function test_down_payment_rejects_cash_received_below_amount(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 70000,
                'payment_method' => 'Cash',
                'cash_received' => 69999.99,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cash_received');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_multiple_down_payments_accumulate(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Transfer']
        )->assertCreated();

        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 20000, 'payment_method' => 'QRIS']
        )->assertCreated()
            ->assertJsonPath('invoice.dp_amount', '90000.00')
            ->assertJsonPath('invoice.accounts_receivable', '10000.00');
    }

    public function test_down_payment_that_rounds_to_zero_is_rejected(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 0.001,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', 'Jumlah pembayaran harus lebih besar dari nol.');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_down_payment_cannot_exceed_receivable(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 120000,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_full_down_payment_marks_invoice_paid(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 100000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('invoice.status', 2)
            ->assertJsonPath('invoice.accounts_receivable', '0.00');
    }

    public function test_settlement_settles_the_full_receivable_without_a_discount(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'payment_method' => 'Cash',
                'cash_received' => 50000,
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '30000.00')
            ->assertJsonPath('payment.cash_received', '50000.00')
            ->assertJsonPath('payment.change_amount', '20000.00')
            ->assertJsonPath('invoice.discount', '0.00')
            ->assertJsonPath('invoice.grand_total', '100000.00')
            ->assertJsonPath('invoice.accounts_receivable', '0.00')
            ->assertJsonPath('invoice.status', 2);
    }

    public function test_settlement_rejects_a_manual_discount(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 10000,
                'payment_method' => 'Cash',
                'cash_received' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.discount.0',
                'Diskon manual hanya dapat diberikan oleh pemilik atau manajer.'
            );

        $fresh = $this->invoice->fresh();

        $this->assertSame('0.00', Decimal::money($fresh->discount));
        $this->assertSame('100000.00', Decimal::money($fresh->grand_total));
        $this->assertSame(0, (int) $fresh->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_settlement_persists_cash_received_and_returns_change_amount(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $response = $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'payment_method' => 'Cash',
                'cash_received' => 60000,
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '30000.00')
            ->assertJsonPath('payment.cash_received', '60000.00')
            ->assertJsonPath('payment.change_amount', '30000.00');

        $this->assertDatabaseHas('payments', [
            'id' => $response->json('payment.id'),
            'type' => 'settlement',
            'cash_received' => 60000,
        ]);
    }

    public function test_settlement_accepts_an_explicit_zero_discount(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 0,
                'payment_method' => 'Cash',
                'cash_received' => 30000,
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '30000.00')
            ->assertJsonPath('payment.change_amount', '0.00')
            ->assertJsonPath('invoice.status', 2);
    }

    public function test_settlement_rejects_a_nonzero_discount_before_checking_short_cash(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 10000,
                'payment_method' => 'Cash',
                'cash_received' => 19999.99,
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.discount.0',
                'Diskon manual hanya dapat diberikan oleh pemilik atau manajer.'
            );

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_non_cash_settlement_persists_cash_received_and_returns_zero_change(): void
    {
        foreach (['Transfer', 'QRIS'] as $index => $method) {
            $invoice = $this->invoice(
                $this->branchOne,
                $this->invoice->customer,
                sprintf('INV-B1-NONCASH-SETTLE-%d', $index)
            );

            $this->actingAs($this->cashier)->postJson(
                "/api/v1/invoices/{$invoice->id}/down-payments",
                ['amount' => 70000, 'payment_method' => 'Cash']
            )->assertCreated();

            $response = $this->actingAs($this->cashier)
                ->postJson("/api/v1/invoices/{$invoice->id}/settlements", [
                    'payment_method' => $method,
                    'cash_received' => 30000,
                ])
                ->assertCreated()
                ->assertJsonStructure(['payment' => ['cash_received', 'change_amount']])
                ->assertJsonPath('payment.amount', '30000.00')
                ->assertJsonPath('payment.cash_received', '30000.00')
                ->assertJsonPath('payment.change_amount', '0.00');

            $this->assertDatabaseHas('payments', [
                'id' => $response->json('payment.id'),
                'payment_method' => $method,
                'cash_received' => 30000,
            ]);
        }
    }

    public function test_non_cash_settlement_ignores_excess_cash_received(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $response = $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'payment_method' => 'Transfer',
                'cash_received' => 99999,
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '30000.00')
            ->assertJsonPath('payment.cash_received', '30000.00')
            ->assertJsonPath('payment.change_amount', '0.00');

        $this->assertDatabaseHas('payments', [
            'id' => $response->json('payment.id'),
            'payment_method' => 'Transfer',
            'cash_received' => 30000,
        ]);
    }

    public function test_settlement_rejects_a_nonzero_discount_above_the_receivable(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 120000,
                'payment_method' => 'Cash',
                'cash_received' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.discount.0',
                'Diskon manual hanya dapat diberikan oleh pemilik atau manajer.'
            );

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_double_settlement_is_rejected(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'payment_method' => 'Cash',
                'cash_received' => 100000,
            ])
            ->assertCreated();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'payment_method' => 'Cash',
                'cash_received' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_cashier_cannot_pay_another_branch_invoice(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->otherInvoice->id}/down-payments", [
                'amount' => 10000,
                'payment_method' => 'Cash',
            ])
            ->assertForbidden();
    }

    public function test_guests_and_non_cashier_roles_cannot_post_payments(): void
    {
        $this->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [])->assertUnauthorized();
        $this->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [])->assertUnauthorized();

        foreach ([$this->owner, $this->designer] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                    'amount' => 10000,
                    'payment_method' => 'Cash',
                ])
                ->assertForbidden();
        }
    }

    public function test_pickup_requires_a_paid_invoice(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertStatus(422);

        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);
        $this->completedOrder($this->invoice);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/pickup")
            ->assertOk()
            ->assertJsonPath('invoice.pickup_status', 1);
    }

    public function test_pickup_is_branch_scoped(): void
    {
        $this->otherInvoice->update(['status' => 2, 'accounts_receivable' => 0]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->otherInvoice->id}/pickup")
            ->assertForbidden();
    }

    public function test_down_payment_writes_payment_audit_with_before_after(): void
    {
        $response = $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 70000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated();

        $paymentId = (string) $response->json('payment.id');

        $log = ActivityLog::query()
            ->where('action', 'PAYMENT')
            ->where('model_type', Payment::class)
            ->where('model_id', $paymentId)
            ->firstOrFail();

        $this->assertSame($this->cashier->id, $log->user_id);
        $this->assertSame($this->cashier->username, $log->username);
        $this->assertSame('cashier', $log->role);
        $this->assertSame($this->branchOne->id, $log->branch_id);

        $this->assertSame($this->invoice->id, $log->payload['invoice_id']);
        $this->assertSame('70000.00', $log->payload['amount']);
        $this->assertSame('Cash', $log->payload['method']);
        $this->assertSame(0, $log->payload['status_before']);
        $this->assertSame(1, $log->payload['status_after']);
        $this->assertSame('100000.00', $log->payload['receivable_before']);
        $this->assertSame('30000.00', $log->payload['receivable_after']);
        $this->assertSame('70000.00', $log->payload['dp_after']);
    }

    public function test_settlement_writes_payment_audit_without_discount_fields(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $response = $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'payment_method' => 'Cash',
                'cash_received' => 30000,
            ])
            ->assertCreated();

        $paymentId = (string) $response->json('payment.id');

        $log = ActivityLog::query()
            ->where('action', 'PAYMENT')
            ->where('model_type', Payment::class)
            ->where('model_id', $paymentId)
            ->firstOrFail();

        $this->assertSame($this->cashier->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);

        $this->assertSame($this->invoice->id, $log->payload['invoice_id']);
        $this->assertSame('30000.00', $log->payload['amount']);
        $this->assertSame('Cash', $log->payload['method']);
        $this->assertSame(1, $log->payload['status_before']);
        $this->assertSame(2, $log->payload['status_after']);
        $this->assertSame('30000.00', $log->payload['receivable_before']);
        $this->assertSame('0.00', $log->payload['receivable_after']);
        $this->assertArrayNotHasKey('discount', $log->payload);
        $this->assertArrayNotHasKey('grand_total_before', $log->payload);
        $this->assertArrayNotHasKey('grand_total_after', $log->payload);
    }

    public function test_zero_amount_settlement_audits_invoice_as_subject(): void
    {
        $this->invoice->update([
            'grand_total' => 0,
            'accounts_receivable' => 0,
            'total_cost' => 0,
            'total_profit' => 0,
        ]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'payment_method' => 'Cash',
                'cash_received' => 0,
            ])
            ->assertCreated()
            ->assertJsonPath('payment', null);

        $log = ActivityLog::query()
            ->where('action', 'PAYMENT')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame('0.00', $log->payload['amount']);
        $this->assertArrayNotHasKey('discount', $log->payload);
        $this->assertSame(0, $log->payload['status_before']);
        $this->assertSame(2, $log->payload['status_after']);
        $this->assertSame('0.00', $log->payload['receivable_after']);
    }

    public function test_pickup_writes_pickup_audit(): void
    {
        $this->invoice->update(['status' => 2, 'accounts_receivable' => 0]);
        $this->completedOrder($this->invoice);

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
        $this->assertSame($this->invoice->fresh()->pickup_date, $log->payload['pickup_date']);
    }

    public function test_failed_payment_does_not_write_audit(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 120000,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->otherInvoice->id}/down-payments", [
                'amount' => 10000,
                'payment_method' => 'Cash',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('activity_logs', 0);
    }

    public function test_legacy_payment_without_cash_received_returns_null_cash_and_change(): void
    {
        DB::table('payments')->insert([
            'id' => (string) Str::uuid(),
            'branch_id' => $this->branchOne->id,
            'invoice_id' => $this->invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => 25000,
            'payment_method' => 'Cash',
            'type' => 'down_payment',
            'cashier_name' => $this->cashier->name,
        ]);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoice->id}")
            ->assertOk()
            ->assertJsonStructure(['invoice' => ['payments' => [['cash_received', 'change_amount']]]])
            ->assertJsonPath('invoice.payments.0.cash_received', null)
            ->assertJsonPath('invoice.payments.0.change_amount', null)
            ->assertJsonPath('invoice.payments.0.cashier_id', $this->cashier->id);
    }

    public function test_first_down_payment_below_seventy_percent_is_rejected(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 69999,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', 'DP pertama minimal 70% dari total pesanan.');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_first_down_payment_minimum_rounds_to_two_decimals(): void
    {
        $this->invoice->update(['grand_total' => 100001, 'accounts_receivable' => 100001]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 70000.69,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', 'DP pertama minimal 70% dari total pesanan.');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 70000.70,
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('invoice.dp_amount', '70000.70')
            ->assertJsonPath('invoice.accounts_receivable', '30000.30');
    }

    public function test_zero_min_dp_branch_accepts_any_positive_first_down_payment(): void
    {
        $this->branchOne->update(['min_dp_percent' => 0]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 1000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('invoice.dp_amount', '1000.00')
            ->assertJsonPath('invoice.status', 1);

        $zeroInvoice = $this->invoice($this->branchOne, $this->invoice->customer, 'INV-B1-ZERO-DP');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$zeroInvoice->id}/down-payments", [
                'amount' => 0,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseMissing('payments', ['invoice_id' => $zeroInvoice->id]);
    }

    public function test_branch_min_dp_percent_sets_the_first_down_payment_floor(): void
    {
        $this->branchOne->update(['min_dp_percent' => 50]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 49999,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', 'DP pertama minimal 50% dari total pesanan.');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 50000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('invoice.dp_amount', '50000.00');
    }

    public function test_invoice_min_dp_override_sets_the_first_down_payment_floor(): void
    {
        $this->invoice->update(['min_dp_override_percent' => 25]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 24999,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', 'DP pertama minimal 25% dari total pesanan.');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 25000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('invoice.dp_amount', '25000.00');
    }

    public function test_fractional_min_dp_percent_formats_with_one_decimal(): void
    {
        $this->branchOne->update(['min_dp_percent' => 12.5]);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 12499,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', 'DP pertama minimal 12.5% dari total pesanan.');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 12500,
                'payment_method' => 'Cash',
            ])
            ->assertCreated();
    }

    public function test_branchless_invoice_first_down_payment_uses_the_default_seventy_percent_floor(): void
    {
        $invoice = $this->invoice($this->branchOne, $this->invoice->customer, 'INV-NO-BRANCH');
        $invoice->branch()->dissociate();
        $invoice->save();

        try {
            app(RegisterDownPayment::class)->execute(
                $invoice,
                ['amount' => 69999, 'payment_method' => 'Cash'],
                $this->cashier,
            );
            $this->fail('Expected the default floor to reject the payment.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'DP pertama minimal 70% dari total pesanan.',
                $exception->errors()['amount'][0] ?? null,
            );
        }

        $this->assertDatabaseMissing('payments', ['invoice_id' => $invoice->id]);
    }

    public function test_settlement_requires_cash_received(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 0,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.cash_received.0', 'Kolom uang diterima wajib diisi.');

        foreach ([
            [null, 'Kolom uang diterima wajib diisi.'],
            [-1, 'Kolom uang diterima minimal 0.'],
            ['abc', 'Kolom uang diterima harus berupa angka.'],
        ] as [$cashReceived, $message]) {
            $this->actingAs($this->cashier)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                    'discount' => 0,
                    'payment_method' => 'Cash',
                    'cash_received' => $cashReceived,
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.cash_received.0', $message);
        }

        foreach (['Transfer', 'QRIS'] as $method) {
            $this->actingAs($this->cashier)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                    'payment_method' => $method,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('cash_received');
        }

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseMissing('payments', ['type' => 'settlement']);
    }

    public function test_settlement_rejects_cash_received_below_the_amount(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 0,
                'payment_method' => 'Cash',
                'cash_received' => 29999.99,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.cash_received.0', 'Uang diterima kurang dari jumlah pelunasan.');

        foreach (['Transfer', 'QRIS'] as $method) {
            $this->actingAs($this->cashier)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                    'payment_method' => $method,
                    'cash_received' => 29999.99,
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.cash_received.0', 'Uang diterima kurang dari jumlah pelunasan.');
        }

        $this->assertSame(1, $this->invoice->fresh()->status);
    }

    public function test_settlement_accepts_cash_received_equal_to_the_amount(): void
    {
        $this->actingAs($this->cashier)->postJson(
            "/api/v1/invoices/{$this->invoice->id}/down-payments",
            ['amount' => 70000, 'payment_method' => 'Cash']
        )->assertCreated();

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 0,
                'payment_method' => 'Cash',
                'cash_received' => 30000,
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '30000.00')
            ->assertJsonPath('invoice.status', 2);
    }

    public function test_guests_cannot_register_payments(): void
    {
        $this->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
            'amount' => 70000,
            'payment_method' => 'Cash',
        ])->assertUnauthorized();

        $this->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
            'payment_method' => 'Cash',
            'cash_received' => 100000,
        ])->assertUnauthorized();
    }

    public function test_non_cashier_roles_cannot_settle_invoices(): void
    {
        foreach ([$this->owner, $this->designer] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                    'payment_method' => 'Cash',
                    'cash_received' => 100000,
                ])
                ->assertForbidden();
        }
    }

    public function test_cashier_cannot_settle_another_branch_invoice(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->otherInvoice->id}/settlements", [
                'payment_method' => 'Cash',
                'cash_received' => 100000,
            ])
            ->assertForbidden();
    }

    public function test_settlement_rejects_a_negative_discount(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => -500,
                'payment_method' => 'Cash',
                'cash_received' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.discount.0',
                'Diskon manual hanya dapat diberikan oleh pemilik atau manajer.'
            );

        $this->assertSame('0.00', Decimal::money($this->invoice->fresh()->discount));
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_settlement_never_mutates_the_invoice_discount_or_profit(): void
    {
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 500,
                'payment_method' => 'Cash',
                'cash_received' => 100000,
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.discount.0',
                'Diskon manual hanya dapat diberikan oleh pemilik atau manajer.'
            );

        $fresh = $this->invoice->fresh();

        $this->assertSame('0.00', Decimal::money($fresh->discount));
        $this->assertSame('100000.00', Decimal::money($fresh->grand_total));
        $this->assertSame('40000.00', Decimal::money($fresh->total_profit));
        $this->assertSame(0, (int) $fresh->status);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_settlement_rounds_three_decimal_cash_received_before_short_cash_check(): void
    {
        $this->invoice->update(['grand_total' => 100, 'accounts_receivable' => 100]);

        $response = $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 0,
                'payment_method' => 'Cash',
                'cash_received' => 99.999,
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '100.00')
            ->assertJsonPath('payment.cash_received', '100.00');

        $this->assertDatabaseHas('payments', [
            'id' => $response->json('payment.id'),
            'amount' => 100,
            'cash_received' => 100,
        ]);
    }

    public function test_down_payment_below_first_dp_floor_is_allowed_when_a_payment_exists(): void
    {
        // A partial settlement payment leaves dp_amount at zero, so the first-DP
        // floor must key off existing payments rather than dp_amount.
        DB::table('payments')->insert([
            'id' => (string) Str::uuid(),
            'branch_id' => $this->branchOne->id,
            'invoice_id' => $this->invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => 50000,
            'payment_method' => 'Cash',
            'type' => 'settlement',
            'cashier_name' => $this->cashier->name,
        ]);
        $this->invoice->update(['accounts_receivable' => 50000, 'status' => 1]);

        $this->assertSame('0.00', Decimal::money($this->invoice->fresh()->dp_amount));

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 1000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('invoice.dp_amount', '1000.00')
            ->assertJsonPath('invoice.accounts_receivable', '49000.00');
    }

    public function test_paid_invoice_rejects_further_settlement_and_down_payment(): void
    {
        // SQLite makes lockForUpdate a no-op, so this covers the sequential status
        // guard only; it is not a concurrency proof.
        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 0,
                'payment_method' => 'Cash',
                'cash_received' => 100000,
            ])
            ->assertCreated()
            ->assertJsonPath('invoice.status', 2);

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/settlements", [
                'discount' => 0,
                'payment_method' => 'Cash',
                'cash_received' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', 'Invoice ini sudah lunas.');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$this->invoice->id}/down-payments", [
                'amount' => 100000,
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount.0', 'Invoice ini sudah lunas.');

        $this->assertDatabaseCount('payments', 1);
    }

    private function completedOrder(Invoice $invoice): Order
    {
        return Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'job.pdf',
            'ordered_at' => now()->toDateString(),
            'status' => 2,
            'pickup_status' => 0,
        ]);
    }

    private function invoice(Branch $branch, Customer $customer, string $number): Invoice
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
}
