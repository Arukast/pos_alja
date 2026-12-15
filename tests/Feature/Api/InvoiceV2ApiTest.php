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
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\QuotePricingService;
use App\Support\Decimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class InvoiceV2ApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $designer;

    private User $otherDesigner;

    private User $branchlessDesigner;

    private User $cashier;

    private User $owner;

    private User $manager;

    private User $production;

    private Customer $customer;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->designer = $this->user('designer', $this->branchOne);
        $this->otherDesigner = $this->user('designer', $this->branchTwo);
        $this->branchlessDesigner = $this->user('designer', null);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->customer = Customer::create([
            'name' => 'Invoice V2 Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $this->category = ProductCategory::create(['name' => 'Invoice V2 Category']);
    }

    public function test_guest_invoice_create_and_item_update_require_authentication(): void
    {
        $invoice = $this->createBaseInvoice();
        $order = Order::query()->where('invoice_id', $invoice->id)->firstOrFail();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/invoices', [])->assertUnauthorized();
        $this->putJson("/api/v1/invoices/{$invoice->id}/items", [
            'items' => [$this->item($order->product_id, ['id' => $order->id])],
        ])->assertUnauthorized();
    }

    public function test_wrong_roles_and_branchless_designer_are_forbidden_for_invoice_create_and_update(): void
    {
        $product = $this->product();
        $payload = $this->payload([$this->item($product->id)]);

        foreach ([
            $this->cashier,
            $this->owner,
            $this->manager,
            $this->production,
            $this->branchlessDesigner,
        ] as $actor) {
            $this->actingAs($actor)->postJson('/api/v1/invoices', $payload)->assertForbidden();
        }

        $invoice = $this->createBaseInvoice();
        $order = Order::query()->where('invoice_id', $invoice->id)->firstOrFail();

        foreach ([
            $this->cashier,
            $this->owner,
            $this->manager,
            $this->production,
            $this->branchlessDesigner,
        ] as $actor) {
            $this->actingAs($actor)
                ->putJson("/api/v1/invoices/{$invoice->id}/items", [
                    'items' => [$this->item($order->product_id, ['id' => $order->id])],
                ])
                ->assertForbidden();
        }
    }

    public function test_cross_branch_product_is_rejected_on_create_and_update(): void
    {
        $foreign = $this->product(['branch_id' => $this->branchTwo->id]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([$this->item($foreign->id)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.product_id' => 'Produk tidak tersedia di cabang ini.',
            ]);

        $invoice = $this->createBaseInvoice();
        $order = Order::query()->where('invoice_id', $invoice->id)->firstOrFail();

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoice->id}/items", [
                'items' => [$this->item($foreign->id, ['id' => $order->id])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.product_id' => 'Produk tidak tersedia di cabang ini.',
            ]);
    }

    public function test_invalid_variant_sides_and_page_count_are_validation_errors(): void
    {
        $product = $this->product();
        $invoice = $this->createBaseInvoice();
        $order = Order::query()->where('invoice_id', $invoice->id)->firstOrFail();

        $cases = [
            [['variant_id' => 'not-a-uuid'], 'variant_id'],
            [['variant_id' => (string) Str::uuid()], 'variant_id'],
            [['sides' => 3], 'sides'],
            [['page_count' => 0], 'page_count'],
            [['page_count' => 'abc'], 'page_count'],
        ];

        foreach ($cases as [$override, $field]) {
            $this->actingAs($this->designer)
                ->postJson('/api/v1/invoices', $this->payload([
                    $this->item($product->id, $override),
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors("items.0.{$field}");

            $this->actingAs($this->designer)
                ->putJson("/api/v1/invoices/{$invoice->id}/items", [
                    'items' => [$this->item($product->id, ['id' => $order->id] + $override)],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors("items.0.{$field}");
        }
    }

    public function test_happy_create_invoice_with_variant_sides_pages_and_setup_fee_matches_quote(): void
    {
        $product = $this->product([
            'price' => '10000.00',
            'cost' => '4000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
            'setup_fee' => '2500.00',
            'setup_cost' => '1000.00',
        ]);
        $variant = $this->variant($product, [
            'name' => 'XL',
            'price_delta' => '1000.00',
            'cost_delta' => '500.00',
        ]);

        $quotePayload = [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'quantity' => 2,
            'sides' => 2,
            'page_count' => 4,
        ];

        $this->actingAs($this->designer)
            ->postJson('/api/v1/quotes', $quotePayload)
            ->assertOk()
            ->assertJsonPath('quote.unit_price', '31000.00')
            ->assertJsonPath('quote.subtotal', '64500.00')
            ->assertJsonPath('quote.setup_fee', '2500.00')
            ->assertJsonPath('quote.sides', 2)
            ->assertJsonPath('quote.page_count', 4)
            ->assertJsonPath('quote.variant_id', $variant->id);

        $serviceQuote = app(QuotePricingService::class)->calculate(array_merge($quotePayload, [
            'material_id' => null,
            'selected_attributes' => [],
            'attribute_quantities' => [],
            'customer_type' => 'Reguler',
            'branch_id' => $this->branchOne->id,
            'width' => 0.0,
            'length' => 0.0,
        ]));

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'variant_id' => $variant->id,
                    'sides' => 2,
                    'page_count' => 4,
                    'quantity' => 2,
                ]),
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.grand_total', '64500.00')
            ->assertJsonPath('invoice.orders.0.unit_price', '31000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '64500.00')
            ->assertJsonPath('invoice.orders.0.variant_id', $variant->id)
            ->assertJsonPath('invoice.orders.0.variant_name', 'XL')
            ->assertJsonPath('invoice.orders.0.sides', 2)
            ->assertJsonPath('invoice.orders.0.page_count', 4)
            ->assertJsonPath('invoice.orders.0.setup_fee', '2500.00');

        $order = Order::query()->findOrFail($created->json('invoice.orders.0.id'));
        $invoice = Invoice::query()->findOrFail($created->json('invoice.id'));

        $this->assertSame($variant->id, $order->variant_id);
        $this->assertSame('XL', $order->variant_name);
        $this->assertSame(2, $order->sides);
        $this->assertSame(4, $order->page_count);
        $this->assertSame('2500.00', Decimal::money($order->setup_fee));
        $this->assertSame($serviceQuote['cost'], Decimal::money($order->cost));
        $this->assertSame('64500.00', Decimal::money($invoice->grand_total));
        $this->assertSame($serviceQuote['cost'], Decimal::money($invoice->total_cost));

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.cost', '26000.00')
            ->assertJsonPath('invoice.orders.0.profit', '38500.00')
            ->assertJsonPath('invoice.total_cost', '26000.00')
            ->assertJsonPath('invoice.total_profit', '38500.00');
    }

    public function test_manual_price_invoice_persists_v2_snapshot_columns(): void
    {
        $product = $this->product([
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
            'setup_fee' => '2500.00',
        ]);
        $variant = $this->variant($product, ['name' => 'XL', 'price_delta' => '1000.00']);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'variant_id' => $variant->id,
                    'sides' => 2,
                    'page_count' => 4,
                    'quantity' => 2,
                    'is_manual_price' => true,
                    'unit_price' => 50000,
                    'cost' => 20000,
                ]),
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '100000.00')
            ->assertJsonPath('invoice.orders.0.is_manual_price', true)
            ->assertJsonPath('invoice.orders.0.variant_id', $variant->id)
            ->assertJsonPath('invoice.orders.0.variant_name', 'XL')
            ->assertJsonPath('invoice.orders.0.sides', 2)
            ->assertJsonPath('invoice.orders.0.page_count', 4)
            ->assertJsonPath('invoice.orders.0.setup_fee', '2500.00');

        $this->assertDatabaseHas('orders', [
            'id' => $created->json('invoice.orders.0.id'),
            'variant_id' => $variant->id,
            'variant_name' => 'XL',
            'sides' => 2,
            'page_count' => 4,
            'setup_fee' => '2500.00',
            'unit_price' => '50000.00',
            'cost' => '40000.00',
            'is_manual_price' => true,
        ]);
    }

    public function test_variant_is_required_on_invoice_creation_when_product_has_active_variants(): void
    {
        $product = $this->product();
        $this->variant($product, ['name' => 'XL']);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([$this->item($product->id)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.variant_id' => 'Varian wajib dipilih untuk produk ini.',
            ]);
    }

    public function test_allow_multiple_and_required_attribute_types_are_enforced_on_invoices(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $type->update(['allow_multiple' => true]);
        $product = $this->product(['uses_attributes' => true]);
        $first = $this->attribute('Glossy', ['type' => $type->slug]);
        $second = $this->attribute('Matte', ['type' => $type->slug]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'selected_attributes' => [$first->id, $second->id],
                ]),
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.selected_attributes', [$first->id, $second->id]);

        $this->assertCount(2, $created->json('invoice.orders.0.selected_attributes'));

        $type->update(['allow_multiple' => false]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'selected_attributes' => [$first->id, $second->id],
                ]),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.selected_attributes' => 'Setiap item hanya dapat memilih satu opsi per jenis atribut.',
            ]);

        $requiredProduct = $this->product(['uses_attributes' => true]);
        $requiredProduct->attributeTypes()->sync([$type->id => ['is_required' => true]]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($requiredProduct->id),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.selected_attributes' => "Tipe atribut {$type->name} wajib dipilih untuk produk ini.",
            ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($requiredProduct->id, [
                    'selected_attributes' => [$first->id],
                ]),
            ]))
            ->assertCreated();
    }

    public function test_meter_lari_and_m2_geometry_errors_keep_existing_invoice_mapping(): void
    {
        $m2Product = $this->product([
            'selling_unit' => 'm2',
            'price' => '10000.00',
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($m2Product->id, ['width' => null, 'length' => null]),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');

        $meterProduct = $this->product([
            'selling_unit' => 'meter_lari',
            'fixed_roll_width' => '0.6000',
            'price' => '10000.00',
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($meterProduct->id, ['length' => null]),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.product_id');

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($meterProduct->id, ['length' => 5, 'quantity' => 2]),
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '100000.00');
    }

    public function test_changed_line_updates_v2_fields_and_recalculates(): void
    {
        $product = $this->product([
            'price' => '10000.00',
            'cost' => '4000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
            'setup_fee' => '1000.00',
        ]);
        $first = $this->variant($product, ['name' => 'A', 'price_delta' => '1000.00']);
        $second = $this->variant($product, ['name' => 'B', 'price_delta' => '3000.00']);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'variant_id' => $first->id,
                    'quantity' => 1,
                ]),
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '12000.00');

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, [
                    'id' => $orderId,
                    'variant_id' => $second->id,
                    'sides' => 2,
                    'page_count' => 2,
                    'quantity' => 2,
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.variant_id', $second->id)
            ->assertJsonPath('invoice.orders.0.variant_name', 'B')
            ->assertJsonPath('invoice.orders.0.sides', 2)
            ->assertJsonPath('invoice.orders.0.page_count', 2)
            ->assertJsonPath('invoice.orders.0.setup_fee', '1000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '37000.00')
            ->assertJsonPath('invoice.grand_total', '37000.00');

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'variant_id' => $second->id,
            'variant_name' => 'B',
            'sides' => 2,
            'page_count' => 2,
            'setup_fee' => '1000.00',
            'subtotal' => '37000.00',
        ]);
    }

    public function test_locked_line_rejects_changed_variant_sides_and_page_count(): void
    {
        $product = $this->product([
            'supports_double_sided' => true,
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
        ]);
        $first = $this->variant($product, ['name' => 'A']);
        $second = $this->variant($product, ['name' => 'B']);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, ['variant_id' => $first->id]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');
        Order::query()->whereKey($orderId)->update(['status' => 1]);

        $baseline = [
            'id' => $orderId,
            'variant_id' => $first->id,
            'sides' => 1,
            'page_count' => 1,
        ];

        foreach ([
            ['variant_id' => $second->id],
            ['sides' => 2],
            ['page_count' => 2],
        ] as $change) {
            $this->actingAs($this->designer)
                ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                    'items' => [$this->item($product->id, array_merge($baseline, $change))],
                ])
                ->assertStatus(409)
                ->assertJsonPath(
                    'message',
                    'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.'
                );

            $order = Order::query()->findOrFail($orderId);

            $this->assertSame($first->id, $order->variant_id);
            $this->assertSame(1, $order->sides);
            $this->assertSame(1, $order->page_count);
            $this->assertSame(1, $order->status);
        }
    }

    public function test_locked_legacy_line_with_omitted_defaults_passes_and_is_preserved_verbatim(): void
    {
        $product = $this->product();
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'status' => 1,
            'unit_price' => '12345.00',
            'subtotal' => '24690.00',
            'cost' => '9999.00',
            'profit' => '14691.00',
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, ['id' => $orderId])],
            ])
            ->assertOk();

        $order = Order::query()->findOrFail($orderId);

        $this->assertSame(1, $order->status);
        $this->assertSame('12345.00', Decimal::money($order->unit_price));
        $this->assertSame('24690.00', Decimal::money($order->subtotal));
        $this->assertSame('9999.00', Decimal::money($order->cost));
        $this->assertNull($order->variant_id);
        $this->assertSame(1, $order->sides);
        $this->assertSame(1, $order->page_count);
    }

    public function test_locked_v2_line_with_exact_stored_fields_passes_and_is_preserved_verbatim(): void
    {
        $product = $this->product([
            'supports_double_sided' => true,
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
        ]);
        $variant = $this->variant($product, ['name' => 'XL', 'price_delta' => '1000.00']);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'variant_id' => $variant->id,
                    'sides' => 2,
                    'page_count' => 2,
                ]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        Order::query()->whereKey($orderId)->update([
            'status' => 1,
            'unit_price' => '12345.00',
            'subtotal' => '24690.00',
            'cost' => '9999.00',
            'profit' => '14691.00',
        ]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, [
                    'id' => $orderId,
                    'variant_id' => $variant->id,
                    'sides' => 2,
                    'page_count' => 2,
                ])],
            ])
            ->assertOk();

        $order = Order::query()->findOrFail($orderId);

        $this->assertSame(1, $order->status);
        $this->assertSame('24690.00', Decimal::money($order->subtotal));
        $this->assertSame($variant->id, $order->variant_id);
        $this->assertSame('XL', $order->variant_name);
        $this->assertSame(2, $order->sides);
        $this->assertSame(2, $order->page_count);
    }

    public function test_unchanged_line_grandfathers_inactive_variant_attributes_and_type(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $product = $this->product([
            'price' => '10000.00',
            'cost' => '4000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
            'setup_fee' => '500.00',
            'uses_attributes' => true,
        ]);
        $variant = $this->variant($product, ['name' => 'XL', 'price_delta' => '1000.00']);
        $attribute = $this->attribute('Glossy', ['type' => $type->slug, 'price' => '500.00']);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'variant_id' => $variant->id,
                    'sides' => 2,
                    'page_count' => 2,
                    'quantity' => 1,
                    'selected_attributes' => [$attribute->id],
                ]),
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '17000.00');

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $variant->update(['is_active' => false]);
        $attribute->update(['is_active' => false]);
        $type->update(['is_active' => false]);
        $product->update(['price' => '12000.00']);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, [
                    'id' => $orderId,
                    'variant_id' => $variant->id,
                    'sides' => 2,
                    'page_count' => 2,
                    'quantity' => 1,
                    'selected_attributes' => [$attribute->id],
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.variant_id', $variant->id)
            ->assertJsonPath('invoice.orders.0.variant_name', 'XL')
            ->assertJsonPath('invoice.orders.0.sides', 2)
            ->assertJsonPath('invoice.orders.0.page_count', 2)
            ->assertJsonPath('invoice.orders.0.setup_fee', '500.00')
            ->assertJsonPath('invoice.orders.0.selected_attributes', [$attribute->id])
            ->assertJsonPath('invoice.orders.0.subtotal', '20000.00');
    }

    public function test_unchanged_line_without_variant_survives_product_adding_active_variant(): void
    {
        $product = $this->product();

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id),
            ]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '1000.00');

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->variant($product, ['name' => 'New Variant', 'price_delta' => '500.00']);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, ['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.variant_id', null)
            ->assertJsonPath('invoice.orders.0.subtotal', '1000.00');
    }

    public function test_changed_line_with_inactive_variant_returns_422_on_variant_id(): void
    {
        $product = $this->product();
        $variant = $this->variant($product, ['name' => 'A']);
        $this->variant($product, ['name' => 'B']);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, ['variant_id' => $variant->id]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');
        $variant->update(['is_active' => false]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, [
                    'id' => $orderId,
                    'variant_id' => $variant->id,
                    'quantity' => 2,
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.variant_id' => 'Varian tidak aktif atau tidak ditemukan.',
            ]);
    }

    public function test_changed_line_with_inactive_attribute_returns_422(): void
    {
        $product = $this->product(['uses_attributes' => true]);
        $attribute = $this->attribute('Glossy');

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, ['selected_attributes' => [$attribute->id]]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');
        $attribute->update(['is_active' => false]);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, [
                    'id' => $orderId,
                    'selected_attributes' => [$attribute->id],
                    'quantity' => 2,
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.selected_attributes');
    }

    public function test_changed_line_with_duplicate_type_returns_422_when_allow_multiple_is_false(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $type->update(['allow_multiple' => false]);
        $product = $this->product(['uses_attributes' => true]);
        $first = $this->attribute('Glossy', ['type' => $type->slug]);
        $second = $this->attribute('Matte', ['type' => $type->slug]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, ['selected_attributes' => [$first->id]]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, [
                    'id' => $orderId,
                    'selected_attributes' => [$first->id, $second->id],
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.selected_attributes' => 'Setiap item hanya dapat memilih satu opsi per jenis atribut.',
            ]);
    }

    public function test_changed_line_missing_required_attribute_type_returns_422(): void
    {
        $type = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $product = $this->product(['uses_attributes' => true]);
        $product->attributeTypes()->sync([$type->id => ['is_required' => true]]);
        $attribute = $this->attribute('Glossy', ['type' => $type->slug]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, ['selected_attributes' => [$attribute->id]]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, [
                    'id' => $orderId,
                    'selected_attributes' => [],
                ])],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'items.0.selected_attributes' => "Tipe atribut {$type->name} wajib dipilih untuk produk ini.",
            ]);
    }

    public function test_invoice_audit_snapshots_include_v2_non_money_fields(): void
    {
        $product = $this->product([
            'supports_double_sided' => true,
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
        ]);
        $first = $this->variant($product, ['name' => 'A']);
        $second = $this->variant($product, ['name' => 'B']);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'variant_id' => $first->id,
                    'sides' => 2,
                    'page_count' => 2,
                ]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $createLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Order::class)
            ->where('model_id', $orderId)
            ->firstOrFail();

        $this->assertSame($first->id, $createLog->payload['variant_id']);
        $this->assertSame('A', $createLog->payload['variant_name']);
        $this->assertSame(2, $createLog->payload['sides']);
        $this->assertSame(2, $createLog->payload['page_count']);

        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item($product->id, [
                    'id' => $orderId,
                    'variant_id' => $second->id,
                    'sides' => 2,
                    'page_count' => 2,
                ])],
            ])
            ->assertOk();

        $updateLog = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoiceId)
            ->firstOrFail();

        $before = $updateLog->payload['before']['orders'][0];
        $after = $updateLog->payload['after']['orders'][0];

        $this->assertSame($first->id, $before['variant_id']);
        $this->assertSame('A', $before['variant_name']);
        $this->assertSame(2, $before['sides']);
        $this->assertSame(2, $before['page_count']);
        $this->assertSame($second->id, $after['variant_id']);
        $this->assertSame('B', $after['variant_name']);
        $this->assertSame(2, $after['sides']);
        $this->assertSame(2, $after['page_count']);
    }

    public function test_production_invoice_and_ticket_responses_are_free_of_v2_money_keys(): void
    {
        $product = $this->product([
            'price' => '1000.00',
            'cost' => '500.00',
            'setup_fee' => '500.00',
            'setup_cost' => '200.00',
            'min_charge_amount' => '100.00',
            'supports_double_sided' => true,
            'supports_pages' => true,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
        ]);
        $variant = $this->variant($product, ['name' => 'XL', 'price_delta' => '100.00']);
        $bomMaterial = Material::create([
            'name' => 'Production BOM',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'price' => 200,
            'cost' => 100,
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, [
                    'variant_id' => $variant->id,
                    'sides' => 2,
                    'page_count' => 2,
                    'quantity' => 2,
                ]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');

        foreach ([
            "/api/v1/invoices/{$invoiceId}",
            "/api/v1/invoices/{$invoiceId}/ticket",
        ] as $endpoint) {
            $response = $this->actingAs($this->production)
                ->getJson($endpoint)
                ->assertOk()
                ->assertJsonMissingPath('invoice.grand_total')
                ->assertJsonMissingPath('invoice.total_cost')
                ->assertJsonMissingPath('invoice.total_profit')
                ->assertJsonMissingPath('invoice.accounts_receivable')
                ->assertJsonMissingPath('invoice.discount')
                ->assertJsonMissingPath('invoice.dp_amount')
                ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown');

            foreach ([
                'unit_price',
                'subtotal',
                'cost',
                'profit',
                'design_fee',
                'setup_fee',
                'setup_cost',
                'bom_sell',
                'bom_cost',
                'min_charge_amount',
                'applied_unit_price',
                'tier_pricing_mode',
                'price_delta',
                'cost_delta',
                'discount_amount',
            ] as $moneyKey) {
                $response->assertJsonMissingPath("invoice.orders.0.{$moneyKey}");
            }
        }
    }

    public function test_designer_breakdown_omits_bom_cost_while_owner_and_manager_keep_it(): void
    {
        $product = $this->product([
            'price' => '1000.00',
            'cost' => '500.00',
        ]);
        $bomMaterial = Material::create([
            'name' => 'Breakdown BOM',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'price' => 300,
            'cost' => 100,
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1.0000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, ['quantity' => 2]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');

        $designerBreakdown = $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.variant_id', null)
            ->assertJsonPath('invoice.orders.0.sides', 1)
            ->assertJsonPath('invoice.orders.0.page_count', 1)
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_sell', '600.00')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown.bom_cost')
            ->json('invoice.orders.0.pricing_breakdown');

        $this->assertSame('2600.00', $designerBreakdown['base_amount']);
        $this->assertArrayNotHasKey('bom_cost', $designerBreakdown);

        foreach ([$this->owner, $this->manager] as $actor) {
            $this->actingAs($actor)
                ->getJson("/api/v1/invoices/{$invoiceId}")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_sell', '600.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.bom_cost', '200.00');
        }
    }

    public function test_designer_order_resource_keeps_setup_fee_and_cashier_hides_breakdown_in_detail(): void
    {
        $product = $this->product([
            'price' => '1000.00',
            'cost' => '500.00',
            'setup_fee' => '300.00',
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id, ['quantity' => 1]),
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.setup_fee', '300.00')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit');

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $items, array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'discount' => 0,
            'items' => $items,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function item(string $productId, array $overrides = []): array
    {
        return array_merge([
            'product_id' => $productId,
            'material_id' => null,
            'quantity' => 1,
            'width' => null,
            'length' => null,
            'is_manual_price' => false,
        ], $overrides);
    }

    private function createBaseInvoice(): Invoice
    {
        $product = $this->product();
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                $this->item($product->id),
            ]))
            ->assertCreated();

        return Invoice::query()->findOrFail($created->json('invoice.id'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function product(array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'branch_id' => $this->branchOne->id,
            'name' => 'Invoice V2 Product '.Str::random(4),
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
            'price' => '1000.00',
            'cost' => '500.00',
            'requires_material' => false,
            'requires_design' => false,
            'uses_attributes' => false,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function variant(Product $product, array $overrides = []): ProductVariant
    {
        return ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'name' => 'Variant '.Str::random(4),
            'sku' => null,
            'price_delta' => '0.00',
            'cost_delta' => '0.00',
            'material_id' => null,
            'sort_order' => 0,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function attribute(string $name, array $overrides = []): Attribute
    {
        return Attribute::create(array_merge([
            'branch_id' => $this->branchOne->id,
            'name' => $name,
            'type' => 'finishing',
            'price' => '100.00',
            'cost' => '50.00',
            'is_active' => true,
        ], $overrides));
    }
}
