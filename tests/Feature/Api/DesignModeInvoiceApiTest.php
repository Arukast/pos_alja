<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class DesignModeInvoiceApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $designer;

    private User $owner;

    private User $cashier;

    private User $production;

    private Customer $customer;

    private Material $material;

    private Product $designProduct;

    private Product $noDesignProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->designer = $this->user('designer', $this->branchOne);
        $this->owner = $this->user('owner', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Design Mode Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create(['name' => 'Design Mode Category']);

        $this->material = Material::create([
            'name' => 'Design Paper',
            'product_category_id' => $category->id,
            'type' => 'sheet',
            'unit' => 'pcs',
            'price' => 2000,
            'cost' => 1000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 1000,
            'min_stock' => 1,
        ]);

        $this->designProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Design Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_design' => true,
        ]);
        $this->designProduct->materials()->sync([$this->material->id]);

        $this->noDesignProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Ready Sticker',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_design' => false,
        ]);
        $this->noDesignProduct->materials()->sync([$this->material->id]);
    }

    public function test_requires_design_product_defaults_to_design_service(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.design_mode', 'design_service')
            ->assertJsonPath('invoice.orders.0.design_fee', '0.00')
            ->assertJsonPath('invoice.orders.0.requires_design', true)
            ->assertJsonPath('invoice.orders.0.design_status', 0)
            ->assertJsonPath('invoice.orders.0.subtotal', '6000.00')
            ->assertJsonPath('invoice.grand_total', '6000.00');

        $this->assertDatabaseHas('orders', [
            'product_id' => $this->designProduct->id,
            'design_mode' => 'design_service',
            'design_fee' => '0.00',
            'requires_design' => true,
            'design_status' => 0,
        ]);
    }

    public function test_file_ready_is_excluded_from_the_design_queue_and_can_start_production(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'design_mode' => 'file_ready',
                    'design_fee' => 5000,
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.design_mode', 'file_ready')
            // A file-ready line never charges the fee.
            ->assertJsonPath('invoice.orders.0.design_fee', '0.00')
            ->assertJsonPath('invoice.orders.0.requires_design', false)
            ->assertJsonPath('invoice.orders.0.design_status', 2)
            ->assertJsonPath('invoice.orders.0.subtotal', '6000.00')
            ->assertJsonPath('invoice.grand_total', '6000.00');

        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Invoice::query()->whereKey($created->json('invoice.id'))->update(['status' => 2]);

        $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$orderId}/start")
            ->assertOk()
            ->assertJsonPath('order.status', 1);
    }

    public function test_design_service_on_a_no_design_product_enters_the_queue(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $this->noDesignProduct->id,
                    'design_mode' => 'design_service',
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.design_mode', 'design_service')
            ->assertJsonPath('invoice.orders.0.requires_design', true)
            ->assertJsonPath('invoice.orders.0.design_status', 0);

        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->getJson('/api/v1/design/queue')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $orderId)
            ->assertJsonPath('data.0.design_mode', 'design_service')
            ->assertJsonPath('data.0.design_fee', '0.00');
    }

    public function test_design_fee_is_added_after_reseller_and_tier_discounts(): void
    {
        $this->branchOne->update(['settings' => ['reseller_discount_percent' => 10]]);
        $this->customer->update(['type' => 'Reseller']);
        ProductQuantityDiscount::create([
            'product_id' => $this->designProduct->id,
            'min_qty' => 1,
            'discount_percent' => 5,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_fee' => 5000])],
            ]))
            ->assertCreated()
            // 6000 gross -> 10% reseller -> 5% tier = 5130; fee is added after.
            ->assertJsonPath('invoice.orders.0.design_fee', '5000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '10130.00')
            ->assertJsonPath('invoice.orders.0.unit_price', '2700.00')
            ->assertJsonPath('invoice.orders.0.discount_amount', '870.00')
            ->assertJsonPath('invoice.grand_total', '10130.00');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices/'.$created->json('invoice.id'))
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.cost', '3000.00')
            ->assertJsonPath('invoice.orders.0.profit', '7130.00')
            ->assertJsonPath('invoice.orders.0.design_fee', '5000.00');
    }

    public function test_design_fee_appears_on_the_receipt_and_is_absent_from_production(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_fee' => 5000])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_fee', '5000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.design_fee', '5000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '6000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '11000.00');

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_mode', 'design_service')
            ->assertJsonMissingPath('invoice.orders.0.design_fee');

        foreach ([
            "/api/v1/invoices/{$invoiceId}",
            "/api/v1/invoices/{$invoiceId}/ticket",
        ] as $endpoint) {
            $this->actingAs($this->production)
                ->getJson($endpoint)
                ->assertOk()
                ->assertJsonMissingPath('invoice.orders.0.design_fee')
                ->assertJsonMissingPath('invoice.orders.0.unit_cost')
                ->assertJsonMissingPath('invoice.orders.0.unit_price')
                ->assertJsonMissingPath('invoice.orders.0.subtotal')
                ->assertJsonMissingPath('invoice.orders.0.cost')
                ->assertJsonMissingPath('invoice.orders.0.profit')
                ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown');
        }
    }

    public function test_invoice_edit_locks_an_approved_design_line(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['file_name' => 'approved.pdf'])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'design_status' => 2,
            'design_approved_at' => now(),
        ]);

        // The approved line is preserved verbatim while its signature is unchanged.
        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'file_name' => 'approved.pdf'])],
            ])
            ->assertOk();

        $unchanged = Order::query()->findOrFail($orderId);
        $this->assertSame('approved.pdf', $unchanged->file_name);
        $this->assertSame(2, (int) $unchanged->design_status);
        $this->assertNotNull($unchanged->design_approved_at);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'file_name' => 'other.pdf'])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.');

        $fresh = Order::query()->findOrFail($orderId);
        $this->assertSame('approved.pdf', $fresh->file_name);
        $this->assertSame(2, (int) $fresh->design_status);
        $this->assertNotNull($fresh->design_approved_at);
    }

    public function test_invoice_edit_locks_a_design_service_line_approved_without_timestamp(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['file_name' => 'approved.pdf'])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'requires_design' => true,
            'design_status' => 2,
            'design_approved_at' => null,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'file_name' => 'other.pdf'])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.');

        $unchanged = Order::query()->findOrFail($orderId);
        $this->assertSame('approved.pdf', $unchanged->file_name);
        $this->assertSame(2, (int) $unchanged->design_status);
        $this->assertNull($unchanged->design_approved_at);
    }

    public function test_omitted_design_fields_preserve_stored_values_on_an_unchanged_line(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_fee' => 4000])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_mode', 'design_service')
            ->assertJsonPath('invoice.orders.0.design_fee', '4000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '10000.00')
            ->assertJsonPath('invoice.grand_total', '10000.00')
            ->assertJsonPath('invoice.orders.0.designer_id', $this->designer->id);

        $unchanged = Order::query()->findOrFail($orderId);
        $this->assertSame(1, (int) $unchanged->design_status);
        $this->assertSame($this->designer->id, $unchanged->designer_id);
    }

    public function test_a_supplied_design_change_reprices_the_line_and_file_ready_clears_the_fee(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_fee' => 4000])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'designer_id' => $this->designer->id,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'design_fee' => 7000])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_fee', '7000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '13000.00');

        $repriced = Order::query()->findOrFail($orderId);
        $this->assertNull($repriced->designer_id);
        $this->assertSame(0, (int) $repriced->design_status);
        $this->assertNull($repriced->design_approved_at);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'design_mode' => 'file_ready'])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_mode', 'file_ready')
            ->assertJsonPath('invoice.orders.0.design_fee', '0.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '6000.00')
            ->assertJsonPath('invoice.orders.0.requires_design', false)
            ->assertJsonPath('invoice.orders.0.design_status', 2);
    }

    public function test_manual_price_line_adds_the_design_fee_after_the_manual_subtotal(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'is_manual_price' => true,
                    'unit_price' => 5000,
                    'cost' => 2000,
                    'design_fee' => 3000,
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.unit_price', '5000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '13000.00')
            ->assertJsonPath('invoice.orders.0.design_fee', '3000.00')
            ->assertJsonPath('invoice.grand_total', '13000.00');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices/'.$created->json('invoice.id'))
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.cost', '4000.00')
            ->assertJsonPath('invoice.orders.0.profit', '9000.00');
    }

    public function test_cross_branch_product_is_rejected_with_422(): void
    {
        $foreign = Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Foreign Design Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'price' => '1000.00',
            'cost' => '500.00',
        ]);
        $foreign->materials()->sync([$this->material->id]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['product_id' => $foreign->id])],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_design_mode_and_fee_are_validated(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_mode' => 'nope'])],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.design_mode');

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_fee' => -1])],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.design_fee');

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_fee' => 1000000000])],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.design_fee');
    }

    public function test_edit_updates_design_mode_and_fee_and_audit_records_them(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_fee' => 4000])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'design_fee' => 7000])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_fee', '7000.00');

        $this->assertDatabaseHas('orders', ['id' => $orderId, 'design_fee' => '7000.00']);

        // Separate the audit timestamps so "latest" is deterministic.
        $this->travel(1)->seconds();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'design_mode' => 'file_ready', 'design_fee' => 5000])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_mode', 'file_ready')
            ->assertJsonPath('invoice.orders.0.design_fee', '0.00')
            ->assertJsonPath('invoice.orders.0.design_status', 2);

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_id', $invoiceId)
            ->latest()
            ->firstOrFail();

        $this->assertSame('file_ready', $log->payload['after']['orders'][0]['design_mode']);
        $this->assertSame('0.00', $log->payload['after']['orders'][0]['design_fee']);
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'discount' => 0,
            'items' => [$this->item()],
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
    private function item(array $overrides = []): array
    {
        return array_merge([
            'product_id' => $this->designProduct->id,
            'material_id' => $this->material->id,
            'quantity' => 2,
            'is_manual_price' => false,
        ], $overrides);
    }
}
