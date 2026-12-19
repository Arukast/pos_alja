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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

/**
 * Pengujian otorisasi Owner/Manager untuk mengatur minimal DP per invoice (FR11 / FR12).
 */
class OverrideDpApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const UNPAID_MESSAGE = 'Minimal DP hanya dapat diatur pada invoice yang belum dibayar.';

    private const PRODUCTION_STARTED_MESSAGE = 'Minimal DP tidak dapat dinaikkan setelah produksi dimulai.';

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

    public function test_guest_cannot_override_the_minimum_dp(): void
    {
        $this->patchJson($this->url($this->invoice), [
            'min_dp_percent' => 25,
            'reason' => self::REASON,
        ])->assertUnauthorized();
    }

    public function test_non_management_roles_cannot_override_the_minimum_dp(): void
    {
        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->patchJson($this->url($this->invoice), [
                    'min_dp_percent' => 25,
                    'reason' => self::REASON,
                ])
                ->assertForbidden();
        }

        $this->assertNull($this->invoice->fresh()->min_dp_override_percent);
    }

    public function test_manager_is_limited_to_own_branch_while_owner_manages_any_branch(): void
    {
        $this->actingAs($this->otherManager)
            ->patchJson($this->url($this->invoice), [
                'min_dp_percent' => 25,
                'reason' => self::REASON,
            ])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->patchJson($this->url($this->otherInvoice), [
                'min_dp_percent' => 25,
                'reason' => self::REASON,
            ])
            ->assertForbidden();

        $this->assertNull($this->invoice->fresh()->min_dp_override_percent);
        $this->assertNull($this->otherInvoice->fresh()->min_dp_override_percent);

        $this->actingAs($this->manager)
            ->patchJson($this->url($this->invoice), [
                'min_dp_percent' => 25,
                'reason' => self::REASON,
            ])
            ->assertOk();

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->otherInvoice), [
                'min_dp_percent' => 10,
                'reason' => self::REASON,
            ])
            ->assertOk();
    }

    public function test_override_validation_rejects_out_of_range_percent_and_invalid_reasons(): void
    {
        foreach ([-1, 100.01] as $percent) {
            $this->actingAs($this->owner)
                ->patchJson($this->url($this->invoice), [
                    'min_dp_percent' => $percent,
                    'reason' => self::REASON,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('min_dp_percent');
        }

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), ['min_dp_percent' => 25])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        foreach (['ab', str_repeat('a', 256)] as $reason) {
            $this->actingAs($this->owner)
                ->patchJson($this->url($this->invoice), [
                    'min_dp_percent' => 25,
                    'reason' => $reason,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('reason');
        }

        $this->assertNull($this->invoice->fresh()->min_dp_override_percent);
    }

    public function test_setting_an_override_persists_the_columns_audits_and_broadcasts(): void
    {
        Event::fake([OrderUpdated::class]);

        $this->actingAs($this->manager)
            ->patchJson($this->url($this->invoice), [
                'min_dp_percent' => 25,
                'reason' => self::REASON,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.effective_min_dp_percent', '25.00')
            ->assertJsonPath('invoice.min_dp_override_percent', '25.00')
            ->assertJsonPath('invoice.min_dp_override_reason', self::REASON);

        $fresh = $this->invoice->fresh();

        $this->assertSame('25.00', $fresh->min_dp_override_percent);
        $this->assertSame(self::REASON, $fresh->min_dp_override_reason);
        $this->assertSame($this->manager->id, $fresh->min_dp_override_by);

        $log = ActivityLog::query()
            ->where('action', 'DP_OVERRIDE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertNull($log->payload['before']['min_dp_override_percent']);
        $this->assertSame('70.00', $log->payload['before']['effective_min_dp_percent']);
        $this->assertSame('25.00', $log->payload['after']['min_dp_override_percent']);
        $this->assertSame('25.00', $log->payload['after']['effective_min_dp_percent']);
        $this->assertSame(self::REASON, $log->payload['after']['min_dp_override_reason']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event) => $event->branchId === $this->branchOne->id
        );
    }

    public function test_clearing_the_override_nulls_all_columns_without_a_reason(): void
    {
        $this->branchOne->update(['min_dp_percent' => 0]);
        $this->invoice->update([
            'min_dp_override_percent' => 25,
            'min_dp_override_reason' => self::REASON,
            'min_dp_override_by' => $this->owner->id,
        ]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), ['min_dp_percent' => null])
            ->assertOk()
            ->assertJsonPath('invoice.effective_min_dp_percent', '0.00')
            ->assertJsonPath('invoice.min_dp_override_percent', null)
            ->assertJsonPath('invoice.min_dp_override_reason', null);

        $fresh = $this->invoice->fresh();

        $this->assertNull($fresh->min_dp_override_percent);
        $this->assertNull($fresh->min_dp_override_reason);
        $this->assertNull($fresh->min_dp_override_by);
        $this->assertTrue($fresh->isPaymentClearedForProduction());

        $log = ActivityLog::query()
            ->where('action', 'DP_OVERRIDE')
            ->where('model_id', $this->invoice->id)
            ->firstOrFail();

        $this->assertSame('25.00', $log->payload['before']['min_dp_override_percent']);
        $this->assertNull($log->payload['after']['min_dp_override_percent']);
        $this->assertSame('0.00', $log->payload['after']['effective_min_dp_percent']);
    }

    public function test_override_is_rejected_unless_the_invoice_is_unpaid(): void
    {
        foreach ([1, 2, 3] as $status) {
            $invoice = $this->invoice($this->branchOne, "INV-B1-STATUS-{$status}", $status);

            $this->actingAs($this->owner)
                ->patchJson($this->url($invoice), [
                    'min_dp_percent' => 25,
                    'reason' => self::REASON,
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.invoice.0', self::UNPAID_MESSAGE);

            $this->assertNull($invoice->fresh()->min_dp_override_percent);
        }
    }

    public function test_override_is_rejected_when_a_payment_exists_and_leaves_the_columns_untouched(): void
    {
        DB::table('payments')->insert([
            'id' => (string) Str::uuid(),
            'branch_id' => $this->branchOne->id,
            'invoice_id' => $this->invoice->id,
            'amount' => 10000,
            'payment_method' => 'Cash',
            'type' => 'down_payment',
            'cashier_name' => 'Kasir',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'min_dp_percent' => 25,
                'reason' => self::REASON,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::UNPAID_MESSAGE);

        $fresh = $this->invoice->fresh();

        $this->assertNull($fresh->min_dp_override_percent);
        $this->assertNull($fresh->min_dp_override_reason);
        $this->assertNull($fresh->min_dp_override_by);
    }

    public function test_raising_the_minimum_after_production_started_is_rejected(): void
    {
        $this->order($this->invoice)->update(['status' => 1]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'min_dp_percent' => 25,
                'reason' => self::REASON,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::PRODUCTION_STARTED_MESSAGE);

        $fresh = $this->invoice->fresh();

        $this->assertNull($fresh->min_dp_override_percent);
        $this->assertNull($fresh->min_dp_override_reason);
        $this->assertNull($fresh->min_dp_override_by);
    }

    public function test_clearing_after_production_started_is_rejected_when_the_branch_floor_is_positive(): void
    {
        $this->invoice->update([
            'min_dp_override_percent' => 0,
            'min_dp_override_reason' => 'Bayar saat ambil',
            'min_dp_override_by' => $this->owner->id,
        ]);
        $this->order($this->invoice)->update(['status' => 1]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), ['min_dp_percent' => null])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::PRODUCTION_STARTED_MESSAGE);

        $this->assertSame('0.00', $this->invoice->fresh()->min_dp_override_percent);
    }

    public function test_zero_override_is_allowed_after_production_started_and_clears_the_gate(): void
    {
        $this->invoice->update([
            'min_dp_override_percent' => 25,
            'min_dp_override_reason' => self::REASON,
            'min_dp_override_by' => $this->owner->id,
        ]);
        $this->order($this->invoice)->update(['status' => 1]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'min_dp_percent' => 0,
                'reason' => 'Bayar saat ambil',
            ])
            ->assertOk();

        $this->assertTrue($this->invoice->fresh()->isPaymentClearedForProduction());
    }

    public function test_sub_cent_percent_rounds_to_zero_before_persistence_and_keeps_the_production_gate_open(): void
    {
        $this->order($this->invoice)->update(['status' => 1]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'min_dp_percent' => 0.001,
                'reason' => 'Pembulatan sen',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.min_dp_override_percent', '0.00')
            ->assertJsonPath('invoice.effective_min_dp_percent', '0.00');

        $stored = DB::table('invoices')->where('id', $this->invoice->id)->value('min_dp_override_percent');

        $this->assertSame(0.0, (float) $stored);
        $this->assertTrue($this->invoice->fresh()->isPaymentClearedForProduction());

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('waiting_payment', 0)
            ->assertJsonPath('processing', 1);
    }

    public function test_hundredth_percent_stays_positive_and_is_rejected_after_production_started(): void
    {
        $this->order($this->invoice)->update(['status' => 1]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($this->invoice), [
                'min_dp_percent' => 0.01,
                'reason' => self::REASON,
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', self::PRODUCTION_STARTED_MESSAGE);

        $this->assertNull($this->invoice->fresh()->min_dp_override_percent);

        $pendingInvoice = $this->invoice($this->branchOne, 'INV-B1-CENT');

        $this->actingAs($this->owner)
            ->patchJson($this->url($pendingInvoice), [
                'min_dp_percent' => 0.01,
                'reason' => self::REASON,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.min_dp_override_percent', '0.01')
            ->assertJsonPath('invoice.effective_min_dp_percent', '0.01');

        $fresh = $pendingInvoice->fresh();

        $this->assertSame('0.01', $fresh->min_dp_override_percent);
        $this->assertFalse($fresh->isPaymentClearedForProduction());
    }

    public function test_branchless_invoice_clears_to_the_default_floor(): void
    {
        $invoice = Invoice::create([
            'invoice_number' => 'INV-NO-BRANCH',
            'branch_id' => null,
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
        ]);

        $this->actingAs($this->owner)
            ->patchJson($this->url($invoice), ['min_dp_percent' => null])
            ->assertOk()
            ->assertJsonPath('invoice.effective_min_dp_percent', '70.00');
    }

    public function test_invoice_detail_exposes_the_floor_and_production_never_sees_it(): void
    {
        $this->invoice->update([
            'min_dp_override_percent' => 25,
            'min_dp_override_reason' => self::REASON,
            'min_dp_override_by' => $this->owner->id,
        ]);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.effective_min_dp_percent', '25.00')
            ->assertJsonPath('invoice.min_dp_override_percent', '25.00')
            ->assertJsonPath('invoice.min_dp_override_reason', self::REASON);

        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoice->id}")
            ->assertOk()
            ->assertJsonMissingPath('invoice.effective_min_dp_percent')
            ->assertJsonMissingPath('invoice.min_dp_override_percent')
            ->assertJsonMissingPath('invoice.min_dp_override_reason');
    }

    private function url(Invoice $invoice): string
    {
        return "/api/v1/invoices/{$invoice->id}/dp-override";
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

    private function order(Invoice $invoice): Order
    {
        return Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'job.pdf',
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
        ]);
    }
}
