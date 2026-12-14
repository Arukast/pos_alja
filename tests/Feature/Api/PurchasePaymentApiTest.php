<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class PurchasePaymentApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $managerWithoutBranch;

    private User $cashier;

    private User $designer;

    private User $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->managerWithoutBranch = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
    }

    public function test_guest_wrong_roles_branchless_and_cross_branch(): void
    {
        $ownPurchase = $this->makePurchase($this->branchOne, $this->manager);
        $foreignPurchase = $this->makePurchase($this->branchTwo, $this->owner);
        $managerPurchase = $this->makePurchase($this->branchOne, $this->manager);

        $payload = ['amount' => '1000', 'payment_method' => 'Cash'];

        $this->postJson($this->paymentUrl($ownPurchase), $payload)->assertUnauthorized();

        foreach ([$this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson($this->paymentUrl($ownPurchase), $payload)
                ->assertForbidden();
        }

        $this->actingAs($this->managerWithoutBranch)
            ->postJson($this->paymentUrl($ownPurchase), $payload)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($foreignPurchase), $payload)
            ->assertForbidden();

        $this->actingAs($this->owner)
            ->postJson($this->paymentUrl($foreignPurchase), $payload)
            ->assertCreated()
            ->assertJsonPath('payment.purchase_id', $foreignPurchase->id)
            ->assertJsonPath('purchase.paid_amount', '1000.00');

        $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($managerPurchase), $payload)
            ->assertCreated()
            ->assertJsonPath('payment.purchase_id', $managerPurchase->id)
            ->assertJsonPath('purchase.paid_amount', '1000.00');

        $this->assertDatabaseCount('purchase_payments', 2);
    }

    public function test_validation_422_for_amount_method_paid_at_reference_notes(): void
    {
        $purchase = $this->makePurchase($this->branchOne, $this->manager);

        $base = [
            'amount' => '10000',
            'payment_method' => 'Cash',
        ];

        $cases = [
            [array_diff_key($base, ['amount' => true]), 'amount'],
            [array_merge($base, ['amount' => '0']), 'amount'],
            [array_merge($base, ['amount' => '-5']), 'amount'],
            [array_merge($base, ['amount' => 'abc']), 'amount'],
            [array_merge($base, ['amount' => '10000000000000']), 'amount'],
            [array_diff_key($base, ['payment_method' => true]), 'payment_method'],
            [array_merge($base, ['payment_method' => 'Tempo']), 'payment_method'],
            [array_merge($base, ['payment_method' => 'Cheque']), 'payment_method'],
            [array_merge($base, ['paid_at' => now()->addDay()->toDateString()]), 'paid_at'],
            [array_merge($base, ['reference_number' => str_repeat('a', 101)]), 'reference_number'],
            [array_merge($base, ['notes' => str_repeat('a', 501)]), 'notes'],
        ];

        foreach ($cases as [$payload, $key]) {
            $this->actingAs($this->manager)
                ->postJson($this->paymentUrl($purchase), $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors([$key]);
        }

        $this->assertDatabaseCount('purchase_payments', 0);
        $this->assertSame('0.00', $this->freshPurchase($purchase)->paid_amount);
        $this->assertSame('unpaid', $this->freshPurchase($purchase)->payment_status);
    }

    public function test_partial_and_full_payment_update_totals_status_and_audit(): void
    {
        $purchase = $this->makePurchase($this->branchOne, $this->manager, [
            'total_amount' => '100000.00',
            'returned_amount' => '10000.00',
            'paid_amount' => '0.00',
            'payment_status' => 'unpaid',
        ]);

        Event::fake([OrderUpdated::class]);

        $paidAt = now()->subDay()->toDateString();

        $partial = $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($purchase), [
                'amount' => '40000',
                'payment_method' => 'Transfer',
                'paid_at' => $paidAt,
                'reference_number' => 'REF-1',
                'notes' => 'Cicilan pertama',
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '40000.00')
            ->assertJsonPath('payment.payment_method', 'Transfer')
            ->assertJsonPath('payment.paid_at', $paidAt)
            ->assertJsonPath('payment.reference_number', 'REF-1')
            ->assertJsonPath('payment.notes', 'Cicilan pertama')
            ->assertJsonPath('payment.purchase_id', $purchase->id)
            ->assertJsonPath('payment.user.id', $this->manager->id)
            ->assertJsonPath('payment.user.name', $this->manager->name)
            ->assertJsonPath('purchase.paid_amount', '40000.00')
            ->assertJsonPath('purchase.payment_status', 'partial');

        $paymentId = $partial->json('payment.id');
        $this->assertIsString($paymentId);
        $this->assertNotNull($partial->json('payment.created_at'));

        $this->assertDatabaseHas('purchase_payments', [
            'id' => $paymentId,
            'purchase_id' => $purchase->id,
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->manager->id,
            'amount' => 40000,
            'payment_method' => 'Transfer',
        ]);

        $fresh = $this->freshPurchase($purchase);
        $this->assertSame('40000.00', $fresh->paid_amount);
        $this->assertSame('partial', $fresh->payment_status);

        $firstAudit = $this->paymentAudit($paymentId);
        $this->assertSame($this->branchOne->id, $firstAudit->branch_id);
        $this->assertSame($this->manager->id, $firstAudit->user_id);
        $this->assertSame(PurchasePayment::class, $firstAudit->model_type);
        $this->assertSame($paymentId, $firstAudit->model_id);
        $this->assertSame($purchase->id, $firstAudit->payload['purchase_id']);
        $this->assertSame('40000.00', $firstAudit->payload['amount']);
        $this->assertSame('Transfer', $firstAudit->payload['payment_method']);
        $this->assertSame($paidAt, $firstAudit->payload['paid_at']);
        $this->assertSame('REF-1', $firstAudit->payload['reference_number']);
        $this->assertSame('Cicilan pertama', $firstAudit->payload['notes']);
        $this->assertSame('0.00', $firstAudit->payload['paid_amount_before']);
        $this->assertSame('40000.00', $firstAudit->payload['paid_amount_after']);
        $this->assertSame('unpaid', $firstAudit->payload['payment_status_before']);
        $this->assertSame('partial', $firstAudit->payload['payment_status_after']);

        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id);
        $dispatchedAfterPartial = Event::dispatched(OrderUpdated::class)->count();
        $this->assertGreaterThanOrEqual(1, $dispatchedAfterPartial);

        $overpay = $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($purchase), [
                'amount' => '50001',
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->assertSame(
            'Jumlah pembayaran melebihi sisa hutang pembelian.',
            $overpay->json('errors')['amount'][0]
        );

        $this->assertDatabaseCount('purchase_payments', 1);
        $this->assertSame(1, ActivityLog::query()->where('action', 'PURCHASE_PAYMENT')->count());
        $this->assertSame($dispatchedAfterPartial, Event::dispatched(OrderUpdated::class)->count());

        $full = $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($purchase), [
                'amount' => '50000',
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('payment.amount', '50000.00')
            ->assertJsonPath('payment.paid_at', now()->toDateString())
            ->assertJsonPath('payment.reference_number', null)
            ->assertJsonPath('payment.notes', null)
            ->assertJsonPath('purchase.paid_amount', '90000.00')
            ->assertJsonPath('purchase.payment_status', 'paid');

        $secondPaymentId = $full->json('payment.id');
        $this->assertIsString($secondPaymentId);
        $this->assertNotSame($paymentId, $secondPaymentId);

        $secondAudit = $this->paymentAudit($secondPaymentId);
        $this->assertSame($this->branchOne->id, $secondAudit->branch_id);
        $this->assertSame('40000.00', $secondAudit->payload['paid_amount_before']);
        $this->assertSame('90000.00', $secondAudit->payload['paid_amount_after']);
        $this->assertSame('partial', $secondAudit->payload['payment_status_before']);
        $this->assertSame('paid', $secondAudit->payload['payment_status_after']);

        $this->assertDatabaseCount('purchase_payments', 2);
        $this->assertSame(2, ActivityLog::query()->where('action', 'PURCHASE_PAYMENT')->count());
        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id);
        $this->assertGreaterThan($dispatchedAfterPartial, Event::dispatched(OrderUpdated::class)->count());
    }

    public function test_rejects_voided_non_tempo_and_already_paid_purchases(): void
    {
        Event::fake([OrderUpdated::class]);

        $voided = $this->makePurchase($this->branchOne, $this->manager, [
            'voided_at' => now(),
            'voided_by' => $this->owner->id,
            'void_reason' => 'Kesalahan input',
        ]);

        $voidedResponse = $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($voided), [
                'amount' => '1000',
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase']);

        $this->assertSame(
            'Pembelian sudah dibatalkan.',
            $voidedResponse->json('errors')['purchase'][0]
        );

        $nonTempo = $this->makePurchase($this->branchOne, $this->manager, [
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
            'paid_amount' => '100000.00',
            'total_amount' => '100000.00',
        ]);

        $nonTempoResponse = $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($nonTempo), [
                'amount' => '1000',
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method']);

        $this->assertSame(
            'Pembayaran hutang hanya untuk pembelian tempo.',
            $nonTempoResponse->json('errors')['payment_method'][0]
        );

        $alreadyPaid = $this->makePurchase($this->branchOne, $this->manager, [
            'payment_method' => 'Tempo',
            'payment_status' => 'paid',
            'paid_amount' => '100000.00',
            'total_amount' => '100000.00',
        ]);

        $paidResponse = $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($alreadyPaid), [
                'amount' => '1000',
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_status']);

        $this->assertSame(
            'Pembelian sudah lunas.',
            $paidResponse->json('errors')['payment_status'][0]
        );

        $this->assertDatabaseCount('purchase_payments', 0);
        $this->assertSame(0, ActivityLog::query()->where('action', 'PURCHASE_PAYMENT')->count());
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_payment_respects_returned_amount_and_overpaid_clamp(): void
    {
        $partial = $this->makePurchase($this->branchOne, $this->manager, [
            'total_amount' => '100000.00',
            'returned_amount' => '40000.00',
            'paid_amount' => '20000.00',
            'payment_status' => 'partial',
        ]);

        $overpay = $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($partial), [
                'amount' => '40001',
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->assertSame(
            'Jumlah pembayaran melebihi sisa hutang pembelian.',
            $overpay->json('errors')['amount'][0]
        );

        $this->assertDatabaseCount('purchase_payments', 0);

        $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($partial), [
                'amount' => '40000',
                'payment_method' => 'Cash',
            ])
            ->assertCreated()
            ->assertJsonPath('purchase.paid_amount', '60000.00')
            ->assertJsonPath('purchase.payment_status', 'paid');

        $alreadyPaid = $this->makePurchase($this->branchOne, $this->manager, [
            'total_amount' => '50000.00',
            'returned_amount' => '0.00',
            'paid_amount' => '50000.00',
            'payment_status' => 'paid',
        ]);

        $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($alreadyPaid), [
                'amount' => '1',
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_status']);

        $clamped = $this->makePurchase($this->branchOne, $this->manager, [
            'total_amount' => '100000.00',
            'returned_amount' => '70000.00',
            'paid_amount' => '50000.00',
            'payment_status' => 'partial',
        ]);

        $clampedResponse = $this->actingAs($this->manager)
            ->postJson($this->paymentUrl($clamped), [
                'amount' => '1',
                'payment_method' => 'Cash',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->assertSame(
            'Jumlah pembayaran melebihi sisa hutang pembelian.',
            $clampedResponse->json('errors')['amount'][0]
        );

        $this->actingAs($this->manager)
            ->getJson('/api/v1/purchases')
            ->assertOk()
            ->assertJsonPath('summary.total_payable', '0.00')
            ->assertJsonPath('summary.total_spend', '140000.00')
            ->assertJsonPath('summary.total_paid', '160000.00')
            ->assertJsonPath('summary.overdue_count', 0);

        $this->assertDatabaseCount('purchase_payments', 1);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePurchase(Branch $branch, User $user, array $overrides = []): Purchase
    {
        return Purchase::create(array_merge([
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'purchased_at' => now()->subDays(5),
            'supplier' => 'Supplier '.Str::random(4),
            'supplier_id' => null,
            'invoice_number' => null,
            'payment_method' => 'Tempo',
            'payment_status' => 'unpaid',
            'paid_amount' => '0.00',
            'returned_amount' => '0.00',
            'due_date' => now()->addDays(7)->toDateString(),
            'voided_at' => null,
            'total_amount' => '100000.00',
            'notes' => null,
            'idempotency_key' => (string) Str::uuid(),
        ], $overrides));
    }

    private function paymentUrl(Purchase $purchase): string
    {
        return '/api/v1/purchases/'.$purchase->id.'/payments';
    }

    private function freshPurchase(Purchase $purchase): Purchase
    {
        return Purchase::query()->whereKey($purchase->id)->firstOrFail();
    }

    private function paymentAudit(string $paymentId): ActivityLog
    {
        return ActivityLog::query()
            ->where('action', 'PURCHASE_PAYMENT')
            ->where('model_type', PurchasePayment::class)
            ->where('model_id', $paymentId)
            ->firstOrFail();
    }
}
