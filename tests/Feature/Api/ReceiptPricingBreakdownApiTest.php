<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReceiptPricingBreakdownApiTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private User $otherManager;

    private Customer $customer;

    private Product $product;

    private Material $material;

    private Attribute $attribute;

    private string $invoiceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'name' => 'Breakdown Branch',
            'code' => Str::upper(Str::random(6)),
        ]);
        $otherBranch = Branch::create([
            'name' => 'Other Breakdown Branch',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->owner = User::factory()->create(['role' => 'owner', 'branch_id' => null]);
        $this->manager = User::factory()->create(['role' => 'manager', 'branch_id' => $this->branch->id]);
        $this->cashier = User::factory()->create(['role' => 'cashier', 'branch_id' => $this->branch->id]);
        $this->designer = User::factory()->create(['role' => 'designer', 'branch_id' => $this->branch->id]);
        $this->production = User::factory()->create(['role' => 'production', 'branch_id' => $this->branch->id]);
        $this->otherManager = User::factory()->create(['role' => 'manager', 'branch_id' => $otherBranch->id]);

        $this->customer = Customer::create([
            'name' => 'Breakdown Customer',
            'phone' => '08123456789',
            'type' => 'Reguler',
        ]);

        $category = ProductCategory::create(['name' => 'Breakdown Category']);
        $this->product = Product::forceCreate([
            'branch_id' => $this->branch->id,
            'name' => 'Breakdown Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
            'price' => '1000.00',
            'cost' => '500.00',
        ]);
        $this->material = Material::create([
            'name' => 'Breakdown Material',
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

        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'attribute_quantities' => [$this->attribute->id => 3],
                ])],
            ]))
            ->assertCreated();

        $this->invoiceId = $response->json('invoice.id');
    }

    public function test_receipt_includes_breakdown_for_owner_manager_and_cashier(): void
    {
        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '3000.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.design_fee', '0.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.name', 'Laminating')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.quantity', 3)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.pricing_unit', 'per_pcs')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.multiplier', 1)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.amount', '4500.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '7500.00');
        }

        $this->actingAs($this->designer)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertForbidden();
    }

    public function test_owner_manager_and_designer_detail_include_breakdown(): void
    {
        foreach ([$this->owner, $this->manager, $this->designer] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$this->invoiceId}")
                ->assertOk()
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '3000.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.name', 'Laminating')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.quantity', 3)
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.attributes.0.amount', '4500.00')
                ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '7500.00');
        }
    }

    public function test_cashier_detail_hides_breakdown(): void
    {
        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$this->invoiceId}")
            ->assertOk()
            ->assertJsonPath('invoice.invoice_number', fn (string $value): bool => $value !== '')
            ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown');
    }

    public function test_invoice_detail_and_receipt_expose_priority_pricing(): void
    {
        $this->branch->update([
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => 25000,
        ]);

        $invoiceId = (string) $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'priority' => 3,
                'items' => [$this->item()],
            ]))
            ->assertCreated()
            ->json('invoice.id');

        foreach ([$this->owner, $this->manager, $this->cashier, $this->designer] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$invoiceId}")
                ->assertOk()
                ->assertJsonPath('invoice.priority', 3)
                ->assertJsonPath('invoice.priority_fee_type', 'flat')
                ->assertJsonPath('invoice.priority_fee_value', '25000.00')
                ->assertJsonPath('invoice.priority_fee', '25000.00');
        }

        foreach ([$this->owner, $this->manager, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
                ->assertOk()
                ->assertJsonPath('invoice.priority', 3)
                ->assertJsonPath('invoice.priority_fee_type', 'flat')
                ->assertJsonPath('invoice.priority_fee_value', '25000.00')
                ->assertJsonPath('invoice.priority_fee', '25000.00');
        }
    }

    public function test_production_detail_and_ticket_have_no_money_or_breakdown(): void
    {
        foreach ([
            "/api/v1/invoices/{$this->invoiceId}",
            "/api/v1/invoices/{$this->invoiceId}/ticket",
        ] as $endpoint) {
            $this->actingAs($this->production)
                ->getJson($endpoint)
                ->assertOk()
                ->assertJsonPath('invoice.priority', 1)
                ->assertJsonPath('invoice.orders.0.priority', 1)
                ->assertJsonMissingPath('invoice.priority_fee')
                ->assertJsonMissingPath('invoice.priority_fee_type')
                ->assertJsonMissingPath('invoice.priority_fee_value')
                ->assertJsonMissingPath('invoice.orders.0.priority_fee')
                ->assertJsonMissingPath('invoice.orders.0.priority_fee_type')
                ->assertJsonMissingPath('invoice.orders.0.priority_fee_value')
                ->assertJsonMissingPath('invoice.orders.0.pricing_breakdown')
                ->assertJsonMissingPath('invoice.orders.0.unit_price')
                ->assertJsonMissingPath('invoice.orders.0.unit_cost')
                ->assertJsonMissingPath('invoice.orders.0.subtotal')
                ->assertJsonMissingPath('invoice.orders.0.cost')
                ->assertJsonMissingPath('invoice.orders.0.profit')
                ->assertJsonMissingPath('invoice.orders.0.design_fee')
                ->assertJsonMissingPath('invoice.grand_total')
                ->assertJsonMissingPath('invoice.accounts_receivable');
        }
    }

    public function test_production_invoice_list_exposes_priority_without_money(): void
    {
        $this->actingAs($this->production)
            ->getJson('/api/v1/invoices')
            ->assertOk()
            ->assertJsonPath('data.0.priority', 1)
            ->assertJsonMissingPath('data.0.priority_fee')
            ->assertJsonMissingPath('data.0.priority_fee_type')
            ->assertJsonMissingPath('data.0.priority_fee_value')
            ->assertJsonMissingPath('data.0.grand_total');
    }

    public function test_production_receipt_is_still_forbidden(): void
    {
        $this->actingAs($this->production)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertForbidden();
    }

    public function test_invoice_list_has_no_breakdown(): void
    {
        foreach ([$this->owner, $this->cashier] as $user) {
            $this->actingAs($user)
                ->getJson('/api/v1/invoices')
                ->assertOk()
                ->assertJsonMissingPath('data.0.orders.0.pricing_breakdown');
        }
    }

    public function test_cross_branch_receipt_and_detail_are_forbidden(): void
    {
        $this->actingAs($this->otherManager)
            ->getJson("/api/v1/invoices/{$this->invoiceId}/receipt")
            ->assertForbidden();

        $this->actingAs($this->otherManager)
            ->getJson("/api/v1/invoices/{$this->invoiceId}")
            ->assertForbidden();
    }

    public function test_receipt_without_attributes_has_no_breakdown_rows(): void
    {
        $response = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [
                    $this->item(['attribute_quantities' => [$this->attribute->id => 3]]),
                    $this->item(['selected_attributes' => [], 'attribute_quantities' => []]),
                ],
            ]))
            ->assertCreated();

        $invoiceId = $response->json('invoice.id');

        $response = $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.1.pricing_breakdown.attributes', []);

        $breakdown = $response->json('invoice.orders.1.pricing_breakdown');
        $this->assertSame($breakdown['line_total'], $breakdown['base_amount']);
    }

    public function test_receipt_breakdown_includes_design_fee_and_subtracts_it_from_base_amount(): void
    {
        $created = $this->actingAs($this->designer)
            ->postJson('/api/v1/invoices', $this->payload([
                'items' => [$this->item([
                    'attribute_quantities' => [$this->attribute->id => 3],
                    'design_fee' => 2000,
                ])],
            ]))
            ->assertCreated();

        $invoiceId = (string) $created->json('invoice.id');

        $this->actingAs($this->cashier)
            ->getJson("/api/v1/invoices/{$invoiceId}/receipt")
            ->assertOk()
            ->assertJsonPath('invoice.orders.0.design_fee', '2000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.design_fee', '2000.00')
            // 9500 line total - 4500 attributes - 2000 fee.
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.base_amount', '3000.00')
            ->assertJsonPath('invoice.orders.0.pricing_breakdown.line_total', '9500.00');
    }

    /** @param array<string, mixed> $overrides */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'items' => [$this->item()],
        ], $overrides);
    }

    /** @param array<string, mixed> $overrides */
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
