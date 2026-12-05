<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\User;
use App\Modules\Catalog\Http\Resources\AttributeResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class AttributeCostVisibilityTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private User $designer;

    private User $manager;

    private User $owner;

    private Attribute $attribute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);

        $this->designer = $this->user('designer', $this->branchOne);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->owner = $this->user('owner', null);

        $this->attribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Glossy',
            'type' => 'finishing',
            'price' => 1500,
            'cost' => 700,
            'is_active' => true,
        ]);
    }

    public function test_designer_quote_options_omit_attribute_cost(): void
    {
        $attributes = $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->json('attributes');

        $attribute = collect($attributes)->firstWhere('id', $this->attribute->id);

        $this->assertNotNull($attribute);
        $this->assertArrayNotHasKey('cost', $attribute);
        $this->assertSame('1500.00', $attribute['price']);
    }

    public function test_owner_and_manager_attribute_lists_keep_cost(): void
    {
        $secondAttribute = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Lamination',
            'type' => 'finishing',
            'price' => 2000,
            'cost' => 900,
            'is_active' => true,
        ]);

        foreach ([$this->owner, $this->manager] as $user) {
            $rows = $this->actingAs($user)
                ->getJson('/api/v1/attributes')
                ->assertOk()
                ->json('data');

            $branchRow = collect($rows)->firstWhere('id', $this->attribute->id);

            $this->assertNotNull($branchRow);
            $this->assertSame('700.00', $branchRow['cost']);
            $this->assertSame('1500.00', $branchRow['price']);

            $secondRow = collect($rows)->firstWhere('id', $secondAttribute->id);

            $this->assertNotNull($secondRow);
            $this->assertSame('900.00', $secondRow['cost']);
        }
    }

    public function test_guest_and_designer_cannot_read_attribute_management_list(): void
    {
        $this->getJson('/api/v1/attributes')->assertUnauthorized();

        $this->actingAs($this->designer)
            ->getJson('/api/v1/attributes')
            ->assertForbidden();
    }

    public function test_production_attribute_resource_omits_price(): void
    {
        foreach (['owner', 'manager', 'designer', 'cashier', 'production'] as $role) {
            $request = Request::create('/');
            $request->setUserResolver(fn () => $this->user($role, $role === 'owner' ? null : $this->branchOne));
            $data = (new AttributeResource($this->attribute))->resolve($request);

            if ($role === 'production') {
                $this->assertArrayNotHasKey('price', $data);
                $this->assertArrayNotHasKey('cost', $data);
            } else {
                $this->assertSame('1500.00', $data['price']);
                if (in_array($role, ['owner', 'manager'], true)) {
                    $this->assertSame('700.00', $data['cost']);
                } else {
                    $this->assertArrayNotHasKey('cost', $data);
                }
            }
        }
    }

    public function test_designer_quote_options_keep_attribute_price(): void
    {
        $attributes = $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->json('attributes');

        $attribute = collect($attributes)->firstWhere('id', $this->attribute->id);

        $this->assertNotNull($attribute);
        $this->assertSame('1500.00', $attribute['price']);
        $this->assertArrayNotHasKey('cost', $attribute);
        $this->assertArrayNotHasKey('profit', $attribute);
    }

    public function test_type_name_is_present_for_every_role(): void
    {
        foreach ([$this->owner, $this->manager] as $user) {
            $rows = $this->actingAs($user)
                ->getJson('/api/v1/attributes')
                ->assertOk()
                ->json('data');

            $row = collect($rows)->firstWhere('id', $this->attribute->id);

            $this->assertNotNull($row);
            $this->assertSame('Finishing', $row['type_name']);
        }

        $quoteAttributes = $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->json('attributes');

        $row = collect($quoteAttributes)->firstWhere('id', $this->attribute->id);

        $this->assertNotNull($row);
        $this->assertSame('Finishing', $row['type_name']);
        $this->assertArrayNotHasKey('cost', $row);
    }

    public function test_orphan_type_attribute_reports_the_raw_slug_for_every_role(): void
    {
        $orphan = Attribute::create([
            'branch_id' => $this->branchOne->id,
            'name' => 'Orphan',
            'type' => 'orphan',
            'price' => 1500,
            'cost' => 700,
            'is_active' => true,
        ]);

        foreach ([$this->owner, $this->manager] as $user) {
            $rows = $this->actingAs($user)
                ->getJson('/api/v1/attributes')
                ->assertOk()
                ->json('data');

            $row = collect($rows)->firstWhere('id', $orphan->id);

            $this->assertNotNull($row);
            $this->assertSame('orphan', $row['type_name']);
        }

        $quoteAttributes = $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->json('attributes');

        $row = collect($quoteAttributes)->firstWhere('id', $orphan->id);

        $this->assertNotNull($row);
        $this->assertSame('orphan', $row['type_name']);
    }

    public function test_pricing_unit_is_visible_to_all_roles_but_usage_is_owner_manager_only(): void
    {
        $this->attribute->update([
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.0200',
        ]);

        foreach ([$this->owner, $this->manager] as $actor) {
            $rows = $this->actingAs($actor)->getJson('/api/v1/attributes')->assertOk()->json('data');
            $row = collect($rows)->firstWhere('id', $this->attribute->id);

            $this->assertNotNull($row);
            $this->assertSame('per_m2', $row['pricing_unit']);
            $this->assertSame('0.0200', $row['material_usage_per_unit']);
        }

        $quoteRows = $this->actingAs($this->designer)
            ->getJson('/api/v1/quotes/options')
            ->assertOk()
            ->json('attributes');
        $row = collect($quoteRows)->firstWhere('id', $this->attribute->id);

        $this->assertNotNull($row);
        $this->assertSame('per_m2', $row['pricing_unit']);
        $this->assertArrayNotHasKey('material_usage_per_unit', $row);
        $this->assertArrayNotHasKey('cost', $row);
    }
}
