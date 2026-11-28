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
}
