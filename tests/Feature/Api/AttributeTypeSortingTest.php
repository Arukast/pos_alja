<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttributeTypeSortingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        // Migrations backfill finishing/cut/display; remove them for deterministic ordering.
        AttributeType::query()->delete();

        $this->owner = User::factory()->create([
            'role' => 'owner',
            'branch_id' => null,
        ]);

        AttributeType::create([
            'name' => 'Beta',
            'slug' => 'beta',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        AttributeType::create([
            'name' => 'Alpha',
            'slug' => 'alpha',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        AttributeType::create([
            'name' => 'Zebra',
            'slug' => 'zebra',
            'sort_order' => 2,
            'is_active' => true,
        ]);
    }

    public function test_attribute_types_sort_by_sort_order_ascending(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=sort_order&direction=asc')
            ->assertOk();

        $this->assertSame([1, 1, 2], collect($response->json('data'))->pluck('sort_order')->all());
    }

    public function test_attribute_types_sort_by_sort_order_descending(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=sort_order&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Zebra');

        $this->assertSame([2, 1, 1], collect($response->json('data'))->pluck('sort_order')->all());
    }

    public function test_attribute_types_sort_by_sort_order_without_direction_defaults_to_ascending(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=sort_order')
            ->assertOk();

        $this->assertSame([1, 1, 2], collect($response->json('data'))->pluck('sort_order')->all());
    }

    public function test_attribute_types_keep_default_sort_order_then_name_without_sort(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types')
            ->assertOk();

        $this->assertSame(
            ['Alpha', 'Beta', 'Zebra'],
            collect($response->json('data'))->pluck('name')->all()
        );
    }

    public function test_empty_sort_keeps_default_order(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=')
            ->assertOk();

        $this->assertSame(
            ['Alpha', 'Beta', 'Zebra'],
            collect($response->json('data'))->pluck('name')->all()
        );
    }

    public function test_attribute_types_ignore_direction_without_sort(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?direction=desc')
            ->assertOk();

        $this->assertSame(
            ['Alpha', 'Beta', 'Zebra'],
            collect($response->json('data'))->pluck('name')->all()
        );
    }

    public function test_guest_cannot_list_sorted_attribute_types(): void
    {
        $this->getJson('/api/v1/attribute-types?sort=sort_order&direction=asc')
            ->assertUnauthorized();
    }

    public function test_cashier_and_designer_cannot_list_sorted_attribute_types(): void
    {
        $branch = Branch::create(['name' => 'Sorting Branch']);

        foreach (['cashier', 'designer'] as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'branch_id' => $branch->id,
            ]);

            $this->actingAs($user)
                ->getJson('/api/v1/attribute-types?sort=sort_order&direction=asc')
                ->assertForbidden();
        }
    }

    public function test_every_allow_listed_sort_column_is_accepted_in_both_directions(): void
    {
        foreach (['name', 'slug', 'sort_order', 'is_active'] as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $response = $this->actingAs($this->owner)
                    ->getJson("/api/v1/attribute-types?sort={$column}&direction={$direction}")
                    ->assertOk();

                $this->assertIsArray($response->json('data'));
            }
        }
    }

    public function test_attribute_types_reject_unknown_sort_column(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->assertSame('Invalid sort column.', $response->json('errors.sort.0'));
    }

    public function test_attribute_types_reject_array_valued_sort(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort[]=name')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_attribute_types_reject_invalid_direction(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=sort_order&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');

        $this->assertSame('Invalid sort direction.', $response->json('errors.direction.0'));
    }

    public function test_attribute_types_return_paginated_envelope_with_default_per_page_twenty(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types')
            ->assertOk()
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ])
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.total', 3);
    }

    public function test_attribute_types_reject_out_of_bounds_pagination_params(): void
    {
        foreach (['page=0' => 'page', 'page=abc' => 'page', 'per_page=0' => 'per_page', 'per_page=101' => 'per_page', 'per_page=abc' => 'per_page'] as $query => $key) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/attribute-types?'.$query)
                ->assertStatus(422)
                ->assertJsonValidationErrors($key);
        }
    }

    public function test_attribute_type_pages_are_disjoint_and_together_follow_default_sort_order(): void
    {
        $pageOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?per_page=2&page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        $pageTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2);

        $this->assertSame(
            ['Alpha', 'Beta'],
            collect($pageOne->json('data'))->pluck('name')->all()
        );
        $this->assertSame(
            ['Zebra'],
            collect($pageTwo->json('data'))->pluck('name')->all()
        );

        $this->assertEmpty(array_intersect(
            collect($pageOne->json('data'))->pluck('id')->all(),
            collect($pageTwo->json('data'))->pluck('id')->all()
        ));
    }

    public function test_attribute_type_custom_sort_ties_break_by_id_across_pages(): void
    {
        $expectedIds = AttributeType::query()->pluck('id')->sort()->values()->all();

        $pageOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=is_active&direction=asc&per_page=2&page=1')
            ->assertOk();

        $pageTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=is_active&direction=asc&per_page=2&page=2')
            ->assertOk();

        $this->assertSame($expectedIds, [
            ...collect($pageOne->json('data'))->pluck('id')->all(),
            ...collect($pageTwo->json('data'))->pluck('id')->all(),
        ]);
    }

    public function test_production_and_branchless_manager_cannot_list_attribute_types(): void
    {
        $branch = Branch::create(['name' => 'Type Branch']);

        $production = User::factory()->create([
            'role' => 'production',
            'branch_id' => $branch->id,
        ]);
        $branchlessManager = User::factory()->create([
            'role' => 'manager',
            'branch_id' => null,
        ]);

        $this->actingAs($production)
            ->getJson('/api/v1/attribute-types')
            ->assertForbidden();

        $this->actingAs($branchlessManager)
            ->getJson('/api/v1/attribute-types')
            ->assertForbidden();
    }
}
