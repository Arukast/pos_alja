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
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class DesignStatusApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const DESIGN_MESSAGE = 'Desain belum disetujui customer.';

    private const NO_DESIGN_MESSAGE = 'Pesanan ini tidak memerlukan desain.';

    private const NOTE_MESSAGE = 'Catatan wajib diisi untuk mengubah status desain ke belakang.';

    private const UNCLAIMED_MESSAGE = 'Desain belum diambil. Ambil desain terlebih dahulu.';

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $designer;

    private User $cashier;

    private User $production;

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

        $this->customer = Customer::create([
            'name' => 'Design Customer',
            'type' => 'Reguler',
        ]);
    }

    public function test_designer_moves_one_step_forward_and_back_from_approved_with_a_note(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order(0);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 1])
            ->assertOk()
            ->assertJsonPath('order.design_status', 1);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'design_status' => 1,
            'design_approved_at' => null,
        ]);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
            ->assertOk();

        $this->assertNotNull($order->fresh()->design_approved_at);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", [
                'status' => 1,
                'note' => 'Revisi desain customer',
            ])
            ->assertOk()
            ->assertJsonPath('order.design_status', 1);

        $this->assertNull($order->fresh()->design_approved_at);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_designer_cannot_reverse_the_first_step_or_skip_a_step(): void
    {
        $reverse = $this->order(1, true, null, $this->designer);
        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$reverse->id}/design-status", ['status' => 0])
            ->assertStatus(422);
        $this->assertSame(1, (int) $reverse->fresh()->design_status);

        $skip = $this->order(0, true, null, $this->designer);
        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$skip->id}/design-status", ['status' => 2])
            ->assertStatus(422);
        $this->assertSame(0, (int) $skip->fresh()->design_status);
    }

    public function test_designer_cannot_advance_an_unclaimed_in_progress_order(): void
    {
        $order = $this->order(1);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
            ->assertStatus(409)
            ->assertJsonPath('message', self::UNCLAIMED_MESSAGE);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => null,
            'design_status' => 1,
            'design_approved_at' => null,
        ]);
    }

    public function test_designer_cannot_revise_an_unclaimed_approved_order(): void
    {
        $order = $this->order(2);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", [
                'status' => 1,
                'note' => 'Revisi desain customer',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', self::UNCLAIMED_MESSAGE);

        $fresh = $order->fresh();
        $this->assertNull($fresh->designer_id);
        $this->assertSame(2, (int) $fresh->design_status);
        $this->assertNotNull($fresh->design_approved_at);
    }

    public function test_designer_cannot_skip_to_approved_on_an_unclaimed_order(): void
    {
        $order = $this->order(0);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
            ->assertStatus(409)
            ->assertJsonPath('message', self::UNCLAIMED_MESSAGE);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => null,
            'design_status' => 0,
            'design_approved_at' => null,
        ]);
    }

    public function test_designer_starting_via_design_status_claims_the_order_implicitly(): void
    {
        $order = $this->order(0);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 1])
            ->assertOk()
            ->assertJsonPath('order.designer_id', $this->designer->id);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);

        $log = ActivityLog::query()
            ->where('action', 'DESIGN_STATUS')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->firstOrFail();

        $this->assertNull($log->payload['before']['designer_id']);
        $this->assertSame($this->designer->id, $log->payload['after']['designer_id']);
    }

    public function test_owner_and_manager_move_any_direction_and_owner_crosses_branches(): void
    {
        $order = $this->order(0);

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
            ->assertOk();
        $this->assertNotNull($order->fresh()->design_approved_at);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", [
                'status' => 0,
                'note' => 'Dibatalkan customer',
            ])
            ->assertOk();
        $this->assertNull($order->fresh()->design_approved_at);

        $otherBranchOrder = $this->order(0, true, $this->branchTwo);
        $this->actingAs($this->owner)
            ->patchJson("/api/v1/orders/{$otherBranchOrder->id}/design-status", ['status' => 1])
            ->assertOk();
    }

    public function test_cross_branch_wrong_roles_guests_and_unassigned_designers_are_denied(): void
    {
        $order = $this->order(0);

        $this->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
            ->assertUnauthorized();

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 1])
            ->assertOk();

        foreach ([$this->cashier, $this->production] as $user) {
            $this->actingAs($user)
                ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
                ->assertForbidden();
        }

        foreach ([
            $this->user('manager', $this->branchTwo),
            $this->user('designer', $this->branchTwo),
        ] as $user) {
            $this->actingAs($user)
                ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
                ->assertForbidden();
        }

        $unassignedDesigner = $this->user('designer', null);
        $this->actingAs($unassignedDesigner)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
            ->assertForbidden();
    }

    public function test_validation_rejects_invalid_status_short_note_missing_backward_note_and_no_design_order(): void
    {
        $order = $this->order(0);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 3])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", [
                'status' => 1,
                'note' => 'ab',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('note');

        $approved = $this->order(2);
        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$approved->id}/design-status", ['status' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.note.0', self::NOTE_MESSAGE);

        $noDesign = $this->order(0, false);
        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$noDesign->id}/design-status", ['status' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.design_status.0', self::NO_DESIGN_MESSAGE);
    }

    public function test_design_status_change_writes_audit_and_never_writes_order_status_log(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order(0);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", [
                'status' => 1,
                'note' => 'Revisi desain',
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'DESIGN_STATUS')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->firstOrFail();

        $this->assertSame($this->designer->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(0, $log->payload['before']['design_status']);
        $this->assertSame(1, $log->payload['after']['design_status']);
        $this->assertNull($log->payload['before']['designer_id']);
        $this->assertSame($this->designer->id, $log->payload['after']['designer_id']);
        $this->assertSame('Revisi desain', $log->payload['note']);

        $this->assertDatabaseCount('order_status_logs', 0);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->branchOne->id
        );
    }

    public function test_start_production_requires_an_approved_design(): void
    {
        foreach ([0, 1] as $designStatus) {
            $blocked = $this->order($designStatus);

            $this->actingAs($this->production)
                ->postJson("/api/v1/orders/{$blocked->id}/start")
                ->assertStatus(422)
                ->assertJsonPath('errors.design_status.0', self::DESIGN_MESSAGE);

            $this->assertDatabaseHas('orders', ['id' => $blocked->id, 'status' => 0]);
        }

        $approved = $this->order(2);
        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$approved->id}/start")
            ->assertOk()
            ->assertJsonPath('order.status', 1);

        $noDesign = $this->order(0, false);
        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$noDesign->id}/start")
            ->assertOk()
            ->assertJsonPath('order.status', 1);
    }

    public function test_file_ready_orders_reject_design_status_writes_and_can_start_production(): void
    {
        $fileReady = $this->order(2, false);
        $fileReady->update(['design_mode' => 'file_ready']);

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$fileReady->id}/design-status", ['status' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.design_status.0', self::NO_DESIGN_MESSAGE);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$fileReady->id}/start")
            ->assertOk()
            ->assertJsonPath('order.status', 1);
    }

    public function test_design_status_write_is_rejected_on_completed_cancelled_or_failed_orders(): void
    {
        foreach ([2, 3, 4] as $orderStatus) {
            $order = $this->order(0);
            $order->update(['status' => $orderStatus]);

            $this->actingAs($this->manager)
                ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
                ->assertStatus(422)
                ->assertJsonValidationErrors('status');
        }

        $cancelled = $this->order(0);
        $cancelled->invoice->update(['status' => 3]);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/orders/{$cancelled->id}/design-status", ['status' => 2])
            ->assertStatus(422)
            ->assertJsonValidationErrors('invoice');
    }

    private function order(
        int $designStatus,
        bool $requiresDesign = true,
        ?Branch $branch = null,
        ?User $claimant = null,
    ): Order {
        $branch = $branch ?? $this->branchOne;

        $invoice = Invoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => 2,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 50000,
            'grand_total' => 50000,
            'total_cost' => 0,
            'total_profit' => 50000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ]);

        return Order::create([
            'invoice_id' => $invoice->id,
            'product_id' => null,
            'material_id' => null,
            'file_name' => 'design-'.$designStatus.'.pdf',
            'notes' => 'Design job',
            'area' => 1,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 50000,
            'cost' => 0,
            'profit' => 50000,
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => $requiresDesign,
            'designer_id' => $claimant?->id,
            'design_status' => $designStatus,
            'design_approved_at' => $designStatus === 2 ? now() : null,
            'priority' => 1,
        ]);
    }
}
