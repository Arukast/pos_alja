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
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class DeliveryInvoiceApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private const PICKUP_LOGISTICS_MESSAGE = 'Kurir dan nomor resi tidak dapat diisi untuk metode pengambilan.';

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $otherManager;

    private User $cashier;

    private User $otherCashier;

    private User $branchlessManager;

    private User $branchlessCashier;

    private User $designer;

    private User $production;

    private Customer $customer;

    private Product $product;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->otherManager = $this->user('manager', $this->branchTwo);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->otherCashier = $this->user('cashier', $this->branchTwo);
        $this->branchlessManager = $this->user('manager', null);
        $this->branchlessCashier = $this->user('cashier', null);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Delivery Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $this->product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Vinyl Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $category->id,
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->product->materials()->sync([$this->material->id]);
    }

    public function test_store_invoice_with_delivery_fee_includes_fee_in_totals_and_profit(): void
    {
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_address' => '  Jl. Merdeka 1  ',
                'delivery_courier' => ' JNE ',
                'delivery_tracking_number' => ' RESI-123 ',
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.delivery_method', 'delivery')
            ->assertJsonPath('invoice.delivery_fee', '15000.00')
            ->assertJsonPath('invoice.delivery_address', 'Jl. Merdeka 1')
            ->assertJsonPath('invoice.delivery_courier', 'JNE')
            ->assertJsonPath('invoice.delivery_tracking_number', 'RESI-123')
            ->assertJsonPath('invoice.grand_total', '315000.00')
            ->assertJsonPath('invoice.accounts_receivable', '315000.00');

        $invoice = Invoice::query()->findOrFail($response->json('invoice.id'));

        $this->assertSame('300000.00', Decimal::money($invoice->orders()->sum('subtotal')));
        $this->assertSame('240000.00', Decimal::money($invoice->total_cost));
        $this->assertSame('75000.00', Decimal::money($invoice->total_profit));

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.total_profit', '75000.00');
    }

    public function test_store_pickup_forces_zero_fee_and_clears_logistics_fields(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'pickup',
                'delivery_fee' => 15000,
                'delivery_address' => 'Jl. Diabaikan',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'TRK-IGNORED',
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.delivery_method', 'pickup')
            ->assertJsonPath('invoice.delivery_fee', '0.00')
            ->assertJsonPath('invoice.delivery_address', null)
            ->assertJsonPath('invoice.delivery_courier', null)
            ->assertJsonPath('invoice.delivery_tracking_number', null)
            ->assertJsonPath('invoice.grand_total', '300000.00');

        $invoice = Invoice::query()->sole();

        $this->assertSame('pickup', $invoice->delivery_method);
        $this->assertSame('0.00', Decimal::money($invoice->delivery_fee));
        $this->assertNull($invoice->delivery_address);
        $this->assertNull($invoice->delivery_courier);
        $this->assertNull($invoice->delivery_tracking_number);
    }

    public function test_store_delivery_validation_rejects_invalid_values(): void
    {
        $cases = [
            [['delivery_method' => 'cod'], 'delivery_method'],
            [['delivery_method' => 'delivery', 'delivery_fee' => -1], 'delivery_fee'],
            [['delivery_method' => 'delivery', 'delivery_fee' => 10000000000], 'delivery_fee'],
            [['delivery_address' => str_repeat('a', 501)], 'delivery_address'],
            [['delivery_courier' => str_repeat('a', 101)], 'delivery_courier'],
            [['delivery_tracking_number' => str_repeat('a', 101)], 'delivery_tracking_number'],
        ];

        foreach ($cases as [$overrides, $field]) {
            $this->actingAs($this->designer)
                ->postJson('/api/v1/invoices', $this->payload($overrides))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_store_discount_cap_excludes_delivery_fee_but_includes_priority_fee(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'discount' => 325000.01,
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
            ]))
            ->assertStatus(422)
            ->assertJsonPath('errors.discount.0', 'Diskon tidak boleh melebihi subtotal invoice.');

        $this->assertDatabaseCount('invoices', 0);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'discount' => 325000,
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.discount', '325000.00')
            ->assertJsonPath('invoice.priority_fee', '25000.00')
            ->assertJsonPath('invoice.delivery_fee', '15000.00')
            ->assertJsonPath('invoice.grand_total', '15000.00')
            ->assertJsonPath('invoice.accounts_receivable', '15000.00');

        $invoice = Invoice::query()->findOrFail($created->json('invoice.id'));

        $this->assertSame('-225000.00', Decimal::money($invoice->total_profit));
    }

    public function test_update_items_can_change_delivery_with_a_locked_line_while_locked_specs_stay_guarded(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update(['design_approved_at' => now()]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'delivery_method' => 'delivery',
                'delivery_fee' => 25000,
                'delivery_address' => 'Jl. Kirim 1',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'TRK-1',
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'delivery')
            ->assertJsonPath('invoice.delivery_fee', '25000.00')
            ->assertJsonPath('invoice.delivery_address', 'Jl. Kirim 1')
            ->assertJsonPath('invoice.delivery_courier', 'JNE')
            ->assertJsonPath('invoice.delivery_tracking_number', 'TRK-1')
            ->assertJsonPath('invoice.grand_total', '325000.00')
            ->assertJsonPath('invoice.accounts_receivable', '325000.00')
            ->assertJsonPath('invoice.orders.0.id', $orderId);

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('85000.00', Decimal::money($invoice->total_profit));
        $this->assertSame('240000.00', Decimal::money($invoice->total_cost));
        $this->assertNotNull(Order::query()->findOrFail($orderId)->design_approved_at);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'delivery_method' => 'delivery',
                'delivery_fee' => 30000,
                'delivery_address' => 'Jl. Lain',
                'items' => [$this->item(['id' => $orderId, 'quantity' => 3])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.');

        $fresh = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('25000.00', Decimal::money($fresh->delivery_fee));
        $this->assertSame('325000.00', Decimal::money($fresh->grand_total));
        $this->assertSame('Jl. Kirim 1', $fresh->delivery_address);
        $this->assertSame(2, (int) Order::query()->findOrFail($orderId)->quantity);
    }

    public function test_update_items_rejects_delivery_changes_on_paid_or_cancelled_invoices(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Invoice::query()->whereKey($invoiceId)->update(['status' => 2]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'delivery_method' => 'delivery',
                'delivery_fee' => 5000,
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Invoice lunas tidak dapat diubah.');

        Invoice::query()->whereKey($invoiceId)->update(['status' => 3]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'delivery_method' => 'delivery',
                'delivery_fee' => 5000,
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Invoice sudah dibatalkan.');

        $fresh = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('pickup', $fresh->delivery_method);
        $this->assertSame('0.00', Decimal::money($fresh->delivery_fee));
        $this->assertSame('300000.00', Decimal::money($fresh->grand_total));
    }

    public function test_update_items_rejects_delivery_amount_below_total_paid(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 150000,
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '450000.00');
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$invoiceId}/down-payments", [
                'amount' => 315000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'delivery_method' => 'delivery',
                'delivery_fee' => 0,
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'errors.items.0',
                'Total baru tidak boleh lebih kecil dari pembayaran yang sudah diterima.'
            );

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('delivery', $invoice->delivery_method);
        $this->assertSame('150000.00', Decimal::money($invoice->delivery_fee));
        $this->assertSame('450000.00', Decimal::money($invoice->grand_total));
        $this->assertSame(1, (int) $invoice->status);
    }

    public function test_update_items_preserves_delivery_and_discount_cap_excludes_delivery(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_address' => 'Jl. A',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'TRK-A',
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Invoice::query()->whereKey($invoiceId)->update(['discount' => 300000]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'delivery')
            ->assertJsonPath('invoice.delivery_fee', '15000.00')
            ->assertJsonPath('invoice.delivery_address', 'Jl. A')
            ->assertJsonPath('invoice.delivery_courier', 'JNE')
            ->assertJsonPath('invoice.delivery_tracking_number', 'TRK-A')
            ->assertJsonPath('invoice.discount', '300000.00')
            ->assertJsonPath('invoice.grand_total', '15000.00')
            ->assertJsonPath('invoice.accounts_receivable', '15000.00');

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('-225000.00', Decimal::money($invoice->total_profit));

        Invoice::query()->whereKey($invoiceId)->update(['discount' => 300000.01]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.discount.0', 'Diskon invoice melebihi subtotal item yang baru.');

        $this->assertSame('15000.00', Decimal::money($invoice->fresh()->delivery_fee));
    }

    public function test_update_items_switching_to_pickup_forces_zero_fee_and_clears_logistics(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_address' => 'Jl. Kirim',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'TRK-9',
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'delivery_method' => 'pickup',
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'pickup')
            ->assertJsonPath('invoice.delivery_fee', '0.00')
            ->assertJsonPath('invoice.delivery_address', null)
            ->assertJsonPath('invoice.delivery_courier', null)
            ->assertJsonPath('invoice.delivery_tracking_number', null)
            ->assertJsonPath('invoice.grand_total', '300000.00')
            ->assertJsonPath('invoice.accounts_receivable', '300000.00');

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('0.00', Decimal::money($invoice->delivery_fee));
        $this->assertNull($invoice->delivery_address);
        $this->assertNull($invoice->delivery_courier);
        $this->assertNull($invoice->delivery_tracking_number);
    }

    public function test_discount_cap_excludes_delivery_fee_and_preserves_delivery_in_totals(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_courier' => 'JNE',
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '340000.00');
        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/invoices/{$invoiceId}/discount", [
                'discount' => 325000.01,
                'reason' => 'Kesepakatan khusus',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.discount.0', 'Diskon tidak boleh melebihi subtotal pesanan.');

        $this->assertSame('0.00', Decimal::money(Invoice::query()->findOrFail($invoiceId)->discount));

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/invoices/{$invoiceId}/discount", [
                'discount' => 10000,
                'reason' => 'Kesepakatan khusus',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'delivery')
            ->assertJsonPath('invoice.delivery_fee', '15000.00')
            ->assertJsonPath('invoice.delivery_courier', 'JNE')
            ->assertJsonPath('invoice.discount', '10000.00')
            ->assertJsonPath('invoice.grand_total', '330000.00')
            ->assertJsonPath('invoice.accounts_receivable', '330000.00')
            ->assertJsonPath('invoice.total_profit', '90000.00');

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('15000.00', Decimal::money($invoice->delivery_fee));
        $this->assertSame('90000.00', Decimal::money($invoice->total_profit));
    }

    public function test_delivery_patch_authorization_matrix(): void
    {
        $branchOneInvoice = $this->invoiceRecord($this->branchOne, 'INV-AUTH-B1');
        $branchTwoInvoice = $this->invoiceRecord($this->branchTwo, 'INV-AUTH-B2');
        $payload = [
            'delivery_method' => 'delivery',
            'delivery_address' => 'Jl. Auth',
            'delivery_courier' => 'JNE',
            'delivery_tracking_number' => 'AUTH-1',
        ];

        $this->patchJson("/api/v1/invoices/{$branchOneInvoice->id}/delivery", $payload)
            ->assertUnauthorized();

        foreach ([$this->designer, $this->production, $this->branchlessManager, $this->branchlessCashier] as $user) {
            $this->actingAs($user)
                ->patchJson("/api/v1/invoices/{$branchOneInvoice->id}/delivery", $payload)
                ->assertForbidden();
        }

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$branchTwoInvoice->id}/delivery", $payload)
            ->assertForbidden();

        $this->actingAs($this->cashier)
            ->patchJson("/api/v1/invoices/{$branchTwoInvoice->id}/delivery", $payload)
            ->assertForbidden();

        $this->assertSame('pickup', $branchOneInvoice->fresh()->delivery_method);
        $this->assertSame('pickup', $branchTwoInvoice->fresh()->delivery_method);
        $this->assertNull($branchOneInvoice->fresh()->delivery_courier);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$branchOneInvoice->id}/delivery", $payload)
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'delivery');

        $this->actingAs($this->cashier)
            ->patchJson("/api/v1/invoices/{$branchOneInvoice->id}/delivery", [
                'delivery_address' => 'Jl. Kasir',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_address', 'Jl. Kasir');

        $this->actingAs($this->otherManager)
            ->patchJson("/api/v1/invoices/{$branchTwoInvoice->id}/delivery", $payload)
            ->assertOk();

        $otherBranchOneInvoice = $this->invoiceRecord($this->branchOne, 'INV-AUTH-B1-OWNER');

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/invoices/{$otherBranchOneInvoice->id}/delivery", $payload)
            ->assertOk();

        $this->actingAs($this->otherCashier)
            ->patchJson("/api/v1/invoices/{$branchTwoInvoice->id}/delivery", [
                'delivery_courier' => 'SiCepat',
            ])
            ->assertOk();
    }

    public function test_delivery_patch_validation_rejects_invalid_values(): void
    {
        $invoice = $this->invoiceRecord($this->branchOne, 'INV-DELIVERY-VALIDATION');

        $cases = [
            [['delivery_method' => 'cod'], 'delivery_method'],
            [['delivery_address' => str_repeat('a', 501)], 'delivery_address'],
            [['delivery_courier' => str_repeat('a', 101)], 'delivery_courier'],
            [['delivery_tracking_number' => str_repeat('a', 101)], 'delivery_tracking_number'],
        ];

        foreach ($cases as [$payload, $field]) {
            $this->actingAs($this->owner)
                ->patchJson("/api/v1/invoices/{$invoice->id}/delivery", $payload)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $fresh = $invoice->fresh();

        $this->assertSame('pickup', $fresh->delivery_method);
        $this->assertNull($fresh->delivery_address);
        $this->assertNull($fresh->delivery_courier);
        $this->assertNull($fresh->delivery_tracking_number);
    }

    public function test_delivery_patch_updates_logistics_without_touching_money(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_address' => 'Jl. Lama',
                'delivery_courier' => 'Lama Express',
                'delivery_tracking_number' => 'OLD-1',
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $before = Invoice::query()->findOrFail($invoiceId);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$invoiceId}/delivery", [
                'delivery_method' => 'delivery',
                'delivery_address' => '  Jl. Baru  ',
                'delivery_courier' => ' SiCepat ',
                'delivery_tracking_number' => ' SIC-1 ',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'delivery')
            ->assertJsonPath('invoice.delivery_address', 'Jl. Baru')
            ->assertJsonPath('invoice.delivery_courier', 'SiCepat')
            ->assertJsonPath('invoice.delivery_tracking_number', 'SIC-1')
            ->assertJsonPath('invoice.delivery_fee', '15000.00')
            ->assertJsonPath('invoice.grand_total', '315000.00')
            ->assertJsonPath('invoice.accounts_receivable', '315000.00')
            ->assertJsonPath('invoice.total_profit', '75000.00')
            ->assertJsonPath('invoice.refunds', []);

        $fresh = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame(Decimal::money($before->delivery_fee), Decimal::money($fresh->delivery_fee));
        $this->assertSame(Decimal::money($before->grand_total), Decimal::money($fresh->grand_total));
        $this->assertSame(Decimal::money($before->total_profit), Decimal::money($fresh->total_profit));
        $this->assertSame(
            Decimal::money($before->accounts_receivable),
            Decimal::money($fresh->accounts_receivable)
        );
        $this->assertSame((int) $before->status, (int) $fresh->status);

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$invoiceId}/delivery", [
                'delivery_tracking_number' => '',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'delivery')
            ->assertJsonPath('invoice.delivery_address', 'Jl. Baru')
            ->assertJsonPath('invoice.delivery_courier', 'SiCepat')
            ->assertJsonPath('invoice.delivery_tracking_number', null)
            ->assertJsonPath('invoice.delivery_fee', '15000.00')
            ->assertJsonPath('invoice.grand_total', '315000.00');

        $this->assertNull(Invoice::query()->findOrFail($invoiceId)->delivery_tracking_number);
    }

    public function test_delivery_patch_allows_paid_walk_in_switch_to_delivery_without_changing_money(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');

        Invoice::query()->whereKey($invoiceId)->update([
            'status' => 2,
            'accounts_receivable' => 0,
            'payment_date' => now()->toDateString(),
        ]);

        $this->actingAs($this->cashier)
            ->patchJson("/api/v1/invoices/{$invoiceId}/delivery", [
                'delivery_method' => 'delivery',
                'delivery_address' => 'Jl. Rumah Pelanggan',
                'delivery_courier' => 'GoSend',
                'delivery_tracking_number' => 'GS-9',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 2)
            ->assertJsonPath('invoice.delivery_method', 'delivery')
            ->assertJsonPath('invoice.delivery_address', 'Jl. Rumah Pelanggan')
            ->assertJsonPath('invoice.delivery_courier', 'GoSend')
            ->assertJsonPath('invoice.delivery_tracking_number', 'GS-9')
            ->assertJsonPath('invoice.delivery_fee', '0.00')
            ->assertJsonPath('invoice.grand_total', '300000.00')
            ->assertJsonPath('invoice.accounts_receivable', '0.00');

        $fresh = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame(2, (int) $fresh->status);
        $this->assertSame('0.00', Decimal::money($fresh->delivery_fee));
        $this->assertSame('300000.00', Decimal::money($fresh->grand_total));
        $this->assertSame('60000.00', Decimal::money($fresh->total_profit));
        $this->assertSame('0.00', Decimal::money($fresh->accounts_receivable));
    }

    public function test_delivery_patch_pickup_clears_stored_logistics_without_touching_money(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_address' => 'Jl. Lama',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'TRK-1',
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$invoiceId}/delivery", [
                'delivery_method' => 'pickup',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'pickup')
            ->assertJsonPath('invoice.delivery_address', null)
            ->assertJsonPath('invoice.delivery_courier', null)
            ->assertJsonPath('invoice.delivery_tracking_number', null)
            ->assertJsonPath('invoice.delivery_fee', '15000.00')
            ->assertJsonPath('invoice.grand_total', '315000.00');

        $fresh = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('pickup', $fresh->delivery_method);
        $this->assertNull($fresh->delivery_address);
        $this->assertNull($fresh->delivery_courier);
        $this->assertNull($fresh->delivery_tracking_number);
        $this->assertSame('15000.00', Decimal::money($fresh->delivery_fee));
        $this->assertSame('315000.00', Decimal::money($fresh->grand_total));
    }

    public function test_delivery_patch_pickup_rejects_explicit_non_empty_courier_or_tracking_and_preserves_fields(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_address' => 'Jl. Lama',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'TRK-1',
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$invoiceId}/delivery", [
                'delivery_method' => 'pickup',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'TRK-2',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.delivery_courier.0', self::PICKUP_LOGISTICS_MESSAGE)
            ->assertJsonPath('errors.delivery_tracking_number.0', self::PICKUP_LOGISTICS_MESSAGE);

        $untouched = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame('delivery', $untouched->delivery_method);
        $this->assertSame('Jl. Lama', $untouched->delivery_address);
        $this->assertSame('JNE', $untouched->delivery_courier);
        $this->assertSame('TRK-1', $untouched->delivery_tracking_number);
        $this->assertSame('15000.00', Decimal::money($untouched->delivery_fee));

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$invoiceId}/delivery", [
                'delivery_method' => 'pickup',
                'delivery_courier' => '',
                'delivery_tracking_number' => '',
            ])
            ->assertOk()
            ->assertJsonPath('invoice.delivery_method', 'pickup')
            ->assertJsonPath('invoice.delivery_address', null)
            ->assertJsonPath('invoice.delivery_courier', null)
            ->assertJsonPath('invoice.delivery_tracking_number', null)
            ->assertJsonPath('invoice.delivery_fee', '15000.00')
            ->assertJsonPath('invoice.grand_total', '315000.00');

        $pickupInvoice = $this->invoiceRecord($this->branchOne, 'INV-PICKUP-GUARD');

        foreach ([
            [['delivery_courier' => 'JNE'], 'delivery_courier'],
            [['delivery_tracking_number' => 'TRK-2'], 'delivery_tracking_number'],
        ] as [$payload, $field]) {
            $this->actingAs($this->manager)
                ->patchJson("/api/v1/invoices/{$pickupInvoice->id}/delivery", $payload)
                ->assertStatus(422)
                ->assertJsonPath("errors.{$field}.0", self::PICKUP_LOGISTICS_MESSAGE);
        }

        $fresh = $pickupInvoice->fresh();

        $this->assertSame('pickup', $fresh->delivery_method);
        $this->assertNull($fresh->delivery_courier);
        $this->assertNull($fresh->delivery_tracking_number);
    }

    public function test_delivery_patch_rejects_cancelled_invoice(): void
    {
        $invoice = $this->invoiceRecord($this->branchOne, 'INV-CANCELLED-DELIVERY', ['status' => 3]);

        $this->actingAs($this->owner)
            ->patchJson("/api/v1/invoices/{$invoice->id}/delivery", [
                'delivery_method' => 'delivery',
                'delivery_courier' => 'JNE',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.invoice.0', 'Invoice sudah dibatalkan.');

        $fresh = $invoice->fresh();

        $this->assertSame('pickup', $fresh->delivery_method);
        $this->assertNull($fresh->delivery_courier);
    }

    public function test_delivery_patch_writes_audit_and_broadcasts(): void
    {
        Event::fake([OrderUpdated::class]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->manager)
            ->patchJson("/api/v1/invoices/{$invoiceId}/delivery", [
                'delivery_method' => 'delivery',
                'delivery_address' => 'Jl. Audit',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'AUD-1',
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'INVOICE_DELIVERY')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoiceId)
            ->firstOrFail();

        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame($this->branchOne->id, $log->branch_id);
        $this->assertSame('pickup', $log->payload['before']['delivery_method']);
        $this->assertNull($log->payload['before']['delivery_address']);
        $this->assertNull($log->payload['before']['delivery_courier']);
        $this->assertNull($log->payload['before']['delivery_tracking_number']);
        $this->assertSame('delivery', $log->payload['after']['delivery_method']);
        $this->assertSame('Jl. Audit', $log->payload['after']['delivery_address']);
        $this->assertSame('JNE', $log->payload['after']['delivery_courier']);
        $this->assertSame('AUD-1', $log->payload['after']['delivery_tracking_number']);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event) => $event->branchId === $this->branchOne->id
        );
    }

    public function test_invoice_resource_exposes_delivery_fields_for_non_production_roles_and_receipt(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_address' => 'Jl. Tampil',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'SHOW-1',
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');

        foreach ([$this->owner, $this->manager, $this->designer, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$invoiceId}")
                ->assertOk()
                ->assertJsonPath('invoice.delivery_method', 'delivery')
                ->assertJsonPath('invoice.delivery_fee', '15000.00')
                ->assertJsonPath('invoice.delivery_address', 'Jl. Tampil')
                ->assertJsonPath('invoice.delivery_courier', 'JNE')
                ->assertJsonPath('invoice.delivery_tracking_number', 'SHOW-1');
        }

        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.delivery_method', 'delivery')
                ->assertJsonPath('invoice.delivery_fee', '15000.00')
                ->assertJsonPath('invoice.delivery_address', 'Jl. Tampil')
                ->assertJsonPath('invoice.delivery_courier', 'JNE')
                ->assertJsonPath('invoice.delivery_tracking_number', 'SHOW-1');
        }
    }

    public function test_production_resources_expose_delivery_method_only_without_money_or_logistics(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'delivery_method' => 'delivery',
                'delivery_fee' => 15000,
                'delivery_address' => 'Jl. Rahasia',
                'delivery_courier' => 'JNE',
                'delivery_tracking_number' => 'SECRET-1',
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');

        foreach ([
            "/api/v1/invoices/{$invoiceId}",
            "/api/v1/invoices/{$invoiceId}/ticket",
        ] as $url) {
            $response = $this->actingAs($this->production)
                ->getJson($url)
                ->assertOk()
                ->assertJsonPath('invoice.delivery_method', 'delivery')
                ->assertJsonMissingPath('invoice.delivery_fee')
                ->assertJsonMissingPath('invoice.delivery_address')
                ->assertJsonMissingPath('invoice.delivery_courier')
                ->assertJsonMissingPath('invoice.delivery_tracking_number');

            $this->assertNoProductionLogisticsOrMoney($response->json('invoice'));
        }

        $list = $this->actingAs($this->production)
            ->getJson('/api/v1/invoices')
            ->assertOk();

        $row = collect($list->json('data'))->firstWhere('id', $invoiceId);

        $this->assertIsArray($row);
        $this->assertSame('delivery', $row['delivery_method']);
        $this->assertArrayNotHasKey('delivery_fee', $row);
        $this->assertArrayNotHasKey('delivery_address', $row);
        $this->assertArrayNotHasKey('delivery_courier', $row);
        $this->assertArrayNotHasKey('delivery_tracking_number', $row);
        $this->assertNoProductionLogisticsOrMoney($row);
    }

    private function assertNoProductionLogisticsOrMoney(mixed $payload): void
    {
        if (! is_array($payload)) {
            return;
        }

        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, [
                    'delivery_fee',
                    'delivery_address',
                    'delivery_courier',
                    'delivery_tracking_number',
                    'unit_price',
                    'subtotal',
                    'cost',
                    'profit',
                    'total_cost',
                    'total_profit',
                    'grand_total',
                ]);
                $this->assertDoesNotMatchRegularExpression(
                    '/price|cost|profit|discount|receivable|payment|total|subtotal|dp_amount|grand_total|delivery_fee/i',
                    $key
                );
            }

            if (is_array($value)) {
                $this->assertNoProductionLogisticsOrMoney($value);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoiceRecord(Branch $branch, string $number, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'invoice_number' => $number,
            'branch_id' => $branch->id,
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
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'discount' => 0,
            'deadline' => '2026-12-20',
            'source' => 'Offline',
            'items' => [$this->item()],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(array $overrides = []): array
    {
        return array_merge([
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'file_name' => 'banner.pdf',
            'notes' => 'Delivery item',
            'quantity' => 2,
            'width' => 2,
            'length' => 3,
            'is_manual_price' => false,
        ], $overrides);
    }
}
