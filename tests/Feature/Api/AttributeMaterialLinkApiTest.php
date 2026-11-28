<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AttributeMaterialLinkApiTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $designer;

    private Material $material;

    private Attribute $attribute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'Attribute Material Branch',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->designer = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $this->branch->id,
        ]);

        $category = ProductCategory::create([
            'name' => 'Attribute Material Category',
        ]);

        $this->material = Material::create([
            'name' => 'Lamination Film',
            'product_category_id' => $category->id,
            'type' => 'roll',
            'cost' => 5000,
            'price' => 10000,
        ]);

        $this->attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Laminating',
            'type' => 'finishing',
            'price' => 1500,
            'cost' => 700,
            'is_active' => true,
            'material_id' => $this->material->id,
        ]);
    }

    public function test_attribute_resource_exposes_material_id_to_designer_without_cost(): void
    {
        $attributes = $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->json('attributes');

        $row = collect($attributes)->firstWhere('id', $this->attribute->id);

        $this->assertNotNull($row);
        $this->assertArrayHasKey('material_id', $row);
        $this->assertSame($this->material->id, $row['material_id']);
        $this->assertArrayNotHasKey('cost', $row);
        $this->assertArrayNotHasKey('profit', $row);
    }

    public function test_order_resource_exposes_attribute_quantities(): void
    {
        $customer = Customer::create([
            'name' => 'Attribute Quantity Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $invoice = Invoice::create([
            'invoice_number' => 'INV-ATTR-QTY-1',
            'created_date' => now(),
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
        ]);

        Order::create([
            'invoice_id' => $invoice->id,
            'ordered_at' => now(),
            'selected_attributes' => [$this->attribute->id],
            'attribute_quantities' => [$this->attribute->id => 3],
        ]);

        $order = $this->actingAs($this->designer)
            ->getJson('/api/v1/invoices/'.$invoice->id)
            ->assertOk()
            ->json('invoice.orders.0');

        $this->assertNotNull($order);
        $this->assertArrayHasKey('attribute_quantities', $order);
        $this->assertSame([$this->attribute->id => 3], $order['attribute_quantities']);
        $this->assertSame([$this->attribute->id], $order['selected_attributes']);
    }
}
