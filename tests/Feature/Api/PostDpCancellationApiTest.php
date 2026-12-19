<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductCategory;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class PostDpCancellationApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const FORFEIT_FORBIDDEN_MESSAGE = 'DP tidak dapat dikembalikan jika pembatalan disebabkan oleh pelanggan.';

    private const MISSING_FAULT_MESSAGE = 'Pilih pihak penyebab pembatalan untuk invoice yang sudah dibayar.';

    private const MISSING_REFUND_METHOD_MESSAGE = 'Metode pengembalian dana wajib dipilih.';

    private const REFUND_LIMIT_MESSAGE = 'Jumlah pengembalian tidak boleh melebihi total pembayaran.';

    private const REFUND_POSITIVE_MESSAGE = 'Jumlah pengembalian harus lebih besar dari 0.';

    private const PICKUP_BLOCKED_MESSAGE =
        'Invoice yang sudah diambil sebagian atau seluruhnya tidak dapat dibatalkan.';

    private const DESIGNER_PAID_MESSAGE = 'Desainer hanya dapat membatalkan invoice yang belum dibayar.';

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $otherManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private Customer $customer;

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
    }

    public function test_owner_and_manager_forfeit_dp_and_paid_invoices_with_customer_fault(): void
    {
        $cases = [
            [$this->owner, 1, 40000.0, '40000.00'],
            [$this->owner, 2, 100000.0, '100000.00'],
            [$this->manager, 1, 40000.0, '40000.00'],
            [$this->manager, 2, 100000.0, '100000.00'],
        ];

        foreach ($cases as $index => [$actor, $invoiceStatus, $paid, $expectedForfeit]) {
            $invoice = $this->invoice($this->branchOne, "INV-FORFEIT-{$index}", $invoiceStatus);
            $this->payment($invoice, $paid);
            $order = $this->order($invoice, "forfeit-{$index}.pdf");

            $this->actingAs($actor)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                    'fault' => 'customer_fault',
                ])
                ->assertOk()
                ->assertJsonPath('invoice.status', 3)
                ->assertJsonPath('invoice.accounts_receivable', '0.00')
                ->assertJsonPath('invoice.cancel_fault', 'customer_fault')
                ->assertJsonPath('invoice.forfeited_amount', $expectedForfeit)
                ->assertJsonPath('invoice.refunded_amount', '0.00')
                ->assertJsonPath('invoice.refunds', []);

            $fresh = $invoice->fresh();

            $this->assertSame(3, (int) $fresh->status);
            $this->assertSame('0.00', Decimal::money($fresh->accounts_receivable));
            $this->assertSame('customer_fault', $fresh->cancel_fault);
            $this->assertSame($expectedForfeit, $fresh->forfeited_amount);
            $this->assertSame('0.00', $fresh->refunded_amount);
            $this->assertNotNull($fresh->cancelled_at);
            $this->assertSame($actor->id, $fresh->cancelled_by);
            $this->assertSame('Pelanggan membatalkan pesanan', $fresh->cancel_reason);
            $this->assertSame(4, (int) $order->fresh()->status);
            $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
        }
    }

    public function test_customer_fault_rejects_refund_amount_and_refund_method(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-FORFEIT-REJECT', 2);
        $this->payment($invoice, 100000.0);
        $this->order($invoice, 'forfeit-reject.pdf');

        foreach ([
            ['refund_amount' => 10000, 'error_key' => 'refund_amount'],
            ['refund_method' => 'Cash', 'error_key' => 'refund_method'],
        ] as $case) {
            $errorKey = $case['error_key'];
            unset($case['error_key']);

            $this->actingAs($this->owner)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", array_merge([
                    'reason' => 'Pelanggan membatalkan pesanan',
                    'fault' => 'customer_fault',
                ], $case))
                ->assertStatus(422)
                ->assertJsonPath("errors.{$errorKey}.0", self::FORFEIT_FORBIDDEN_MESSAGE);
        }

        $this->assertSame(2, (int) $invoice->fresh()->status);
        $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
    }

    public function test_shop_fault_requires_refund_method(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-SHOP-NO-METHOD', 2);
        $this->payment($invoice, 100000.0);
        $this->order($invoice, 'shop-no-method.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                'reason' => 'Kesalahan percetakan',
                'fault' => 'shop_fault',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.refund_method.0', self::MISSING_REFUND_METHOD_MESSAGE);

        $this->assertSame(2, (int) $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->cancel_fault);
        $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
    }

    public function test_shop_fault_defaults_to_full_refund_and_creates_audited_refund(): void
    {
        Event::fake([OrderUpdated::class]);

        $invoice = $this->invoice($this->branchOne, 'INV-SHOP-FULL', 1);
        $this->payment($invoice, 40000.0);
        $order = $this->order($invoice, 'shop-full.pdf');

        $this->actingAs($this->manager)
            ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                'reason' => 'Kesalahan percetakan',
                'fault' => 'shop_fault',
                'refund_method' => 'Transfer',
                'refund_notes' => 'Salah cetak warna',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 3)
            ->assertJsonPath('invoice.accounts_receivable', '0.00')
            ->assertJsonPath('invoice.cancel_fault', 'shop_fault')
            ->assertJsonPath('invoice.forfeited_amount', '0.00')
            ->assertJsonPath('invoice.refunded_amount', '40000.00')
            ->assertJsonPath('invoice.refunds.0.amount', '40000.00')
            ->assertJsonPath('invoice.refunds.0.refund_method', 'Transfer');

        $fresh = $invoice->fresh();

        $this->assertSame(3, (int) $fresh->status);
        $this->assertSame('shop_fault', $fresh->cancel_fault);
        $this->assertSame('0.00', $fresh->forfeited_amount);
        $this->assertSame('40000.00', $fresh->refunded_amount);
        $this->assertSame('0.00', Decimal::money($fresh->accounts_receivable));
        $this->assertSame(4, (int) $order->fresh()->status);

        $refund = InvoiceRefund::query()->where('invoice_id', $invoice->id)->sole();

        $this->assertSame($invoice->id, $refund->invoice_id);
        $this->assertSame($this->branchOne->id, $refund->branch_id);
        $this->assertSame($this->manager->id, $refund->user_id);
        $this->assertSame('40000.00', $refund->amount);
        $this->assertSame('Transfer', $refund->refund_method);
        $this->assertNotNull($refund->refunded_at);
        $this->assertSame('Kesalahan percetakan', $refund->reason);
        $this->assertSame('Salah cetak warna', $refund->notes);

        $log = ActivityLog::query()
            ->where('action', 'CANCEL_INVOICE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoice->id)
            ->firstOrFail();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(3, $log->payload['after']['status']);
        $this->assertSame('shop_fault', $log->payload['cancel_fault']);
        $this->assertSame('0.00', $log->payload['forfeited_amount']);
        $this->assertSame('40000.00', $log->payload['refunded_amount']);
        $this->assertSame('Transfer', $log->payload['refund_method']);
        $this->assertSame($refund->id, $log->payload['refund_id']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_shop_fault_supports_partial_refund(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-SHOP-PARTIAL', 2);
        $this->payment($invoice, 100000.0);
        $order = $this->order($invoice, 'shop-partial.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                'reason' => 'Kesalahan percetakan sebagian',
                'fault' => 'shop_fault',
                'refund_method' => 'Cash',
                'refund_amount' => 60000,
            ])
            ->assertOk()
            ->assertJsonPath('invoice.cancel_fault', 'shop_fault')
            ->assertJsonPath('invoice.refunded_amount', '60000.00')
            ->assertJsonPath('invoice.forfeited_amount', '40000.00');

        $fresh = $invoice->fresh();

        $this->assertSame('60000.00', $fresh->refunded_amount);
        $this->assertSame('40000.00', $fresh->forfeited_amount);
        $this->assertSame(4, (int) $order->fresh()->status);

        $refund = InvoiceRefund::query()->where('invoice_id', $invoice->id)->sole();

        $this->assertSame('60000.00', $refund->amount);
        $this->assertSame('Cash', $refund->refund_method);
        $this->assertNull($refund->notes);
    }

    public function test_shop_fault_rejects_refund_amount_over_total_paid_or_non_positive(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-SHOP-LIMIT', 2);
        $this->payment($invoice, 100000.0);
        $this->order($invoice, 'shop-limit.pdf');

        foreach ([
            [100000.01, self::REFUND_LIMIT_MESSAGE],
            [0, self::REFUND_POSITIVE_MESSAGE],
            [-5, self::REFUND_POSITIVE_MESSAGE],
        ] as [$amount, $message]) {
            $this->actingAs($this->owner)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Kesalahan percetakan',
                    'fault' => 'shop_fault',
                    'refund_method' => 'Cash',
                    'refund_amount' => $amount,
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.refund_amount.0', $message);
        }

        $this->assertSame(2, (int) $invoice->fresh()->status);
        $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
    }

    public function test_paid_invoice_requires_fault(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-NO-FAULT', 1);
        $this->payment($invoice, 50000.0);
        $this->order($invoice, 'no-fault.pdf');

        foreach ([
            ['reason' => 'Pelanggan membatalkan pesanan'],
            ['reason' => 'Pelanggan membatalkan pesanan', 'fault' => null],
        ] as $payload) {
            $this->actingAs($this->owner)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", $payload)
                ->assertStatus(422)
                ->assertJsonPath('errors.fault.0', self::MISSING_FAULT_MESSAGE);
        }

        $this->assertSame(1, (int) $invoice->fresh()->status);
    }

    public function test_cancellation_is_blocked_when_invoice_or_any_order_is_picked_up(): void
    {
        $cases = [
            ['invoice_pickup_status' => 1, 'order_pickup_status' => 0],
            ['invoice_pickup_status' => 2, 'order_pickup_status' => 0],
            ['invoice_pickup_status' => 0, 'order_pickup_status' => 1],
        ];

        foreach ($cases as $index => $case) {
            $invoice = $this->invoice($this->branchOne, "INV-PICKED-{$index}", 2, [
                'pickup_status' => $case['invoice_pickup_status'],
            ]);
            $this->payment($invoice, 100000.0);
            $order = $this->order($invoice, "picked-{$index}.pdf", [
                'status' => $case['order_pickup_status'] === 1 ? 2 : 0,
                'pickup_status' => $case['order_pickup_status'],
            ]);

            $this->actingAs($this->owner)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                    'fault' => 'customer_fault',
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.invoice.0', self::PICKUP_BLOCKED_MESSAGE);

            $this->assertSame(2, (int) $invoice->fresh()->status);
            $this->assertSame((int) $order->status, (int) $order->fresh()->status);
            $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
        }
    }

    public function test_designer_cannot_cancel_paid_or_down_payment_invoice(): void
    {
        $cases = [
            [1, 40000.0],
            [2, 100000.0],
            [0, 10000.0],
        ];

        foreach ($cases as $index => [$status, $paid]) {
            $invoice = $this->invoice($this->branchOne, "INV-DESIGNER-PAID-{$index}", $status);
            $this->payment($invoice, $paid);
            $order = $this->order($invoice, "designer-paid-{$index}.pdf");

            $this->actingAs($this->designer)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                ])
                ->assertStatus(422)
                ->assertJsonPath('errors.invoice.0', self::DESIGNER_PAID_MESSAGE);

            $this->assertSame($status, (int) $invoice->fresh()->status);
            $this->assertSame(0, (int) $order->fresh()->status);
            $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
            $this->assertDatabaseMissing('activity_logs', [
                'action' => 'CANCEL_INVOICE',
                'model_id' => $invoice->id,
            ]);
        }
    }

    public function test_cashier_cross_branch_manager_branchless_manager_and_guest_cannot_cancel_paid_invoice(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-AUTH-PAID', 2);
        $this->payment($invoice, 100000.0);
        $order = $this->order($invoice, 'auth-paid.pdf');

        $this->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
            'reason' => 'Pelanggan membatalkan pesanan',
            'fault' => 'customer_fault',
        ])->assertUnauthorized();

        $branchlessManager = $this->user('manager', null);

        foreach ([$this->cashier, $this->otherManager, $branchlessManager] as $actor) {
            $this->actingAs($actor)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                    'fault' => 'customer_fault',
                ])
                ->assertForbidden();
        }

        $this->assertSame(2, (int) $invoice->fresh()->status);
        $this->assertSame(0, (int) $order->fresh()->status);
        $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
    }

    public function test_invalid_fault_refund_method_refund_amount_and_notes_fail_validation(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-VALIDATION', 2);
        $this->payment($invoice, 100000.0);
        $this->order($invoice, 'validation.pdf');

        $cases = [
            [
                'payload' => ['reason' => 'Pembatalan', 'fault' => 'other'],
                'field' => 'fault',
            ],
            [
                'payload' => [
                    'reason' => 'Kesalahan percetakan',
                    'fault' => 'shop_fault',
                    'refund_method' => 'Bitcoin',
                ],
                'field' => 'refund_method',
            ],
            [
                'payload' => [
                    'reason' => 'Kesalahan percetakan',
                    'fault' => 'shop_fault',
                    'refund_method' => 'Cash',
                    'refund_amount' => 'abc',
                ],
                'field' => 'refund_amount',
            ],
            [
                'payload' => [
                    'reason' => 'Kesalahan percetakan',
                    'fault' => 'shop_fault',
                    'refund_method' => 'Cash',
                    'refund_amount' => 99999999999999,
                ],
                'field' => 'refund_amount',
            ],
            [
                'payload' => [
                    'reason' => 'Pelanggan membatalkan pesanan',
                    'fault' => 'customer_fault',
                    'refund_notes' => str_repeat('a', 501),
                ],
                'field' => 'refund_notes',
            ],
        ];

        foreach ($cases as $case) {
            $this->actingAs($this->owner)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", $case['payload'])
                ->assertStatus(422)
                ->assertJsonValidationErrors($case['field']);
        }

        $this->assertSame(2, (int) $invoice->fresh()->status);
        $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
    }

    public function test_consumed_stock_is_not_reversed_on_post_production_cancellation(): void
    {
        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);

        $material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $category->id,
            'unit' => 'm2',
            'cost' => 10000,
            'price' => 15000,
        ]);

        $stock = MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 4,
            'min_stock' => 1,
        ]);

        $invoice = $this->invoice($this->branchOne, 'INV-STOCK-PAID', 2);
        $this->payment($invoice, 100000.0);
        $order = $this->order($invoice, 'stock-paid.pdf', [
            'status' => 2,
            'material_id' => $material->id,
        ]);

        StockLedger::create([
            'branch_id' => $this->branchOne->id,
            'material_id' => $material->id,
            'type' => 'usage',
            'reason' => 'Pemakaian produksi',
            'user_id' => $this->production->id,
            'reference_type' => 'order',
            'reference_id' => $order->id,
            'logged_at' => now()->toDateTimeString(),
            'initial_stock' => 10,
            'added_stock' => 0,
            'used_stock' => 6,
            'wasted_stock' => 0,
            'remaining_stock' => 4,
            'notes' => 'Consumed during production',
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
                'fault' => 'customer_fault',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 3);

        $this->assertSame(1, StockLedger::query()->where('material_id', $material->id)->count());
        $this->assertDatabaseHas('stock_ledgers', [
            'material_id' => $material->id,
            'reference_id' => $order->id,
            'type' => 'usage',
            'used_stock' => 6,
            'remaining_stock' => 4,
        ]);
        $this->assertSame(4.0, (float) $stock->fresh()->current_stock);
    }

    public function test_unpaid_invoice_with_started_or_completed_orders_can_be_cancelled_by_owner_or_manager(): void
    {
        foreach ([$this->owner, $this->manager] as $index => $actor) {
            $invoice = $this->invoice($this->branchOne, "INV-UNPAID-PROCESSED-{$index}", 0);
            $started = $this->order($invoice, "started-{$index}.pdf", ['status' => 1]);
            $completed = $this->order($invoice, "completed-{$index}.pdf", ['status' => 2]);

            $this->actingAs($actor)
                ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                    'reason' => 'Pelanggan membatalkan pesanan',
                ])
                ->assertOk()
                ->assertJsonPath('invoice.status', 3)
                ->assertJsonPath('invoice.accounts_receivable', '0.00')
                ->assertJsonPath('invoice.cancel_fault', null)
                ->assertJsonPath('invoice.forfeited_amount', '0.00')
                ->assertJsonPath('invoice.refunded_amount', '0.00');

            $fresh = $invoice->fresh();

            $this->assertSame(3, (int) $fresh->status);
            $this->assertSame('0.00', $fresh->forfeited_amount);
            $this->assertSame('0.00', $fresh->refunded_amount);
            $this->assertNull($fresh->cancel_fault);
            $this->assertSame(4, (int) $started->fresh()->status);
            $this->assertSame(4, (int) $completed->fresh()->status);
            $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $invoice->id]);
        }
    }

    public function test_unpaid_cancellation_stores_optional_fault_and_rejects_refund_fields(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-UNPAID-FAULT', 0);
        $this->order($invoice, 'unpaid-fault.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
                'fault' => 'customer_fault',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.cancel_fault', 'customer_fault')
            ->assertJsonPath('invoice.forfeited_amount', '0.00')
            ->assertJsonPath('invoice.refunded_amount', '0.00');

        $rejected = $this->invoice($this->branchOne, 'INV-UNPAID-REFUND-REJECT', 0);
        $this->order($rejected, 'unpaid-refund-reject.pdf');

        foreach ([
            ['refund_amount' => 10000, 'error_key' => 'refund_amount'],
            ['refund_method' => 'Cash', 'error_key' => 'refund_method'],
        ] as $case) {
            $errorKey = $case['error_key'];
            unset($case['error_key']);

            $this->actingAs($this->owner)
                ->postJson("/api/v1/invoices/{$rejected->id}/cancel", array_merge([
                    'reason' => 'Pelanggan membatalkan pesanan',
                    'fault' => 'customer_fault',
                ], $case))
                ->assertStatus(422)
                ->assertJsonPath("errors.{$errorKey}.0", self::FORFEIT_FORBIDDEN_MESSAGE);
        }

        $this->assertSame(0, (int) $rejected->fresh()->status);
        $this->assertDatabaseMissing('invoice_refunds', ['invoice_id' => $rejected->id]);
    }

    public function test_outsourced_order_at_vendor_is_cancelled_keeping_vendor_and_cost_history(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-OUTSOURCE-CANCEL', 0);
        $sentAt = now()->subDay()->toDateTimeString();
        $order = $this->order($invoice, 'outsource-cancel.pdf', [
            'status' => 1,
            'is_outsourced' => true,
            'outsource_status' => 'at_vendor',
            'outsource_vendor_name' => 'Vendor Makloon',
            'outsource_cost' => '150000.00',
            'outsource_original_cost' => '100000.00',
            'outsource_sent_at' => $sentAt,
            'outsource_notes' => 'Dikirim ke vendor',
        ]);

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 3);

        $freshOrder = $order->fresh();

        $this->assertSame(4, (int) $freshOrder->status);
        $this->assertTrue((bool) $freshOrder->is_outsourced);
        $this->assertSame('cancelled', $freshOrder->outsource_status);
        $this->assertSame('Vendor Makloon', $freshOrder->outsource_vendor_name);
        $this->assertSame('150000.00', $freshOrder->outsource_cost);
        $this->assertSame('100000.00', $freshOrder->outsource_original_cost);
        $this->assertSame('Dikirim ke vendor', $freshOrder->outsource_notes);
        $this->assertNotNull($freshOrder->outsource_sent_at);
    }

    public function test_forfeit_audit_payload_contains_cancel_and_refund_fields_and_broadcasts(): void
    {
        Event::fake([OrderUpdated::class]);

        $invoice = $this->invoice($this->branchOne, 'INV-AUDIT-FORFEIT', 1);
        $this->payment($invoice, 40000.0);
        $this->order($invoice, 'audit-forfeit.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                'reason' => 'Pelanggan membatalkan pesanan',
                'fault' => 'customer_fault',
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'CANCEL_INVOICE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoice->id)
            ->firstOrFail();

        $this->assertSame(1, $log->payload['before']['status']);
        $this->assertSame(3, $log->payload['after']['status']);
        $this->assertSame('customer_fault', $log->payload['cancel_fault']);
        $this->assertSame('40000.00', $log->payload['forfeited_amount']);
        $this->assertSame('0.00', $log->payload['refunded_amount']);
        $this->assertNull($log->payload['refund_method']);
        $this->assertNull($log->payload['refund_id']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_invoice_resource_exposes_cancel_fields_only_to_owner_manager_cashier(): void
    {
        $invoice = $this->invoice($this->branchOne, 'INV-RESOURCE-FIELDS', 2);
        $this->payment($invoice, 100000.0);
        $this->order($invoice, 'resource-fields.pdf');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/invoices/{$invoice->id}/cancel", [
                'reason' => 'Kesalahan percetakan',
                'fault' => 'shop_fault',
                'refund_method' => 'Cash',
                'refund_amount' => 60000,
                'refund_notes' => 'Salah cetak',
            ])
            ->assertOk();

        $refund = InvoiceRefund::query()->where('invoice_id', $invoice->id)->sole();

        foreach ([$this->owner, $this->manager, $this->cashier] as $actor) {
            foreach ([
                "/api/v1/invoices/{$invoice->id}",
                "/api/v1/invoices/{$invoice->id}/receipt",
            ] as $url) {
                $response = $this->actingAs($actor)
                    ->getJson($url)
                    ->assertOk()
                    ->assertJsonPath('invoice.cancel_fault', 'shop_fault')
                    ->assertJsonPath('invoice.forfeited_amount', '40000.00')
                    ->assertJsonPath('invoice.refunded_amount', '60000.00')
                    ->assertJsonPath('invoice.refunds.0.id', $refund->id)
                    ->assertJsonPath('invoice.refunds.0.amount', '60000.00')
                    ->assertJsonPath('invoice.refunds.0.refund_method', 'Cash')
                    ->assertJsonPath('invoice.refunds.0.reason', 'Kesalahan percetakan')
                    ->assertJsonPath('invoice.refunds.0.notes', 'Salah cetak');

                $this->assertNotNull($response->json('invoice.refunds.0.refunded_at'));
            }
        }

        $designerResponse = $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$invoice->id}")
            ->assertOk();

        foreach (['cancel_fault', 'forfeited_amount', 'refunded_amount', 'refunds'] as $key) {
            $designerResponse->assertJsonMissingPath("invoice.{$key}");
        }

        foreach ([
            "/api/v1/invoices/{$invoice->id}",
            "/api/v1/invoices/{$invoice->id}/ticket",
        ] as $url) {
            $productionResponse = $this->actingAs($this->production)
                ->getJson($url)
                ->assertOk();

            foreach (['cancel_fault', 'forfeited_amount', 'refunded_amount', 'refunds'] as $key) {
                $productionResponse->assertJsonMissingPath("invoice.{$key}");
            }
        }
    }

    private function invoice(Branch $branch, string $number, int $status = 0, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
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
        ], $overrides));
    }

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

    private function payment(Invoice $invoice, float $amount, string $method = 'Cash'): Payment
    {
        return Payment::create([
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'user_id' => $this->cashier->id,
            'amount' => $amount,
            'payment_method' => $method,
            'type' => 'down_payment',
            'cashier_name' => $this->cashier->name,
        ]);
    }
}
