<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockLedger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class AttributeMaterialUsageTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $designer;

    private User $owner;

    private User $production;

    private Customer $customer;

    private Material $linkedMaterial;

    private Attribute $attribute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Usage Branch');
        $this->designer = $this->user('designer', $this->branch);
        $this->owner = $this->user('owner', null);
        $this->production = $this->user('production', $this->branch);

        $this->customer = Customer::create([
            'name' => 'Usage Customer',
            'type' => 'Reguler',
        ]);

        $this->linkedMaterial = Material::create([
            'name' => 'Laminating Cair',
            'product_category_id' => ProductCategory::create(['name' => 'Usage Category'])->id,
            'type' => 'liquid',
            'unit' => 'liter',
            'price' => 90000,
            'cost' => 45000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $this->linkedMaterial->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $this->attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Laminating Glossy',
            'type' => 'finishing',
            'price' => 3000,
            'cost' => 1500,
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
            'material_id' => $this->linkedMaterial->id,
            'is_active' => true,
        ]);
    }

    public function test_linked_material_sell_is_never_added_and_cost_uses_fractional_usage(): void
    {
        [$product, $mainMaterial] = $this->m2Product();
        $this->attachAttribute($product, 'per_m2', '0.0200');

        $created = $this->createInvoice($product, $mainMaterial, [
            'quantity' => 1,
            'width' => 3,
            'length' => 2,
            'selected_attributes' => [$this->attribute->id],
            'attribute_quantities' => [$this->attribute->id => 1],
        ])->assertCreated()
            // (50000 + 32000) * 6 + 3000 * 6 = 510000; the 90000/liter sell is not added.
            ->assertJsonPath('invoice.orders.0.subtotal', '510000.00')
            ->assertJsonPath('invoice.orders.0.unit_price', '85000.00');

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            // 276000 product+material + 9000 laminate + 45000 * 0.02 * 6 = 5400.
            ->assertJsonPath('invoice.orders.0.cost', '290400.00')
            ->assertJsonPath('invoice.orders.0.profit', '219600.00');

        $this->start($created, $orderId)->assertOk();

        $this->assertEqualsWithDelta(94.0, $this->stock($mainMaterial), 0.0001);
        $this->assertEqualsWithDelta(99.88, $this->stock($this->linkedMaterial), 0.0001);
    }

    public function test_per_pcs_override_uses_the_override_usage_for_cost_and_stock(): void
    {
        [$product, $mainMaterial] = $this->pcsProduct();
        $this->attachAttribute($product, 'per_pcs', '0.0005');

        $created = $this->createInvoice($product, $mainMaterial, [
            'quantity' => 10,
            'selected_attributes' => [$this->attribute->id],
            'attribute_quantities' => [$this->attribute->id => 2],
        ])->assertCreated()
            ->assertJsonPath('invoice.orders.0.subtotal', '210000.00')
            ->assertJsonPath('invoice.orders.0.unit_price', '21000.00');

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            // 55000 product+material + 30000 lamination + 45000 * 0.0005 * 2 * 10 = 450.
            ->assertJsonPath('invoice.orders.0.cost', '85450.00');

        $this->start($created, $orderId)->assertOk();

        $this->assertEqualsWithDelta(90.0, $this->stock($mainMaterial), 0.0001);
        $this->assertEqualsWithDelta(99.99, $this->stock($this->linkedMaterial), 0.0001);
    }

    public function test_null_usage_falls_back_to_unit_one_for_cost_and_stock(): void
    {
        [$product, $mainMaterial] = $this->m2Product();
        $this->attribute->update(['material_usage_per_unit' => null]);
        $this->attachAttribute($product, 'per_m2', null);

        $created = $this->createInvoice($product, $mainMaterial, [
            'quantity' => 1,
            'width' => 3,
            'length' => 2,
            'selected_attributes' => [$this->attribute->id],
            'attribute_quantities' => [$this->attribute->id => 1],
        ])->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');
        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->actingAs($this->owner)
            ->getJson("/api/v1/invoices/{$invoiceId}")
            ->assertOk()
            // 276000 product+main + 9000 laminate + 45000 * 1.0 * 1 * 6 = 555000.
            ->assertJsonPath('invoice.orders.0.cost', '555000.00');

        $this->start($created, $orderId)->assertOk();

        // Legacy fallback: 1.0 * count 1 * raw area (3 x 2) * quantity 1 = 6.
        $this->assertEqualsWithDelta(94.0, $this->stock($this->linkedMaterial), 0.0001);
    }

    public function test_zero_usage_skips_the_availability_check_and_deduction(): void
    {
        [$product, $mainMaterial] = $this->m2Product();
        $this->attribute->update(['material_usage_per_unit' => '0']);
        $this->attachAttribute($product, 'per_m2', '0');

        MaterialBranchStock::query()
            ->where('material_id', $this->linkedMaterial->id)
            ->where('branch_id', $this->branch->id)
            ->update(['is_active' => false]);

        $created = $this->createInvoice($product, $mainMaterial, [
            'quantity' => 1,
            'width' => 3,
            'length' => 2,
            'selected_attributes' => [$this->attribute->id],
            'attribute_quantities' => [$this->attribute->id => 1],
        ])->assertCreated();

        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->start($created, $orderId)->assertOk();

        $this->assertEqualsWithDelta(100.0, $this->stock($this->linkedMaterial), 0.0001);
        $this->assertSame(0, StockLedger::query()
            ->where('material_id', $this->linkedMaterial->id)
            ->where('reference_id', $orderId)
            ->count());
    }

    public function test_zero_override_writes_no_ledger_rows_for_an_active_material(): void
    {
        [$product, $mainMaterial] = $this->m2Product();
        $this->attachAttribute($product, 'per_m2', '0');

        $created = $this->createInvoice($product, $mainMaterial, [
            'quantity' => 1,
            'width' => 3,
            'length' => 2,
            'selected_attributes' => [$this->attribute->id],
            'attribute_quantities' => [$this->attribute->id => 1],
        ])->assertCreated();

        $orderId = (string) $created->json('invoice.orders.0.id');

        $this->start($created, $orderId)->assertOk();

        $this->assertEqualsWithDelta(94.0, $this->stock($mainMaterial), 0.0001);
        $this->assertEqualsWithDelta(100.0, $this->stock($this->linkedMaterial), 0.0001);
        $this->assertSame(0, StockLedger::query()
            ->where('material_id', $this->linkedMaterial->id)
            ->where('reference_id', $orderId)
            ->count());
    }

    public function test_attribute_writes_reject_guest_and_wrong_roles(): void
    {
        $payload = $this->attributePayload();

        $this->postJson('/api/v1/attributes', $payload)->assertUnauthorized();
        $this->putJson('/api/v1/attributes/'.$this->attribute->id, $payload)->assertUnauthorized();

        foreach (['cashier', 'designer', 'production'] as $role) {
            $actor = $this->user($role, $this->branch);

            $this->actingAs($actor)
                ->postJson('/api/v1/attributes', $payload)
                ->assertForbidden();

            $this->actingAs($actor)
                ->putJson('/api/v1/attributes/'.$this->attribute->id, $payload)
                ->assertForbidden();
        }
    }

    public function test_manager_cannot_write_foreign_branch_or_branchless_attributes(): void
    {
        $otherBranch = $this->branch('Other Usage Branch');
        $otherManager = $this->user('manager', $otherBranch);
        $branchlessManager = $this->user('manager', null);

        $foreignAttribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Foreign Usage Attribute',
            'type' => 'finishing',
            'price' => 1000,
            'cost' => 500,
            'is_active' => true,
        ]);

        $payload = $this->attributePayload(['name' => 'Manager Foreign Create']);

        $this->actingAs($otherManager)
            ->postJson('/api/v1/attributes', $payload)
            ->assertForbidden();

        $this->actingAs($otherManager)
            ->putJson('/api/v1/attributes/'.$foreignAttribute->id, $this->attributePayload())
            ->assertForbidden();

        $this->actingAs($branchlessManager)
            ->postJson('/api/v1/attributes', $this->attributePayload())
            ->assertForbidden();

        $this->actingAs($branchlessManager)
            ->putJson('/api/v1/attributes/'.$this->attribute->id, $this->attributePayload())
            ->assertForbidden();
    }

    public function test_manager_can_create_and_update_own_branch_linked_attribute(): void
    {
        $manager = $this->user('manager', $this->branch);

        $created = $this->actingAs($manager)
            ->postJson('/api/v1/attributes', $this->attributePayload([
                'name' => 'Manager Linked Usage',
                'material_id' => $this->linkedMaterial->id,
                'material_usage_per_unit' => '0.5000',
            ]))
            ->assertCreated()
            ->assertJsonPath('attribute.branch_id', $this->branch->id)
            ->assertJsonPath('attribute.material_id', $this->linkedMaterial->id)
            ->assertJsonPath('attribute.material_usage_per_unit', '0.5000');

        $id = (string) $created->json('attribute.id');

        $this->actingAs($manager)
            ->putJson('/api/v1/attributes/'.$id, $this->attributePayload([
                'name' => 'Manager Linked Usage',
                'material_id' => $this->linkedMaterial->id,
                'material_usage_per_unit' => '0.2500',
            ]))
            ->assertOk()
            ->assertJsonPath('attribute.material_usage_per_unit', '0.2500');

        $this->assertSame('0.2500', Attribute::query()->findOrFail($id)->material_usage_per_unit);
    }

    /** @return array{0: Product, 1: Material} */
    private function m2Product(): array
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Usage Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->linkedMaterial->product_category_id,
            'price' => '50000.00',
            'cost' => '28000.00',
            'requires_design' => false,
        ]);

        $mainMaterial = Material::create([
            'name' => 'Vinyl Usage',
            'product_category_id' => $this->linkedMaterial->product_category_id,
            'type' => 'roll',
            'unit' => 'm2',
            'price' => 32000,
            'cost' => 18000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $mainMaterial->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $product->materials()->sync([$mainMaterial->id]);

        return [$product, $mainMaterial];
    }

    /** @return array{0: Product, 1: Material} */
    private function pcsProduct(): array
    {
        $product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Usage ID Card',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->linkedMaterial->product_category_id,
            'price' => '10000.00',
            'cost' => '3500.00',
            'requires_design' => false,
        ]);

        $mainMaterial = Material::create([
            'name' => 'PVC Usage',
            'product_category_id' => $this->linkedMaterial->product_category_id,
            'type' => 'sheet',
            'unit' => 'pcs',
            'price' => 5000,
            'cost' => 2000,
        ]);

        MaterialBranchStock::create([
            'material_id' => $mainMaterial->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 100,
            'min_stock' => 1,
        ]);

        $product->materials()->sync([$mainMaterial->id]);

        return [$product, $mainMaterial];
    }

    private function attachAttribute(Product $product, string $unit, ?string $usage): void
    {
        $product->compatibleAttributes()->sync([
            $this->attribute->id => [
                'pricing_unit' => $unit,
                'material_usage_per_unit' => $usage,
            ],
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function attributePayload(array $overrides = []): array
    {
        return array_merge([
            'branch_id' => $this->branch->id,
            'name' => 'Usage Attribute',
            'type' => 'finishing',
            'price' => 1000,
            'cost' => 500,
        ], $overrides);
    }

    /** @param array<string, mixed> $itemOverrides */
    private function createInvoice(Product $product, Material $material, array $itemOverrides)
    {
        return $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', [
                'customer_id' => $this->customer->id,
                'items' => [array_merge([
                    'product_id' => $product->id,
                    'material_id' => $material->id,
                    'is_manual_price' => false,
                ], $itemOverrides)],
            ]);
    }

    private function start($created, string $orderId)
    {
        Invoice::query()->whereKey($created->json('invoice.id'))->update(['status' => 2]);

        return $this->actingAs($this->production)
            ->postJson("/api/v1/orders/{$orderId}/start");
    }

    private function stock(Material $material): float
    {
        return (float) $material->stocks()
            ->where('branch_id', $this->branch->id)
            ->value('current_stock');
    }
}
