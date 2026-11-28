<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\AttributeType;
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

    public function test_attribute_types_reject_unknown_sort_column(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=not_a_column')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    public function test_attribute_types_reject_array_valued_sort(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort[]=name')
            ->assertStatus(422);
    }

    public function test_attribute_types_reject_invalid_direction(): void
    {
        $this->actingAs($this->owner)
            ->getJson('/api/v1/attribute-types?sort=sort_order&direction=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
    }
}
