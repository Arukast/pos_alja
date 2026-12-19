<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

/**
 * Pengujian fitur API manajemen pemesanan, penawaran, visibilitas uang, dan pengambilan invoice (PB-02).
 */
class InvoiceApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private User $otherCashier;

    private Customer $customer;

    private Invoice $invoiceOne;

    private Invoice $invoiceTwo;

    /**
     * Menyiapkan dua cabang, seluruh peran pengguna, pelanggan, invoice, pesanan, dan pembayaran awal.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);
        $this->otherCashier = $this->user('cashier', $this->branchTwo);

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $this->invoiceOne = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-B1-001',
            'status' => 1,
        ]);
        $this->invoiceTwo = $this->invoice($this->branchTwo, [
            'invoice_number' => 'INV-B2-001',
            'status' => 1,
        ]);

        $this->order($this->invoiceOne);
        $this->order($this->invoiceTwo);

        $this->payment($this->invoiceOne, $this->branchOne, $this->cashier);
        $this->payment($this->invoiceTwo, $this->branchTwo, $this->otherCashier);
    }

    /**
     * Memastikan tamu yang belum login ditolak dengan status 401 pada seluruh endpoint invoice dan penawaran.
     */
    public function test_guests_receive_401_for_invoice_and_quote_endpoints(): void
    {
        $this->getJson('/api/v1/invoices')->assertUnauthorized();
        $this->postJson('/api/v1/invoices', [])->assertUnauthorized();
        $this->getJson("/api/v1/invoices/{$this->invoiceOne->id}")->assertUnauthorized();
        $this->getJson("/api/v1/invoices/{$this->invoiceOne->id}/ticket")->assertUnauthorized();
        $this->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")->assertUnauthorized();
        $this->getJson('/api/v1/quotes/options')->assertUnauthorized();
        $this->postJson('/api/v1/quotes', [])->assertUnauthorized();
    }

    /**
     * Memastikan pencarian pelanggan mencocokkan nama dan nomor telepon untuk kasir dan desainer.
     */
    public function test_customer_search_matches_name_and_phone_for_cashier_and_designer(): void
    {
        foreach ([$this->cashier, $this->designer] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/customers?search=Jane')
                ->assertOk()
                ->assertJsonFragment(['id' => $this->customer->id]);

            $this->actingAs($user)
                ->getJson('/api/v1/customers?search=081234')
                ->assertOk()
                ->assertJsonFragment(['id' => $this->customer->id]);
        }
    }

    /**
     * Memastikan peran produksi dilarang mencari data pelanggan.
     */
    public function test_production_cannot_search_customers(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/customers?search=Jane')
            ->assertForbidden();
    }

    /**
     * Memastikan daftar invoice dibatasi pada cabang pengguna non-owner dan terbuka penuh untuk owner.
     */
    public function test_invoice_list_is_branch_scoped(): void
    {
        $cashierResponse = $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices')
            ->assertOk();

        $cashierIds = collect($cashierResponse->json('data'))->pluck('id')->all();

        $this->assertContains($this->invoiceOne->id, $cashierIds);
        $this->assertNotContains($this->invoiceTwo->id, $cashierIds);

        $ownerResponse = $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices')
            ->assertOk();

        $ownerIds = collect($ownerResponse->json('data'))->pluck('id')->all();

        $this->assertContains($this->invoiceOne->id, $ownerIds);
        $this->assertContains($this->invoiceTwo->id, $ownerIds);
    }

    /**
     * Memastikan daftar invoice memuat orders tanpa membocorkan field uang kepada produksi.
     */
    public function test_invoice_list_includes_orders_without_leaking_money_to_production(): void
    {
        $product = Product::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Banner Produksi',
        ]);
        $this->invoiceOne->orders()->first()->update(['product_id' => $product->id]);
        $product->delete();

        $designer = $this->actingAs($this->designer)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->invoiceOne->id)
            ->assertJsonPath('data.0.orders.0.file_name', 'banner.pdf')
            ->assertJsonPath('data.0.orders.0.is_manual_price', false);

        $this->assertSame('50000.00', $designer->json('data.0.orders.0.unit_price'));

        $this->actingAs($this->production)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonPath('data.0.orders.0.file_name', 'banner.pdf')
            ->assertJsonPath('data.0.orders.0.product', 'Banner Produksi')
            ->assertJsonMissingPath('data.0.orders.0.unit_price')
            ->assertJsonMissingPath('data.0.orders.0.subtotal')
            ->assertJsonMissingPath('data.0.orders.0.cost')
            ->assertJsonMissingPath('data.0.orders.0.profit')
            ->assertJsonMissingPath('data.0.grand_total');

        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.product', 'Banner Produksi');
    }

    /**
     * Memastikan owner dapat memfilter cabang, sedangkan pengguna cabang tidak dapat menembus cakupan cabangnya.
     */
    public function test_owner_can_filter_invoices_by_branch_while_non_owner_cannot_escape_branch(): void
    {
        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices?branch_id={$this->branchTwo->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->invoiceTwo->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?branch_id=all')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices?branch_id={$this->branchTwo->id}&sort=created_at&direction=desc")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->invoiceOne->id);
    }

    /**
     * Memastikan pengguna non-owner tanpa cabang ditolak dan tidak diperlakukan sebagai akses global.
     */
    public function test_non_owner_without_branch_is_denied_invoice_and_quote_access(): void
    {
        $homelessDesigner = $this->user('designer', null);

        $this->actingAs($homelessDesigner)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($homelessDesigner)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertForbidden();

        $this->actingAs($homelessDesigner)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/ticket")
            ->assertForbidden();

        $this->actingAs($homelessDesigner)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertForbidden();

        $this->actingAs($homelessDesigner)
            ->getJson('/api/v1/quotes/options')
            ->assertForbidden();

        $this->actingAs($homelessDesigner)
            ->postJson('/api/v1/quotes', [
                'product_id' => (string) Str::uuid(),
                'material_id' => (string) Str::uuid(),
                'quantity' => 1,
            ])
            ->assertForbidden();

        $this->actingAs($homelessDesigner)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $this->customer->id,
                'items' => [
                    [
                        'product_id' => (string) Str::uuid(),
                        'quantity' => 1,
                    ],
                ],
            ])
            ->assertForbidden();
    }

    /**
     * Memastikan daftar invoice bagi produksi menyembunyikan seluruh kolom finansial.
     */
    public function test_invoice_list_is_available_to_production_without_money(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonMissingPath('data.0.grand_total')
            ->assertJsonMissingPath('data.0.total_cost')
            ->assertJsonMissingPath('data.0.total_profit')
            ->assertJsonMissingPath('data.0.discount')
            ->assertJsonMissingPath('data.0.dp_amount')
            ->assertJsonMissingPath('data.0.accounts_receivable')
            ->assertJsonPath('data.0.id', $this->invoiceOne->id);
    }

    /**
     * Memastikan detail invoice memuat pelanggan, pesanan, pembayaran, serta menyembunyikan HPP dan profit bagi kasir.
     */
    public function test_invoice_detail_includes_customer_orders_and_payments(): void
    {
        $this->invoiceOne->orders()->first()->update(['designer_id' => $this->designer->id]);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertOk()
            ->assertJsonPath('invoice.id', $this->invoiceOne->id)
            ->assertJsonPath('invoice.customer.id', $this->customer->id)
            ->assertJsonPath('invoice.orders.0.file_name', 'banner.pdf')
            ->assertJsonPath('invoice.orders.0.designer_id', $this->designer->id)
            ->assertJsonPath('invoice.orders.0.designer.name', $this->designer->name)
            ->assertJsonPath('invoice.payments.0.amount', '50000.00')
            ->assertJsonPath('invoice.grand_total', '100000.00')
            ->assertJsonMissingPath('invoice.total_cost')
            ->assertJsonMissingPath('invoice.total_profit')
            ->assertJsonMissingPath('invoice.orders.0.unit_price')
            ->assertJsonMissingPath('invoice.orders.0.subtotal')
            ->assertJsonMissingPath('invoice.orders.0.quantity_discount_percent')
            ->assertJsonMissingPath('invoice.orders.0.discount_amount')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit');
    }

    /**
     * Memastikan desainer melihat harga jual tetapi tidak melihat biaya maupun profit.
     */
    public function test_designer_sees_sell_price_but_not_cost_or_profit(): void
    {
        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.unit_price', '50000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '100000.00')
            ->assertJsonPath('invoice.orders.0.quantity_discount_percent', '0.00')
            ->assertJsonPath('invoice.orders.0.discount_amount', '0.00')
            ->assertJsonPath('invoice.discount', '0.00')
            ->assertJsonPath('invoice.dp_amount', '50000.00')
            ->assertJsonPath('invoice.accounts_receivable', '50000.00')
            ->assertJsonPath('invoice.grand_total', '100000.00')
            ->assertJsonPath('invoice.payments.0.amount', '50000.00')
            ->assertJsonPath('invoice.payments.0.payment_method', 'Cash')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit')
            ->assertJsonMissingPath('invoice.total_cost')
            ->assertJsonMissingPath('invoice.total_profit');
    }

    /**
     * Memastikan owner dan manajer dapat melihat total biaya dan profit.
     */
    public function test_owner_and_manager_see_cost_and_profit(): void
    {
        foreach ([$this->owner, $this->manager] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
                ->assertOk()
                ->assertJsonPath('invoice.total_cost', '60000.00')
                ->assertJsonPath('invoice.total_profit', '40000.00')
                ->assertJsonPath('invoice.orders.0.cost', '60000.00')
                ->assertJsonPath('invoice.orders.0.profit', '40000.00');
        }
    }

    /**
     * Memastikan detail invoice menampilkan minimal DP efektif hanya untuk owner, manajer, dan kasir.
     */
    public function test_invoice_detail_exposes_effective_min_dp_to_non_production_roles_only(): void
    {
        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
                ->assertOk()
                ->assertJsonPath('invoice.effective_min_dp_percent', '70.00')
                ->assertJsonPath('invoice.min_dp_override_percent', null)
                ->assertJsonPath('invoice.min_dp_override_reason', null);
        }

        $this->invoiceOne->update([
            'min_dp_override_percent' => 0,
            'min_dp_override_reason' => 'Pelanggan langganan',
            'min_dp_override_by' => $this->manager->id,
        ]);

        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
                ->assertOk()
                ->assertJsonPath('invoice.effective_min_dp_percent', '0.00')
                ->assertJsonPath('invoice.min_dp_override_percent', '0.00')
                ->assertJsonPath('invoice.min_dp_override_reason', 'Pelanggan langganan');
        }

        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertOk()
            ->assertJsonMissingPath('invoice.effective_min_dp_percent')
            ->assertJsonMissingPath('invoice.min_dp_override_percent')
            ->assertJsonMissingPath('invoice.min_dp_override_reason');
    }

    /**
     * Memastikan detail invoice memuat label harga dan archetype untuk form edit desainer.
     */
    public function test_invoice_detail_includes_order_identity_snapshots(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $this->customer->id,
                'items' => [
                    [
                        'product_id' => $fixture['product']->id,
                        'material_id' => $fixture['material']->id,
                        'quantity' => 1,
                        'width' => 2,
                        'length' => 1,
                        'is_manual_price' => false,
                    ],
                ],
            ])
            ->assertCreated();

        $this->actingAs($this->designer)
            ->getJson('/api/v1/invoices/'.$created->json('invoice.id'))
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.product_id', $fixture['product']->id)
            ->assertJsonPath('invoice.orders.0.product', 'Spanduk Flexy')
            ->assertJsonPath('invoice.orders.0.material_id', $fixture['material']->id)
            ->assertJsonPath('invoice.orders.0.material', 'Flexy 340gr')
            ->assertJsonMissingPath('invoice.orders.0.pricing');
    }

    /**
     * Memastikan detail invoice tetap menampilkan nama bahan yang dihapus lunak dari snapshot pesanan.
     */
    public function test_invoice_detail_resolves_soft_deleted_material_from_the_order(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $this->customer->id,
                'items' => [
                    [
                        'product_id' => $fixture['product']->id,
                        'material_id' => $fixture['material']->id,
                        'quantity' => 1,
                        'width' => 2,
                        'length' => 1,
                        'is_manual_price' => false,
                    ],
                ],
            ])
            ->assertCreated();

        $fixture['material']->delete();

        $this->actingAs($this->designer)
            ->getJson('/api/v1/invoices/'.$created->json('invoice.id'))
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.material_id', $fixture['material']->id)
            ->assertJsonPath('invoice.orders.0.material', 'Flexy 340gr');
    }

    /**
     * Memastikan peran tidak dikenal ditolak saat membaca daftar dan detail invoice.
     */
    public function test_unknown_role_cannot_read_invoices(): void
    {
        $unknown = User::factory()->create([
            'role' => 'legacy_setting',
            'branch_id' => $this->branchOne->id,
        ]);

        $this->actingAs($unknown)->getJson('/api/v1/invoices')->assertForbidden();
        $this->actingAs($unknown)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertForbidden();
    }

    /**
     * Memastikan akses detail invoice lintas cabang ditolak.
     */
    public function test_cross_branch_invoice_detail_is_forbidden(): void
    {
        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceTwo->id}")
            ->assertForbidden();
    }

    /**
     * Memastikan akses tiket lintas cabang oleh produksi ditolak.
     */
    public function test_production_cross_branch_ticket_is_forbidden(): void
    {
        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceTwo->id}/ticket")
            ->assertForbidden();
    }

    /**
     * Memastikan detail invoice untuk produksi menghapus seluruh atribut uang dan pembayaran.
     */
    public function test_production_invoice_detail_redacts_every_money_field(): void
    {
        $product = Product::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Banner Produksi',
        ]);
        $this->invoiceOne->orders()->first()->update(['product_id' => $product->id]);

        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.file_name', 'banner.pdf')
            ->assertJsonPath('invoice.orders.0.product', 'Banner Produksi')
            ->assertJsonMissingPath('invoice.orders.0.designer')
            ->assertJsonMissingPath('invoice.orders.0.designer_id')
            ->assertJsonMissingPath('invoice.grand_total')
            ->assertJsonMissingPath('invoice.total_cost')
            ->assertJsonMissingPath('invoice.total_profit')
            ->assertJsonMissingPath('invoice.discount')
            ->assertJsonMissingPath('invoice.dp_amount')
            ->assertJsonMissingPath('invoice.accounts_receivable')
            ->assertJsonMissingPath('invoice.payments')
            ->assertJsonMissingPath('invoice.payments.0.cash_received')
            ->assertJsonMissingPath('invoice.payments.0.change_amount')
            ->assertJsonMissingPath('invoice.orders.0.unit_price')
            ->assertJsonMissingPath('invoice.orders.0.subtotal')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit')
            ->assertJsonMissingPath('invoice.orders.0.attribute_names')
            ->assertJsonMissingPath('invoice.orders.0.material')
            ->assertJsonMissingPath('invoice.orders.0.width')
            ->assertJsonMissingPath('invoice.orders.0.length')
            ->assertJsonMissingPath('invoice.orders.0.selected_attributes')
            ->assertJsonMissingPath('invoice.orders.0.attribute_quantities')
            ->assertJsonMissingPath('invoice.orders.0.operator');
    }

    /**
     * Memastikan produksi tidak diperbolehkan membuka nota pembayaran.
     */
    public function test_production_cannot_open_receipt(): void
    {
        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertForbidden();
    }

    /**
     * Memastikan nota pembayaran hanya dapat dibuka owner, manajer, dan kasir di cabang yang sama.
     */
    public function test_receipt_is_allowed_for_owner_manager_and_cashier_only(): void
    {
        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.id', $this->invoiceOne->id);
        }

        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertForbidden();

        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/ticket")
            ->assertOk();

        $this->actingAs($this->manager)
            ->getJson("/api/v1/invoices/{$this->invoiceTwo->id}/receipt")
            ->assertForbidden();
    }

    /**
     * Memastikan produksi dapat membuka tiket kerja tanpa satu pun field finansial.
     */
    public function test_production_ticket_is_allowed_and_has_no_money(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);
        $this->invoiceOne->orders()->first()->update([
            'product_id' => $fixture['product']->id,
            'material_id' => $fixture['material']->id,
            'width' => 3,
            'length' => 1,
            'selected_attributes' => [$fixture['finishing']->id],
            'attribute_quantities' => [$fixture['finishing']->id => 2],
            'operator_id' => $this->production->id,
        ]);

        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/ticket")
            ->assertOk()
            ->assertJsonPath('invoice.id', $this->invoiceOne->id)
            ->assertJsonPath('invoice.orders.0.product', 'Spanduk Flexy')
            ->assertJsonPath('invoice.orders.0.material', 'Flexy 340gr')
            ->assertJsonPath('invoice.orders.0.width', '3.00')
            ->assertJsonPath('invoice.orders.0.length', '1.00')
            ->assertJsonPath('invoice.orders.0.selected_attributes', [$fixture['finishing']->id])
            ->assertJsonPath('invoice.orders.0.attribute_names', ['Mata Ayam'])
            ->assertJsonPath('invoice.orders.0.attribute_quantities', [$fixture['finishing']->id => 2])
            ->assertJsonPath('invoice.orders.0.operator.id', $this->production->id)
            ->assertJsonPath('invoice.orders.0.operator.name', $this->production->name)
            ->assertJsonMissingPath('invoice.orders.0.designer')
            ->assertJsonMissingPath('invoice.orders.0.designer_id')
            ->assertJsonMissingPath('invoice.grand_total')
            ->assertJsonMissingPath('invoice.total_cost')
            ->assertJsonMissingPath('invoice.total_profit')
            ->assertJsonMissingPath('invoice.discount')
            ->assertJsonMissingPath('invoice.dp_amount')
            ->assertJsonMissingPath('invoice.accounts_receivable')
            ->assertJsonMissingPath('invoice.payments')
            ->assertJsonMissingPath('invoice.payments.0.cash_received')
            ->assertJsonMissingPath('invoice.payments.0.change_amount')
            ->assertJsonMissingPath('invoice.orders.0.unit_price')
            ->assertJsonMissingPath('invoice.orders.0.subtotal')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown');
    }

    /**
     * Memastikan pengayaan tiket hanya muncul di tiket, bebas uang, dan tanggal saja.
     */
    public function test_ticket_enrichment_is_ticket_only_money_free_and_date_only(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);
        $deletedAttribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Finishing Dihapus',
            'type' => 'finishing',
        ]);

        $unknownAttributeId = (string) Str::uuid();

        $this->invoiceOne->update(['deadline' => '2026-12-22']);
        $this->order($this->invoiceOne, 2);

        $firstOrder = Order::query()
            ->where('invoice_id', $this->invoiceOne->id)
            ->where('priority', 1)
            ->firstOrFail();
        $firstOrder->update([
            'material_id' => $fixture['material']->id,
            'width' => 3,
            'length' => 1,
            'deadline' => '2026-12-20',
            'selected_attributes' => [
                strtoupper($fixture['finishing']->id),
                $deletedAttribute->id,
                $unknownAttributeId,
                strtoupper($fixture['finishing']->id),
            ],
            'attribute_quantities' => [$fixture['finishing']->id => 2],
            'operator_id' => $this->production->id,
        ]);

        $secondOrder = Order::query()
            ->where('invoice_id', $this->invoiceOne->id)
            ->where('priority', 2)
            ->firstOrFail();
        $secondOrder->update([
            'selected_attributes' => [$fixture['display']->id, $deletedAttribute->id],
            'attribute_quantities' => [$fixture['display']->id => 1],
            'operator_id' => null,
        ]);

        $fixture['material']->delete();
        $deletedAttribute->delete();

        foreach ([$this->owner, $this->manager, $this->cashier, $this->designer, $this->production] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/ticket")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.material', 'Flexy 340gr')
                ->assertJsonPath('invoice.orders.0.operator.id', $this->production->id)
                ->assertJsonPath('invoice.orders.0.operator.name', $this->production->name)
                ->assertJsonPath('invoice.orders.1.operator', null);
        }

        $response = $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/ticket")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.width', '3.00')
            ->assertJsonPath('invoice.orders.0.length', '1.00')
            ->assertJsonPath('invoice.orders.0.selected_attributes', [
                strtoupper($fixture['finishing']->id),
                $deletedAttribute->id,
                $unknownAttributeId,
                strtoupper($fixture['finishing']->id),
            ])
            ->assertJsonPath('invoice.orders.0.attribute_names', [
                'Mata Ayam',
                'Finishing Dihapus',
            ])
            ->assertJsonPath('invoice.orders.0.attribute_quantities', [$fixture['finishing']->id => 2])
            ->assertJsonPath('invoice.orders.1.attribute_names', [
                'X-Banner',
                'Finishing Dihapus',
            ])
            ->assertJsonPath('invoice.orders.1.attribute_quantities', [$fixture['display']->id => 1])
            ->assertJsonPath('invoice.orders.1.material', null)
            ->assertJsonPath('invoice.orders.1.width', null)
            ->assertJsonPath('invoice.orders.1.length', null)
            ->assertJsonPath('invoice.orders.0.deadline', '2026-12-20')
            ->assertJsonPath('invoice.orders.0.effective_deadline', '2026-12-20')
            ->assertJsonPath('invoice.orders.1.effective_deadline', '2026-12-22')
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
            ->assertJsonMissingPath('invoice.orders.0.profit')
            ->assertJsonMissingPath('invoice.orders.0.design_fee')
            ->assertJsonMissingPath('invoice.orders.0.setup_fee')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown')
            ->assertJsonMissingPath('invoice.orders.0.outsource_vendor_name')
            ->assertJsonMissingPath('invoice.orders.0.outsource_cost')
            ->assertJsonMissingPath('invoice.orders.0.outsource_supplier_id')
            ->assertJsonMissingPath('invoice.orders.0.outsource_original_cost')
            ->assertJsonMissingPath('invoice.orders.1.unit_price')
            ->assertJsonMissingPath('invoice.orders.1.pricing_breakdown');

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}$/',
            (string) $response->json('invoice.orders.0.deadline')
        );
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}$/',
            (string) $response->json('invoice.orders.0.effective_deadline')
        );
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}$/',
            (string) $response->json('invoice.orders.1.effective_deadline')
        );
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}$/',
            (string) $response->json('invoice.deadline')
        );
    }

    /**
     * Memastikan akses tiket dan nota lintas cabang ditolak.
     */
    public function test_cross_branch_ticket_and_receipt_are_forbidden(): void
    {
        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceTwo->id}/ticket")
            ->assertForbidden();

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceTwo->id}/receipt")
            ->assertForbidden();
    }

    /**
     * Memastikan nota mencantumkan nama atribut sesuai urutan pilihan, termasuk yang dihapus lunak.
     */
    public function test_receipt_resolves_attribute_names_in_selection_order(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);
        $deleted = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Finishing Dihapus',
            'type' => 'finishing',
        ]);

        $order = Order::query()->where('invoice_id', $this->invoiceOne->id)->firstOrFail();
        $order->update([
            'selected_attributes' => [
                strtoupper($fixture['finishing']->id),
                $deleted->id,
                (string) Str::uuid(),
                strtoupper($fixture['finishing']->id),
            ],
        ]);

        $this->order($this->invoiceOne, 2);
        $secondOrder = Order::query()
            ->where('invoice_id', $this->invoiceOne->id)
            ->where('priority', 2)
            ->firstOrFail();
        $secondOrder->update([
            'selected_attributes' => [$fixture['display']->id, $deleted->id],
        ]);

        $deleted->delete();

        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.attribute_names', [
                    'Mata Ayam',
                    'Finishing Dihapus',
                ])
                ->assertJsonPath('invoice.orders.1.attribute_names', [
                    'X-Banner',
                    'Finishing Dihapus',
                ]);
        }
    }

    /**
     * Memastikan harga per baris hanya terbuka bagi kasir di nota, bukan di detail maupun daftar.
     */
    public function test_cashier_receipt_line_money_does_not_widen_invoice_detail(): void
    {
        $this->order($this->invoiceOne, 2);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.unit_price', '50000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '100000.00')
            ->assertJsonPath('invoice.orders.1.unit_price', '50000.00')
            ->assertJsonPath('invoice.orders.1.subtotal', '100000.00')
            ->assertJsonMissingPath('invoice.orders.0.quantity_discount_percent')
            ->assertJsonMissingPath('invoice.orders.0.discount_amount')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit');

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertOk()
            ->assertJsonMissingPath('invoice.orders.0.unit_price')
            ->assertJsonMissingPath('invoice.orders.0.subtotal')
            ->assertJsonMissingPath('invoice.orders.1.unit_price')
            ->assertJsonMissingPath('invoice.orders.1.subtotal');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonMissingPath('data.0.orders.0.unit_price')
            ->assertJsonMissingPath('data.0.orders.0.subtotal')
            ->assertJsonMissingPath('data.0.orders.1.unit_price')
            ->assertJsonMissingPath('data.0.orders.1.subtotal');
    }

    /**
     * Memastikan nota menampilkan uang diterima dan kembalian dari pembayaran.
     */
    public function test_receipt_payments_expose_cash_received_and_change_amount(): void
    {
        $payment = Payment::query()->where('invoice_id', $this->invoiceOne->id)->firstOrFail();
        $payment->update(['cash_received' => 75000]);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.payments.0.cash_received', '75000.00')
            ->assertJsonPath('invoice.payments.0.change_amount', '25000.00');

        $payment->update(['cash_received' => null]);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.payments.0.cash_received', null)
            ->assertJsonPath('invoice.payments.0.change_amount', null);
    }

    /**
     * Memastikan nota memuat nama produk dan bahan, termasuk bahan yang dihapus lunak.
     */
    public function test_receipt_resolves_product_and_material_names_including_soft_deleted_master(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);

        Order::query()
            ->where('invoice_id', $this->invoiceOne->id)
            ->update([
                'product_id' => $fixture['product']->id,
                'material_id' => $fixture['material']->id,
            ]);

        $fixture['material']->delete();

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.product', 'Spanduk Flexy')
            ->assertJsonPath('invoice.orders.0.material', 'Flexy 340gr');
    }

    /**
     * Memastikan nota invoice yang dibatalkan tetap dapat dicetak dengan statusnya.
     */
    public function test_receipt_of_cancelled_invoice_still_returns_payload(): void
    {
        $this->invoiceOne->update(['status' => 3]);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.id', $this->invoiceOne->id)
            ->assertJsonPath('invoice.status', 3)
            ->assertJsonCount(1, 'invoice.orders')
            ->assertJsonCount(1, 'invoice.payments');
    }

    /**
     * Memastikan nota mengekspos satuan jual, id kasir, dan desainer pesanan.
     */
    public function test_receipt_exposes_selling_unit_cashier_id_and_order_designer(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);
        $order = Order::query()->where('invoice_id', $this->invoiceOne->id)->firstOrFail();
        $order->update([
            'product_id' => $fixture['product']->id,
            'designer_id' => $this->designer->id,
        ]);

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.selling_unit', $fixture['product']->selling_unit)
            ->assertJsonPath('invoice.orders.0.designer.id', $this->designer->id)
            ->assertJsonPath('invoice.orders.0.designer.name', $this->designer->name)
            ->assertJsonPath('invoice.payments.0.cashier_id', $this->cashier->id);
    }

    /**
     * Memastikan owner dapat membaca detail invoice dari cabang mana pun.
     */
    public function test_owner_can_read_any_branch_invoice(): void
    {
        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$this->invoiceTwo->id}")
            ->assertOk()
            ->assertJsonPath('invoice.id', $this->invoiceTwo->id);
    }

    /**
     * Memastikan pencarian invoice mencocokkan nomor invoice, nama pelanggan, dan telepon.
     */
    public function test_invoice_search_matches_number_customer_or_phone(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?search=INV-B2-001')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->invoiceTwo->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?search=Jane')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?search=0812345')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    /**
     * Memastikan filter status pembayaran bekerja sesuai kode status invoice.
     */
    public function test_invoice_status_filter(): void
    {
        $this->invoiceOne->update(['status' => 2]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?status=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->invoiceOne->id);
    }

    /**
     * Memastikan filter status pengambilan bekerja dan parameter filter tidak valid ditolak dengan 422.
     */
    public function test_invoice_pickup_filter_and_invalid_filter_validation(): void
    {
        $this->invoiceOne->update(['status' => 2, 'pickup_status' => 1]);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?pickup_status=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->invoiceOne->id);

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?status=1&pickup_status=0')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?status=invalid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?status=9')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/invoices?pickup_status=9')
            ->assertStatus(422)
            ->assertJsonValidationErrors('pickup_status');
    }

    /**
     * Memastikan endpoint opsi dan kalkulasi penawaran menegakkan peran desainer serta validasi atribut cabang.
     */
    public function test_quote_options_and_quote_enforce_designer_role_and_attribute_rules(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);

        $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->assertJsonFragment(['id' => $fixture['product']->id])
            ->assertJsonFragment(['id' => $fixture['finishing']->id]);

        foreach ([$this->cashier, $this->owner, $this->manager, $this->production] as $user) {
            $this->actingAs($user)->getJson('/api/v1/quotes/options')->assertForbidden();
            $this->actingAs($user)
                ->postJson('/api/v1/quotes', [
                    'product_id' => $fixture['product']->id,
                    'material_id' => $fixture['material']->id,
                    'quantity' => 1,
                ])
                ->assertForbidden();
        }

        // Product/material (25000 x 6) plus per-pcs finishing (5000 x 2) and display (10000 x 2) => 180000.00.
        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $fixture['product']->id,
                'material_id' => $fixture['material']->id,
                'selected_attributes' => [$fixture['finishing']->id, $fixture['display']->id],
                'quantity' => 2,
                'width' => 2,
                'length' => 1.5,
            ])
            ->assertOk()
            ->assertJsonPath('quote.unit_price', '30000.00')
            ->assertJsonPath('quote.subtotal', '180000.00');

        $extraFinishing = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Laminasi Glossy',
            'type' => 'finishing',
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $fixture['product']->id,
                'material_id' => $fixture['material']->id,
                'selected_attributes' => [$fixture['finishing']->id, $extraFinishing->id],
                'quantity' => 1,
                'width' => 1,
                'length' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('quote');

        $otherBranchAttribute = Attribute::create([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Finishing Cabang Lain',
            'type' => 'finishing',
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', [
                'product_id' => $fixture['product']->id,
                'material_id' => $fixture['material']->id,
                'selected_attributes' => [$otherBranchAttribute->id],
                'quantity' => 1,
                'width' => 1,
                'length' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('selected_attributes');
    }

    /**
     * Memastikan pembuatan invoice menerapkan diskon reseller cabang dari data pelanggan serta merapikan teks opsional.
     */
    public function test_create_invoice_applies_reseller_branch_discount_and_trims_optional_text(): void
    {
        $this->branchOne->update([
            'code' => '---',
            'reseller_discount_percent' => 10,
        ]);

        $fixture = $this->catalogFixture($this->branchOne);

        $reseller = Customer::create([
            'name' => 'Toko Reseller',
            'phone' => '0899887766',
            'type' => 'Reseller',
        ]);

        // Product/material 25000 x 2 plus per-pcs finishing 5000 = 55000; 10% reseller => 49500.00.
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $reseller->id,
                'discount' => 0,
                'source' => 'Online',
                'items' => [
                    [
                        'product_id' => $fixture['product']->id,
                        'material_id' => $fixture['material']->id,
                        'selected_attributes' => [$fixture['finishing']->id],
                        'file_name' => '  spanduk-final.pdf  ',
                        'notes' => '   ',
                        'quantity' => 1,
                        'width' => 2,
                        'length' => 1,
                        'is_manual_price' => false,
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('invoice.source', 1)
            ->assertJsonPath('invoice.grand_total', '49500.00')
            ->assertJsonPath('invoice.orders.0.file_name', 'spanduk-final.pdf')
            ->assertJsonPath('invoice.orders.0.notes', null);

        $this->assertStringStartsWith('INV-BO-', (string) $response->json('invoice.invoice_number'));
    }

    /**
     * Memastikan pembuatan invoice menolak daftar item kosong dan peran selain desainer.
     */
    public function test_create_invoice_rejects_empty_items_and_non_designer_roles(): void
    {
        foreach ([$this->cashier, $this->production, $this->manager, $this->owner] as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/invoices', [
                    'customer_id' => $this->customer->id,
                    'items' => [
                        [
                            'product_id' => (string) Str::uuid(),
                            'quantity' => 1,
                        ],
                    ],
                ])
                ->assertForbidden();
        }

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $this->customer->id,
                'items' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');
    }

    /**
     * Memastikan aksi pickup hanya boleh dilakukan oleh kasir pada cabang yang sama.
     */
    public function test_pickup_is_restricted_to_cashier_role(): void
    {
        $this->invoiceOne->update(['status' => 2, 'accounts_receivable' => 0]);

        foreach ([$this->designer, $this->production, $this->owner, $this->manager] as $user) {
            $this->actingAs($user)
                ->postJson("/api/v1/invoices/{$this->invoiceOne->id}/pickup")
                ->assertForbidden();
        }
    }

    public function test_invoice_detail_renders_order_snapshots_without_pricing_object(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $this->customer->id,
                'items' => [[
                    'product_id' => $fixture['product']->id,
                    'material_id' => $fixture['material']->id,
                    'quantity' => 2,
                    'width' => 2,
                    'length' => 1,
                    'is_manual_price' => false,
                ]],
            ])
            ->assertCreated();

        $this->actingAs($this->designer)
            ->getJson('/api/v1/invoices/'.$created->json('invoice.id'))
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.product_id', $fixture['product']->id)
            ->assertJsonPath('invoice.orders.0.material', 'Flexy 340gr')
            ->assertJsonMissingPath('invoice.orders.0.pricing')
            ->assertJsonMissingPath('invoice.orders.0.pricing_id');
    }

    public function test_order_line_snapshots_survive_later_branch_price_change(): void
    {
        $fixture = $this->catalogFixture($this->branchOne);
        $product = $fixture['product'];
        $product->update(['price' => 40000, 'cost' => 20000]);

        $invoiceId = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $this->customer->id,
                'items' => [[
                    'product_id' => $product->id,
                    'material_id' => $fixture['material']->id,
                    'quantity' => 1,
                    'width' => 2,
                    'length' => 1,
                    'is_manual_price' => false,
                ]],
            ])
            ->assertCreated()
            ->json('invoice.id');

        $order = Order::query()->where('invoice_id', $invoiceId)->firstOrFail();
        $captured = [
            'unit_price' => $order->unit_price,
            'subtotal' => $order->subtotal,
            'cost' => $order->cost,
        ];

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$product->id}", [
                'name' => 'Repriced',
                'product_category_id' => $product->product_category_id,
                'selling_unit' => $product->selling_unit,
                'price' => '99999',
                'cost' => '88888',
            ])
            ->assertOk();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            ...$captured,
        ]);
    }

    public function test_order_resource_renders_legacy_order_with_null_identity(): void
    {
        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$this->invoiceOne->id}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.product_id', null)
            ->assertJsonPath('invoice.orders.0.material', null)
            ->assertJsonPath('invoice.orders.0.unit_price', '50000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '100000.00');
    }

    public function test_invoice_list_rejects_unknown_sort_column(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_invoice_list_rejects_invalid_direction(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?sort=invoice_number&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_invoice_list_sorts_by_allowed_column_in_both_directions(): void
    {
        $this->invoice($this->branchOne, ['invoice_number' => 'INV-AAA-SORT']);
        $this->invoice($this->branchOne, ['invoice_number' => 'INV-ZZZ-SORT']);

        $uri = '/api/v1/invoices?search=SORT&branch_id='.$this->branchOne->id.'&sort=invoice_number';

        $this->actingAs($this->owner)
            ->getJson($uri)
            ->assertOk()
            ->assertJsonPath('data.0.invoice_number', 'INV-AAA-SORT');

        $this->actingAs($this->owner)
            ->getJson($uri.'&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.invoice_number', 'INV-ZZZ-SORT');
    }

    public function test_invoice_list_restricts_money_sort_by_role(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/invoices?sort=grand_total')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        foreach (['discount', 'dp_amount', 'accounts_receivable'] as $column) {
            $this->actingAs($this->production)
                ->getJson('/api/v1/invoices?sort='.$column)
                ->assertStatus(422)
                ->assertJsonValidationErrors('sort');
        }

        foreach (['payment_date', 'dp_date'] as $column) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/invoices?sort='.$column)
                ->assertStatus(422)
                ->assertJsonValidationErrors('sort');
        }

        foreach ([$this->cashier, $this->designer] as $user) {
            foreach (['total_cost', 'total_profit'] as $column) {
                $this->actingAs($user)
                    ->getJson('/api/v1/invoices?sort='.$column)
                    ->assertStatus(422)
                    ->assertJsonValidationErrors('sort');
            }
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?sort=grand_total')
            ->assertOk();
    }

    public function test_invoice_list_is_paginated_at_twenty_per_page(): void
    {
        for ($index = 1; $index <= 20; $index++) {
            $this->invoice($this->branchOne, ['invoice_number' => sprintf('INV-PAGE-%02d', $index)]);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?search=INV-PAGE')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 20)
            ->assertJsonCount(20, 'data');
    }

    public function test_invoices_with_the_same_created_date_keep_a_stable_order_across_pages(): void
    {
        $invoices = [];

        for ($index = 1; $index <= 21; $index++) {
            $invoices[] = $this->invoice($this->branchOne, [
                'invoice_number' => sprintf('INV-STABLE-%02d', $index),
                'created_date' => '2026-01-15',
            ]);
        }

        $uri = '/api/v1/invoices?search=INV-STABLE&sort=created_date&direction=desc';

        $pageOne = $this->actingAs($this->owner)->getJson($uri)
            ->assertOk()->assertJsonCount(20, 'data');
        $pageTwo = $this->actingAs($this->owner)->getJson($uri.'&page=2')
            ->assertOk()->assertJsonCount(1, 'data');

        $expected = collect($invoices)->pluck('id')->sortDesc()->values()->all();
        $actual = [
            ...collect($pageOne->json('data'))->pluck('id')->all(),
            ...collect($pageTwo->json('data'))->pluck('id')->all(),
        ];

        $this->assertSame($expected, $actual);
    }

    public function test_invoice_list_sorts_by_max_order_priority_across_orders(): void
    {
        $mid = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-PRIORITY-MID',
            'created_date' => '2026-01-01',
            'created_at' => '2026-01-01 08:00:00',
        ]);
        $this->order($mid, 2);

        $high = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-PRIORITY-HIGH',
            'created_date' => '2026-01-02',
            'created_at' => '2026-01-02 08:00:00',
        ]);
        $this->order($high, 1);
        $this->order($high, 3);

        $low = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-PRIORITY-1',
            'created_date' => '2026-01-03',
            'created_at' => '2026-01-03 08:00:00',
        ]);
        $this->order($low, 1);

        // Zero orders coalesce to priority 1; the later date puts it first in that tied group.
        $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-PRIORITY-0',
            'created_date' => '2026-01-04',
            'created_at' => '2026-01-04 08:00:00',
        ]);

        $uri = '/api/v1/invoices?search=INV-PRIORITY-&branch_id='.$this->branchOne->id.'&sort=priority';

        $this->actingAs($this->owner)
            ->getJson($uri.'&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.*.invoice_number', [
                'INV-PRIORITY-HIGH',
                'INV-PRIORITY-MID',
                'INV-PRIORITY-0',
                'INV-PRIORITY-1',
            ]);

        $this->actingAs($this->owner)
            ->getJson($uri.'&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.*.invoice_number', [
                'INV-PRIORITY-1',
                'INV-PRIORITY-0',
                'INV-PRIORITY-MID',
                'INV-PRIORITY-HIGH',
            ]);

        $pageIds = [];
        for ($index = 1; $index <= 21; $index++) {
            $invoice = $this->invoice($this->branchOne, [
                'invoice_number' => sprintf('INV-PRIORITY-PAGE-%02d', $index),
                'created_date' => '2026-02-01',
            ]);
            $this->order($invoice, 3);
            $pageIds[] = $invoice->id;
        }

        $pageUri = '/api/v1/invoices?search=INV-PRIORITY-PAGE&sort=priority&direction=desc';
        $pageOne = $this->actingAs($this->owner)->getJson($pageUri)
            ->assertOk()->assertJsonCount(20, 'data');
        $pageTwo = $this->actingAs($this->owner)->getJson($pageUri.'&page=2')
            ->assertOk()->assertJsonCount(1, 'data');

        $actual = [
            ...collect($pageOne->json('data'))->pluck('id')->all(),
            ...collect($pageTwo->json('data'))->pluck('id')->all(),
        ];
        sort($pageIds);
        sort($actual);

        $this->assertSame($pageIds, $actual);
    }

    public function test_invoice_list_priority_sort_accepts_all_roles_and_respects_branch_scope(): void
    {
        $this->getJson('/api/v1/invoices?sort=priority')->assertUnauthorized();

        $otherManager = $this->user('manager', $this->branchTwo);
        $scoped = collect($this->actingAs($otherManager)
            ->getJson('/api/v1/invoices?sort=priority&branch_id='.$this->branchOne->id)
            ->assertOk()
            ->json('data'))->pluck('id')->all();

        $this->assertNotContains($this->invoiceOne->id, $scoped);
        $this->assertContains($this->invoiceTwo->id, $scoped);

        $this->actingAs($this->production)
            ->getJson('/api/v1/invoices?sort=priority&direction=desc')
            ->assertOk()
            ->assertJsonMissingPath('data.0.cost')
            ->assertJsonMissingPath('data.0.profit')
            ->assertJsonMissingPath('data.0.discount')
            ->assertJsonMissingPath('data.0.dp_amount')
            ->assertJsonMissingPath('data.0.accounts_receivable')
            ->assertJsonMissingPath('data.0.grand_total')
            ->assertJsonMissingPath('data.0.total_cost')
            ->assertJsonMissingPath('data.0.total_profit')
            ->assertJsonMissingPath('data.0.payments')
            ->assertJsonMissingPath('data.0.payment_date')
            ->assertJsonMissingPath('data.0.dp_date')
            ->assertJsonMissingPath('data.0.orders.0.unit_price')
            ->assertJsonMissingPath('data.0.orders.0.subtotal')
            ->assertJsonMissingPath('data.0.orders.0.cost')
            ->assertJsonMissingPath('data.0.orders.0.profit');

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?sort=priority&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');

        $low = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-PRIORITY-ASC-LOW',
            'created_date' => '2026-03-01',
        ]);
        $this->order($low, 1);
        $high = $this->invoice($this->branchOne, [
            'invoice_number' => 'INV-PRIORITY-ASC-HIGH',
            'created_date' => '2026-03-02',
        ]);
        $this->order($high, 3);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices?search=INV-PRIORITY-ASC&sort=priority')
            ->assertOk()
            ->assertJsonPath('data.0.invoice_number', 'INV-PRIORITY-ASC-LOW')
            ->assertJsonPath('data.1.invoice_number', 'INV-PRIORITY-ASC-HIGH');
    }

    /**
     * Membuat data katalog lengkap untuk pengujian penawaran dan pembuatan invoice.
     *
     * @return array{product: Product, material: Material, finishing: Attribute, display: Attribute}
     */
    private function catalogFixture(Branch $branch): array
    {
        $category = ProductCategory::create([
            'name' => 'Large Format '.Str::random(4),
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing', 'display'],
        ]);

        $product = Product::forceCreate([
            'branch_id' => $branch->id,
            'name' => 'Spanduk Flexy',
            'selling_unit' => 'm2',
            'product_category_id' => $category->id,
        ]);

        $material = Material::create([
            'name' => 'Flexy 340gr',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);

        $material->branchStocks()->create([
            'branch_id' => $branch->id,
            'current_stock' => 100,
            'min_stock' => 10,
        ]);

        $product->materials()->sync([$material->id]);

        $finishing = Attribute::create([
            'branch_id' => $branch->id,
            'name' => 'Mata Ayam',
            'type' => 'finishing',
            'price' => 5000,
            'cost' => 2000,
        ]);

        $display = Attribute::create([
            'branch_id' => $branch->id,
            'name' => 'X-Banner',
            'type' => 'display',
            'price' => 10000,
            'cost' => 4000,
        ]);

        return [
            'product' => $product,
            'material' => $material,
            'finishing' => $finishing,
            'display' => $display,
        ];
    }

    /**
     * Membuat entitas invoice uji untuk cabang tertentu.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(Branch $branch, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'branch_id' => $branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $this->customer->id,
            'designer_id' => $this->designer->id,
            'status' => 1,
            'discount' => 0,
            'dp_amount' => 50000,
            'accounts_receivable' => 50000,
            'grand_total' => 100000,
            'total_cost' => 60000,
            'total_profit' => 40000,
            'deadline' => now()->addDay()->toDateString(),
            'pickup_status' => 0,
            'source' => 0,
        ], $overrides));
    }

    /**
     * Membuat satu item pesanan uji pada invoice terkait.
     */
    private function order(Invoice $invoice, int $priority = 1): void
    {
        Order::create([
            'invoice_id' => $invoice->id,
            'file_name' => 'banner.pdf',
            'notes' => 'Test item',
            'area' => 2,
            'quantity' => 1,
            'unit_price' => 50000,
            'subtotal' => 100000,
            'cost' => 60000,
            'profit' => 40000,
            'ordered_at' => now()->toDateString(),
            'status' => 0,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'priority' => $priority,
        ]);
    }

    /**
     * Membuat catatan pembayaran uang muka uji untuk invoice terkait.
     */
    private function payment(Invoice $invoice, Branch $branch, User $cashier): void
    {
        Payment::create([
            'branch_id' => $branch->id,
            'invoice_id' => $invoice->id,
            'user_id' => $cashier->id,
            'amount' => 50000,
            'payment_method' => 'Cash',
            'type' => 'down_payment',
            'cashier_name' => $cashier->name,
        ]);
    }
}
