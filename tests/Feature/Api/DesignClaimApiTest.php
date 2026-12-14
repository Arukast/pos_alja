<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Modules\Sales\Actions\ReleaseDesign;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class DesignClaimApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const NO_DESIGN_MESSAGE = 'Pesanan ini tidak memerlukan desain.';

    private const CANCELLED_INVOICE_MESSAGE = 'Invoice pesanan ini sudah dibatalkan.';

    private const ORDER_STATUS_MESSAGE = 'Pesanan ini tidak dapat diambil pada status ini.';

    private const APPROVED_MESSAGE = 'Desain sudah disetujui dan tidak dapat diambil.';

    private const UNCLAIMED_RELEASE_MESSAGE = 'Pesanan ini belum diambil desainer.';

    private const UNCLAIMED_MESSAGE = 'Desain belum diambil. Ambil desain terlebih dahulu.';

    private const NOT_YOUR_CLAIM_MESSAGE = 'Desain ini bukan milik Anda.';

    private const PRODUCTION_STARTED_MESSAGE =
        'Pesanan yang sudah masuk produksi tidak dapat dilepas oleh desainer.';

    private const APPROVED_RELEASE_MESSAGE =
        'Desain yang sudah disetujui hanya dapat dilepas oleh pemilik atau manajer.';

    private const MONEY_KEYS = [
        'unit_price',
        'subtotal',
        'cost',
        'profit',
        'discount',
        'discount_amount',
        'dp_amount',
        'accounts_receivable',
        'grand_total',
        'total_cost',
        'total_profit',
    ];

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
            'name' => 'Design Claim Customer',
            'type' => 'Reguler',
        ]);
    }

    public function test_guest_cannot_claim_or_release_design(): void
    {
        $order = $this->order();

        $this->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertUnauthorized();

        $this->deleteJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertUnauthorized();
    }

    public function test_wrong_roles_get_403(): void
    {
        $order = $this->order();

        foreach ([$this->owner, $this->manager, $this->cashier, $this->production] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertForbidden();
        }

        foreach ([$this->cashier, $this->production] as $user) {
            $this->actingAs($user)
                ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertForbidden();
        }

        $this->assertNull($order->fresh()->designer_id);
        $this->assertSame(0, $this->logCount('DESIGN_CLAIM', $order));
        $this->assertSame(0, $this->logCount('DESIGN_RELEASE', $order));
    }

    public function test_cross_branch_designer_and_manager_are_denied(): void
    {
        $order = $this->order();

        foreach ([
            $this->user('designer', $this->branchTwo),
            $this->user('designer', null),
        ] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertForbidden();
        }

        foreach ([
            $this->user('manager', $this->branchTwo),
            $this->user('manager', null),
        ] as $user) {
            $this->actingAs($user)
                ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertForbidden();
        }

        $this->assertNull($order->fresh()->designer_id);
    }

    public function test_owner_and_manager_release_a_claim_at_status_1(): void
    {
        foreach ([$this->manager, $this->owner] as $actor) {
            $order = $this->order(['claimant' => $this->designer, 'design_status' => 1]);

            Event::fake([OrderUpdated::class]);

            $this->actingAs($actor)
                ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertOk()
                ->assertJsonPath('order.designer_id', null)
                ->assertJsonPath('order.design_status', 0)
                ->assertJsonPath('order.design_approved_at', null);

            $logs = $this->logs('DESIGN_RELEASE', $order);
            $this->assertCount(1, $logs);
            $log = $logs->first();
            $this->assertSame($actor->id, $log->user_id);
            $this->assertSame($this->branchOne->id, $log->branch_id);
            $this->assertSame($this->designer->id, $log->payload['before']['designer_id']);
            $this->assertSame($this->designer->name, $log->payload['before']['designer_name']);
            $this->assertSame(1, $log->payload['before']['design_status']);
            $this->assertSame(['designer_id' => null, 'design_status' => 0], $log->payload['after']);

            $this->assertDatabaseHas('orders', [
                'id' => $order->id,
                'designer_id' => null,
                'design_status' => 0,
                'design_approved_at' => null,
            ]);

            // The action broadcasts with the invoice branch; BroadcastApiChange adds one per successful write.
            Event::assertDispatchedTimes(OrderUpdated::class, 2);
        }
    }

    public function test_designer_claims_a_pending_order_and_the_response_names_the_claimant(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order();

        $this->actingAs($this->designer)
            ->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertOk()
            ->assertJsonPath('order.designer_id', $this->designer->id)
            ->assertJsonPath('order.designer.name', $this->designer->name)
            ->assertJsonPath('order.design_status', 1)
            ->assertJsonPath('order.design_approved_at', null);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
            'design_approved_at' => null,
        ]);

        $log = $this->log('DESIGN_CLAIM', $order);
        $this->assertSame($this->designer->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame(['designer_id' => null, 'design_status' => 0], $log->payload['before']);
        $this->assertSame([
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ], $log->payload['after']);

        Event::assertDispatchedTimes(OrderUpdated::class, 2);
    }

    public function test_claim_is_idempotent_for_the_same_designer(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order();

        $this->actingAs($this->designer)
            ->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertOk()
            ->assertJsonPath('order.designer_id', $this->designer->id)
            ->assertJsonPath('order.design_status', 1);

        Event::fake([OrderUpdated::class]);

        $this->actingAs($this->designer)
            ->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertOk()
            ->assertJsonPath('order.designer_id', $this->designer->id)
            ->assertJsonPath('order.design_status', 1);

        $this->assertCount(1, $this->logs('DESIGN_CLAIM', $order));
        // Only BroadcastApiChange fires for the idempotent re-claim; the action itself stays silent.
        Event::assertDispatchedTimes(OrderUpdated::class, 1);
    }

    public function test_another_designer_cannot_claim_a_claimed_order(): void
    {
        $order = $this->order(['claimant' => $this->designer, 'design_status' => 1]);
        $otherDesigner = $this->user('designer', $this->branchOne);

        $this->actingAs($otherDesigner)
            ->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Desain sudah diambil oleh '.$this->designer->name.'.');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);
        $this->assertSame(0, $this->logCount('DESIGN_CLAIM', $order));
    }

    public function test_claim_rejects_no_design_completed_cancelled_and_cancelled_invoice(): void
    {
        $cases = [
            [$this->order(['requires_design' => false]), 'design_status', self::NO_DESIGN_MESSAGE],
            [$this->order(['invoice_status' => 3]), 'invoice', self::CANCELLED_INVOICE_MESSAGE],
            [$this->order(['status' => 2]), 'status', self::ORDER_STATUS_MESSAGE],
            [$this->order(['status' => 4]), 'status', self::ORDER_STATUS_MESSAGE],
        ];

        foreach ($cases as [$order, $field, $message]) {
            $this->actingAs($this->designer)
                ->postJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertStatus(422)
                ->assertJsonPath("errors.{$field}.0", $message);

            $this->assertDatabaseHas('orders', [
                'id' => $order->id,
                'designer_id' => null,
                'design_status' => 0,
            ]);
            $this->assertSame(0, $this->logCount('DESIGN_CLAIM', $order));
        }
    }

    public function test_claim_adopts_an_unclaimed_in_progress_order(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order(['design_status' => 1]);

        $this->actingAs($this->designer)
            ->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertOk()
            ->assertJsonPath('order.designer_id', $this->designer->id)
            ->assertJsonPath('order.design_status', 1)
            ->assertJsonPath('order.design_approved_at', null);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
            'design_approved_at' => null,
        ]);

        $log = $this->log('DESIGN_CLAIM', $order);
        $this->assertSame(['designer_id' => null, 'design_status' => 1], $log->payload['before']);
        $this->assertSame([
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ], $log->payload['after']);

        Event::assertDispatchedTimes(OrderUpdated::class, 2);
    }

    public function test_claim_rejects_an_approved_order(): void
    {
        $order = $this->order(['design_status' => 2]);

        $this->actingAs($this->designer)
            ->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertStatus(409)
            ->assertJsonPath('message', self::APPROVED_MESSAGE);

        $fresh = $order->fresh();
        $this->assertNull($fresh->designer_id);
        $this->assertSame(2, (int) $fresh->design_status);
        $this->assertNotNull($fresh->design_approved_at);
        $this->assertSame(0, $this->logCount('DESIGN_CLAIM', $order));
    }

    public function test_designer_start_via_design_status_claims_implicitly(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order();

        $this->actingAs($this->designer)
            ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 1])
            ->assertOk()
            ->assertJsonPath('order.designer_id', $this->designer->id)
            ->assertJsonPath('order.design_status', 1);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);

        $log = $this->log('DESIGN_STATUS', $order);
        $this->assertNull($log->payload['before']['designer_id']);
        $this->assertSame($this->designer->id, $log->payload['after']['designer_id']);

        Event::assertDispatchedTimes(OrderUpdated::class, 2);
    }

    public function test_locked_claim_blocks_other_designers_on_design_status(): void
    {
        $otherDesigner = $this->user('designer', $this->branchOne);
        $forward = $this->order(['claimant' => $this->designer, 'design_status' => 1]);

        $this->actingAs($otherDesigner)
            ->patchJson("/api/v1/orders/{$forward->id}/design-status", ['status' => 2])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Desain sudah diambil oleh '.$this->designer->name.'.');

        $this->assertDatabaseHas('orders', [
            'id' => $forward->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);

        $backward = $this->order(['claimant' => $this->designer, 'design_status' => 2]);

        $this->actingAs($otherDesigner)
            ->patchJson("/api/v1/orders/{$backward->id}/design-status", [
                'status' => 1,
                'note' => 'Revisi desain customer',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Desain sudah diambil oleh '.$this->designer->name.'.');

        $fresh = $backward->fresh();
        $this->assertSame($this->designer->id, $fresh->designer_id);
        $this->assertSame(2, (int) $fresh->design_status);
        $this->assertNotNull($fresh->design_approved_at);
    }

    public function test_owner_and_manager_override_a_claimed_order_without_transferring_it(): void
    {
        foreach ([$this->owner, $this->manager] as $actor) {
            $order = $this->order(['claimant' => $this->designer, 'design_status' => 1]);

            $this->actingAs($actor)
                ->patchJson("/api/v1/orders/{$order->id}/design-status", ['status' => 2])
                ->assertOk()
                ->assertJsonPath('order.designer_id', $this->designer->id);

            $this->actingAs($actor)
                ->patchJson("/api/v1/orders/{$order->id}/design-status", [
                    'status' => 1,
                    'note' => 'Revisi desain customer',
                ])
                ->assertOk()
                ->assertJsonPath('order.designer_id', $this->designer->id);

            $this->assertSame($this->designer->id, $order->fresh()->designer_id);
        }
    }

    public function test_release_of_an_approved_order_resets_it_to_pending(): void
    {
        foreach ([$this->manager, $this->owner] as $actor) {
            Event::fake([OrderUpdated::class]);

            $order = $this->order(['claimant' => $this->designer, 'design_status' => 2]);

            $this->actingAs($actor)
                ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertOk()
                ->assertJsonPath('order.designer_id', null)
                ->assertJsonPath('order.design_status', 0)
                ->assertJsonPath('order.design_approved_at', null);

            $fresh = $order->fresh();
            $this->assertNull($fresh->designer_id);
            $this->assertSame(0, (int) $fresh->design_status);
            $this->assertNull($fresh->design_approved_at);

            $log = $this->log('DESIGN_RELEASE', $order);
            $this->assertSame($actor->id, $log->user_id);
            $this->assertSame($this->designer->id, $log->payload['before']['designer_id']);
            $this->assertSame($this->designer->name, $log->payload['before']['designer_name']);
            $this->assertSame(2, $log->payload['before']['design_status']);
            $this->assertSame(['designer_id' => null, 'design_status' => 0], $log->payload['after']);

            Event::assertDispatchedTimes(OrderUpdated::class, 2);
        }
    }

    public function test_designer_can_release_own_claim_at_design_status_one(): void
    {
        Event::fake([OrderUpdated::class]);

        $order = $this->order(['claimant' => $this->designer, 'design_status' => 1]);

        $this->actingAs($this->designer)
            ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertOk()
            ->assertJsonPath('order.designer_id', null)
            ->assertJsonPath('order.design_status', 0)
            ->assertJsonPath('order.design_approved_at', null);

        $fresh = $order->fresh();
        $this->assertNull($fresh->designer_id);
        $this->assertSame(0, (int) $fresh->design_status);
        $this->assertNull($fresh->design_approved_at);

        $log = $this->log('DESIGN_RELEASE', $order);
        $this->assertSame($this->designer->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame($this->designer->id, $log->payload['before']['designer_id']);
        $this->assertSame(['designer_id' => null, 'design_status' => 0], $log->payload['after']);

        Event::assertDispatchedTimes(OrderUpdated::class, 2);
    }

    public function test_designer_cannot_release_another_designers_claim(): void
    {
        $order = $this->order(['claimant' => $this->designer, 'design_status' => 1]);
        $otherDesigner = $this->user('designer', $this->branchOne);

        $this->actingAs($otherDesigner)
            ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertForbidden();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);
        $this->assertSame(0, $this->logCount('DESIGN_RELEASE', $order));
    }

    public function test_release_action_rejects_a_designer_who_does_not_own_the_claim(): void
    {
        $order = $this->order(['claimant' => $this->designer, 'design_status' => 1]);
        $otherDesigner = $this->user('designer', $this->branchOne);

        try {
            app(ReleaseDesign::class)->execute($order, $otherDesigner);
            $this->fail('Expected the release action to reject a foreign claim.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
            $this->assertSame(self::NOT_YOUR_CLAIM_MESSAGE, $exception->getMessage());
        }

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);
        $this->assertSame(0, $this->logCount('DESIGN_RELEASE', $order));
    }

    public function test_designer_cannot_release_after_production_starts(): void
    {
        $order = $this->order([
            'claimant' => $this->designer,
            'design_status' => 1,
            'status' => 1,
        ]);

        $this->actingAs($this->designer)
            ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::PRODUCTION_STARTED_MESSAGE);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);
        $this->assertSame(0, $this->logCount('DESIGN_RELEASE', $order));
    }

    public function test_designer_cannot_release_an_approved_design(): void
    {
        $order = $this->order(['claimant' => $this->designer, 'design_status' => 2]);

        $this->actingAs($this->designer)
            ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', self::APPROVED_RELEASE_MESSAGE);

        $fresh = $order->fresh();
        $this->assertSame($this->designer->id, $fresh->designer_id);
        $this->assertSame(2, (int) $fresh->design_status);
        $this->assertNotNull($fresh->design_approved_at);
        $this->assertSame(0, $this->logCount('DESIGN_RELEASE', $order));
    }

    public function test_release_rejects_an_unclaimed_order(): void
    {
        $order = $this->order(['design_status' => 1]);

        foreach ([$this->manager, $this->owner] as $actor) {
            $this->actingAs($actor)
                ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertStatus(422)
                ->assertJsonPath('errors.designer.0', self::UNCLAIMED_RELEASE_MESSAGE);
        }

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'designer_id' => null,
            'design_status' => 1,
        ]);
        $this->assertSame(0, $this->logCount('DESIGN_RELEASE', $order));
    }

    public function test_unclaimed_designer_moves_are_409_without_writing_state(): void
    {
        $cases = [
            [$this->order(['design_status' => 1]), 2, null],
            [$this->order(['design_status' => 2]), 1, 'Revisi desain customer'],
            [$this->order(), 2, null],
        ];

        foreach ($cases as [$order, $target, $note]) {
            $this->actingAs($this->designer)
                ->patchJson("/api/v1/orders/{$order->id}/design-status", [
                    'status' => $target,
                    'note' => $note,
                ])
                ->assertStatus(409)
                ->assertJsonPath('message', self::UNCLAIMED_MESSAGE);

            $fresh = $order->fresh();
            $this->assertNull($fresh->designer_id);
            $this->assertSame((int) $order->design_status, (int) $fresh->design_status);
            $this->assertSame(
                $order->design_approved_at?->toDateTimeString(),
                $fresh->design_approved_at?->toDateTimeString()
            );
            $this->assertSame(0, $this->logCount('DESIGN_STATUS', $order));
        }
    }

    public function test_conflict_message_does_not_fail_when_the_claimant_was_soft_deleted(): void
    {
        $order = $this->order();

        $this->actingAs($this->designer)
            ->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertOk();

        $this->designer->delete();

        $this->actingAs($this->user('designer', $this->branchOne))
            ->postJson("/api/v1/orders/{$order->id}/design-claim")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Desain sudah diambil oleh desainer lain.');
    }

    public function test_queue_exposes_claimant_and_submitter_and_stays_forbidden_for_other_roles(): void
    {
        $order = $this->order(['claimant' => $this->manager]);

        $rows = $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame([
            'id' => $this->manager->id,
            'name' => $this->manager->name,
        ], $rows[0]['designer']);
        $this->assertSame([
            'id' => $this->designer->id,
            'name' => $this->designer->name,
        ], $rows[0]['invoice_designer']);

        foreach (self::MONEY_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $rows[0]);
        }

        foreach ([$this->cashier, $this->production] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/design/queue')
                ->assertForbidden();
        }

        $this->assertSame($order->id, $rows[0]['id']);
    }

    public function test_invoice_item_edit_clears_the_claimant_only_on_a_changed_line(): void
    {
        $category = ProductCategory::create([
            'name' => 'Claim Banner Category',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);
        $product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Claim Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $category->id,
            'requires_design' => true,
        ]);
        $changedProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Changed Claim Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $category->id,
            'requires_design' => true,
        ]);
        $material = Material::create([
            'name' => 'Claim Vinyl Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);
        MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);
        $product->materials()->sync([$material->id]);
        $changedProduct->materials()->sync([$material->id]);

        $item = [
            'product_id' => $product->id,
            'material_id' => $material->id,
            'file_name' => 'claim.pdf',
            'notes' => 'Claim item',
            'quantity' => 1,
            'width' => 1,
            'length' => 1,
            'is_manual_price' => false,
        ];

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $this->customer->id,
                'discount' => 0,
                'deadline' => now()->addDay()->toDateString(),
                'source' => 'Offline',
                'items' => [$item],
            ])
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [['id' => $orderId] + $item],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.designer_id', $this->designer->id);

        $this->assertSame($this->designer->id, Order::query()->findOrFail($orderId)->designer_id);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [['id' => $orderId] + array_merge($item, ['product_id' => $changedProduct->id])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.designer_id', null);

        $this->assertNull(Order::query()->findOrFail($orderId)->designer_id);
    }

    public function test_production_invoice_and_ticket_stay_money_free_and_carry_product_name(): void
    {
        $product = Product::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Claim Production Banner',
        ]);
        $order = $this->order([
            'product_id' => $product->id,
            'claimant' => $this->designer,
            'design_status' => 1,
        ]);

        foreach ([
            "/api/v1/invoices/{$order->invoice_id}",
            "/api/v1/invoices/{$order->invoice_id}/ticket",
        ] as $path) {
            $response = $this->actingAs($this->production)
                ->getJson($path)
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.product', 'Claim Production Banner')
                ->assertJsonMissingPath('invoice.orders.0.designer')
                ->assertJsonMissingPath('invoice.orders.0.designer_id')
                ->assertJsonMissingPath('invoice.grand_total')
                ->assertJsonMissingPath('invoice.total_cost')
                ->assertJsonMissingPath('invoice.total_profit')
                ->assertJsonMissingPath('invoice.discount')
                ->assertJsonMissingPath('invoice.dp_amount')
                ->assertJsonMissingPath('invoice.accounts_receivable')
                ->assertJsonMissingPath('invoice.payments')
                ->assertJsonMissingPath('invoice.orders.0.unit_price')
                ->assertJsonMissingPath('invoice.orders.0.subtotal')
                ->assertJsonMissingPath('invoice.orders.0.cost')
                ->assertJsonMissingPath('invoice.orders.0.profit');

            foreach (self::MONEY_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $response->json('invoice'));
                $this->assertArrayNotHasKey($key, $response->json('invoice.orders.0'));
            }
        }
    }

    public function test_release_is_rejected_on_completed_or_cancelled_orders(): void
    {
        foreach ([2, 4] as $orderStatus) {
            $order = $this->order([
                'claimant' => $this->designer,
                'design_status' => 1,
                'status' => $orderStatus,
            ]);

            $this->actingAs($this->manager)
                ->deleteJson("/api/v1/orders/{$order->id}/design-claim")
                ->assertStatus(422)
                ->assertJsonValidationErrors('status');
        }

        $cancelled = $this->order([
            'claimant' => $this->designer,
            'design_status' => 1,
            'invoice_status' => 3,
        ]);

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/orders/{$cancelled->id}/design-claim")
            ->assertStatus(422)
            ->assertJsonValidationErrors('invoice');
    }

    private function logs(string $action, Order $order): Collection
    {
        return ActivityLog::query()
            ->where('action', $action)
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->get();
    }

    private function logCount(string $action, Order $order): int
    {
        return ActivityLog::query()
            ->where('action', $action)
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->count();
    }

    private function log(string $action, Order $order): ActivityLog
    {
        return ActivityLog::query()
            ->where('action', $action)
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = []): Order
    {
        /** @var Branch $branch */
        $branch = $overrides['branch'] ?? $this->branchOne;
        /** @var int $designStatus */
        $designStatus = $overrides['design_status'] ?? 0;
        /** @var bool $requiresDesign */
        $requiresDesign = $overrides['requires_design'] ?? true;
        /** @var int $orderStatus */
        $orderStatus = $overrides['status'] ?? 0;
        /** @var int $invoiceStatus */
        $invoiceStatus = $overrides['invoice_status'] ?? 2;
        /** @var User|null $claimant */
        $claimant = $overrides['claimant'] ?? null;
        /** @var string|null $productId */
        $productId = $overrides['product_id'] ?? null;

        $invoice = Invoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => $invoiceStatus,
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
            'product_id' => $productId,
            'material_id' => null,
            'file_name' => 'design-claim.pdf',
            'notes' => 'Design job',
            'area' => 1,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 50000,
            'cost' => 0,
            'profit' => 50000,
            'ordered_at' => now()->toDateString(),
            'status' => $orderStatus,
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
