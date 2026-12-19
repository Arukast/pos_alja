<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttributeSortingTest extends TestCase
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

        $branch = Branch::create(['name' => 'Attribute Sorting Branch']);

        Attribute::create([
            'branch_id' => $branch->id,
            'name' => 'Alpha',
            'type' => 'finishing',
            'price' => 900,
            'cost' => 100,
            'is_active' => true,
        ]);

        Attribute::create([
            'branch_id' => $branch->id,
            'name' => 'Zeta',
            'type' => 'finishing',
            'price' => 100,
            'cost' => 10,
            'is_active' => true,
        ]);
    }

    public function test_attributes_sort_by_price_ascending(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=price&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Zeta')
            ->assertJsonPath('data.1.name', 'Alpha');
    }

    public function test_attributes_sort_by_price_descending(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=price&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_attributes_sort_by_price_without_direction_defaults_to_ascending(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=price')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Zeta')
            ->assertJsonPath('data.1.name', 'Alpha');
    }

    public function test_attributes_keep_default_name_order_without_sort(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_empty_sort_keeps_default_order(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_attributes_ignore_direction_without_sort(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Alpha')
            ->assertJsonPath('data.1.name', 'Zeta');
    }

    public function test_guest_cannot_list_sorted_attributes(): void
    {
        $this->getJson('/api/v1/attributes?sort=price&direction=asc')
            ->assertUnauthorized();
    }

    public function test_cashier_and_designer_cannot_list_sorted_attributes(): void
    {
        $branch = Branch::create(['name' => 'Sorting Branch']);

        foreach (['cashier', 'designer'] as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'branch_id' => $branch->id,
            ]);

            $this->actingAs($user)
                ->getJson('/api/v1/attributes?sort=price&direction=asc')
                ->assertForbidden();
        }
    }

    public function test_every_allow_listed_sort_column_is_accepted_in_both_directions(): void
    {
        foreach (['name', 'price', 'cost', 'is_active'] as $column) {
            foreach (['asc', 'desc'] as $direction) {
                $response = $this->actingAs($this->owner)
                    ->getJson("/api/v1/attributes?sort={$column}&direction={$direction}")
                    ->assertOk();

                $this->assertIsArray($response->json('data'));
            }
        }
    }

    public function test_attributes_reject_unknown_sort_column(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->assertSame('Invalid sort column.', $response->json('errors.sort.0'));
    }

    public function test_attributes_reject_array_valued_sort(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort[]=name')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_attributes_reject_invalid_direction(): void
    {
        $response = $this->actingAs($this->owner)
            ->getJson('/api/v1/attributes?sort=price&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');

        $this->assertSame('Invalid sort direction.', $response->json('errors.direction.0'));
    }
}
