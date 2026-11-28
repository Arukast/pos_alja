<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Support\MaterialPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MaterialPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_effective_money_prefers_branch_override_and_falls_back_to_global(): void
    {
        $category = ProductCategory::create(['name' => 'Pricing Category']);

        $material = Material::create([
            'name' => 'Priced Material',
            'product_category_id' => $category->id,
            'price' => 100,
            'cost' => 60,
        ]);
        $branchA = Branch::create(['name' => 'Branch A']);
        $branchB = Branch::create(['name' => 'Branch B']);

        MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $branchA->id,
            'current_stock' => 10,
            'min_stock' => 1,
            'price' => 150,
            'cost' => 90,
        ]);

        $this->assertSame(
            ['price' => 150.0, 'cost' => 90.0],
            MaterialPricing::effective($material->id, $branchA->id)
        );
        $this->assertSame(
            ['price' => 100.0, 'cost' => 60.0],
            MaterialPricing::effective($material->id, $branchB->id)
        );
        $this->assertSame(
            ['price' => 100.0, 'cost' => 60.0],
            MaterialPricing::effective($material->id, null)
        );
    }

    public function test_effective_money_falls_back_per_field_and_treats_all_as_global(): void
    {
        $category = ProductCategory::create(['name' => 'Partial Category']);

        $material = Material::create([
            'name' => 'Partial Material',
            'product_category_id' => $category->id,
            'price' => 100,
            'cost' => 60,
        ]);
        $branch = Branch::create(['name' => 'Partial Branch']);

        MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $branch->id,
            'current_stock' => 10,
            'min_stock' => 1,
            'price' => 175,
        ]);

        $this->assertSame(
            ['price' => 175.0, 'cost' => 60.0],
            MaterialPricing::effective($material->id, $branch->id)
        );
        $this->assertSame(
            ['price' => 100.0, 'cost' => 60.0],
            MaterialPricing::effective($material->id, 'all')
        );
    }
}
