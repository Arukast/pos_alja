<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

final class ProductCategoryUniqueNameTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    private User $manager;

    private User $branchlessManager;

    private User $cashier;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = $this->branch('Category Branch');
        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branch);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->branch);
        $this->category = ProductCategory::create([
            'name' => 'Nota',
            'description' => 'Cetak nota',
            'is_active' => true,
        ]);
    }

    public function test_duplicate_name_returns_422(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', ['name' => 'Nota'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name')
            ->assertJsonPath('errors.name.0', 'Nama kategori sudah digunakan.');

        $this->assertSame(1, ProductCategory::query()->count());
    }

    public function test_case_variant_duplicate_returns_422(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', ['name' => 'nota'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name')
            ->assertJsonPath('errors.name.0', 'Nama kategori sudah digunakan.');

        $this->assertSame(1, ProductCategory::query()->count());
    }

    public function test_name_is_trimmed_before_uniqueness_check(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', ['name' => '  Nota  '])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name')
            ->assertJsonPath('errors.name.0', 'Nama kategori sudah digunakan.');

        $this->assertSame(1, ProductCategory::query()->count());
    }

    public function test_update_ignoring_own_name_succeeds(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$this->category->id}", [
                'name' => 'Nota',
                'description' => 'Cetak nota diperbarui',
            ])
            ->assertOk()
            ->assertJsonPath('category.name', 'Nota')
            ->assertJsonPath('category.description', 'Cetak nota diperbarui');
    }

    public function test_update_to_other_existing_name_returns_422(): void
    {
        ProductCategory::create([
            'name' => 'Display',
            'description' => 'Media promosi',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/categories/{$this->category->id}", [
                'name' => 'Display',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name')
            ->assertJsonPath('errors.name.0', 'Nama kategori sudah digunakan.');

        $this->assertDatabaseHas('product_categories', [
            'id' => $this->category->id,
            'name' => 'Nota',
        ]);
    }

    public function test_owner_can_create_category_with_trimmed_name(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/categories', [
                'name' => '  Stempel  ',
                'description' => 'Stempel kayu',
            ])
            ->assertCreated()
            ->assertJsonPath('category.name', 'Stempel')
            ->assertJsonPath('category.description', 'Stempel kayu')
            ->assertJsonPath('category.is_active', true);

        $this->assertDatabaseHas('product_categories', ['name' => 'Stempel']);
    }

    public function test_guest_and_non_owner_cannot_write_categories(): void
    {
        $this->postJson('/api/v1/categories', ['name' => 'Guest'])
            ->assertUnauthorized();
        $this->putJson("/api/v1/categories/{$this->category->id}", ['name' => 'Guest'])
            ->assertUnauthorized();

        foreach ([$this->manager, $this->branchlessManager, $this->cashier] as $actor) {
            $this->actingAs($actor)
                ->postJson('/api/v1/categories', ['name' => 'Forbidden'])
                ->assertForbidden();
            $this->actingAs($actor)
                ->putJson("/api/v1/categories/{$this->category->id}", ['name' => 'Forbidden'])
                ->assertForbidden();
        }

        $this->assertSame(1, ProductCategory::query()->count());
        $this->assertDatabaseHas('product_categories', [
            'id' => $this->category->id,
            'name' => 'Nota',
        ]);
    }
}
