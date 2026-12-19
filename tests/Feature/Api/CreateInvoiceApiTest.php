<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Sales\Actions\UpdateInvoiceItems;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class CreateInvoiceApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $designer;

    private User $cashier;

    private User $owner;

    private Customer $customer;

    private Product $product;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->designer = $this->user('designer', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->owner = $this->user('owner', null);

        $this->customer = Customer::create([
            'name' => 'Jane Customer',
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

    public function test_designer_creates_invoice_with_server_recomputed_prices(): void
    {
        $item = $this->item([
            'unit_price' => 1,
            'cost' => 1,
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '300000.00')
            ->assertJsonPath('invoice.orders.0.unit_price', '25000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '300000.00')
            ->assertJsonMissingPath('invoice.total_cost')
            ->assertJsonMissingPath('invoice.total_profit')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit');

        $this->assertStringStartsWith(
            'INV-'.strtoupper((string) $this->branchOne->code).'-',
            $response->json('invoice.invoice_number')
        );

        $this->assertDatabaseHas('orders', [
            'invoice_id' => $response->json('invoice.id'),
            'unit_price' => 25000,
            'subtotal' => 300000,
            'is_manual_price' => false,
        ]);
    }

    public function test_invoice_creation_audits_the_invoice_and_each_order(): void
    {
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['discount' => 50000]))
            ->assertCreated();

        $invoiceId = (string) $response->json('invoice.id');
        $orderId = (string) $response->json('invoice.orders.0.id');

        $invoiceLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoiceId)
            ->firstOrFail();

        $this->assertSame('50000.00', $invoiceLog->payload['discount']);
        $this->assertSame([$orderId], $invoiceLog->payload['order_ids']);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'CREATE',
            'branch_id' => $this->branchOne->id,
            'user_id' => $this->designer->id,
            'model_type' => Order::class,
            'model_id' => $orderId,
        ]);

        $orderLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Order::class)
            ->where('model_id', $orderId)
            ->firstOrFail();

        $this->assertSame($invoiceId, $orderLog->payload['invoice_id']);
        $this->assertSame('banner.pdf', $orderLog->payload['file_name']);
    }

    public function test_manual_price_requires_values_and_is_audit_logged(): void
    {
        $this->branchOne->update(['reseller_discount_percent' => 10]);
        $this->customer->update(['type' => 'Reseller']);

        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 2,
            'discount_percent' => 5,
        ]);

        $item = $this->item([
            'is_manual_price' => true,
            'unit_price' => 60000,
            'cost' => 25000,
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '720000.00')
            ->assertJsonPath('invoice.orders.0.is_manual_price', true);

        $this->assertDatabaseHas('orders', [
            'id' => $response->json('invoice.orders.0.id'),
            'is_manual_price' => true,
            'discount_amount' => '0.00',
            'reseller_discount_percent' => '0.00',
            'quantity_discount_percent' => '0.00',
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'MANUAL_PRICE',
            'model_id' => $response->json('invoice.orders.0.id'),
        ]);

        $invalid = $this->item([
            'is_manual_price' => true,
            'unit_price' => 60000,
            'cost' => null,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$invalid]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.unit_price');
    }

    public function test_m2_item_with_missing_geometry_returns_422(): void
    {
        $item = $this->item(['width' => null, 'length' => null]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_manual_price_uses_area_factor_only_for_m2(): void
    {
        $item = $this->item([
            'is_manual_price' => true,
            'unit_price' => 60000,
            'cost' => 25000,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '720000.00'); // 60000 * 2 * area 6

        $this->product->update(['selling_unit' => 'pcs']);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '120000.00'); // 60000 * 2 * factor 1
    }

    public function test_quote_failure_maps_to_422_instead_of_500(): void
    {
        $this->product->update(['is_active' => false]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item()],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_manual_cost_cannot_exceed_price(): void
    {
        $item = $this->item([
            'is_manual_price' => true,
            'unit_price' => 100,
            'cost' => 200,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.unit_price');
    }

    public function test_cashier_and_owner_cannot_create_invoices(): void
    {
        foreach ([$this->cashier, $this->owner] as $user) {
            $this->actingAs($user)
                ->postJson('/api/v1/invoices', $this->payload())
                ->assertForbidden();
        }
    }

    public function test_designer_updates_items_on_an_unpaid_dp_invoice(): void
    {
        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');
        $orderId = (string) $invoiceResponse->json('invoice.orders.0.id');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$invoiceId}/down-payments", [
                'amount' => 210000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'deadline' => now()->addDays(5)->toDateString(),
                'items' => [$this->item([
                    'id' => $orderId,
                    'quantity' => 3,
                    'file_name' => 'banner-revisi.pdf',
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.status', 1)
            ->assertJsonPath('invoice.grand_total', '450000.00')
            ->assertJsonPath('invoice.dp_amount', '210000.00')
            ->assertJsonPath('invoice.accounts_receivable', '240000.00')
            ->assertJsonPath('invoice.orders.0.id', $orderId)
            ->assertJsonPath('invoice.orders.0.file_name', 'banner-revisi.pdf');
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'quantity' => 3]);

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'UPDATE',
            'model_id' => $invoiceId,
        ]);
    }

    public function test_invoice_creation_rejects_a_pricing_with_a_missing_material_relation(): void
    {
        $this->material->delete();

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.material_id');
    }

    public function test_invoice_creation_persists_width_length_and_selected_attributes(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Mata Ayam',
            'type' => 'finishing',
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'width' => 2.5,
                    'length' => 4,
                    'selected_attributes' => [$attribute->id],
                ])],
            ]))
            ->assertCreated();

        $order = Order::query()->where('invoice_id', $response->json('invoice.id'))->firstOrFail();

        $this->assertEquals(2.5, (float) $order->width);
        $this->assertEquals(4, (float) $order->length);
        $this->assertSame([$attribute->id], $order->selected_attributes);
    }

    public function test_invoice_item_update_persists_width_length_and_selected_attributes(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Mata Ayam',
            'type' => 'finishing',
        ]);

        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');
        $orderId = (string) $invoiceResponse->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item([
                    'id' => $orderId,
                    'width' => 1.5,
                    'length' => 2.5,
                    'selected_attributes' => [$attribute->id],
                ])],
            ])
            ->assertOk();

        $order = Order::query()->findOrFail($orderId);

        $this->assertEquals(1.5, (float) $order->width);
        $this->assertEquals(2.5, (float) $order->length);
        $this->assertSame([$attribute->id], $order->selected_attributes);
    }

    public function test_invoice_creation_rejects_an_inactive_attribute(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Inactive Finishing',
            'type' => 'finishing',
            'is_active' => false,
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => [$attribute->id]])],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.selected_attributes');

        $errorBag = $response->json('errors');

        $this->assertStringContainsString(
            'atribut',
            strtolower((string) ($errorBag['items.0.selected_attributes'][0] ?? ''))
        );
    }

    public function test_invoice_creation_rejects_an_inactive_type(): void
    {
        $type = AttributeType::create([
            'name' => 'Stempel',
            'slug' => 'stempel',
            'sort_order' => 4,
            'is_active' => false,
        ]);

        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Stempel Karet',
            'type' => $type->slug,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => [$attribute->id]])],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.selected_attributes');
    }

    public function test_invoice_creation_accepts_a_custom_type_attribute(): void
    {
        $type = AttributeType::create([
            'name' => 'Mata Ayam',
            'slug' => 'mata-ayam',
            'sort_order' => 4,
            'is_active' => true,
        ]);

        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Mata Ayam 12mm',
            'type' => $type->slug,
            'price' => 5000,
            'cost' => 3000,
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => [$attribute->id]])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.unit_price', '25833.33')
            ->assertJsonPath('invoice.grand_total', '310000.00')
            ->assertJsonPath('invoice.orders.0.selected_attributes.0', $attribute->id);

        $order = Order::query()->where('invoice_id', $response->json('invoice.id'))->firstOrFail();

        $this->assertSame([$attribute->id], $order->selected_attributes);
    }

    public function test_invoice_edit_keeps_an_inactive_attribute_already_on_the_invoice(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Mata Ayam',
            'type' => 'finishing',
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => [$attribute->id]])],
            ]))
            ->assertCreated();

        $attribute->update(['is_active' => false]);
        AttributeType::query()->where('slug', 'finishing')->update(['is_active' => false]);

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [$this->item([
                    'id' => $created->json('invoice.orders.0.id'),
                    'selected_attributes' => [$attribute->id],
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.selected_attributes.0', $attribute->id);
    }

    public function test_invoice_edit_keeps_an_attribute_of_an_inactive_type_already_on_the_invoice(): void
    {
        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Mata Ayam',
            'type' => 'finishing',
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => [$attribute->id]])],
            ]))
            ->assertCreated();

        AttributeType::query()->where('slug', 'finishing')->update(['is_active' => false]);

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [$this->item([
                    'id' => $created->json('invoice.orders.0.id'),
                    'selected_attributes' => [$attribute->id],
                ])],
            ])
            ->assertOk();
    }

    public function test_invoice_edit_rejects_a_different_inactive_attribute(): void
    {
        $onInvoice = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Mata Ayam',
            'type' => 'finishing',
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => [$onInvoice->id]])],
            ]))
            ->assertCreated();

        $other = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Inactive Laminasi',
            'type' => 'finishing',
            'is_active' => false,
        ]);

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [$this->item([
                    'id' => $created->json('invoice.orders.0.id'),
                    'selected_attributes' => [$other->id],
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.selected_attributes');
    }

    public function test_invoice_edit_allowance_is_invoice_wide_across_items(): void
    {
        $finishing = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Mata Ayam',
            'type' => 'finishing',
        ]);
        $display = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'X-Banner',
            'type' => 'display',
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [
                    $this->item(['selected_attributes' => [$finishing->id]]),
                    $this->item(['selected_attributes' => [$display->id]]),
                ],
            ]))
            ->assertCreated();

        $finishing->update(['is_active' => false]);
        $display->update(['is_active' => false]);

        $orderIds = collect($created->json('invoice.orders'))->pluck('id')->all();

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [
                    $this->item(['id' => $orderIds[0], 'selected_attributes' => [$finishing->id]]),
                    $this->item(['id' => $orderIds[1], 'selected_attributes' => [$display->id]]),
                ],
            ])
            ->assertOk();
    }

    public function test_invoice_edit_ignores_a_client_supplied_allowance(): void
    {
        $onInvoice = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Mata Ayam',
            'type' => 'finishing',
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => [$onInvoice->id]])],
            ]))
            ->assertCreated();

        $other = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Inactive Laminasi',
            'type' => 'finishing',
            'is_active' => false,
        ]);

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'inactive_attribute_allowance' => [$other->id],
                'allow_inactive_attributes' => true,
                'items' => [$this->item([
                    'id' => $created->json('invoice.orders.0.id'),
                    'selected_attributes' => [$other->id],
                    'inactive_attribute_allowance' => [$other->id],
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.selected_attributes');
    }

    public function test_invoice_edit_allows_more_than_three_attributes(): void
    {
        $customType = AttributeType::create([
            'name' => 'Mata Ayam',
            'slug' => 'mata-ayam',
            'sort_order' => 4,
            'is_active' => true,
        ]);

        $attributes = [
            Attribute::create([
                'branch_id' => $this->branchOne->id,
                'name' => 'Glossy',
                'type' => 'finishing',
            ]),
            Attribute::create([
                'branch_id' => $this->branchOne->id,
                'name' => 'Potong Lurus',
                'type' => 'cut',
            ]),
            Attribute::create([
                'branch_id' => $this->branchOne->id,
                'name' => 'X-Banner',
                'type' => 'display',
            ]),
            Attribute::create([
                'branch_id' => $this->branchOne->id,
                'name' => 'Mata Ayam 12mm',
                'type' => $customType->slug,
            ]),
        ];
        $ids = array_map(static fn (Attribute $attribute): string => $attribute->id, $attributes);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => $ids])],
            ]))
            ->assertCreated()
            ->assertJsonCount(4, 'invoice.orders.0.selected_attributes');

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [$this->item([
                    'id' => $created->json('invoice.orders.0.id'),
                    'selected_attributes' => $ids,
                ])],
            ])
            ->assertOk()
            ->assertJsonCount(4, 'invoice.orders.0.selected_attributes');
    }

    public function test_invoice_item_update_preserves_an_omitted_deadline_and_clears_an_explicit_null(): void
    {
        $deadline = now()->addDays(5)->toDateString();

        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['deadline' => $deadline]))
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');
        $orderId = (string) $invoiceResponse->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk();

        $this->assertSame($deadline, Invoice::query()->findOrFail($invoiceId)->deadline);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'deadline' => null,
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk();

        $this->assertNull(Invoice::query()->findOrFail($invoiceId)->deadline);
    }

    public function test_invoice_item_update_rejects_manual_price_orders(): void
    {
        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'is_manual_price' => true,
                    'unit_price' => 60000,
                    'cost' => 25000,
                ])],
            ]))
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');
        $orderId = (string) $invoiceResponse->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertStatus(409);

        $order = Order::query()->findOrFail($orderId);

        $this->assertTrue((bool) $order->is_manual_price);
        $this->assertEquals(60000, (float) $order->unit_price);
    }

    /** A designer can append a line and later remove it while keeping the invoice payment history. */
    public function test_designer_can_add_and_remove_invoice_items(): void
    {
        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');
        $existingOrderId = (string) $invoiceResponse->json('invoice.orders.0.id');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$invoiceId}/down-payments", [
                'amount' => 210000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $existingOrderId]), $this->item(['quantity' => 1])],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'invoice.orders')
            ->assertJsonPath('invoice.grand_total', '450000.00')
            ->assertJsonPath('invoice.accounts_receivable', '240000.00');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $existingOrderId, 'quantity' => 2])],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'invoice.orders')
            ->assertJsonPath('invoice.grand_total', '300000.00')
            ->assertJsonPath('invoice.accounts_receivable', '90000.00');

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('orders', 1);
    }

    /** Item updates require a designer in the invoice branch and return 401 to guests. */
    public function test_invoice_item_update_enforces_auth_and_branch_scope(): void
    {
        $this->putJson('/api/v1/invoices/'.Str::uuid().'/items', [])->assertUnauthorized();

        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');
        $payload = ['items' => [$this->item()]];

        $this->actingAs($this->cashier)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", $payload)
            ->assertForbidden();

        $otherDesigner = $this->user('designer', $this->branchTwo);
        $this->actingAs($otherDesigner)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", $payload)
            ->assertForbidden();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", ['items' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');
    }

    /** A paid invoice stays locked; a line in production only blocks changes to that line. */
    public function test_invoice_item_update_is_blocked_after_payment_or_production(): void
    {
        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');
        $orderId = (string) $invoiceResponse->json('invoice.orders.0.id');
        $payload = ['items' => [$this->item()]];

        Invoice::query()->whereKey($invoiceId)->update(['status' => 2]);
        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", $payload)
            ->assertStatus(409);

        Invoice::query()->whereKey($invoiceId)->update(['status' => 1]);
        Order::query()->whereKey($orderId)->update(['status' => 1]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", $payload)
            ->assertStatus(409)
            ->assertJsonPath('message', 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat dihapus.');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'quantity' => 3])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk();

        $this->assertSame(1, (int) Order::query()->findOrFail($orderId)->status);
    }

    /** A locked line is kept verbatim while the pending line is still repriced. */
    public function test_invoice_edit_updates_only_unlocked_lines(): void
    {
        ['invoice_id' => $invoiceId, 'locked_id' => $lockedId, 'editable_id' => $editableId] = $this->invoiceWithLockedAndEditableLines();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [
                    $this->item(['id' => $lockedId, 'priority' => 2]),
                    $this->item(['id' => $editableId, 'quantity' => 3]),
                ],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'invoice.orders');

        $locked = Order::query()->findOrFail($lockedId);

        $this->assertSame(1, (int) $locked->status);
        $this->assertSame($this->cashier->id, $locked->operator_id);
        $this->assertSame(1, (int) $locked->pickup_status);
        $this->assertSame('2026-12-20', Carbon::parse((string) $locked->pickup_date)->toDateString());
        $this->assertSame('12345.00', Decimal::money($locked->unit_price));
        $this->assertSame('24690.00', Decimal::money($locked->subtotal));
        $this->assertSame('9999.00', Decimal::money($locked->cost));
        $this->assertSame('14691.00', Decimal::money($locked->profit));
        $this->assertSame('111.00', Decimal::money($locked->discount_amount));
        $this->assertSame(1, (int) $locked->design_status);
        $this->assertSame($this->designer->id, $locked->designer_id);
        $this->assertNotNull($locked->design_approved_at);
        $this->assertSame(2, (int) $locked->priority);
        $this->assertSame(1, OrderStatusLog::query()->where('order_id', $lockedId)->count());

        $editable = Order::query()->findOrFail($editableId);

        $this->assertSame(3, (int) $editable->quantity);
        $this->assertSame('450000.00', Decimal::money($editable->subtotal));

        $invoice = Invoice::query()->findOrFail($invoiceId);
        $expectedSubtotal = round((float) $locked->subtotal + (float) $editable->subtotal, 2);
        $expectedCost = round((float) $locked->cost + (float) $editable->cost, 2);

        $this->assertSame(Decimal::money($expectedSubtotal), Decimal::money($invoice->grand_total));
        $this->assertSame(Decimal::money($expectedCost), Decimal::money($invoice->total_cost));
        $this->assertSame(Decimal::money($expectedSubtotal - $expectedCost), Decimal::money($invoice->total_profit));
        $this->assertSame(Decimal::money($expectedSubtotal), Decimal::money($invoice->accounts_receivable));
    }

    public function test_invoice_edit_rejects_a_modified_locked_line(): void
    {
        ['invoice_id' => $invoiceId, 'locked_id' => $lockedId, 'editable_id' => $editableId] = $this->invoiceWithLockedAndEditableLines();
        $before = Decimal::money(Invoice::query()->findOrFail($invoiceId)->grand_total);

        foreach ([
            ['quantity' => 3],
            ['width' => 3],
            ['length' => 4],
        ] as $change) {
            $this->actingAs($this->designer)
                ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                    'items' => [
                        $this->item(['id' => $lockedId, 'priority' => 2] + $change),
                        $this->item(['id' => $editableId]),
                    ],
                ])
                ->assertStatus(409)
                ->assertJsonPath('message', 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.');

            $fresh = Order::query()->findOrFail($lockedId);

            $this->assertSame('24690.00', Decimal::money($fresh->subtotal));
            $this->assertSame(1, (int) $fresh->status);
            $this->assertSame($this->designer->id, $fresh->designer_id);
        }

        $this->assertSame($before, Decimal::money(Invoice::query()->findOrFail($invoiceId)->grand_total));
        $this->assertSame(2, Order::query()->where('invoice_id', $invoiceId)->count());
    }

    public function test_invoice_edit_rejects_removing_a_locked_line(): void
    {
        ['invoice_id' => $invoiceId, 'locked_id' => $lockedId, 'editable_id' => $editableId] = $this->invoiceWithLockedAndEditableLines();
        $before = Decimal::money(Invoice::query()->findOrFail($invoiceId)->grand_total);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $editableId, 'quantity' => 3])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat dihapus.');

        $this->assertDatabaseHas('orders', ['id' => $lockedId, 'status' => 1]);
        $this->assertSame('24690.00', Decimal::money(Order::query()->findOrFail($lockedId)->subtotal));
        $this->assertSame($before, Decimal::money(Invoice::query()->findOrFail($invoiceId)->grand_total));
    }

    public function test_invoice_edit_allows_adding_a_line_while_another_is_locked(): void
    {
        ['invoice_id' => $invoiceId, 'locked_id' => $lockedId, 'editable_id' => $editableId] = $this->invoiceWithLockedAndEditableLines();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [
                    $this->item(['id' => $lockedId, 'priority' => 2]),
                    $this->item(['id' => $editableId]),
                    $this->item(['quantity' => 1]),
                ],
            ])
            ->assertOk()
            ->assertJsonCount(3, 'invoice.orders');

        $newLine = Order::query()
            ->where('invoice_id', $invoiceId)
            ->whereNotIn('id', [$lockedId, $editableId])
            ->firstOrFail();

        $this->assertSame(0, (int) $newLine->status);
        $this->assertSame(0, (int) $newLine->pickup_status);
        $this->assertSame(1, (int) $newLine->quantity);
        $this->assertSame(1, (int) Order::query()->findOrFail($lockedId)->status);
    }

    public function test_invoice_edit_rejects_a_locked_line_claimed_by_another_designer(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');
        $otherDesigner = $this->user('designer', $this->branchOne);

        Order::query()->whereKey($orderId)->update([
            'designer_id' => $otherDesigner->id,
            'design_status' => 1,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'file_name' => 'changed.pdf'])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Desain sudah diambil oleh '.$otherDesigner->name.'.');

        $fresh = Order::query()->findOrFail($orderId);

        $this->assertSame($otherDesigner->id, $fresh->designer_id);
        $this->assertSame('banner.pdf', $fresh->file_name);
    }

    public function test_file_ready_line_stays_unlocked(): void
    {
        $fileReadyProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Ready Stock Sticker',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'requires_design' => false,
        ]);
        $fileReadyProduct->materials()->sync([$this->material->id]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => $fileReadyProduct->id,
                    'design_mode' => 'file_ready',
                ])],
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'requires_design' => false,
            'design_status' => 2,
            'design_approved_at' => null,
            'status' => 0,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item([
                    'id' => $orderId,
                    'product_id' => $fileReadyProduct->id,
                    'design_mode' => 'file_ready',
                    'quantity' => 3,
                ])],
            ])
            ->assertOk();

        $order = Order::query()->findOrFail($orderId);

        $this->assertSame(3, (int) $order->quantity);
        $this->assertSame('450000.00', Decimal::money($order->subtotal));
        $this->assertSame(0, (int) $order->status);
    }

    /** New totals below previously collected payments are rejected without losing payment history. */
    public function test_invoice_item_update_cannot_make_receivable_negative(): void
    {
        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$invoiceId}/down-payments", [
                'amount' => 210000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['width' => 0.5, 'length' => 1, 'quantity' => 1])],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('payments', 1);
        $this->assertEquals(90000, Invoice::query()->findOrFail($invoiceId)->accounts_receivable);
    }

    public function test_cross_branch_material_is_rejected(): void
    {
        $otherMaterial = Material::create([
            'name' => 'Other Branch Material',
            'product_category_id' => $this->material->product_category_id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $otherMaterial->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['material_id' => $otherMaterial->id])],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.material_id');
    }

    public function test_discount_cannot_exceed_subtotal(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['discount' => 700000]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('discount');
    }

    public function test_invoice_creation_rolls_back_when_a_later_item_fails(): void
    {
        $otherMaterial = Material::create([
            'name' => 'Unavailable Roll',
            'product_category_id' => $this->material->product_category_id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $otherMaterial->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [
                    $this->item(),
                    $this->item(['material_id' => $otherMaterial->id]),
                ],
            ]))
            ->assertStatus(422);

        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_designer_can_create_a_customer_and_cashier_cannot(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/customers', [
                'name' => 'New Customer',
                'phone' => '0812000000',
                'institution' => 'Masyarakat/Retail',
                'type' => 'Reguler',
            ])
            ->assertCreated()
            ->assertJsonPath('customer.name', 'New Customer');

        $this->actingAs($this->cashier)
            ->postJson('/api/v1/customers', [
                'name' => 'Blocked Customer',
            ])
            ->assertForbidden();
    }

    public function test_invoice_stores_the_chosen_institution(): void
    {
        $this->customer->update(['institutions' => ['Sekolah', 'Masyarakat/Retail']]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['institution' => 'Sekolah']))
            ->assertCreated()
            ->assertJsonPath('invoice.customer.institution', 'Sekolah');

        $this->assertDatabaseHas('invoices', [
            'id' => $response->json('invoice.id'),
            'institution' => 'Sekolah',
        ]);
    }

    public function test_invoice_rejects_institution_outside_customer_labels(): void
    {
        $this->customer->update(['institutions' => ['Sekolah', 'Masyarakat/Retail']]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['institution' => 'Universitas']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('institution');

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_invoice_defaults_to_first_customer_institution(): void
    {
        $this->customer->update(['institutions' => ['Masyarakat/Retail', 'Sekolah']]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();

        $this->assertDatabaseHas('invoices', [
            'id' => $response->json('invoice.id'),
            'institution' => 'Masyarakat/Retail',
        ]);
    }

    public function test_invoice_omitted_institution_falls_back_to_legacy_customer_label(): void
    {
        $this->customer->update(['institutions' => ['Lainnya']]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();

        $this->assertSame(
            'Lainnya',
            Invoice::query()->findOrFail($response->json('invoice.id'))->institution
        );
    }

    public function test_invoice_institution_snapshot_survives_customer_update(): void
    {
        $this->customer->update(['institutions' => ['Sekolah', 'Masyarakat/Retail']]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['institution' => 'Sekolah']))
            ->assertCreated();

        $invoiceId = (string) $response->json('invoice.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/customers/{$this->customer->id}", [
                'name' => 'Jane Customer',
                'institutions' => ['Universitas'],
            ])
            ->assertOk();

        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.customer.institution', 'Sekolah');
    }

    public function test_legacy_invalid_singular_label_request_is_422(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['institution' => 'Lainnya']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('institution');
    }

    public function test_invoice_detail_exposes_product_composition_for_edit(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();

        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => $type->slug,
        ]);

        $this->product->attributeTypes()->sync([$type->id]);
        $this->product->compatibleAttributes()->sync([$attribute->id]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => [$attribute->id]])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $response->json('invoice.id');

        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.product_id', $this->product->id)
            ->assertJsonPath('invoice.orders.0.material_id', $this->material->id)
            ->assertJsonPath('invoice.orders.0.material', 'Vinyl Roll')
            ->assertJsonMissingPath('invoice.orders.0.pricing');
    }

    public function test_invoice_detail_exposes_disabled_composition_flags_with_pivot_ids(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();

        $attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => $type->slug,
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();

        $invoiceId = (string) $response->json('invoice.id');

        // T5 rejects attributes on new lines once the flags are off; flip them after creation.
        $this->product->update([
            'requires_material' => false,
            'uses_attributes' => false,
        ]);
        $this->product->attributeTypes()->sync([$type->id]);
        $this->product->compatibleAttributes()->sync([$attribute->id]);

        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.product_id', $this->product->id)
            ->assertJsonPath('invoice.orders.0.material_id', $this->material->id)
            ->assertJsonMissingPath('invoice.orders.0.pricing');
    }

    public function test_invoice_edit_grandfathers_a_whole_unchanged_line_after_product_change(): void
    {
        $attribute = $this->makeAttribute('Glossy', 'finishing');
        $invoice = $this->invoiceWithAttributes([$attribute->id]);
        $this->makeProductIncompatible(keepMaterial: true);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoice['id']}/items", [
                'items' => [$this->item([
                    'id' => $invoice['order_id'],
                    'selected_attributes' => [$attribute->id],
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.selected_attributes.0', $attribute->id);
    }

    public function test_invoice_edit_rejects_changed_pricing_line_after_product_change(): void
    {
        $attribute = $this->makeAttribute('Glossy', 'finishing');
        $invoice = $this->invoiceWithAttributes([$attribute->id]);
        $this->makeProductIncompatible(keepMaterial: true);

        $otherMaterial = Material::create([
            'name' => 'Incompatible Roll',
            'product_category_id' => $this->material->product_category_id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $otherMaterial->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoice['id']}/items", [
                'items' => [$this->item([
                    'id' => $invoice['order_id'],
                    'material_id' => $otherMaterial->id,
                    'selected_attributes' => [$attribute->id],
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.material_id');
    }

    public function test_invoice_edit_rejects_changed_selection_after_product_change(): void
    {
        $glossy = $this->makeAttribute('Glossy', 'finishing');
        $matte = $this->makeAttribute('Matte', 'finishing');
        $invoice = $this->invoiceWithAttributes([$glossy->id]);
        $this->makeProductIncompatible(keepMaterial: true);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoice['id']}/items", [
                'items' => [$this->item([
                    'id' => $invoice['order_id'],
                    'selected_attributes' => [$matte->id],
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.selected_attributes');
    }

    public function test_invoice_edit_rejects_a_new_incompatible_line(): void
    {
        $attribute = $this->makeAttribute('Glossy', 'finishing');
        $invoice = $this->invoiceWithAttributes([$attribute->id]);
        $this->makeProductIncompatible(keepMaterial: true);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoice['id']}/items", [
                'items' => [$this->item(['selected_attributes' => [$attribute->id]])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.selected_attributes');
    }

    public function test_invoice_edit_grandfathering_ignores_attribute_order_and_client_flags(): void
    {
        $finishing = $this->makeAttribute('Glossy', 'finishing');
        $display = $this->makeAttribute('X-Banner', 'display');
        $invoice = $this->invoiceWithAttributes([$finishing->id, $display->id]);
        $this->makeProductIncompatible(keepMaterial: true);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoice['id']}/items", [
                'inactive_attribute_allowance' => [$finishing->id, $display->id],
                'allow_product_capability' => true,
                'items' => [$this->item([
                    'id' => $invoice['order_id'],
                    'selected_attributes' => [$display->id, $finishing->id],
                    'inactive_attribute_allowance' => [$finishing->id, $display->id],
                    'allow_product_capability' => true,
                ])],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'invoice.orders.0.selected_attributes');
    }

    public function test_invoice_edit_client_skip_flag_cannot_grandfather_a_changed_line(): void
    {
        $attribute = $this->makeAttribute('Glossy', 'finishing');
        $invoice = $this->invoiceWithAttributes([$attribute->id]);
        $this->makeProductIncompatible(keepMaterial: true);

        $otherMaterial = Material::create([
            'name' => 'Incompatible Roll',
            'product_category_id' => $this->material->product_category_id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $otherMaterial->id,
            'branch_id' => $this->branchOne->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoice['id']}/items", [
                'skip_product_capability_checks' => true,
                'items' => [$this->item([
                    'id' => $invoice['order_id'],
                    'material_id' => $otherMaterial->id,
                    'selected_attributes' => [$attribute->id],
                    'skip_product_capability_checks' => true,
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.material_id');
    }

    public function test_invoice_creation_rejects_unknown_product_or_material(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'product_id' => (string) Str::uuid(),
                    'material_id' => null,
                ])],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['material_id' => (string) Str::uuid()])],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.material_id');
    }

    public function test_invoice_creation_rejects_material_from_another_branch(): void
    {
        $otherMaterial = Material::create([
            'name' => 'Other Branch Roll',
            'product_category_id' => $this->material->product_category_id,
            'type' => 'roll',
            'cost' => 20000,
            'price' => 25000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $otherMaterial->id,
            'branch_id' => $this->branchTwo->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['material_id' => $otherMaterial->id])],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.material_id');
    }

    public function test_invoice_creation_rejects_product_from_another_branch(): void
    {
        $foreignProduct = Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Other Branch Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->product->product_category_id,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['product_id' => $foreignProduct->id])],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_id' => 'Produk tidak tersedia di cabang ini.']);
    }

    public function test_invoice_item_update_rejects_product_from_another_branch(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');
        $beforeTotal = (string) Invoice::query()->findOrFail($invoiceId)->grand_total;

        $foreignProduct = Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Other Branch Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->product->product_category_id,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item([
                    'id' => $orderId,
                    'product_id' => $foreignProduct->id,
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_id' => 'Produk tidak tersedia di cabang ini.']);

        $this->assertSame($beforeTotal, (string) Invoice::query()->findOrFail($invoiceId)->grand_total);
    }

    public function test_create_invoice_writes_full_line_snapshot_and_ignores_client_money(): void
    {
        $this->branchOne->update(['reseller_discount_percent' => 10]);
        $this->customer->update(['type' => 'Reseller']);

        $product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Digital Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
        ]);
        $product->materials()->sync([$this->material->id]);

        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 10,
            'discount_percent' => 5,
        ]);

        $this->material->update(['price' => 125000, 'cost' => 50000]);

        $item = $this->item([
            'product_id' => $product->id,
            'quantity' => 10,
            'width' => null,
            'length' => null,
            'unit_price' => '1.00',
            'discount_amount' => '999999.00',
            'reseller_discount_percent' => '99.00',
            'quantity_discount_percent' => '99.00',
            'customer_type' => 'Reguler',
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.unit_price', '112500.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '1068750.00')
            ->assertJsonPath('invoice.orders.0.customer_type', 'Reseller')
            ->assertJsonMissingPath('invoice.orders.0.pricing');

        $this->assertDatabaseHas('orders', [
            'id' => $response->json('invoice.orders.0.id'),
            'product_id' => $product->id,
            'material_id' => $this->material->id,
            'customer_type' => 'Reseller',
            'reseller_discount_percent' => '10.00',
            'quantity_discount_percent' => '5.00',
            'discount_amount' => '181250.00',
            'unit_price' => '112500.00',
            'subtotal' => '1068750.00',
        ]);
    }

    public function test_create_invoice_snapshot_adds_product_base_cost_to_material_cost(): void
    {
        $this->product->update([
            'selling_unit' => 'pcs',
            'price' => '100000.00',
            'cost' => '40000.00',
        ]);
        $this->material->update(['cost' => 25000]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                'width' => null,
                'length' => null,
            ])]]))
            ->assertCreated();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices/'.$created->json('invoice.id'))
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.subtotal', '250000.00')
            ->assertJsonPath('invoice.orders.0.cost', '130000.00')
            ->assertJsonPath('invoice.orders.0.profit', '120000.00');
    }

    public function test_update_invoice_writes_new_snapshots_and_keeps_payment_rows(): void
    {
        $this->branchOne->update(['reseller_discount_percent' => 10]);
        $this->customer->update(['type' => 'Reseller']);

        $invoiceResponse = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $invoiceResponse->json('invoice.id');
        $orderId = (string) $invoiceResponse->json('invoice.orders.0.id');

        $this->actingAs($this->cashier)
            ->postJson("/api/v1/invoices/{$invoiceId}/down-payments", [
                'amount' => 210000,
                'payment_method' => 'Cash',
            ])
            ->assertCreated();

        $paymentId = (string) Payment::query()->where('invoice_id', $invoiceId)->value('id');

        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 10,
            'discount_percent' => 5,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'quantity' => 10])],
            ])
            ->assertOk();

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'customer_type' => 'Reseller',
            'reseller_discount_percent' => '10.00',
            'quantity_discount_percent' => '5.00',
            'discount_amount' => '217500.00',
            'unit_price' => '22500.00',
            'subtotal' => '1282500.00',
        ]);
        $this->assertDatabaseHas('payments', [
            'id' => $paymentId,
            'invoice_id' => $invoiceId,
            'amount' => 210000,
        ]);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_create_invoice_ignores_the_legacy_pricing_id_key(): void
    {
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['pricing_id' => (string) Str::uuid()])],
            ]))
            ->assertCreated()
            ->assertJsonMissingPath('invoice.orders.0.pricing_id')
            ->assertJsonMissingPath('invoice.orders.0.pricing');

        $this->assertDatabaseHas('orders', [
            'id' => $response->json('invoice.orders.0.id'),
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
        ]);
    }

    public function test_invoice_creation_snapshots_design_requirement_and_priority(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'items' => [$this->item()],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.requires_design', true)
            ->assertJsonPath('invoice.orders.0.designer_id', null)
            ->assertJsonPath('invoice.orders.0.design_status', 0)
            ->assertJsonPath('invoice.orders.0.design_approved_at', null)
            ->assertJsonPath('invoice.orders.0.priority', 3);

        $invoice = Invoice::query()->findOrFail($created->json('invoice.id'));

        $this->assertSame(3, (int) $invoice->priority);
        $this->assertNull($invoice->priority_fee_type);
        $this->assertSame('0.00', Decimal::money($invoice->priority_fee));

        $noDesignProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Ready Stock Sticker',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'requires_design' => false,
        ]);
        $noDesignProduct->materials()->sync([$this->material->id]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'items' => [$this->item([
                    'product_id' => $noDesignProduct->id,
                    'width' => null,
                    'length' => null,
                ])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.requires_design', false)
            ->assertJsonPath('invoice.orders.0.design_status', 2)
            ->assertJsonPath('invoice.orders.0.design_approved_at', null)
            ->assertJsonPath('invoice.orders.0.priority', 3);

        $this->assertDatabaseHas('orders', [
            'invoice_id' => $created->json('invoice.id'),
            'requires_design' => false,
            'design_status' => 2,
            'design_approved_at' => null,
            'priority' => 3,
        ]);
    }

    public function test_invoice_creation_defaults_omitted_priority_to_one(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item()]]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.priority', 1);

        $invoice = Invoice::query()->findOrFail($created->json('invoice.id'));

        $this->assertSame(1, (int) $invoice->priority);
        $this->assertNull($invoice->priority_fee_type);
        $this->assertSame('0.00', Decimal::money($invoice->priority_fee));
    }

    public function test_invoice_creation_rejects_priority_outside_one_to_three(): void
    {
        foreach ([0, -1, 4, 5, 6] as $priority) {
            $this->actingAs($this->designer)
                ->postJson('/api/v1/invoices', $this->payload(['priority' => $priority]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('priority');
        }

        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_invoice_creation_applies_percent_priority_fee_on_subtotal_including_design_fee(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 10,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'items' => [$this->item(['design_fee' => 5000])],
            ]))
            ->assertCreated()
            // 300000 material subtotal + 5000 design fee, then 10% urgent fee.
            ->assertJsonPath('invoice.orders.0.subtotal', '305000.00')
            ->assertJsonPath('invoice.grand_total', '335500.00')
            ->assertJsonPath('invoice.accounts_receivable', '335500.00');

        $invoice = Invoice::query()->findOrFail($created->json('invoice.id'));

        $this->assertSame(3, (int) $invoice->priority);
        $this->assertSame('percent', $invoice->priority_fee_type);
        $this->assertSame('10.00', Decimal::money($invoice->priority_fee_value));
        $this->assertSame('30500.00', Decimal::money($invoice->priority_fee));
        $this->assertSame('95500.00', Decimal::money($invoice->total_profit));
    }

    public function test_invoice_creation_applies_flat_priority_fee(): void
    {
        $this->branchOne->update([
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 25000,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['priority' => 2]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '325000.00');

        $invoice = Invoice::query()->findOrFail($created->json('invoice.id'));

        $this->assertSame(2, (int) $invoice->priority);
        $this->assertSame('flat', $invoice->priority_fee_type);
        $this->assertSame('25000.00', Decimal::money($invoice->priority_fee_value));
        $this->assertSame('25000.00', Decimal::money($invoice->priority_fee));
    }

    public function test_invoice_creation_charges_no_fee_for_priority_one_or_a_zero_rate(): void
    {
        $this->branchOne->update([
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 0,
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 10,
        ]);

        foreach ([1, 2] as $priority) {
            $created = $this->actingAs($this->designer)
                ->postJson('/api/v1/invoices', $this->payload(['priority' => $priority]))
                ->assertCreated()
                ->assertJsonPath('invoice.grand_total', '300000.00');

            $invoice = Invoice::query()->findOrFail($created->json('invoice.id'));

            $this->assertSame($priority, (int) $invoice->priority);
            $this->assertNull($invoice->priority_fee_type);
            $this->assertSame('0.00', Decimal::money($invoice->priority_fee_value));
            $this->assertSame('0.00', Decimal::money($invoice->priority_fee));
        }
    }

    public function test_invoice_creation_ignores_client_supplied_priority_fee_fields(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'priority_fee_type' => 'percent',
                'priority_fee_value' => 99,
                'priority_fee' => 999999,
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '325000.00');

        $invoice = Invoice::query()->findOrFail($created->json('invoice.id'));

        $this->assertSame('flat', $invoice->priority_fee_type);
        $this->assertSame('25000.00', Decimal::money($invoice->priority_fee_value));
        $this->assertSame('25000.00', Decimal::money($invoice->priority_fee));
    }

    public function test_invoice_creation_allows_discount_up_to_items_subtotal_plus_priority_fee(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'discount' => 325000,
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '0.00')
            ->assertJsonPath('invoice.accounts_receivable', '0.00');

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'discount' => 325000.01,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('discount')
            ->assertJsonPath('errors.discount.0', 'Diskon tidak boleh melebihi subtotal invoice.');

        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_invoice_creation_gives_every_order_the_invoice_priority(): void
    {
        $this->branchOne->update([
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => 10000,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 2,
                'items' => [
                    $this->item(['priority' => 1]),
                    $this->item(['priority' => 3]),
                ],
            ]))
            ->assertCreated()
            ->assertJsonCount(2, 'invoice.orders')
            ->assertJsonPath('invoice.orders.0.priority', 2)
            ->assertJsonPath('invoice.orders.1.priority', 2)
            // One invoice-level fee, regardless of the number of lines.
            ->assertJsonPath('invoice.grand_total', '610000.00');

        $this->assertSame(
            [2, 2],
            Order::query()
                ->where('invoice_id', $created->json('invoice.id'))
                ->pluck('priority')
                ->map(static fn (mixed $priority): int => (int) $priority)
                ->all()
        );
    }

    public function test_invoice_creation_audits_priority_and_priority_fee(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 10,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['priority' => 3]))
            ->assertCreated();

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $created->json('invoice.id'))
            ->firstOrFail();

        $this->assertSame(3, $log->payload['priority']);
        $this->assertSame('30000.00', $log->payload['priority_fee']);
    }

    public function test_invoice_edit_preserves_design_snapshot_and_unchanged_order_priority(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 2,
                'items' => [$this->item()],
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'designer_id' => $this->designer->id,
            'design_status' => 1,
            'priority' => 3,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.designer_id', $this->designer->id)
            ->assertJsonPath('invoice.grand_total', '300000.00');

        $order = Order::query()->findOrFail($orderId);
        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame($this->designer->id, $order->designer_id);
        $this->assertSame(1, (int) $order->design_status);
        $this->assertNull($order->design_approved_at);
        // The stored line priority is an operational override; an unchanged invoice keeps it.
        $this->assertSame(3, (int) $order->priority);
        $this->assertSame(2, (int) $invoice->priority);
        $this->assertSame('0.00', Decimal::money($invoice->priority_fee));
    }

    public function test_invoice_edit_resets_design_snapshot_for_changed_and_new_lines(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 2,
                'items' => [$this->item()],
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'designer_id' => $this->designer->id,
            'design_status' => 1,
            'priority' => 3,
        ]);

        $designProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Custom Design Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'requires_design' => true,
        ]);
        $designProduct->materials()->sync([$this->material->id]);

        $noDesignProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Ready Stock Sticker',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->material->product_category_id,
            'requires_design' => false,
        ]);
        $noDesignProduct->materials()->sync([$this->material->id]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'product_id' => $designProduct->id])],
            ])
            ->assertOk();

        $changed = Order::query()->findOrFail($orderId);

        $this->assertNull($changed->designer_id);
        $this->assertSame(0, (int) $changed->design_status);
        $this->assertNull($changed->design_approved_at);
        // A retained line keeps its stored priority while the invoice priority is unchanged.
        $this->assertSame(3, (int) $changed->priority);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [
                    $this->item(['id' => $orderId, 'product_id' => $designProduct->id]),
                    $this->item([
                        'product_id' => $noDesignProduct->id,
                        'width' => null,
                        'length' => null,
                    ]),
                ],
            ])
            ->assertOk();

        $newLine = Order::query()
            ->where('invoice_id', $invoiceId)
            ->where('product_id', $noDesignProduct->id)
            ->firstOrFail();

        $this->assertFalse((bool) $newLine->requires_design);
        $this->assertNull($newLine->designer_id);
        $this->assertSame(2, (int) $newLine->design_status);
        $this->assertNull($newLine->design_approved_at);
        // A new line inherits the invoice priority.
        $this->assertSame(2, (int) $newLine->priority);
    }

    public function test_invoice_edit_reprices_an_unchanged_priority_at_current_branch_rates(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 10,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['priority' => 3]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '330000.00');
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->branchOne->update(['priority_urgent_fee_value' => 20]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.grand_total', '360000.00')
            ->assertJsonPath('invoice.accounts_receivable', '360000.00');

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame(3, (int) $invoice->priority);
        $this->assertSame('percent', $invoice->priority_fee_type);
        $this->assertSame('20.00', Decimal::money($invoice->priority_fee_value));
        $this->assertSame('60000.00', Decimal::money($invoice->priority_fee));
    }

    public function test_invoice_edit_changed_priority_syncs_all_order_lines_and_the_invoice_fee(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(), $this->item(['quantity' => 1])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '450000.00');
        $invoiceId = (string) $created->json('invoice.id');
        $firstId = (string) $created->json('invoice.orders.0.id');
        $secondId = (string) $created->json('invoice.orders.1.id');

        $this->branchOne->update([
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 10,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'priority' => 3,
                'items' => [
                    $this->item(['id' => $firstId]),
                    $this->item(['id' => $secondId, 'quantity' => 1]),
                ],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.grand_total', '495000.00')
            ->assertJsonPath('invoice.orders.0.priority', 3)
            ->assertJsonPath('invoice.orders.1.priority', 3);

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame(3, (int) $invoice->priority);
        $this->assertSame('percent', $invoice->priority_fee_type);
        $this->assertSame('10.00', Decimal::money($invoice->priority_fee_value));
        $this->assertSame('45000.00', Decimal::money($invoice->priority_fee));
        $this->assertSame('495000.00', Decimal::money($invoice->accounts_receivable));
    }

    public function test_invoice_edit_rejects_a_priority_change_when_a_line_is_locked(): void
    {
        ['invoice_id' => $invoiceId, 'locked_id' => $lockedId, 'editable_id' => $editableId]
            = $this->invoiceWithLockedAndEditableLines();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'priority' => 3,
                'items' => [
                    $this->item(['id' => $lockedId]),
                    $this->item(['id' => $editableId, 'quantity' => 1]),
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Prioritas invoice tidak dapat diubah karena terdapat item yang sudah dikerjakan.');

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame(1, (int) $invoice->priority);
        $this->assertSame(2, (int) Order::query()->findOrFail($lockedId)->priority);
        $this->assertSame(1, (int) Order::query()->findOrFail($editableId)->priority);
    }

    public function test_invoice_edit_pins_the_priority_fee_when_a_line_is_locked(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 10,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'items' => [$this->item(), $this->item(['quantity' => 1])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '495000.00');
        $invoiceId = (string) $created->json('invoice.id');
        $lockedId = (string) $created->json('invoice.orders.0.id');
        $otherId = (string) $created->json('invoice.orders.1.id');

        Order::query()->whereKey($lockedId)->update(['status' => 1]);
        $this->branchOne->update(['priority_urgent_fee_value' => 20]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [
                    $this->item(['id' => $lockedId]),
                    $this->item(['id' => $otherId, 'quantity' => 1]),
                ],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.grand_total', '495000.00');

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame(3, (int) $invoice->priority);
        $this->assertSame('percent', $invoice->priority_fee_type);
        $this->assertSame('10.00', Decimal::money($invoice->priority_fee_value));
        $this->assertSame('45000.00', Decimal::money($invoice->priority_fee));
        $this->assertSame(1, (int) Order::query()->findOrFail($lockedId)->status);
    }

    public function test_invoice_edit_keeps_zero_fee_for_a_legacy_invoice_with_unchanged_priority(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['priority' => 3]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '300000.00');
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->branchOne->update([
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => 10,
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.grand_total', '300000.00');

        $invoice = Invoice::query()->findOrFail($invoiceId);

        $this->assertSame(3, (int) $invoice->priority);
        $this->assertNull($invoice->priority_fee_type);
        $this->assertSame('0.00', Decimal::money($invoice->priority_fee_value));
        $this->assertSame('0.00', Decimal::money($invoice->priority_fee));
    }

    public function test_invoice_edit_discount_cap_includes_the_priority_fee(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['priority' => 3]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '325000.00');
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Invoice::query()->whereKey($invoiceId)->update(['discount' => 320000]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'discount' => 0,
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.grand_total', '5000.00')
            ->assertJsonPath('invoice.accounts_receivable', '5000.00');

        // The discount stays read-only from the stored invoice.
        $this->assertSame(
            '320000.00',
            Decimal::money(Invoice::query()->findOrFail($invoiceId)->discount)
        );

        Invoice::query()->whereKey($invoiceId)->update(['discount' => 325000.01]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('discount')
            ->assertJsonPath('errors.discount.0', 'Diskon invoice melebihi subtotal item yang baru.');
    }

    public function test_invoice_edit_audits_priority_and_priority_fee(): void
    {
        $this->branchOne->update([
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'priority' => 3,
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk();

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoiceId)
            ->firstOrFail();

        $this->assertSame(1, $log->payload['before']['priority']);
        $this->assertSame('0.00', $log->payload['before']['priority_fee']);
        $this->assertSame(3, $log->payload['after']['priority']);
        $this->assertSame('25000.00', $log->payload['after']['priority_fee']);
    }

    public function test_invoice_edit_ignores_a_per_line_priority(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'priority' => 3])],
            ])
            ->assertOk();

        $this->assertSame(1, (int) Order::query()->findOrFail($orderId)->priority);
        $this->assertSame(1, (int) Invoice::query()->findOrFail($invoiceId)->priority);
    }

    public function test_invoice_edit_rejects_priority_outside_one_to_three(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        foreach ([0, 4] as $priority) {
            $this->actingAs($this->designer)
                ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                    'priority' => $priority,
                    'items' => [$this->item(['id' => $orderId])],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('priority');
        }

        $this->assertSame(1, (int) Invoice::query()->findOrFail($invoiceId)->priority);
    }

    public function test_non_claimant_designer_cannot_evict_a_claim_by_editing_a_changed_line(): void
    {
        ['invoice_id' => $invoiceId, 'order_id' => $orderId] = $this->claimedInvoice();
        $otherDesigner = $this->user('designer', $this->branchOne);

        $this->actingAs($otherDesigner)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item([
                    'id' => $orderId,
                    'product_id' => $this->designProduct('Other Designer Banner')->id,
                ])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Desain sudah diambil oleh '.$this->designer->name.'.');

        $fresh = Order::query()->findOrFail($orderId);
        $this->assertSame($this->designer->id, $fresh->designer_id);
        $this->assertSame(1, (int) $fresh->design_status);
        $this->assertNull($fresh->design_approved_at);
    }

    public function test_claimant_designer_can_edit_a_changed_line_and_clears_the_claim(): void
    {
        ['invoice_id' => $invoiceId, 'order_id' => $orderId] = $this->claimedInvoice();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item([
                    'id' => $orderId,
                    'product_id' => $this->designProduct('Claimant Banner')->id,
                ])],
            ])
            ->assertOk();

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'designer_id' => null,
            'design_status' => 0,
            'design_approved_at' => null,
        ]);
    }

    public function test_manager_can_edit_a_claimed_line_and_clears_the_claim(): void
    {
        ['invoice_id' => $invoiceId, 'order_id' => $orderId] = $this->claimedInvoice();
        $manager = $this->user('manager', $this->branchOne);

        // InvoicePolicy::update is designer-only; exercise the action so the policy stays unchanged.
        $this->actingAs($manager)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", ['items' => [$this->item(['id' => $orderId])]])
            ->assertForbidden();
        app(UpdateInvoiceItems::class)->execute(
            Invoice::query()->findOrFail($invoiceId),
            ['items' => [$this->item([
                'id' => $orderId,
                'product_id' => $this->designProduct('Manager Banner')->id,
            ])]],
            $manager,
        );

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'designer_id' => null,
            'design_status' => 0,
            'design_approved_at' => null,
        ]);
    }

    public function test_non_claimant_designer_cannot_delete_a_claimed_line_by_omitting_it(): void
    {
        ['invoice_id' => $invoiceId, 'order_id' => $orderId] = $this->claimedInvoice();
        $otherDesigner = $this->user('designer', $this->branchOne);

        $this->actingAs($otherDesigner)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", ['items' => [$this->item()]])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Desain sudah diambil oleh '.$this->designer->name.'.');

        $claimed = Order::query()->findOrFail($orderId);
        $this->assertSame($this->designer->id, $claimed->designer_id);
        $this->assertSame(1, (int) $claimed->design_status);
        $this->assertNull($claimed->design_approved_at);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", ['items' => [$this->item()]])
            ->assertOk();

        $this->assertDatabaseMissing('orders', ['id' => $orderId]);
    }

    public function test_non_claimant_designer_can_edit_an_unchanged_line_of_a_claimed_order(): void
    {
        ['invoice_id' => $invoiceId, 'order_id' => $orderId] = $this->claimedInvoice();
        $otherDesigner = $this->user('designer', $this->branchOne);

        $this->actingAs($otherDesigner)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk();

        $fresh = Order::query()->findOrFail($orderId);
        $this->assertSame($this->designer->id, $fresh->designer_id);
        $this->assertSame(1, (int) $fresh->design_status);
        $this->assertNull($fresh->design_approved_at);
    }

    public function test_non_claimant_designer_cannot_change_file_name_or_notes_on_a_claimed_line(): void
    {
        ['invoice_id' => $invoiceId, 'order_id' => $orderId] = $this->claimedInvoice();
        $otherDesigner = $this->user('designer', $this->branchOne);

        foreach ([
            ['file_name' => 'other.pdf'],
            ['notes' => 'other'],
        ] as $payload) {
            $this->actingAs($otherDesigner)
                ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                    'items' => [$this->item(['id' => $orderId] + $payload)],
                ])
                ->assertStatus(409)
                ->assertJsonPath('message', 'Desain sudah diambil oleh '.$this->designer->name.'.');

            $fresh = Order::query()->findOrFail($orderId);
            $this->assertSame('banner.pdf', $fresh->file_name);
            $this->assertSame('Test item', $fresh->notes);
            $this->assertSame(1, (int) $fresh->priority);
        }
    }

    public function test_locked_line_with_a_soft_deleted_product_does_not_block_the_edit(): void
    {
        $legacyProduct = $this->designProduct('Legacy Locked Banner');

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [
                    $this->item(['product_id' => $legacyProduct->id, 'quantity' => 2]),
                    $this->item(['quantity' => 1]),
                ],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $lockedId = (string) $created->json('invoice.orders.0.id');
        $lockedSubtotal = Decimal::money($created->json('invoice.orders.0.subtotal'));

        Order::query()->whereKey($lockedId)->update(['status' => 1]);
        $legacyProduct->delete();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [
                    $this->item(['id' => $lockedId, 'product_id' => $legacyProduct->id]),
                    $this->item(['id' => (string) $created->json('invoice.orders.1.id'), 'quantity' => 3]),
                    $this->item(),
                ],
            ])
            ->assertOk()
            ->assertJsonCount(3, 'invoice.orders');

        $locked = Order::query()->findOrFail($lockedId);

        $this->assertSame($legacyProduct->id, $locked->product_id);
        $this->assertSame($lockedSubtotal, Decimal::money($locked->subtotal));
        $this->assertSame(1, (int) $locked->status);
    }

    public function test_modifying_another_designers_approved_line_returns_the_locked_line_message(): void
    {
        ['invoice_id' => $invoiceId, 'order_id' => $orderId] = $this->claimedInvoice();
        Order::query()->whereKey($orderId)->update(['design_approved_at' => now()]);
        $otherDesigner = $this->user('designer', $this->branchOne);

        $this->actingAs($otherDesigner)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item([
                    'id' => $orderId,
                    'product_id' => $this->designProduct('Approved Banner')->id,
                ])],
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.');

        $fresh = Order::query()->findOrFail($orderId);

        $this->assertSame($this->designer->id, $fresh->designer_id);
        $this->assertNotNull($fresh->design_approved_at);
    }

    public function test_non_claimant_designer_cannot_change_quantity_or_dimensions_on_a_claimed_line(): void
    {
        ['invoice_id' => $invoiceId, 'order_id' => $orderId] = $this->claimedInvoice();
        $otherDesigner = $this->user('designer', $this->branchOne);

        foreach ([
            ['quantity' => 3],
            ['width' => 4],
            ['length' => 5],
        ] as $change) {
            $this->actingAs($otherDesigner)
                ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                    'items' => [$this->item(['id' => $orderId] + $change)],
                ])
                ->assertStatus(409)
                ->assertJsonPath('message', 'Desain sudah diambil oleh '.$this->designer->name.'.');

            $fresh = Order::query()->findOrFail($orderId);

            $this->assertSame(2, (int) $fresh->quantity);
            $this->assertSame(2.0, (float) $fresh->width);
            $this->assertSame(3.0, (float) $fresh->length);
            $this->assertSame($this->designer->id, $fresh->designer_id);
        }
    }

    public function test_invoice_creation_adds_design_fee_and_keeps_it_out_of_production_responses(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['design_fee' => 5000])],
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.design_mode', 'design_service')
            ->assertJsonPath('invoice.orders.0.design_fee', '5000.00')
            // (0 product + 25000 material) * 12 = 300000, plus the flat design fee.
            ->assertJsonPath('invoice.orders.0.subtotal', '305000.00')
            ->assertJsonPath('invoice.orders.0.unit_price', '25000.00')
            ->assertJsonPath('invoice.grand_total', '305000.00');

        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_fee', '5000.00')
            ->assertJsonPath('invoice.orders.0.cost', '240000.00')
            ->assertJsonPath('invoice.orders.0.profit', '65000.00');

        foreach ([
            "/api/v1/invoices/{$invoiceId}",
            "/api/v1/invoices/{$invoiceId}/ticket",
        ] as $endpoint) {
            $this->actingAs($this->user('production', $this->branchOne))
                ->getJson($endpoint)
                ->assertOk()
                ->assertJsonMissingPath('invoice.orders.0.design_fee')
                ->assertJsonMissingPath('invoice.orders.0.unit_cost')
                ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown');
        }
    }

    /**
     * Creates an invoice whose first line already started production and whose second line is pending.
     *
     * @return array{invoice_id: string, locked_id: string, editable_id: string}
     */
    private function invoiceWithLockedAndEditableLines(): array
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [
                    $this->item(['quantity' => 2]),
                    $this->item(['quantity' => 1]),
                ],
            ]))
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $lockedId = (string) $created->json('invoice.orders.0.id');
        $editableId = (string) $created->json('invoice.orders.1.id');

        Order::query()->whereKey($lockedId)->update([
            'status' => 1,
            'operator_id' => $this->cashier->id,
            'pickup_status' => 1,
            'pickup_date' => '2026-12-20',
            'unit_price' => '12345.00',
            'subtotal' => '24690.00',
            'cost' => '9999.00',
            'profit' => '14691.00',
            'discount_amount' => '111.00',
            'requires_design' => true,
            'design_mode' => 'design_service',
            'design_status' => 1,
            'designer_id' => $this->designer->id,
            'design_approved_at' => '2026-12-10 08:00:00',
            'priority' => 2,
        ]);

        return ['invoice_id' => $invoiceId, 'locked_id' => $lockedId, 'editable_id' => $editableId];
    }

    /**
     * @return array{invoice_id: string, order_id: string}
     */
    private function claimedInvoice(): array
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload())
            ->assertCreated();
        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'designer_id' => $this->designer->id,
            'design_status' => 1,
        ]);

        return ['invoice_id' => $invoiceId, 'order_id' => $orderId];
    }

    private function designProduct(string $name): Product
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => $name,
            'selling_unit' => 'm2',
            'product_category_id' => $this->material->product_category_id,
            'requires_design' => true,
        ]);
        $product->materials()->sync([$this->material->id]);

        return $product;
    }

    private function makeAttribute(string $name, string $type): Attribute
    {
        return Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => $name,
            'type' => $type,
        ]);
    }

    /**
     * @param  list<string>  $attributeIds
     * @return array{id: string, order_id: string}
     */
    private function invoiceWithAttributes(array $attributeIds): array
    {
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item(['selected_attributes' => $attributeIds])],
            ]))
            ->assertCreated();

        return [
            'id' => (string) $response->json('invoice.id'),
            'order_id' => (string) $response->json('invoice.orders.0.id'),
        ];
    }

    private function makeProductIncompatible(bool $keepMaterial = false): void
    {
        $this->product->update([
            'requires_material' => $keepMaterial,
            'uses_attributes' => false,
        ]);

        if (! $keepMaterial) {
            $this->product->materials()->sync([]);
        }

        $this->product->attributeTypes()->sync([]);
        $this->product->compatibleAttributes()->sync([]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'discount' => 0,
            'deadline' => now()->addDay()->toDateString(),
            'source' => 'Offline',
            'items' => [$this->item()],
        ], $overrides);
    }

    private function item(array $overrides = []): array
    {
        return array_merge([
            'product_id' => $this->product->id,
            'material_id' => $this->material->id,
            'file_name' => 'banner.pdf',
            'notes' => 'Test item',
            'quantity' => 2,
            'width' => 2,
            'length' => 3,
            // Legacy clients may still send machine_id; it must be ignored.
            'machine_id' => (string) Str::uuid(),
            'is_manual_price' => false,
        ], $overrides);
    }
}
