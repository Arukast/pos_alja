<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ProductionQueueVisibilityApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $production;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Visibility Branch');
        $this->production = $this->user('production', $this->branch);

        $this->customer = Customer::create([
            'name' => 'Visibility Customer',
            'type' => 'Reguler',
        ]);
    }

    public function test_default_queue_returns_only_actionable_rows(): void
    {
        $paid = $this->invoice(2, 'INV-VIS-PAID');
        $downPayment = $this->invoice(1, 'INV-VIS-DP');
        $unpaid = $this->invoice(0, 'INV-VIS-UNPAID');

        $actionablePaid = $this->order($paid, 0);
        $actionableDownPayment = $this->order($downPayment, 1, true, 2);
        $designPending = $this->order($paid, 0, true, 0);
        $paymentPending = $this->order($unpaid, 0);

        $default = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->json('data'));

        $this->assertEqualsCanonicalizing(
            [$actionablePaid->id, $actionableDownPayment->id],
            $default->pluck('id')->all()
        );
        $this->assertNotContains($designPending->id, $default->pluck('id')->all());
        $this->assertNotContains($paymentPending->id, $default->pluck('id')->all());

        $explicitZero = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?blocked=0')
            ->assertOk()
            ->json('data'));

        $this->assertEqualsCanonicalizing(
            [$actionablePaid->id, $actionableDownPayment->id],
            $explicitZero->pluck('id')->all()
        );

        foreach ($default as $row) {
            $this->assertTrue($row['is_actionable']);
            $this->assertSame([], $row['blocked_reasons']);
        }
    }

    public function test_blocked_queue_returns_only_gated_rows(): void
    {
        $paid = $this->invoice(2, 'INV-VIS-PAID');
        $downPayment = $this->invoice(1, 'INV-VIS-DP');
        $unpaid = $this->invoice(0, 'INV-VIS-UNPAID');

        $actionablePaid = $this->order($paid, 0);
        $actionableDownPayment = $this->order($downPayment, 1, true, 2);
        $designPending = $this->order($paid, 0, true, 0);
        $paymentPending = $this->order($unpaid, 0);

        $blocked = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?blocked=1')
            ->assertOk()
            ->json('data'));

        $this->assertEqualsCanonicalizing(
            [$designPending->id, $paymentPending->id],
            $blocked->pluck('id')->all()
        );
        $this->assertNotContains($actionablePaid->id, $blocked->pluck('id')->all());
        $this->assertNotContains($actionableDownPayment->id, $blocked->pluck('id')->all());

        foreach ($blocked as $row) {
            $this->assertFalse($row['is_actionable']);
        }
    }

    public function test_blocked_reasons_report_payment_design_and_both(): void
    {
        $paid = $this->invoice(2, 'INV-VIS-PAID');
        $unpaid = $this->invoice(0, 'INV-VIS-UNPAID');

        $designOnly = $this->order($paid, 0, true, 1);
        $paymentOnly = $this->order($unpaid, 0);
        $both = $this->order($unpaid, 0, true, 0);

        $rows = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?blocked=1')
            ->assertOk()
            ->json('data'))
            ->keyBy('id');

        $this->assertSame(['design'], $rows[$designOnly->id]['blocked_reasons']);
        $this->assertSame(['payment'], $rows[$paymentOnly->id]['blocked_reasons']);
        $this->assertSame(['payment', 'design'], $rows[$both->id]['blocked_reasons']);
    }

    public function test_summary_splits_queued_waiting_payment_and_waiting_design(): void
    {
        $paid = $this->invoice(2, 'INV-VIS-PAID');
        $downPayment = $this->invoice(1, 'INV-VIS-DP');
        $unpaid = $this->invoice(0, 'INV-VIS-UNPAID');

        $this->order($paid, 0);
        $this->order($paid, 1, true, 0);
        $this->order($paid, 2);
        $this->order($paid, 3);

        $this->order($downPayment, 0, true, 0);
        $this->order($downPayment, 1);

        $this->order($unpaid, 0);
        $this->order($unpaid, 0, true, 0);

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('waiting_payment', 2)
            ->assertJsonPath('waiting_design', 1)
            ->assertJsonPath('processing', 2)
            ->assertJsonPath('completed_today', 1)
            ->assertJsonPath('failed', 1);
    }

    public function test_cancelled_invoices_and_orders_never_appear_in_either_mode(): void
    {
        $paid = $this->invoice(2, 'INV-VIS-PAID');
        $cancelledInvoice = $this->invoice(3, 'INV-VIS-CANCELLED');

        $this->order($paid, 0);
        $this->order($paid, 4);
        $this->order($cancelledInvoice, 0);

        $default = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->json('data'));

        $blocked = collect($this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?blocked=1')
            ->assertOk()
            ->json('data'));

        $this->assertCount(1, $default);
        $this->assertCount(0, $blocked);
        $this->assertSame([0], $default->pluck('status')->all());

        $this->actingAs($this->production)
            ->getJson('/api/v1/production/summary')
            ->assertOk()
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('waiting_payment', 0)
            ->assertJsonPath('waiting_design', 0)
            ->assertJsonPath('processing', 0)
            ->assertJsonPath('completed_today', 0)
            ->assertJsonPath('failed', 0);
    }

    public function test_production_payloads_are_money_free_and_is_actionable_matches_mode(): void
    {
        $paid = $this->invoice(2, 'INV-VIS-PAID');
        $unpaid = $this->invoice(0, 'INV-VIS-UNPAID');

        $this->order($paid, 0);
        $this->order($paid, 0, true, 0);
        $this->order($unpaid, 0);

        $default = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->json('data');

        $blocked = $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?blocked=1')
            ->assertOk()
            ->json('data');

        $this->assertMoneyFree($default);
        $this->assertMoneyFree($blocked);

        $this->assertTrue(collect($default)->every(fn (array $row): bool => $row['is_actionable'] === true));
        $this->assertTrue(collect($blocked)->every(fn (array $row): bool => $row['is_actionable'] === false));

        foreach (['design_status', 'requires_design'] as $key) {
            $this->assertArrayHasKey($key, $default[0]);
            $this->assertArrayHasKey($key, $blocked[0]);
        }
    }

    public function test_blocked_filter_rejects_a_non_boolean_value(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/production/queue?blocked=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('blocked');
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function assertMoneyFree(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertDoesNotMatchRegularExpression(
                    '/price|cost|profit|discount|receivable|payment|total|subtotal|dp_amount|grand_total/i',
                    $key
                );
            }

            if (is_array($value)) {
                $this->assertMoneyFree($value);
            }
        }
    }

    private function invoice(int $status, string $number): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $this->branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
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

    private function order(
        Invoice $invoice,
        int $status,
        bool $requiresDesign = false,
        int $designStatus = 2
    ): Order {
        return Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'visibility-'.Str::lower(Str::random(8)).'.pdf',
            'notes' => 'Visibility job',
            'area' => 1,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 50000,
            'cost' => 30000,
            'profit' => 20000,
            'ordered_at' => now()->toDateString(),
            'status' => $status,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => $requiresDesign,
            'design_status' => $designStatus,
            'priority' => 0,
        ]);
    }
}
