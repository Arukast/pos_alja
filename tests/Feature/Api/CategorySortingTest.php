<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategorySortingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create([
            'role' => 'owner',
            'branch_id' => null,
        ]);

        ProductCategory::create([
            'name' => 'Alpha',
            'calculation_archetype' => 'per_piece',
            'is_active' => true,
        ]);

        ProductCategory::create([
            'name' => 'Zeta',
            'calculation_archetype' => 'per_piece',
            'is_active' => true,
        ]);
    }

    public function test_categories_sort_by_name_ascending(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=name&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_categories_sort_by_name_descending(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=name&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Zeta')
            ->assertJsonPath('data.1.name', 'Alpha');
    }

    public function test_categories_sort_by_name_without_direction_defaults_to_ascending(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=name')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_categories_keep_default_name_order_without_sort(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_empty_sort_keeps_default_order(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_categories_ignore_direction_without_sort(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_guest_cannot_list_sorted_categories(): void
    {
        $this->getJson('/api/v1/categories?sort=name&direction=asc')
            ->assertUnauthorized();
    }

    public function test_cashier_and_designer_cannot_list_sorted_categories(): void
    {
        $branch = Branch::create(['name' => 'Sorting Branch']);

        foreach (['cashier', 'designer'] as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'branch_id' => $branch->id,
            ]);

            $this->actingAs($user)
                ->getJson('/api/v1/categories?sort=name&direction=asc')
                ->assertForbidden();
        }
    }

    public function test_every_allow_listed_sort_column_is_accepted_in_both_directions(): void
    {
        foreach (['name', 'description', 'is_active'] as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $response = $this->actingAs($this->owner)
                    ->getJson("/api/v1/categories?sort={$column}&direction={$direction}")
                    ->assertOk();

                $this->assertIsArray($response->json('data'));
            }
        }
    }

    public function test_categories_reject_unknown_sort_column(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->assertSame('Invalid sort column.', $response->json('errors.sort.0'));
    }

    public function test_categories_reject_array_valued_sort(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort[]=name')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_categories_reject_invalid_direction(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=name&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');

        $this->assertSame('Invalid sort direction.', $response->json('errors.direction.0'));
    }

    public function test_categories_return_paginated_envelope_with_default_per_page_twenty(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/categories')
            ->assertOk()
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ])
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_categories_reject_out_of_bounds_pagination_params(): void
    {
        foreach (['page=0' => 'page', 'page=abc' => 'page', 'per_page=0' => 'per_page', 'per_page=101' => 'per_page', 'per_page=abc' => 'per_page'] as $query => $key) {
            $this->actingAs($this->owner)
                ->getJson('/api/v1/categories?'.$query)
                ->assertStatus(422)
                ->assertJsonValidationErrors($key);
        }
    }

    public function test_category_pages_are_disjoint_and_together_follow_default_name_order(): void
    {
        foreach (['Charlie', 'Bravo', 'Delta', 'Echo'] as $name) {
            ProductCategory::create([
                'name' => $name,
                'calculation_archetype' => 'per_piece',
                'is_active' => true,
            ]);
        }

        $pageOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?per_page=3&page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 3)
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('meta.last_page', 2);

        $pageTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?per_page=3&page=2')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2);

        $names = [
            ...collect($pageOne->json('data'))->pluck('name')->all(),
            ...collect($pageTwo->json('data'))->pluck('name')->all(),
        ];

        $this->assertSame(['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Zeta'], $names);

        $pageOneIds = collect($pageOne->json('data'))->pluck('id')->all();
        $pageTwoIds = collect($pageTwo->json('data'))->pluck('id')->all();

        $this->assertEmpty(array_intersect($pageOneIds, $pageTwoIds));
    }

    public function test_category_custom_sort_ties_break_by_id_across_pages(): void
    {
        ProductCategory::query()->delete();

        $created = [];

        foreach (['Zulu Tie', 'Mike Tie', 'Alpha Tie'] as $name) {
            $created[] = ProductCategory::create([
                'name' => $name,
                'description' => 'Tie Description',
                'calculation_archetype' => 'per_piece',
                'is_active' => true,
            ]);
        }

        $expectedIds = collect($created)->pluck('id')->sort()->values()->all();

        $pageOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=description&direction=asc&per_page=2&page=1')
            ->assertOk();

        $pageTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?sort=description&direction=asc&per_page=2&page=2')
            ->assertOk();

        $this->assertSame($expectedIds, [
            ...collect($pageOne->json('data'))->pluck('id')->all(),
            ...collect($pageTwo->json('data'))->pluck('id')->all(),
        ]);
    }

    public function test_category_search_and_is_active_filters_apply_across_pages(): void
    {
        ProductCategory::query()->delete();

        foreach (['Panda One', 'Panda Two', 'Panda Three'] as $name) {
            ProductCategory::create([
                'name' => $name,
                'calculation_archetype' => 'per_piece',
                'is_active' => true,
            ]);
        }

        ProductCategory::create([
            'name' => 'Panda Inactive',
            'calculation_archetype' => 'per_piece',
            'is_active' => false,
        ]);
        ProductCategory::create([
            'name' => 'Other Active',
            'calculation_archetype' => 'per_piece',
            'is_active' => true,
        ]);

        $pageOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?search=Panda&is_active=1&per_page=2&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $pageTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/categories?search=Panda&is_active=1&per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $names = [
            ...collect($pageOne->json('data'))->pluck('name')->all(),
            ...collect($pageTwo->json('data'))->pluck('name')->all(),
        ];

        $this->assertSame(['Panda One', 'Panda Three', 'Panda Two'], $names);
    }

    public function test_production_and_branchless_manager_cannot_list_categories(): void
    {
        $branch = Branch::create(['name' => 'Category Branch']);

        $production = User::factory()->create([
            'role' => 'production',
            'branch_id' => $branch->id,
        ]);
        $branchlessManager = User::factory()->create([
            'role' => 'manager',
            'branch_id' => null,
        ]);

        $this->actingAs($production)
            ->getJson('/api/v1/categories')
            ->assertForbidden();

        $this->actingAs($branchlessManager)
            ->getJson('/api/v1/categories')
            ->assertForbidden();
    }
}
