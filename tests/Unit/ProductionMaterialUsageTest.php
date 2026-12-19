<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Services\ProductionMaterialUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ProductionMaterialUsageTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private ProductCategory $category;

    private Invoice $invoice;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create(['name' => 'Usage Branch']);
        $this->category = ProductCategory::create(['name' => 'Usage Category']);
        $customer = Customer::create(['name' => 'Usage Customer', 'type' => 'Reguler']);
        $this->invoice = Invoice::create([
            'invoice_number' => 'INV-USE-'.Str::upper(Str::random(8)),
            'branch_id' => $this->branch->id,
            'created_date' => now()->toDateString(),
            'customer_id' => $customer->id,
        ]);
    }

    public function test_main_m2_material_uses_area_quantity_sheets_per_unit_and_yield(): void
    {
        $product = $this->product('m2', [
            'supports_pages' => true,
            'pages_per_sheet' => 1,
            'default_pages' => 2,
        ]);
        $material = $this->material('m2');
        $product->materials()->sync([$material->id => ['yield_quantity' => '2.0000']]);

        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => $material->id,
            'area' => 3,
            'quantity' => 2,
            'sides' => 1,
            'page_count' => 2,
        ]);

        $this->assertSame(
            [['material_id' => $material->id, 'quantity' => 6.0]],
            $this->usage($order)
        );
    }

    public function test_main_meter_lari_material_formulas(): void
    {
        $bannerProduct = $this->product('meter_lari', ['fixed_roll_width' => '0.6000']);
        $rollMaterial = $this->material('m2');
        $bannerOrder = $this->order([
            'product_id' => $bannerProduct->id,
            'material_id' => $rollMaterial->id,
            'area' => 0,
            'length' => 10,
            'quantity' => 2,
        ]);

        $this->assertSame(
            [['material_id' => $rollMaterial->id, 'quantity' => 12.0]],
            $this->usage($bannerOrder)
        );

        $cutProduct = $this->product('meter_lari', ['fixed_roll_width' => null]);
        $stickerMaterial = $this->material('pcs');
        $cutOrder = $this->order([
            'product_id' => $cutProduct->id,
            'material_id' => $stickerMaterial->id,
            'area' => 0,
            'length' => 4,
            'quantity' => 3,
        ]);

        $this->assertSame(
            [['material_id' => $stickerMaterial->id, 'quantity' => 12.0]],
            $this->usage($cutOrder)
        );
    }

    public function test_main_material_falls_back_to_quantity_times_sheets_per_unit(): void
    {
        $product = $this->product('pcs', [
            'supports_pages' => true,
            'pages_per_sheet' => 1,
            'default_pages' => 3,
        ]);
        $material = $this->material('lembar');
        $product->materials()->sync([$material->id => ['yield_quantity' => '2.0000']]);

        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => $material->id,
            'area' => 0,
            'quantity' => 4,
            'sides' => 1,
            'page_count' => 3,
        ]);

        $this->assertSame(
            [['material_id' => $material->id, 'quantity' => 6.0]],
            $this->usage($order)
        );
    }

    public function test_product_null_uses_single_sides_pages_and_sheets(): void
    {
        $material = $this->material('m2');
        $order = $this->order([
            'product_id' => null,
            'material_id' => $material->id,
            'area' => 2,
            'quantity' => 3,
        ]);

        $this->assertSame(
            [['material_id' => $material->id, 'quantity' => 6.0]],
            $this->usage($order)
        );
    }

    public function test_bom_quantities_use_raw_units_pages_sheets_and_flat(): void
    {
        $product = $this->product('m2', [
            'requires_material' => false,
            'supports_pages' => true,
            'pages_per_sheet' => 1,
            'default_pages' => 4,
        ]);
        $materials = [
            'per_unit' => $this->material('pcs'),
            'per_page' => $this->material('pcs'),
            'per_sheet' => $this->material('pcs'),
            'flat' => $this->material('pcs'),
        ];
        $definitions = [
            'per_unit' => ['0.5', 2.0],
            'per_page' => ['0.25', 2.0],
            'per_sheet' => ['0.125', 1.0],
            'flat' => ['3', 3.0],
        ];

        foreach ($definitions as $basis => [$usage, $expected]) {
            ProductBomItem::create([
                'product_id' => $product->id,
                'material_id' => $materials[$basis]->id,
                'usage_per_unit' => $usage,
                'usage_basis' => $basis,
                'include_price' => false,
            ]);
        }

        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'area' => 2,
            'quantity' => 2,
            'sides' => 1,
            'page_count' => 4,
        ]);

        $lines = $this->usage($order);
        $actual = array_column($lines, 'quantity', 'material_id');
        $expected = [];

        foreach ($definitions as $basis => [$usage, $quantity]) {
            $expected[$materials[$basis]->id] = $quantity;
        }

        ksort($actual, SORT_STRING);
        ksort($expected, SORT_STRING);

        $this->assertSame($expected, $actual);
    }

    public function test_meter_lari_bom_per_unit_uses_length_raw_units(): void
    {
        $product = $this->product('meter_lari', [
            'requires_material' => false,
            'fixed_roll_width' => '0.6000',
        ]);
        $material = $this->material('pcs');
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $material->id,
            'usage_per_unit' => '2',
            'usage_basis' => 'per_unit',
            'include_price' => false,
        ]);

        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'length' => 3,
            'quantity' => 2,
        ]);

        $this->assertSame(
            [['material_id' => $material->id, 'quantity' => 12.0]],
            $this->usage($order)
        );
    }

    public function test_variant_linked_material_and_bom_deduct_when_requires_material_is_false(): void
    {
        $product = $this->product('pcs', ['requires_material' => false]);
        $bomMaterial = $this->material('pcs');
        $variantMaterial = $this->material('pcs');
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '2',
            'usage_basis' => 'flat',
            'include_price' => false,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'material_id' => $variantMaterial->id,
            'is_active' => true,
        ]);

        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'variant_id' => $variant->id,
            'quantity' => 10,
        ]);

        $lines = $this->usage($order);
        $actual = array_column($lines, 'quantity', 'material_id');

        $this->assertSame([
            $bomMaterial->id => 2.0,
            $variantMaterial->id => 10.0,
        ], $this->sortedByMaterialId($actual));
    }

    public function test_per_sheet_attribute_usage_uses_quantity_times_sheets_per_unit(): void
    {
        $product = $this->product('pcs', [
            'requires_material' => false,
            'supports_pages' => true,
            'pages_per_sheet' => 1,
            'default_pages' => 4,
        ]);
        $material = $this->material('pcs');
        $attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Per Sheet Finishing',
            'type' => 'finishing',
            'price' => 0,
            'cost' => 0,
            'material_id' => $material->id,
            'pricing_unit' => 'per_sheet',
            'material_usage_per_unit' => '0.5000',
            'is_active' => true,
        ]);

        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'attribute_quantities' => [$attribute->id => 3],
            'quantity' => 2,
            'sides' => 1,
            'page_count' => 4,
        ]);

        $this->assertSame(
            [['material_id' => $material->id, 'quantity' => 12.0]],
            $this->usage($order)
        );
    }

    public function test_lines_are_aggregated_by_material_and_sorted_by_material_id(): void
    {
        $main = $this->material('pcs');
        $bomMaterial = $this->material('pcs');
        $variantMaterial = $this->material('pcs');
        $product = $this->product('pcs', ['requires_material' => true]);
        $product->materials()->sync([$main->id => ['yield_quantity' => '1.0000']]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '3',
            'usage_basis' => 'flat',
            'include_price' => false,
        ]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'material_id' => $variantMaterial->id,
            'is_active' => true,
        ]);
        $attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Share Main Material',
            'type' => 'finishing',
            'price' => 0,
            'cost' => 0,
            'material_id' => $main->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '1.0000',
            'is_active' => true,
        ]);

        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => $main->id,
            'variant_id' => $variant->id,
            'selected_attributes' => [$attribute->id],
            'attribute_quantities' => [$attribute->id => 1],
            'quantity' => 2,
        ]);

        $lines = $this->usage($order);
        $ids = [$main->id, $bomMaterial->id, $variantMaterial->id];
        sort($ids, SORT_STRING);
        $quantities = [
            $main->id => 4.0,
            $bomMaterial->id => 3.0,
            $variantMaterial->id => 2.0,
        ];
        $expected = [];

        foreach ($ids as $id) {
            $expected[] = ['material_id' => $id, 'quantity' => $quantities[$id]];
        }

        $this->assertSame($expected, $lines);
    }

    public function test_unavailable_main_material_throws_materials_error(): void
    {
        $product = $this->product('pcs', ['requires_material' => true]);
        $inactive = $this->material('pcs');
        $inactive->update(['is_active' => false]);
        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => $inactive->id,
            'quantity' => 1,
        ]);

        $this->assertUsageError($order, 'materials', 'Bahan pada pesanan ini tidak tersedia.');

        $deleted = $this->material('pcs');
        $deleted->delete();
        $deletedOrder = $this->order([
            'product_id' => $product->id,
            'material_id' => $deleted->id,
            'quantity' => 1,
        ]);

        $this->assertUsageError($deletedOrder, 'materials', 'Bahan pada pesanan ini tidak tersedia.');
    }

    public function test_unavailable_bom_material_throws_materials_error(): void
    {
        $product = $this->product('pcs', ['requires_material' => false]);
        $bomMaterial = $this->material('pcs');
        $bomMaterial->update(['is_active' => false]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $bomMaterial->id,
            'usage_per_unit' => '1',
            'usage_basis' => 'per_unit',
            'include_price' => false,
        ]);
        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'quantity' => 1,
        ]);

        $this->assertUsageError($order, 'materials', 'Bahan pada pesanan ini tidak tersedia.');
    }

    public function test_unavailable_variant_material_throws_materials_error(): void
    {
        $product = $this->product('pcs', ['requires_material' => false]);
        $variantMaterial = $this->material('pcs');
        $variantMaterial->update(['is_active' => false]);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'XL',
            'material_id' => $variantMaterial->id,
            'is_active' => true,
        ]);
        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'variant_id' => $variant->id,
            'quantity' => 1,
        ]);

        $this->assertUsageError($order, 'materials', 'Bahan pada pesanan ini tidak tersedia.');
    }

    public function test_unavailable_attribute_material_throws_attributes_error(): void
    {
        $product = $this->product('pcs', ['requires_material' => false]);
        $attributeMaterial = $this->material('pcs');
        $attributeMaterial->update(['is_active' => false]);
        $attribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Unavailable Finishing',
            'type' => 'finishing',
            'price' => 0,
            'cost' => 0,
            'material_id' => $attributeMaterial->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '1.0000',
            'is_active' => true,
        ]);
        $order = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$attribute->id],
            'quantity' => 1,
        ]);

        $this->assertUsageError($order, 'attributes', 'Bahan atribut pada pesanan ini tidak tersedia.');
    }

    public function test_zero_override_skips_attribute_material_and_null_usage_defaults_to_one(): void
    {
        $product = $this->product('pcs', ['requires_material' => false]);
        $skippedMaterial = $this->material('pcs');
        $defaultMaterial = $this->material('pcs');
        $skippedAttribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Skipped Finishing',
            'type' => 'finishing',
            'price' => 0,
            'cost' => 0,
            'material_id' => $skippedMaterial->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0200',
            'is_active' => true,
        ]);
        $product->compatibleAttributes()->sync([
            $skippedAttribute->id => [
                'pricing_unit' => 'per_pcs',
                'material_usage_per_unit' => '0',
            ],
        ]);
        $skippedMaterial->update(['is_active' => false]);

        $skippedOrder = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$skippedAttribute->id],
            'quantity' => 2,
        ]);

        $this->assertSame([], $this->usage($skippedOrder));

        $defaultAttribute = Attribute::create([
            'branch_id' => $this->branch->id,
            'name' => 'Null Usage Finishing',
            'type' => 'finishing',
            'price' => 0,
            'cost' => 0,
            'material_id' => $defaultMaterial->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => null,
            'is_active' => true,
        ]);
        $defaultOrder = $this->order([
            'product_id' => $product->id,
            'material_id' => null,
            'selected_attributes' => [$defaultAttribute->id],
            'quantity' => 2,
        ]);

        $this->assertSame(
            [['material_id' => $defaultMaterial->id, 'quantity' => 2.0]],
            $this->usage($defaultOrder)
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(string $sellingUnit, array $attributes = []): Product
    {
        $this->sequence++;

        return Product::forceCreate(array_merge([
            'branch_id' => $this->branch->id,
            'name' => 'Usage Product '.$this->sequence,
            'selling_unit' => $sellingUnit,
            'product_category_id' => $this->category->id,
            'requires_material' => false,
        ], $attributes));
    }

    private function material(string $unit): Material
    {
        $this->sequence++;
        $material = Material::create([
            'name' => 'Usage Material '.$this->sequence,
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => $unit,
            'cost' => 1000,
            'price' => 2000,
            'is_active' => true,
        ]);
        MaterialBranchStock::create([
            'material_id' => $material->id,
            'branch_id' => $this->branch->id,
            'current_stock' => 100,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        return $material;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = []): Order
    {
        return Order::create(array_merge([
            'invoice_id' => $this->invoice->id,
            'ordered_at' => now()->toDateString(),
            'file_name' => 'job.pdf',
            'notes' => 'Production job',
            'area' => 0,
            'width' => 0,
            'length' => 0,
            'quantity' => 1,
            'sides' => 1,
            'page_count' => 1,
            'selected_attributes' => [],
            'attribute_quantities' => [],
            'status' => 0,
            'pickup_status' => 0,
            'is_manual_price' => false,
            'requires_design' => false,
            'design_status' => 2,
        ], $overrides));
    }

    /**
     * @return list<array{material_id: string, quantity: float}>
     */
    private function usage(Order $order): array
    {
        return app(ProductionMaterialUsage::class)->usageLines($order, $this->branch->id);
    }

    private function assertUsageError(Order $order, string $key, string $message): void
    {
        try {
            $this->usage($order);
            $this->fail('Expected a validation exception for '.$key.'.');
        } catch (ValidationException $exception) {
            $this->assertSame([$key => [$message]], $exception->errors());
        }
    }

    /**
     * @param  array<string, float>  $lines
     * @return array<string, float>
     */
    private function sortedByMaterialId(array $lines): array
    {
        ksort($lines, SORT_STRING);

        return $lines;
    }
}
