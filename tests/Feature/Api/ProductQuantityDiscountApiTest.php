<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class ProductQuantityDiscountApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $branchlessManager;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $branch);
        $this->cashier = $this->user('cashier', $branch);
        $this->branchlessManager = $this->user('manager', null);

        $category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);

        $this->product = Product::forceCreate([
            'branch_id' => $branch->id,
            'name' => 'Vinyl Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $category->id,
        ]);
    }

    public function test_guest_receives_401_on_all_tier_endpoints(): void
    {
        $this->getJson('/api/v1/product-quantity-discounts')
            ->assertUnauthorized();

        $this->postJson('/api/v1/product-quantity-discounts', [
            'product_id' => $this->product->id,
            'min_qty' => 10,
            'discount_percent' => 15,
        ])->assertUnauthorized();
    }

    public function test_cashier_receives_403_on_tier_index_and_store(): void
    {
        $this->actingAs($this->cashier)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertForbidden();

        $this->actingAs($this->cashier)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertForbidden();
    }

    public function test_manager_can_read_tiers(): void
    {
        DB::table('product_quantity_discounts')->insert([
            'id' => (string) Str::uuid(),
            'product_id' => $this->product->id,
            'min_qty' => 5,
            'discount_percent' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.min_qty', 5)
            ->assertJsonPath('data.0.discount_percent', '10.00')
            ->assertJsonPath('data.0.product.name', $this->product->name);

        $this->assertDatabaseCount('product_quantity_discounts', 1);
    }

    public function test_manager_creates_updates_and_deletes_own_branch_tiers(): void
    {
        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertCreated()
            ->assertJsonPath('tier.product_id', $this->product->id)
            ->assertJsonPath('tier.product.name', $this->product->name)
            ->assertJsonPath('tier.min_qty', 10)
            ->assertJsonPath('tier.discount_percent', '15.00')
            ->json('tier');

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $created['id'],
            'product_id' => $this->product->id,
            'min_qty' => 10,
        ]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/product-quantity-discounts/{$created['id']}", [
                'min_qty' => 20,
                'discount_percent' => 25,
            ])
            ->assertOk()
            ->assertJsonPath('tier.product.name', $this->product->name)
            ->assertJsonPath('tier.min_qty', 20)
            ->assertJsonPath('tier.discount_percent', '25.00');

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $created['id'],
            'min_qty' => 20,
        ]);

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/product-quantity-discounts/{$created['id']}")
            ->assertNoContent();

        $this->assertDatabaseMissing('product_quantity_discounts', ['id' => $created['id']]);
    }

    public function test_manager_cannot_write_another_branch_product_tiers(): void
    {
        $otherBranch = Branch::create([
            'name' => 'Branch Two',
            'code' => Str::upper(Str::random(6)),
        ]);

        $foreignProduct = Product::forceCreate([
            'branch_id' => $otherBranch->id,
            'name' => 'Foreign Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->product->product_category_id,
        ]);

        $foreignTier = ProductQuantityDiscount::create([
            'product_id' => $foreignProduct->id,
            'min_qty' => 5,
            'discount_percent' => 10,
        ]);

        $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $foreignProduct->id,
                'min_qty' => 15,
                'discount_percent' => 20,
            ])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->putJson("/api/v1/product-quantity-discounts/{$foreignTier->id}", [
                'min_qty' => 15,
                'discount_percent' => 20,
            ])
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/product-quantity-discounts/{$foreignTier->id}")
            ->assertForbidden();

        $this->assertDatabaseCount('product_quantity_discounts', 1);
        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $foreignTier->id,
            'min_qty' => 5,
        ]);
    }

    public function test_branchless_manager_cannot_write_tiers(): void
    {
        $tier = ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 5,
            'discount_percent' => 10,
        ]);

        $this->actingAs($this->branchlessManager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 15,
                'discount_percent' => 20,
            ])
            ->assertForbidden();

        $this->actingAs($this->branchlessManager)
            ->putJson("/api/v1/product-quantity-discounts/{$tier->id}", [
                'min_qty' => 15,
                'discount_percent' => 20,
            ])
            ->assertForbidden();

        $this->actingAs($this->branchlessManager)
            ->deleteJson("/api/v1/product-quantity-discounts/{$tier->id}")
            ->assertForbidden();

        $this->assertDatabaseCount('product_quantity_discounts', 1);
        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $tier->id,
            'min_qty' => 5,
        ]);
    }

    public function test_guest_401_and_cashier_403_remain(): void
    {
        $tier = ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 5,
            'discount_percent' => 10,
        ]);

        $this->getJson('/api/v1/product-quantity-discounts')->assertUnauthorized();
        $this->postJson('/api/v1/product-quantity-discounts', [
            'product_id' => $this->product->id,
            'min_qty' => 15,
            'discount_percent' => 20,
        ])->assertUnauthorized();
        $this->putJson("/api/v1/product-quantity-discounts/{$tier->id}", [
            'min_qty' => 15,
            'discount_percent' => 20,
        ])->assertUnauthorized();
        $this->deleteJson("/api/v1/product-quantity-discounts/{$tier->id}")->assertUnauthorized();

        $this->actingAs($this->cashier)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertForbidden();
        $this->actingAs($this->cashier)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 15,
                'discount_percent' => 20,
            ])
            ->assertForbidden();
        $this->actingAs($this->cashier)
            ->putJson("/api/v1/product-quantity-discounts/{$tier->id}", [
                'min_qty' => 15,
                'discount_percent' => 20,
            ])
            ->assertForbidden();
        $this->actingAs($this->cashier)
            ->deleteJson("/api/v1/product-quantity-discounts/{$tier->id}")
            ->assertForbidden();
    }

    public function test_validation_422_for_min_qty_and_discount(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 0,
                'discount_percent' => 101,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['min_qty', 'discount_percent']);

        $this->product->delete();

        $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_id');

        $this->assertDatabaseCount('product_quantity_discounts', 0);
    }

    public function test_tier_write_records_audit_branch_and_broadcast(): void
    {
        Event::fake([OrderUpdated::class]);

        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertCreated()
            ->json('tier');

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', ProductQuantityDiscount::class)
            ->where('model_id', $created['id'])
            ->sole();

        $this->assertSame($this->product->branch_id, $log->branch_id);
        $this->assertSame($this->manager->id, $log->user_id);
        $this->assertSame('tier', $log->payload['type'] ?? null);

        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->product->branch_id
        );

        Event::fake([OrderUpdated::class]);

        $ownerTier = $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 20,
                'discount_percent' => 25,
            ])
            ->assertCreated()
            ->json('tier');

        $ownerLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', ProductQuantityDiscount::class)
            ->where('model_id', $ownerTier['id'])
            ->sole();

        $this->assertSame($this->product->branch_id, $ownerLog->branch_id);
        Event::assertDispatched(
            OrderUpdated::class,
            fn (OrderUpdated $event): bool => $event->branchId === $this->product->branch_id
        );
    }

    public function test_store_response_eager_loads_product(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertCreated()
            ->assertJsonPath('tier.product.id', $this->product->id)
            ->assertJsonPath('tier.product.name', $this->product->name);
    }

    public function test_owner_can_create_update_and_delete_a_tier(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertCreated()
            ->assertJsonPath('tier.min_qty', 10)
            ->assertJsonPath('tier.discount_percent', '15.00')
            ->json('tier');

        $id = $created['id'];

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $id,
            'product_id' => $this->product->id,
            'min_qty' => 10,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$id}", [
                'min_qty' => 20,
                'discount_percent' => 25,
            ])
            ->assertOk()
            ->assertJsonPath('tier.min_qty', 20)
            ->assertJsonPath('tier.discount_percent', '25.00');

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $id,
            'min_qty' => 20,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$id}", [
                'min_qty' => 20,
                'discount_percent' => 30,
            ])
            ->assertOk()
            ->assertJsonPath('tier.discount_percent', '30.00');

        $this->actingAs($this->owner)
            ->deleteJson("/api/v1/product-quantity-discounts/{$id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('product_quantity_discounts', ['id' => $id]);
    }

    public function test_store_validates_product_min_qty_and_discount_percent(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => 'nope',
                'min_qty' => 0,
                'discount_percent' => 101,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id', 'min_qty', 'discount_percent']);

        $this->assertDatabaseCount('product_quantity_discounts', 0);
    }

    public function test_store_rejects_malformed_product_uuid_as_422(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => 'not-a-uuid',
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_id')
            ->assertJsonMissingValidationErrors(['min_qty', 'discount_percent']);

        $this->assertDatabaseCount('product_quantity_discounts', 0);
    }

    public function test_branchless_manager_is_forbidden_when_product_cannot_be_resolved(): void
    {
        foreach ([
            ['min_qty' => 10, 'discount_percent' => 15],
            ['product_id' => (string) Str::uuid(), 'min_qty' => 10, 'discount_percent' => 15],
            ['product_id' => 'not-a-uuid', 'min_qty' => 10, 'discount_percent' => 15],
        ] as $payload) {
            $this->actingAs($this->branchlessManager)
                ->postJson('/api/v1/product-quantity-discounts', $payload)
                ->assertForbidden();
        }

        $this->assertDatabaseCount('product_quantity_discounts', 0);
    }

    public function test_owner_and_manager_with_branch_get_422_when_product_is_missing_or_unknown(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_id');

        $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => (string) Str::uuid(),
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_id');

        $this->assertDatabaseCount('product_quantity_discounts', 0);
    }

    public function test_duplicate_product_min_qty_is_rejected(): void
    {
        $first = $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertCreated()
            ->json('tier');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 20,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('min_qty');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 20,
                'discount_percent' => 5,
            ])
            ->assertCreated();

        $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$first['id']}", [
                'min_qty' => 20,
                'discount_percent' => 25,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('min_qty');

        $this->assertDatabaseCount('product_quantity_discounts', 2);
    }

    public function test_discount_percent_is_percent_only_between_zero_and_one_hundred(): void
    {
        foreach ([0, 100] as $index => $percent) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/product-quantity-discounts', [
                    'product_id' => $this->product->id,
                    'min_qty' => 10 + $index,
                    'discount_percent' => $percent,
                ])
                ->assertCreated()
                ->assertJsonPath('tier.discount_percent', $percent === 0 ? '0.00' : '100.00');
        }

        foreach ([-1, 100.01] as $index => $percent) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/product-quantity-discounts', [
                    'product_id' => $this->product->id,
                    'min_qty' => 30 + $index,
                    'discount_percent' => $percent,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('discount_percent');
        }
    }

    public function test_manager_without_branch_is_denied_tier_read(): void
    {
        $this->actingAs($this->branchlessManager)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertForbidden();
    }

    public function test_tiers_are_paginated_at_twenty_per_page(): void
    {
        for ($index = 1; $index <= 21; $index++) {
            ProductQuantityDiscount::create([
                'product_id' => $this->product->id,
                'min_qty' => $index,
                'discount_percent' => 10,
            ]);
        }

        $this->actingAs($this->owner)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.total', 21)
            ->assertJsonCount(20, 'data');
    }

    public function test_list_rejects_unknown_sort_column(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/product-quantity-discounts?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_list_rejects_invalid_direction(): void
    {
        $this->actingAs($this->manager)
            ->getJson('/api/v1/product-quantity-discounts?sort=min_qty&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }

    public function test_list_sorts_by_allowed_column_in_both_directions(): void
    {
        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 3,
            'discount_percent' => 10,
        ]);
        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 9,
            'discount_percent' => 20,
        ]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/product-quantity-discounts?sort=min_qty')
            ->assertOk()
            ->assertJsonPath('data.0.min_qty', 3);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/product-quantity-discounts?sort=min_qty&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.min_qty', 9);
    }

    public function test_v2_tier_fields_create_update_and_resource_shape(): void
    {
        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'tier_basis' => 'charge_units',
                'pricing_mode' => 'fixed_unit_price',
                'unit_price' => '4500',
                'discount_percent' => '99',
            ])
            ->assertCreated()
            ->assertJsonPath('tier.tier_basis', 'charge_units')
            ->assertJsonPath('tier.pricing_mode', 'fixed_unit_price')
            ->assertJsonPath('tier.unit_price', '4500.00')
            ->assertJsonPath('tier.discount_percent', '0.00')
            ->json('tier');

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $created['id'],
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '4500.00',
            'discount_percent' => 0,
        ]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/product-quantity-discounts/{$created['id']}", [
                'min_qty' => 20,
                'tier_basis' => 'charge_units',
                'pricing_mode' => 'percent_discount',
                'discount_percent' => '12.5',
                'unit_price' => '9999',
            ])
            ->assertOk()
            ->assertJsonPath('tier.min_qty', 20)
            ->assertJsonPath('tier.tier_basis', 'charge_units')
            ->assertJsonPath('tier.pricing_mode', 'percent_discount')
            ->assertJsonPath('tier.discount_percent', '12.50')
            ->assertJsonPath('tier.unit_price', null);

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $created['id'],
            'min_qty' => 20,
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'percent_discount',
            'discount_percent' => 12.5,
            'unit_price' => null,
        ]);

        $row = $this->actingAs($this->manager)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertOk()
            ->assertJsonPath('data.0.tier_basis', 'charge_units')
            ->assertJsonPath('data.0.pricing_mode', 'percent_discount')
            ->assertJsonPath('data.0.unit_price', null)
            ->json('data.0');

        $this->assertArrayHasKey('tier_basis', $row);
        $this->assertArrayHasKey('pricing_mode', $row);
        $this->assertArrayHasKey('unit_price', $row);
    }

    public function test_legacy_tier_payload_defaults_to_quantity_percent_discount_and_null_unit_price(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'discount_percent' => 15,
            ])
            ->assertCreated()
            ->assertJsonPath('tier.tier_basis', 'quantity')
            ->assertJsonPath('tier.pricing_mode', 'percent_discount')
            ->assertJsonPath('tier.unit_price', null)
            ->json('tier');

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $created['id'],
            'tier_basis' => 'quantity',
            'pricing_mode' => 'percent_discount',
            'unit_price' => null,
            'discount_percent' => 15,
        ]);
    }

    public function test_fixed_tier_requires_unit_price_and_percent_tier_requires_discount(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'pricing_mode' => 'fixed_unit_price',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unit_price');

        foreach (['-1', '10000000000', 'abc'] as $invalidUnitPrice) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/product-quantity-discounts', [
                    'product_id' => $this->product->id,
                    'min_qty' => 10,
                    'pricing_mode' => 'fixed_unit_price',
                    'unit_price' => $invalidUnitPrice,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('unit_price');
        }

        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'pricing_mode' => 'percent_discount',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('discount_percent');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'pricing_mode' => 'percent_discount',
                'discount_percent' => 101,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('discount_percent');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'tier_basis' => 'area',
                'discount_percent' => 5,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tier_basis');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'pricing_mode' => 'bogus',
                'discount_percent' => 5,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pricing_mode');

        $this->assertDatabaseCount('product_quantity_discounts', 0);

        $tier = ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 5,
            'discount_percent' => 10,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$tier->id}", [
                'min_qty' => 5,
                'pricing_mode' => 'fixed_unit_price',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unit_price');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$tier->id}", [
                'min_qty' => 5,
                'tier_basis' => 'area',
                'discount_percent' => 10,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tier_basis');
    }

    public function test_mixed_tier_basis_on_same_product_is_rejected_for_store_and_update(): void
    {
        $existing = $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'tier_basis' => 'charge_units',
                'discount_percent' => 5,
            ])
            ->assertCreated()
            ->json('tier');

        $storeMismatch = $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 20,
                'tier_basis' => 'quantity',
                'discount_percent' => 6,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tier_basis');

        $this->assertContains(
            'Basis tier pada satu produk harus sama.',
            $storeMismatch->json('errors.tier_basis'),
        );

        $implicitMismatch = $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 25,
                'discount_percent' => 6,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tier_basis');

        $this->assertContains(
            'Basis tier pada satu produk harus sama.',
            $implicitMismatch->json('errors.tier_basis'),
        );

        $second = $this->actingAs($this->owner)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 30,
                'tier_basis' => 'charge_units',
                'discount_percent' => 7,
            ])
            ->assertCreated()
            ->json('tier');

        $updateMismatch = $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$existing['id']}", [
                'min_qty' => 10,
                'tier_basis' => 'quantity',
                'discount_percent' => 5,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tier_basis');

        $this->assertContains(
            'Basis tier pada satu produk harus sama.',
            $updateMismatch->json('errors.tier_basis'),
        );

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $existing['id'],
            'tier_basis' => 'charge_units',
        ]);
        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $second['id'],
            'tier_basis' => 'charge_units',
        ]);
        $this->assertDatabaseCount('product_quantity_discounts', 2);
    }

    public function test_update_omission_preserves_v2_fields_and_normalizes_mode_specific_values(): void
    {
        $tier = ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 10,
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '4500.00',
            'discount_percent' => '0.00',
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$tier->id}", [
                'min_qty' => 15,
            ])
            ->assertOk()
            ->assertJsonPath('tier.min_qty', 15)
            ->assertJsonPath('tier.tier_basis', 'charge_units')
            ->assertJsonPath('tier.pricing_mode', 'fixed_unit_price')
            ->assertJsonPath('tier.unit_price', '4500.00')
            ->assertJsonPath('tier.discount_percent', '0.00');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$tier->id}", [
                'min_qty' => 15,
                'tier_basis' => 'charge_units',
                'pricing_mode' => 'fixed_unit_price',
                'discount_percent' => '40',
                'unit_price' => '5000',
            ])
            ->assertOk()
            ->assertJsonPath('tier.pricing_mode', 'fixed_unit_price')
            ->assertJsonPath('tier.unit_price', '5000.00')
            ->assertJsonPath('tier.discount_percent', '0.00');

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $tier->id,
            'min_qty' => 15,
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '5000.00',
            'discount_percent' => 0,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/product-quantity-discounts/{$tier->id}", [
                'min_qty' => 15,
                'pricing_mode' => 'percent_discount',
                'discount_percent' => '8.25',
            ])
            ->assertOk()
            ->assertJsonPath('tier.pricing_mode', 'percent_discount')
            ->assertJsonPath('tier.unit_price', null)
            ->assertJsonPath('tier.discount_percent', '8.25')
            ->assertJsonPath('tier.tier_basis', 'charge_units');

        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $tier->id,
            'pricing_mode' => 'percent_discount',
            'unit_price' => null,
            'discount_percent' => 8.25,
            'tier_basis' => 'charge_units',
        ]);
    }

    public function test_tier_audit_snapshots_include_v2_fields(): void
    {
        $created = $this->actingAs($this->manager)
            ->postJson('/api/v1/product-quantity-discounts', [
                'product_id' => $this->product->id,
                'min_qty' => 10,
                'tier_basis' => 'charge_units',
                'pricing_mode' => 'fixed_unit_price',
                'unit_price' => '4500',
            ])
            ->assertCreated()
            ->json('tier');

        $createLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', ProductQuantityDiscount::class)
            ->where('model_id', $created['id'])
            ->sole();

        $this->assertSame('charge_units', $createLog->payload['after']['tier_basis']);
        $this->assertSame('fixed_unit_price', $createLog->payload['after']['pricing_mode']);
        $this->assertSame('4500.00', $createLog->payload['after']['unit_price']);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/product-quantity-discounts/{$created['id']}", [
                'min_qty' => 20,
                'tier_basis' => 'charge_units',
                'pricing_mode' => 'percent_discount',
                'discount_percent' => '12.5',
            ])
            ->assertOk();

        $updateLog = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', ProductQuantityDiscount::class)
            ->where('model_id', $created['id'])
            ->sole();

        $this->assertSame('charge_units', $updateLog->payload['before']['tier_basis']);
        $this->assertSame('fixed_unit_price', $updateLog->payload['before']['pricing_mode']);
        $this->assertSame('4500.00', $updateLog->payload['before']['unit_price']);
        $this->assertSame('charge_units', $updateLog->payload['after']['tier_basis']);
        $this->assertSame('percent_discount', $updateLog->payload['after']['pricing_mode']);
        $this->assertNull($updateLog->payload['after']['unit_price']);

        $this->actingAs($this->manager)
            ->deleteJson("/api/v1/product-quantity-discounts/{$created['id']}")
            ->assertNoContent();

        $deleteLog = ActivityLog::query()
            ->where('action', 'DELETE')
            ->where('model_type', ProductQuantityDiscount::class)
            ->where('model_id', $created['id'])
            ->sole();

        $this->assertSame('charge_units', $deleteLog->payload['before']['tier_basis']);
        $this->assertSame('percent_discount', $deleteLog->payload['before']['pricing_mode']);
        $this->assertNull($deleteLog->payload['before']['unit_price']);
    }

    public function test_production_and_other_wrong_roles_are_forbidden_without_money_data(): void
    {
        $branch = Branch::findOrFail((string) $this->product->branch_id);
        $designer = $this->user('designer', $branch);
        $production = $this->user('production', $branch);

        $tier = ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 5,
            'discount_percent' => 10,
        ]);

        $payload = [
            'product_id' => $this->product->id,
            'min_qty' => 15,
            'discount_percent' => 20,
        ];
        $updatePayload = [
            'min_qty' => 15,
            'discount_percent' => 20,
        ];

        $responses = [
            $this->actingAs($production)
                ->getJson('/api/v1/product-quantity-discounts')
                ->assertForbidden(),
            $this->actingAs($production)
                ->postJson('/api/v1/product-quantity-discounts', $payload)
                ->assertForbidden(),
            $this->actingAs($production)
                ->putJson("/api/v1/product-quantity-discounts/{$tier->id}", $updatePayload)
                ->assertForbidden(),
            $this->actingAs($production)
                ->deleteJson("/api/v1/product-quantity-discounts/{$tier->id}")
                ->assertForbidden(),
            $this->actingAs($designer)
                ->getJson('/api/v1/product-quantity-discounts')
                ->assertForbidden(),
            $this->actingAs($designer)
                ->postJson('/api/v1/product-quantity-discounts', $payload)
                ->assertForbidden(),
        ];

        foreach ($responses as $response) {
            $json = $response->json();
            $this->assertIsArray($json);

            foreach (['data', 'tier', 'tier_basis', 'pricing_mode', 'unit_price', 'discount_percent'] as $key) {
                $this->assertArrayNotHasKey($key, $json);
            }
        }

        $this->assertDatabaseCount('product_quantity_discounts', 1);
        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $tier->id,
            'min_qty' => 5,
        ]);
    }

    public function test_manager_only_sees_tiers_of_own_branch_products(): void
    {
        $otherBranch = Branch::create([
            'name' => 'Branch Two',
            'code' => Str::upper(Str::random(6)),
        ]);

        $foreignProduct = Product::forceCreate([
            'branch_id' => $otherBranch->id,
            'name' => 'Foreign Banner',
            'selling_unit' => 'm2',
            'product_category_id' => $this->product->product_category_id,
        ]);

        ProductQuantityDiscount::create([
            'product_id' => $this->product->id,
            'min_qty' => 5,
            'discount_percent' => 10,
        ]);

        ProductQuantityDiscount::create([
            'product_id' => $foreignProduct->id,
            'min_qty' => 5,
            'discount_percent' => 20,
        ]);

        $this->actingAs($this->manager)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.id', $this->product->id);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/product-quantity-discounts')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
