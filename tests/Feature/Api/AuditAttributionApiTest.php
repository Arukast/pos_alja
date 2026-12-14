<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class AuditAttributionApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    public function test_owner_user_write_records_target_branch(): void
    {
        $owner = $this->user('owner', null);
        $branchB = $this->branch('Branch B');

        $this->actingAs($owner)
            ->postJson('/api/v1/users', [
                'name' => 'Manager B',
                'username' => 'manager.b',
                'email' => 'manager.b@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'manager',
                'branch_id' => $branchB->id,
            ])
            ->assertCreated();

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', User::class)
            ->firstOrFail();

        $this->assertSame($branchB->id, $log->branch_id);
    }

    public function test_owner_branch_write_records_target_branch(): void
    {
        $owner = $this->user('owner', null);

        $response = $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Target Branch',
                'code' => 'TGT',
            ])
            ->assertCreated();

        $log = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Branch::class)
            ->firstOrFail();

        $this->assertSame($response->json('branch.id'), $log->branch_id);
    }

    public function test_owner_product_write_records_product_branch(): void
    {
        $owner = $this->user('owner', null);
        $branchB = $this->branch('Branch B');
        $category = $this->category();

        $created = $this->actingAs($owner)
            ->postJson('/api/v1/products', [
                'name' => 'Branch B Product',
                'branch_id' => $branchB->id,
                'product_category_id' => $category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertCreated()
            ->json('product.id');

        $this->actingAs($owner)
            ->putJson("/api/v1/products/{$created}", [
                'name' => 'Branch B Product Updated',
                'product_category_id' => $category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertOk();

        $this->actingAs($owner)
            ->deleteJson("/api/v1/products/{$created}")
            ->assertNoContent();

        $this->actingAs($owner)
            ->postJson("/api/v1/products/{$created}/restore")
            ->assertOk();

        foreach (['CREATE', 'UPDATE', 'DELETE', 'RESTORE'] as $action) {
            $log = ActivityLog::query()
                ->where('action', $action)
                ->where('model_type', Product::class)
                ->where('model_id', $created)
                ->firstOrFail();

            $this->assertSame($branchB->id, $log->branch_id, "Action {$action} should record the product branch.");
        }
    }

    public function test_product_branch_move_broadcasts_both_branches(): void
    {
        Event::fake([OrderUpdated::class]);

        $owner = $this->user('owner', null);
        $branchA = $this->branch('Branch A');
        $branchB = $this->branch('Branch B');
        $category = $this->category();
        $product = Product::forceCreate([
            'name' => 'Moving Product',
            'branch_id' => $branchA->id,
            'product_category_id' => $category->id,
            'selling_unit' => 'pcs',
        ]);

        $this->actingAs($owner)
            ->putJson("/api/v1/products/{$product->id}", [
                'name' => 'Moving Product',
                'branch_id' => $branchB->id,
                'product_category_id' => $category->id,
                'selling_unit' => 'pcs',
            ])
            ->assertOk();

        $branchIds = $this->dispatchedBranchIds();

        $this->assertSame([$branchA->id, $branchB->id], array_slice($branchIds, 0, 2));

        $log = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Product::class)
            ->where('model_id', $product->id)
            ->firstOrFail();

        $this->assertSame($branchB->id, $log->branch_id);
    }

    public function test_attribute_write_broadcasts_attribute_branch(): void
    {
        $owner = $this->user('owner', null);
        $branchB = $this->branch('Branch B');

        Event::fake([OrderUpdated::class]);

        $attributeId = $this->actingAs($owner)
            ->postJson('/api/v1/attributes', [
                'name' => 'Glossy',
                'type' => 'finishing',
                'branch_id' => $branchB->id,
                'price' => 5000,
                'cost' => 2000,
            ])
            ->assertCreated()
            ->json('attribute.id');

        $this->assertSame($branchB->id, $this->dispatchedBranchIds()[0] ?? null);

        $manager = $this->user('manager', $branchB);

        Event::fake([OrderUpdated::class]);

        $this->actingAs($manager)
            ->putJson("/api/v1/attributes/{$attributeId}", [
                'name' => 'Glossy Updated',
                'type' => 'finishing',
                'price' => 6000,
                'cost' => 2500,
            ])
            ->assertOk();

        $this->assertSame($branchB->id, $this->dispatchedBranchIds()[0] ?? null);
    }

    public function test_user_and_branch_writes_do_not_double_broadcast(): void
    {
        $owner = $this->user('owner', null);
        $branchB = $this->branch('Branch B');

        Event::fake([OrderUpdated::class]);

        $this->actingAs($owner)
            ->postJson('/api/v1/users', [
                'name' => 'Cashier B',
                'username' => 'cashier.b',
                'email' => 'cashier.b@example.com',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => 'cashier',
                'branch_id' => $branchB->id,
            ])
            ->assertCreated();

        Event::assertDispatchedTimes(OrderUpdated::class, 1);

        Event::fake([OrderUpdated::class]);

        $this->actingAs($owner)
            ->postJson('/api/v1/branches', [
                'name' => 'Another Branch',
                'code' => 'ANB',
            ])
            ->assertCreated();

        Event::assertDispatchedTimes(OrderUpdated::class, 1);
    }

    /**
     * @return list<string|null>
     */
    private function dispatchedBranchIds(): array
    {
        return Event::dispatched(OrderUpdated::class)
            ->map(static fn (array $arguments): ?string => $arguments[0]->branchId)
            ->values()
            ->all();
    }

    private function category(): ProductCategory
    {
        return ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);
    }
}
