<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Modules\Sales\Actions\CreateInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttributeQuantityInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $designer;

    private User $owner;

    private Customer $customer;

    private Product $product;

    private Material $material;

    private Attribute $attribute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'Attribute Invoice Branch',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->designer = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $this->branch->id,
        ]);
        $this->owner = User::factory()->create([
            'role' => 'owner',
            'branch_id' => null,
        ]);

        $this->customer = Customer::create([
            'name' => 'Attribute Invoice Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create([
            'name' => 'Attribute Invoice Category',
        ]);

        $this->product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Quantity Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
            'price' => '1000.00',
            'cost' => '500.00',
        ]);

        $this->material = Material::create([
            'name' => 'Main Roll',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'price' => 2000,
            'cost' => 1000,
        ]);
        $this->product->materials()->sync([$this->material->id]);

        MaterialBranchStock::create([
            'material_id' => $this->material->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Laminating',
            'type' => 'finishing',
            'price' => 1500,
            'cost' => 700,
            'is_active' => true,
        ]);
    }

    public function test_create_invoice_stores_counts_and_recomputes_price(): void
    {
        $item = $this->item([
            'attribute_quantities' => [$this->attribute->id => 3],
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertCreated()
            // 1000 product + 2000 material + 3 x 1500 attribute.
            ->assertJsonPath('invoice.orders.0.unit_price', '7500.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '7500.00')
            ->assertJsonPath('invoice.orders.0.attribute_quantities', [$this->attribute->id => 3])
            ->assertJsonMissingPath('invoice.orders.0.unit_cost')
            ->assertJsonMissingPath('invoice.orders.0.cost')
            ->assertJsonMissingPath('invoice.orders.0.profit');

        $order = Order::query()->findOrFail($response->json('invoice.orders.0.id'));

        $this->assertSame([$this->attribute->id => 3], $order->attribute_quantities);

        // Owner sees scaled cost: 500 product + 1000 material + 3 x 700 attribute.
        $this->actingAs($this->owner)
            ->getJson('/api/v1/invoices/'.$response->json('invoice.id'))
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.cost', '3600.00')
            ->assertJsonPath('invoice.orders.0.profit', '3900.00');
    }

    public function test_manual_client_price_cannot_override_scaled_attribute_price(): void
    {
        $item = $this->item([
            'attribute_quantities' => [$this->attribute->id => 3],
            'unit_price' => '1.00',
            'cost' => '1.00',
        ]);

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$item]]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.unit_price', '7500.00');

        $this->assertDatabaseHas('orders', [
            'id' => $response->json('invoice.orders.0.id'),
            'unit_price' => '7500.00',
            'cost' => '3600.00',
            'subtotal' => '7500.00',
            'is_manual_price' => false,
        ]);
    }

    public function test_edit_without_counts_preserves_persisted_counts_and_price(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                'attribute_quantities' => [$this->attribute->id => 3],
            ])]]))
            ->assertCreated();

        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.unit_price', '7500.00')
            ->assertJsonPath('invoice.orders.0.attribute_quantities', [$this->attribute->id => 3]);

        $order = Order::query()->findOrFail($orderId);

        $this->assertSame([$this->attribute->id => 3], $order->attribute_quantities);
        $this->assertSame(7500.0, (float) $order->unit_price);
    }

    public function test_edit_with_changed_count_reprices(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                'attribute_quantities' => [$this->attribute->id => 3],
            ])]]))
            ->assertCreated();

        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [$this->item([
                    'id' => $orderId,
                    'attribute_quantities' => [$this->attribute->id => 2],
                ])],
            ])
            ->assertOk()
            // 1000 product + 2000 material + 2 x 1500 attribute.
            ->assertJsonPath('invoice.orders.0.unit_price', '6000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '6000.00')
            ->assertJsonPath('invoice.orders.0.attribute_quantities', [$this->attribute->id => 2])
            ->assertJsonPath('invoice.grand_total', '6000.00');

        $order = Order::query()->findOrFail($orderId);

        $this->assertSame([$this->attribute->id => 2], $order->attribute_quantities);
    }

    public function test_invalid_item_count_returns_422(): void
    {
        foreach (['3', 0, 1001, 1.5] as $invalid) {
            $this->actingAs($this->designer)
                ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                    'attribute_quantities' => [$this->attribute->id => $invalid],
                ])]]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('items.0.attribute_quantities.'.$this->attribute->id);
        }

        $unselected = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Unselected Finishing',
            'type' => 'finishing',
            'price' => 2500,
            'cost' => 1200,
            'is_active' => true,
        ]);

        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                'attribute_quantities' => [$unselected->id => 2],
            ])]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.attribute_quantities');

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                'attribute_quantities' => [$this->attribute->id => 3],
            ])]]))
            ->assertCreated();

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [$this->item([
                    'id' => $created->json('invoice.orders.0.id'),
                    'attribute_quantities' => [$this->attribute->id => '2'],
                ])],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.attribute_quantities.'.$this->attribute->id);
    }

    public function test_create_rejects_duplicate_selected_attribute_ids(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                'selected_attributes' => [$this->attribute->id, $this->attribute->id],
            ])]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.selected_attributes.1');
    }

    public function test_create_persists_lowercased_selected_attribute_ids(): void
    {
        $invoice = $this->app->make(CreateInvoice::class)->execute($this->payload([
            'items' => [$this->item([
                'selected_attributes' => [Str::upper($this->attribute->id)],
            ])],
        ]), $this->designer);

        $this->assertSame(
            [$this->attribute->id],
            $invoice->orders()->firstOrFail()->selected_attributes
        );
    }

    public function test_edit_without_counts_drops_keys_for_removed_attributes(): void
    {
        $removed = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Removed Cut',
            'type' => 'cut',
            'price' => 500,
            'cost' => 200,
            'is_active' => true,
        ]);

        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                'selected_attributes' => [$this->attribute->id, $removed->id],
                'attribute_quantities' => [$this->attribute->id => 3, $removed->id => 2],
            ])]]))
            ->assertCreated();

        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->designer)
            ->putJson('/api/v1/invoices/'.$created->json('invoice.id').'/items', [
                'items' => [$this->item([
                    'id' => $orderId,
                    'selected_attributes' => [$this->attribute->id],
                ])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.attribute_quantities', [$this->attribute->id => 3]);

        $this->assertSame(
            [$this->attribute->id => 3],
            Order::query()->findOrFail($orderId)->attribute_quantities
        );
    }

    public function test_design_fields_are_part_of_the_unchanged_line_signature(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload(['items' => [$this->item([
                'attribute_quantities' => [$this->attribute->id => 3],
                'design_fee' => 2000,
            ])]]))
            ->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '9500.00');

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        // Omitted design fields on an otherwise unchanged line preserve the stored fee.
        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_mode', 'design_service')
            ->assertJsonPath('invoice.orders.0.design_fee', '2000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '9500.00');

        // A supplied fee change reprices the line.
        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'design_fee' => 3000])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_fee', '3000.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '10500.00');

        // A file-ready change clears the fee and the design requirement.
        $this->actingAs($this->designer)
            ->putJson("/api/v1/invoices/{$invoiceId}/items", [
                'items' => [$this->item(['id' => $orderId, 'design_mode' => 'file_ready'])],
            ])
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_fee', '0.00')
            ->assertJsonPath('invoice.orders.0.subtotal', '7500.00')
            ->assertJsonPath('invoice.orders.0.requires_design', false)
            ->assertJsonPath('invoice.orders.0.design_status', 2);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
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
            'selected_attributes' => [$this->attribute->id],
            'quantity' => 1,
            'is_manual_price' => false,
        ], $overrides);
    }
}
