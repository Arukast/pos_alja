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
use Tests\Traits\CreatesBranchesAndUsers;

class AttributeMaterialLinkApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private Branch $otherBranch;

    private User $designer;

    private User $owner;

    private User $manager;

    private User $otherManager;

    private Material $material;

    private Attribute $attribute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'Attribute Material Branch',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->otherBranch = Branch::create([
            'name' => 'Other Attribute Material Branch',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->designer = $this->user('designer', $this->branch);
        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branch);
        $this->otherManager = $this->user('manager', $this->otherBranch);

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
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '1.0000',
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
        $this->assertSame('per_pcs', $row['pricing_unit']);
        $this->assertArrayNotHasKey('material_usage_per_unit', $row);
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

    public function test_guest_cannot_link_material(): void
    {
        $this->postJson('/api/v1/attributes', $this->payload([
            'material_id' => $this->material->id,
        ]))->assertUnauthorized();

        $this->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
            'material_id' => $this->material->id,
        ]))->assertUnauthorized();

        $this->assertSame($this->material->id, $this->attribute->fresh()?->material_id);
    }

    public function test_designer_cannot_link_material(): void
    {
        $this->actingAs($this->designer)
            ->postJson('/api/v1/attributes', $this->payload([
                'material_id' => $this->material->id,
            ]))
            ->assertForbidden();

        $this->actingAs($this->designer)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
                'material_id' => null,
            ]))
            ->assertForbidden();

        $this->assertSame($this->material->id, $this->attribute->fresh()?->material_id);
    }

    public function test_manager_cannot_configure_another_branch_attribute(): void
    {
        $this->actingAs($this->otherManager)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
                'material_id' => null,
            ]))
            ->assertForbidden();

        $this->assertSame($this->material->id, $this->attribute->fresh()?->material_id);

        $this->actingAs($this->manager)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
                'material_id' => $this->material->id,
                'material_usage_per_unit' => '1.5000',
            ]))
            ->assertOk()
            ->assertJsonPath('attribute.material_id', $this->material->id);
    }

    public function test_invalid_material_id_returns_422(): void
    {
        foreach ([(string) Str::uuid(), 'not-a-uuid'] as $invalid) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/attributes', $this->payload([
                    'material_id' => $invalid,
                    'material_usage_per_unit' => '1.0000',
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('material_id');

            $this->actingAs($this->owner)
                ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
                    'material_id' => $invalid,
                    'material_usage_per_unit' => '1.0000',
                ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('material_id');
        }
    }

    public function test_owner_can_link_and_unlink_material(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', $this->payload([
                'material_id' => $this->material->id,
                'material_usage_per_unit' => '2.5000',
            ]))
            ->assertCreated()
            ->assertJsonPath('attribute.material_id', $this->material->id)
            ->assertJsonPath('attribute.material_usage_per_unit', '2.5000')
            ->json('attribute');

        $this->assertIsString($created['id']);
        $this->assertDatabaseHas('attributes', [
            'id' => $created['id'],
            'material_id' => $this->material->id,
        ]);

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attributes/'.$created['id'], $this->payload([
                'material_id' => null,
            ]))
            ->assertOk()
            ->assertJsonPath('attribute.material_id', null)
            ->assertJsonPath('attribute.material_usage_per_unit', null);

        $this->assertDatabaseHas('attributes', [
            'id' => $created['id'],
            'material_id' => null,
            'material_usage_per_unit' => null,
        ]);
    }

    public function test_update_without_material_key_preserves_the_link(): void
    {
        $this->actingAs($this->owner)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload())
            ->assertOk()
            ->assertJsonPath('attribute.material_id', $this->material->id);

        $this->assertSame($this->material->id, $this->attribute->fresh()?->material_id);
    }

    public function test_store_requires_usage_when_material_is_set(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', $this->payload([
                'material_id' => $this->material->id,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('material_usage_per_unit');
    }

    public function test_store_rejects_zero_usage(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', $this->payload([
                'material_id' => $this->material->id,
                'material_usage_per_unit' => 0,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('material_usage_per_unit');
    }

    public function test_store_rejects_usage_above_decimal_bound(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', $this->payload([
                'material_id' => $this->material->id,
                'material_usage_per_unit' => 100000000,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('material_usage_per_unit');
    }

    public function test_soft_deleted_material_is_rejected(): void
    {
        $this->material->delete();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', $this->payload([
                'material_id' => $this->material->id,
                'material_usage_per_unit' => '1.0000',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('material_id');

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
                'material_id' => $this->material->id,
                'material_usage_per_unit' => '1.0000',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('material_id');
    }

    public function test_owner_store_rejects_soft_deleted_branch(): void
    {
        $this->branch->delete();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/attributes', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('branch_id');
    }

    public function test_update_with_explicit_null_material_clears_usage_and_keeps_pricing_unit(): void
    {
        $this->attribute->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '2.0000',
        ]);

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
                'material_id' => null,
                'material_usage_per_unit' => '5.0000',
            ]))
            ->assertOk()
            ->assertJsonPath('attribute.material_id', null)
            ->assertJsonPath('attribute.material_usage_per_unit', null)
            ->assertJsonPath('attribute.pricing_unit', 'per_m2');

        $this->assertDatabaseHas('attributes', [
            'id' => $this->attribute->id,
            'material_id' => null,
            'material_usage_per_unit' => null,
            'pricing_unit' => 'per_m2',
        ]);
    }

    public function test_update_omitting_material_with_legacy_null_usage_returns_422(): void
    {
        $this->attribute->update(['material_usage_per_unit' => null]);

        $response = $this->actingAs($this->owner)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('material_usage_per_unit');

        $this->assertContains(
            'Pemakaian bahan per satuan wajib diisi dan lebih dari nol.',
            (array) $response->json('errors.material_usage_per_unit')
        );
    }

    public function test_update_omitting_material_with_positive_usage_returns_200(): void
    {
        $this->attribute->update(['material_usage_per_unit' => null]);

        $this->actingAs($this->owner)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
                'material_usage_per_unit' => 2,
            ]))
            ->assertOk()
            ->assertJsonPath('attribute.material_id', $this->material->id)
            ->assertJsonPath('attribute.material_usage_per_unit', '2.0000');

        $this->assertSame('2.0000', $this->attribute->fresh()?->material_usage_per_unit);
    }

    public function test_update_rejects_zero_usage_while_keeping_material(): void
    {
        $this->actingAs($this->owner)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->payload([
                'material_id' => $this->material->id,
                'material_usage_per_unit' => 0,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('material_usage_per_unit');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'branch_id' => $this->branch->id,
            'name' => 'Lamination Test',
            'type' => 'finishing',
            'price' => 1500,
            'cost' => 700,
        ], $overrides);
    }
}
