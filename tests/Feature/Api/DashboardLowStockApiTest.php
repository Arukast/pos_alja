<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class DashboardLowStockApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private ProductCategory $category;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Cabang Satu');
        $this->branchOne->update(['code' => 'B1']);
        $this->branchTwo = $this->branch('Cabang Dua');
        $this->branchTwo->update(['code' => 'B2']);

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
            'calculation_archetype' => 'surface_area',
        ]);
    }

    public function test_owner_dashboard_low_stock_alerts_cover_all_and_single_branch(): void
    {
        $this->getJson('/api/v1/dashboard')->assertUnauthorized();

        $this->seedLowStockScenario();

        $all = $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('low_stock_count', 8)
            ->assertJsonCount(5, 'low_stock_items');

        $items = $all->json('low_stock_items');

        $this->assertSame([
            ['Alpha Kritis', $this->branchOne->id, 'm2', '-5.00', '5.00'],
            ['Bravo Mendesak', $this->branchOne->id, 'lembar', '2.00', '8.00'],
            ['Charlie Dua Cabang', $this->branchOne->id, 'kg', '1.00', '5.00'],
            ['Delta Negatif', $this->branchOne->id, 'roll', '-3.00', '0.00'],
            ['Echo Cabang Dua', $this->branchTwo->id, 'pcs', '1.00', '4.00'],
        ], array_map(static fn (array $item): array => [
            $item['material_name'],
            $item['branch_id'],
            $item['unit'],
            $item['current_stock'],
            $item['min_stock'],
        ], $items));

        foreach ($items as $item) {
            $this->assertSame([
                'material_id',
                'material_name',
                'unit',
                'branch_id',
                'branch_name',
                'current_stock',
                'min_stock',
            ], array_keys($item));
            $this->assertIsString($item['current_stock']);
            $this->assertIsString($item['min_stock']);
            $this->assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', $item['current_stock']);
            $this->assertMatchesRegularExpression('/^-?\d+\.\d{2}$/', $item['min_stock']);
        }

        $this->assertSame($this->branchOne->name, $items[0]['branch_name']);

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('low_stock_count', 8);

        $branchOne = $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branchOne->id)
            ->assertOk()
            ->assertJsonPath('low_stock_count', 6)
            ->assertJsonCount(5, 'low_stock_items');

        $this->assertSame(
            ['Alpha Kritis', 'Bravo Mendesak', 'Charlie Dua Cabang', 'Delta Negatif', 'Foxtrot Minor'],
            array_column($branchOne->json('low_stock_items'), 'material_name')
        );

        foreach ($branchOne->json('low_stock_items') as $item) {
            $this->assertSame($this->branchOne->id, $item['branch_id']);
        }

        $branchTwo = $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id='.$this->branchTwo->id)
            ->assertOk()
            ->assertJsonPath('low_stock_count', 2)
            ->assertJsonCount(2, 'low_stock_items');

        $this->assertSame(
            ['Echo Cabang Dua', 'Charlie Dua Cabang'],
            array_column($branchTwo->json('low_stock_items'), 'material_name')
        );
    }

    public function test_manager_dashboard_low_stock_is_own_branch_only(): void
    {
        $this->seedLowStockScenario();

        $response = $this->actingAs($this->manager)
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('low_stock_count', 6)
            ->assertJsonCount(5, 'low_stock_items');

        $items = $response->json('low_stock_items');

        $this->assertSame(
            ['Alpha Kritis', 'Bravo Mendesak', 'Charlie Dua Cabang', 'Delta Negatif', 'Foxtrot Minor'],
            array_column($items, 'material_name')
        );

        foreach ($items as $item) {
            $this->assertSame($this->branchOne->id, $item['branch_id']);
            $this->assertSame($this->branchOne->name, $item['branch_name']);
        }

        foreach (['all', $this->branchTwo->id] as $branchId) {
            $this->actingAs($this->manager)
                ->getJson('/api/v1/dashboard?branch_id='.$branchId)
                ->assertForbidden();
        }

        $this->actingAs($this->user('manager', null))
            ->getJson('/api/v1/dashboard')
            ->assertForbidden();
    }

    public function test_cashier_designer_production_dashboards_omit_low_stock_keys(): void
    {
        $material = $this->makeMaterial('Alpha Kritis');
        $this->makeStock($material, $this->branchOne, 0, 5);

        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            $response = $this->actingAs($actor)
                ->getJson('/api/v1/dashboard')
                ->assertOk();

            $this->assertArrayNotHasKey('low_stock_count', $response->json());
            $this->assertArrayNotHasKey('low_stock_items', $response->json());
        }
    }

    public function test_deactivated_material_branch_and_stock_rows_are_excluded(): void
    {
        $included = $this->makeMaterial('Aktif Rendah');
        $this->makeStock($included, $this->branchOne, 1, 3);

        $inactiveMaterial = $this->makeMaterial('Bahan Nonaktif', 'm2', false);
        $this->makeStock($inactiveMaterial, $this->branchOne, 0, 5);

        $deletedMaterial = $this->makeMaterial('Bahan Terhapus');
        $this->makeStock($deletedMaterial, $this->branchOne, 0, 5);
        $deletedMaterial->delete();

        $inactiveStockMaterial = $this->makeMaterial('Stok Nonaktif');
        $this->makeStock($inactiveStockMaterial, $this->branchOne, 0, 5, false);

        $inactiveBranch = $this->branch('Cabang Nonaktif');
        $inactiveBranch->update(['is_active' => false]);
        $inactiveBranchMaterial = $this->makeMaterial('Cabang Nonaktif Bahan');
        $this->makeStock($inactiveBranchMaterial, $inactiveBranch, 0, 5);

        $deletedBranch = $this->branch('Cabang Terhapus');
        $deletedBranchMaterial = $this->makeMaterial('Cabang Terhapus Bahan');
        $this->makeStock($deletedBranchMaterial, $deletedBranch, 0, 5);
        $deletedBranch->delete();

        $this->actingAs($this->owner)
            ->getJson('/api/v1/dashboard?branch_id=all')
            ->assertOk()
            ->assertJsonPath('low_stock_count', 1)
            ->assertJsonCount(1, 'low_stock_items')
            ->assertJsonPath('low_stock_items.0.material_id', $included->id);
    }

    private function seedLowStockScenario(): void
    {
        $alpha = $this->makeMaterial('Alpha Kritis', 'm2');
        $bravo = $this->makeMaterial('Bravo Mendesak', 'lembar');
        $charlie = $this->makeMaterial('Charlie Dua Cabang', 'kg');
        $delta = $this->makeMaterial('Delta Negatif', 'roll');
        $echo = $this->makeMaterial('Echo Cabang Dua', 'pcs');
        $foxtrot = $this->makeMaterial('Foxtrot Minor', 'm2');
        $golf = $this->makeMaterial('Golf Pas Minimum', 'm2');
        $healthy = $this->makeMaterial('Hotel Aman', 'm2');
        $zeroZero = $this->makeMaterial('India Nol Nol', 'm2');

        $this->makeStock($alpha, $this->branchOne, -5, 5);
        $this->makeStock($bravo, $this->branchOne, 2, 8);
        $this->makeStock($charlie, $this->branchOne, 1, 5);
        $this->makeStock($charlie, $this->branchTwo, 0, 2);
        $this->makeStock($delta, $this->branchOne, -3, 0);
        $this->makeStock($echo, $this->branchTwo, 1, 4);
        $this->makeStock($foxtrot, $this->branchOne, 4, 5);
        $this->makeStock($golf, $this->branchOne, 5, 5);
        $this->makeStock($healthy, $this->branchOne, 10, 2);
        $this->makeStock($zeroZero, $this->branchOne, 0, 0);
    }

    private function makeMaterial(string $name, string $unit = 'm2', bool $isActive = true): Material
    {
        return Material::create([
            'name' => $name,
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => $unit,
            'cost' => 1000,
            'price' => 2000,
            'is_active' => $isActive,
        ]);
    }

    private function makeStock(
        Material $material,
        Branch $branch,
        float $currentStock,
        float $minStock,
        bool $isActive = true,
    ): MaterialBranchStock {
        return MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $branch->id,
            'current_stock' => $currentStock,
            'min_stock' => $minStock,
            'is_active' => $isActive,
        ]);
    }
}
