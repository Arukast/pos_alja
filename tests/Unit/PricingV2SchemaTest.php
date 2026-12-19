<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\InvalidVariantSelectionException;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class PricingV2SchemaTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create(['name' => 'Pricing V2 Branch']);
        $this->category = ProductCategory::create(['name' => 'Pricing V2 Category']);
    }

    public function test_pricing_v2_columns_exist_with_expected_defaults(): void
    {
        $this->assertTrue(Schema::hasColumns('attribute_types', ['allow_multiple']));
        $this->assertTrue(Schema::hasColumns('attribute_type_product', ['is_required']));
        $this->assertTrue(Schema::hasColumns('products', [
            'sku',
            'estimated_lead_hours',
            'fixed_roll_width',
            'min_charge_unit',
            'min_charge_mode',
            'min_charge_amount',
            'setup_fee',
            'setup_cost',
            'supports_double_sided',
            'double_sided_price_multiplier',
            'supports_pages',
            'default_pages',
            'pages_per_sheet',
        ]));
        $this->assertTrue(Schema::hasColumns('product_bom_items', [
            'id',
            'product_id',
            'material_id',
            'usage_per_unit',
            'usage_basis',
            'include_price',
        ]));
        $this->assertTrue(Schema::hasColumns('product_variants', [
            'id',
            'product_id',
            'name',
            'sku',
            'price_delta',
            'cost_delta',
            'material_id',
            'sort_order',
            'is_active',
        ]));
        $this->assertTrue(Schema::hasColumns('product_quantity_discounts', [
            'tier_basis',
            'pricing_mode',
            'unit_price',
        ]));
        $this->assertTrue(Schema::hasColumns('orders', [
            'variant_id',
            'variant_name',
            'sides',
            'page_count',
            'setup_fee',
        ]));

        $product = $this->product()->fresh();

        $this->assertNull($product->sku);
        $this->assertNull($product->estimated_lead_hours);
        $this->assertNull($product->fixed_roll_width);
        $this->assertNull($product->min_charge_unit);
        $this->assertSame('total', $product->min_charge_mode);
        $this->assertSame('0.00', $product->min_charge_amount);
        $this->assertSame('0.00', $product->setup_fee);
        $this->assertSame('0.00', $product->setup_cost);
        $this->assertFalse($product->supports_double_sided);
        $this->assertSame('1.0000', $product->double_sided_price_multiplier);
        $this->assertFalse($product->supports_pages);
        $this->assertSame(1, $product->default_pages);
        $this->assertSame(1, $product->pages_per_sheet);
    }

    public function test_product_fillable_and_casts_accept_pricing_v2_values(): void
    {
        $product = $this->product([
            'sku' => 'SKU-V2-001',
            'estimated_lead_hours' => 48,
            'fixed_roll_width' => '0.6000',
            'min_charge_unit' => '0.5000',
            'min_charge_mode' => 'per_piece',
            'min_charge_amount' => '25000.00',
            'setup_fee' => '10000.00',
            'setup_cost' => '4000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.5000',
            'supports_pages' => true,
            'default_pages' => 40,
            'pages_per_sheet' => 2,
        ]);

        $this->assertSame('SKU-V2-001', $product->sku);
        $this->assertSame(48, $product->estimated_lead_hours);
        $this->assertSame('0.6000', $product->fixed_roll_width);
        $this->assertSame('0.5000', $product->min_charge_unit);
        $this->assertSame('per_piece', $product->min_charge_mode);
        $this->assertSame('25000.00', $product->min_charge_amount);
        $this->assertSame('10000.00', $product->setup_fee);
        $this->assertSame('4000.00', $product->setup_cost);
        $this->assertTrue($product->supports_double_sided);
        $this->assertSame('1.5000', $product->double_sided_price_multiplier);
        $this->assertTrue($product->supports_pages);
        $this->assertSame(40, $product->default_pages);
        $this->assertSame(2, $product->pages_per_sheet);
    }

    public function test_attribute_type_allow_multiple_defaults_false_and_casts_boolean(): void
    {
        $type = AttributeType::create([
            'name' => 'Finishing V2',
            'slug' => 'finishing-v2',
        ]);

        $this->assertFalse($type->fresh()->allow_multiple);

        $type->update(['allow_multiple' => true]);

        $this->assertTrue($type->fresh()->allow_multiple);
    }

    public function test_attribute_type_product_pivot_is_required_defaults_false(): void
    {
        $type = AttributeType::create([
            'name' => 'Finishing Pivot',
            'slug' => 'finishing-pivot',
        ]);
        $product = $this->product();

        $product->attributeTypes()->attach($type->id);

        $pivot = DB::table('attribute_type_product')
            ->where('product_id', $product->id)
            ->where('attribute_type_id', $type->id)
            ->first();
        $this->assertNotNull($pivot);
        $this->assertFalse((bool) $pivot->is_required);

        $product->attributeTypes()->updateExistingPivot($type->id, ['is_required' => true]);

        $relation = $product->fresh()->attributeTypes()->first();
        $this->assertNotNull($relation);
        $this->assertTrue((bool) $relation->pivot->is_required);
    }

    public function test_product_quantity_discount_defaults_and_new_fillable_fields(): void
    {
        $product = $this->product();

        $tier = ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 10,
            'discount_percent' => 5,
        ])->fresh();

        $this->assertSame('quantity', $tier->tier_basis);
        $this->assertSame('percent_discount', $tier->pricing_mode);
        $this->assertNull($tier->unit_price);
        $this->assertSame('5.00', $tier->discount_percent);

        $fixed = ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 20,
            'discount_percent' => 0,
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '5000',
        ]);

        $this->assertSame('charge_units', $fixed->tier_basis);
        $this->assertSame('fixed_unit_price', $fixed->pricing_mode);
        $this->assertSame('5000.00', $fixed->unit_price);
    }

    public function test_product_bom_item_uuid_defaults_casts_and_material_relation(): void
    {
        $material = $this->material();
        $product = $this->product();

        $item = ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $material->id,
            'usage_per_unit' => '1.25',
        ])->fresh();

        $this->assertTrue(Str::isUuid($item->id));
        $this->assertSame('per_unit', $item->usage_basis);
        $this->assertSame('1.2500', $item->usage_per_unit);
        $this->assertFalse($item->include_price);
        $this->assertTrue($item->material->is($material));

        $item->update(['usage_basis' => 'per_page', 'include_price' => true]);

        $fresh = $item->fresh();
        $this->assertSame('per_page', $fresh->usage_basis);
        $this->assertTrue($fresh->include_price);
    }

    public function test_product_variant_uuid_defaults_casts_and_material_relation(): void
    {
        $material = $this->material();
        $product = $this->product();

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Merah XL',
            'material_id' => $material->id,
        ])->fresh();

        $this->assertTrue(Str::isUuid($variant->id));
        $this->assertSame('0.00', $variant->price_delta);
        $this->assertSame('0.00', $variant->cost_delta);
        $this->assertSame(0, $variant->sort_order);
        $this->assertTrue($variant->is_active);
        $this->assertTrue($variant->material->is($material));

        $variant->update([
            'sku' => 'KAOS-MERAH-XL',
            'price_delta' => '2500',
            'cost_delta' => '-500',
            'sort_order' => 3,
            'is_active' => false,
        ]);

        $fresh = $variant->fresh();
        $this->assertSame('KAOS-MERAH-XL', $fresh->sku);
        $this->assertSame('2500.00', $fresh->price_delta);
        $this->assertSame('-500.00', $fresh->cost_delta);
        $this->assertSame(3, $fresh->sort_order);
        $this->assertFalse($fresh->is_active);
    }

    public function test_product_bom_items_are_ordered_by_material_id(): void
    {
        $first = $this->material('BOM A');
        $second = $this->material('BOM B');
        $product = $this->product();

        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $second->id,
            'usage_per_unit' => 1,
        ]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $first->id,
            'usage_per_unit' => 1,
        ]);

        $expected = [$first->id, $second->id];
        sort($expected, SORT_STRING);

        $this->assertSame($expected, $product->fresh()->bomItems->pluck('material_id')->all());
    }

    public function test_product_variants_are_ordered_by_sort_order_then_name(): void
    {
        $product = $this->product();

        ProductVariant::create(['product_id' => $product->id, 'name' => 'Zeta', 'sort_order' => 1]);
        ProductVariant::create(['product_id' => $product->id, 'name' => 'Alpha', 'sort_order' => 2]);
        ProductVariant::create(['product_id' => $product->id, 'name' => 'Beta', 'sort_order' => 1]);

        $this->assertSame(
            ['Beta', 'Zeta', 'Alpha'],
            $product->fresh()->variants->pluck('name')->all()
        );
    }

    public function test_order_fillable_casts_and_variant_relation(): void
    {
        $variant = ProductVariant::create([
            'product_id' => $this->product()->id,
            'name' => 'Hitam L',
        ]);
        $customer = Customer::create(['name' => 'Order Customer']);
        $invoice = Invoice::create([
            'invoice_number' => 'INV-V2-'.Str::random(8),
            'branch_id' => $this->branch->id,
            'created_date' => now(),
            'customer_id' => $customer->id,
        ]);

        $order = Order::create([
            'invoice_id' => $invoice->id,
            'ordered_at' => now(),
            'variant_id' => $variant->id,
            'variant_name' => 'Hitam L',
            'sides' => 2,
            'page_count' => 12,
            'setup_fee' => '15000.00',
        ]);

        $this->assertSame($variant->id, $order->variant_id);
        $this->assertSame('Hitam L', $order->variant_name);
        $this->assertSame(2, $order->sides);
        $this->assertSame(12, $order->page_count);
        $this->assertSame('15000.00', $order->setup_fee);
        $this->assertNotNull($order->variant);
        $this->assertTrue($order->variant->is($variant));
    }

    public function test_sku_partial_unique_index_exists_and_blocks_duplicates_in_same_branch(): void
    {
        $this->assertTrue(Schema::hasIndex('products', 'products_branch_id_sku_unique'));

        $this->product(['name' => 'SKU First', 'sku' => 'DUPLICATE-SKU']);

        $this->expectException(QueryException::class);

        $this->product(['name' => 'SKU Second', 'sku' => 'DUPLICATE-SKU']);
    }

    public function test_sku_may_repeat_across_branches(): void
    {
        $otherBranch = Branch::create(['name' => 'Other Branch']);

        $this->product(['name' => 'SKU Branch A', 'sku' => 'SHARED-SKU']);
        $second = $this->product([
            'branch_id' => $otherBranch->id,
            'name' => 'SKU Branch B',
            'sku' => 'SHARED-SKU',
        ]);

        $this->assertSame('SHARED-SKU', $second->sku);
    }

    public function test_sku_may_repeat_after_soft_delete(): void
    {
        $first = $this->product(['name' => 'SKU Deleted', 'sku' => 'REUSED-SKU']);
        $first->delete();

        $second = $this->product(['name' => 'SKU New', 'sku' => 'REUSED-SKU']);

        $this->assertSame('REUSED-SKU', $second->sku);
    }

    public function test_null_sku_is_not_limited_by_unique_index(): void
    {
        $this->product(['name' => 'No SKU One', 'sku' => null]);
        $this->product(['name' => 'No SKU Two', 'sku' => null]);

        $this->assertSame(2, Product::query()->whereNull('sku')->count());
    }

    public function test_add_printing_pricing_v2_columns_migration_down_and_up_restores_index_and_columns(): void
    {
        $migration = $this->migration('2026_12_15_000002_add_printing_pricing_v2_columns_to_products_table.php');

        $this->assertTrue(Schema::hasIndex('products', 'products_branch_id_sku_unique'));

        $migration->down();

        $this->assertFalse(Schema::hasIndex('products', 'products_branch_id_sku_unique'));
        $this->assertFalse(Schema::hasColumn('products', 'sku'));

        $migration->up();

        $this->assertTrue(Schema::hasIndex('products', 'products_branch_id_sku_unique'));
        $this->assertTrue(Schema::hasColumn('products', 'sku'));
    }

    public function test_all_pricing_v2_migrations_roll_back_and_reapply_on_sqlite(): void
    {
        $files = [
            '2026_12_15_000005_add_pricing_v2_columns_to_orders_table.php',
            '2026_12_15_000004_upgrade_product_quantity_discounts_for_area_and_fixed_price.php',
            '2026_12_15_000003_create_product_bom_items_and_product_variants_tables.php',
            '2026_12_15_000002_add_printing_pricing_v2_columns_to_products_table.php',
            '2026_12_15_000001_add_allow_multiple_to_attribute_types_and_required_to_pivot.php',
        ];

        foreach ($files as $file) {
            $this->migration($file)->down();
        }

        $this->assertFalse(Schema::hasColumn('products', 'sku'));
        $this->assertFalse(Schema::hasColumn('orders', 'variant_id'));
        $this->assertFalse(Schema::hasTable('product_bom_items'));
        $this->assertFalse(Schema::hasTable('product_variants'));
        $this->assertFalse(Schema::hasColumn('attribute_types', 'allow_multiple'));

        foreach (array_reverse($files) as $file) {
            $this->migration($file)->up();
        }

        $this->assertTrue(Schema::hasColumn('products', 'sku'));
        $this->assertTrue(Schema::hasColumn('orders', 'variant_id'));
        $this->assertTrue(Schema::hasTable('product_bom_items'));
        $this->assertTrue(Schema::hasTable('product_variants'));
        $this->assertTrue(Schema::hasColumn('attribute_types', 'allow_multiple'));
        $this->assertTrue(Schema::hasIndex('products', 'products_branch_id_sku_unique'));
    }

    public function test_product_audit_snapshot_includes_v2_composition_and_tier_fields(): void
    {
        $material = $this->material();
        $type = AttributeType::create([
            'name' => 'Finishing Audit',
            'slug' => 'finishing-audit',
        ]);
        $product = $this->product();

        $product->attributeTypes()->attach($type->id, ['is_required' => true]);
        ProductBomItem::create([
            'product_id' => $product->id,
            'material_id' => $material->id,
            'usage_per_unit' => '0.5000',
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);
        ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Merah',
            'price_delta' => '1000.00',
        ]);
        ProductQuantityDiscount::create([
            'product_id' => $product->id,
            'min_qty' => 10,
            'discount_percent' => 5,
        ]);

        $snapshot = $product->fresh()->auditSnapshot();

        $this->assertArrayHasKey('requires_material', $snapshot);
        $this->assertArrayHasKey('requires_design', $snapshot);
        $this->assertArrayHasKey('uses_attributes', $snapshot);
        $this->assertArrayHasKey('material_ids', $snapshot);
        $this->assertArrayHasKey('attribute_type_ids', $snapshot);
        $this->assertArrayHasKey('attribute_ids', $snapshot);
        $this->assertArrayHasKey('material_yields', $snapshot);
        $this->assertArrayHasKey('attribute_overrides', $snapshot);
        $this->assertArrayHasKey('tiers', $snapshot);
        $this->assertSame([$type->id], $snapshot['required_attribute_type_ids']);
        $this->assertCount(1, $snapshot['bom_items']);
        $this->assertSame($material->id, $snapshot['bom_items'][0]['material_id']);
        $this->assertCount(1, $snapshot['variants']);
        $this->assertSame('Merah', $snapshot['variants'][0]['name']);
        $this->assertSame('quantity', $snapshot['tiers'][0]['tier_basis']);
        $this->assertSame('percent_discount', $snapshot['tiers'][0]['pricing_mode']);
        $this->assertNull($snapshot['tiers'][0]['unit_price']);
    }

    public function test_invalid_variant_selection_exception_extends_invalid_argument_exception(): void
    {
        $this->assertTrue(is_subclass_of(
            InvalidVariantSelectionException::class,
            InvalidArgumentException::class
        ));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes = []): Product
    {
        return Product::create(array_merge([
            'branch_id' => $this->branch->id,
            'name' => 'Product '.Str::random(8),
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ], $attributes));
    }

    private function material(string $name = 'BOM Material'): Material
    {
        return Material::create([
            'name' => $name,
            'product_category_id' => $this->category->id,
            'unit' => 'pcs',
            'price' => 1000,
            'cost' => 500,
        ]);
    }

    private function migration(string $file): Migration
    {
        $path = database_path('migrations/'.$file);
        $this->assertFileExists($path);

        return require $path;
    }
}
