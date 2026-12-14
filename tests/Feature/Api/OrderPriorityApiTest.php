<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class OrderPriorityApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $designer;

    private User $cashier;

    private User $production;

    private User $otherManager;

    private User $otherDesigner;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
        $this->otherManager = $this->user('manager', $this->branchTwo);
        $this->otherDesigner = $this->user('designer', $this->branchTwo);

        $this->customer = Customer::create([
            'name' => 'Priority Customer',
            'type' => 'Reguler',
        ]);
    }

    public function test_priority_boundaries_are_accepted_and_invalid_values_are_rejected(): void
    {
        $order = $this->order($this->invoice($this->branchOne, 'INV-PRIORITY'));

        foreach ([1, 2, 3] as $priority) {
            $this->actingAs($this->manager)
                ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => $priority])
                ->assertOk()
                ->assertJsonPath('order.priority', $priority);

            $this->assertSame($priority, (int) $order->fresh()->priority);
        }

        foreach ([0, -1, 4, 5, 6, 2.5, 'high', null] as $invalid) {
            $this->actingAs($this->manager)
                ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => $invalid])
                ->assertStatus(422)
                ->assertJsonValidationErrors('priority');
        }

        $this->assertSame(3, (int) $order->fresh()->priority);
    }

    public function test_owner_updates_any_branch_while_manager_and_designer_are_own_branch_only(): void
    {
        $own = $this->order($this->invoice($this->branchOne, 'INV-OWN'));
        $other = $this->order($this->invoice($this->branchTwo, 'INV-OTHER'));

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/orders/{$other->id}/priority", ['priority' => 3])
            ->assertOk()
            ->assertJsonPath('order.priority', 3);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$own->id}/priority", ['priority' => 3])
            ->assertOk();

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$own->id}/priority", ['priority' => 2])
            ->assertOk();

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$other->id}/priority", ['priority' => 1])
            ->assertForbidden();

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$other->id}/priority", ['priority' => 1])
            ->assertForbidden();

        $this->assertSame(3, (int) $other->fresh()->priority);
    }

    public function test_designer_cannot_raise_priority_on_another_designers_claimed_order(): void
    {
        $order = $this->order($this->invoice($this->branchOne, 'INV-CLAIMED'));
        $order->forceFill(['designer_id' => $this->designer->id])->save();

        $this->actingAs($this->user('designer', $this->branchOne))
            ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 3])
            ->assertForbidden();

        $this->assertSame(1, (int) $order->fresh()->priority);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 2])
            ->assertOk()
            ->assertJsonPath('order.priority', 2);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 3])
            ->assertOk()
            ->assertJsonPath('order.priority', 3);

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 1])
            ->assertOk()
            ->assertJsonPath('order.priority', 1);
    }

    public function test_cross_branch_cashier_production_and_guests_are_denied(): void
    {
        $order = $this->order($this->invoice($this->branchOne, 'INV-DENIED'));

        $this->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 2])
            ->assertUnauthorized();

        foreach ([$this->cashier, $this->production] as $user) {
            $this->actingAs($user)
                ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 2])
                ->assertForbidden();
        }

        foreach ([$this->otherManager, $this->otherDesigner] as $user) {
            $this->actingAs($user)
                ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 2])
                ->assertForbidden();
        }

        $this->assertSame(1, (int) $order->fresh()->priority);
    }

    public function test_priority_update_broadcasts_order_updated_after_commit(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order($this->invoice($this->branchOne, 'INV-BROADCAST'));

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 3])
            ->assertOk();

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_priority_write_is_rejected_on_completed_or_cancelled_orders(): void
    {
        foreach ([2, 4] as $orderStatus) {
            $order = $this->order($this->invoice($this->branchOne, 'INV-TERMINAL-'.$orderStatus));
            $order->update(['status' => $orderStatus]);

            $this->actingAs($this->manager)
                ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 3])
                ->assertStatus(422)
                ->assertJsonValidationErrors('status');
        }

        $cancelled = $this->order($this->invoice($this->branchOne, 'INV-CANCELLED-PRIORITY'));
        $cancelled->invoice->update(['status' => 3]);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$cancelled->id}/priority", ['priority' => 3])
            ->assertStatus(422)
            ->assertJsonValidationErrors('invoice');
    }

    public function test_priority_change_writes_an_audit_row(): void
    {
        $order = $this->order($this->invoice($this->branchOne, 'INV-AUDIT-PRIORITY'));

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$order->id}/priority", ['priority' => 3])
            ->assertOk();

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'ORDER_PRIORITY',
            'model_id' => $order->id,
            'user_id' => $this->manager->id,
        ]);
    }

    public function test_production_queue_default_order_is_priority_then_deadline_then_created_at(): void
    {
        $branch = $this->branch('Priority Queue Branch');
        $actor = $this->user('production', $branch);

        $highNullDeadline = $this->order($this->invoice($branch, 'INV-HIGH-NULL'), 3);
        $highLaterDeadline = $this->order(
            $this->invoice($branch, 'INV-HIGH-LATER', now()->addDays(3)->toDateString()),
            3
        );
        $highSoonerDeadline = $this->order(
            $this->invoice($branch, 'INV-HIGH-SOONER', now()->addDays(1)->toDateString()),
            3
        );
        $lowEarlier = $this->order(
            $this->invoice($branch, 'INV-LOW-EARLIER', now()->addDays(2)->toDateString()),
            2
        );
        $lowLater = $this->order(
            $this->invoice($branch, 'INV-LOW-LATER', now()->addDays(2)->toDateString()),
            2
        );

        $lowEarlier->forceFill(['created_at' => now()->subDays(2)])->save();
        $lowLater->forceFill(['created_at' => now()->subDay()])->save();

        $ids = collect($this->actingAs($actor)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertSame([
            $highSoonerDeadline->id,
            $highLaterDeadline->id,
            $highNullDeadline->id,
            $lowEarlier->id,
            $lowLater->id,
        ], $ids);
    }

    public function test_sort_priority_and_deadline_are_accepted_and_deadline_keeps_nulls_last(): void
    {
        $branch = $this->branch('Priority Sort Branch');
        $actor = $this->user('production', $branch);

        $low = $this->order($this->invoice($branch, 'INV-SORT-LOW', now()->addDays(5)->toDateString()), 1);
        $mid = $this->order($this->invoice($branch, 'INV-SORT-MID', now()->addDays(3)->toDateString()), 2);
        $highNull = $this->order($this->invoice($branch, 'INV-SORT-HIGH-NULL'), 3);
        $highSooner = $this->order(
            $this->invoice($branch, 'INV-SORT-HIGH-SOONER', now()->addDays(1)->toDateString()),
            3
        );

        $byPriority = $this->actingAs($actor)
            ->getJson('/api/v1/production/queue?sort=priority&direction=desc')
            ->assertOk();

        $this->assertSame(
            [3, 3, 2, 1],
            collect($byPriority->json('data'))->pluck('priority')->all()
        );

        $ascending = collect($this->actingAs($actor)
            ->getJson('/api/v1/production/queue?sort=deadline&direction=asc')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertSame([$highSooner->id, $mid->id, $low->id, $highNull->id], $ascending);

        $descending = collect($this->actingAs($actor)
            ->getJson('/api/v1/production/queue?sort=deadline&direction=desc')
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertSame([$low->id, $mid->id, $highSooner->id, $highNull->id], $descending);

        $this->actingAs($actor)
            ->getJson('/api/v1/production/queue?sort=priority&direction=asc')
            ->assertOk();
    }

    public function test_production_queue_resource_includes_priority(): void
    {
        $branch = $this->branch('Priority Resource Branch');
        $actor = $this->user('production', $branch);

        $this->order($this->invoice($branch, 'INV-RESOURCE'), 3);

        $this->actingAs($actor)
            ->getJson('/api/v1/production/queue')
            ->assertOk()
            ->assertJsonPath('data.0.priority', 3);
    }

    public function test_invoice_priority_sort_falls_back_to_the_invoice_priority_column(): void
    {
        $noOrders = $this->invoice($this->branchOne, 'INV-PRIORITY-SORT-NO-ORDERS', null, '2026-03-01');
        $noOrders->update(['priority' => 3]);

        $bumped = $this->invoice($this->branchOne, 'INV-PRIORITY-SORT-BUMPED', null, '2026-03-02');
        $this->order($bumped, 3);

        // Order priority wins over the invoice column once the invoice has orders.
        $ignoredColumn = $this->invoice($this->branchOne, 'INV-PRIORITY-SORT-IGNORED-COLUMN', null, '2026-03-03');
        $ignoredColumn->update(['priority' => 3]);
        $this->order($ignoredColumn, 2);

        $low = $this->invoice($this->branchOne, 'INV-PRIORITY-SORT-LOW', null, '2026-03-04');
        $this->order($low, 1);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?search=INV-PRIORITY-SORT-&sort=priority&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.*.invoice_number', [
                'INV-PRIORITY-SORT-BUMPED',
                'INV-PRIORITY-SORT-NO-ORDERS',
                'INV-PRIORITY-SORT-IGNORED-COLUMN',
                'INV-PRIORITY-SORT-LOW',
            ]);
    }

    private function invoice(Branch $branch, string $number, ?string $deadline = null, ?string $createdDate = null): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
            'created_date' => $createdDate ?? now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => 2,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 100000,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => $deadline,
            'pickup_status' => 0,
            'source' => 0,
        ]);
    }

    private function order(Invoice $invoice, int $priority = 1): Order
    {
        return Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'priority-'.Str::lower(Str::random(6)).'.pdf',
            'notes' => 'Priority job',
            'area' => 1,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 50000,
            'cost' => 30000,
            'profit' => 20000,
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => false,
            'design_status' => 2,
            'priority' => $priority,
        ]);
    }
}
