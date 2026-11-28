<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class QuoteOptionsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_designer_only_sees_products_from_their_branch(): void
    {
        $branchOne = Branch::create([
            'name' => 'Branch One',
            'code' => Str::upper(Str::random(6)),
        ]);
        $branchTwo = Branch::create([
            'name' => 'Branch Two',
            'code' => Str::upper(Str::random(6)),
        ]);

        $designer = User::factory()->create([
            'role' => 'designer',
            'branch_id' => $branchOne->id,
        ]);

        $category = ProductCategory::create(['name' => 'Banners']);

        $own = Product::forceCreate([
            'branch_id' => $branchOne->id,
            'name' => 'Own Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);
        $other = Product::forceCreate([
            'branch_id' => $branchTwo->id,
            'name' => 'Other Banner',
            'selling_unit' => 'pcs',
            'product_category_id' => $category->id,
        ]);

        $ids = collect(
            $this->actingAs($designer)
                ->getJson('/api/v1/quotes/options')
                ->assertOk()
                ->json('products')
        )->pluck('id')->all();

        $this->assertContains($own->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }
}
