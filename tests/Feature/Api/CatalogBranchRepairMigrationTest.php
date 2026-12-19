<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Support\CatalogBranchRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class CatalogBranchRepairMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_attributes_are_copied_to_product_and_order_branches(): void
    {
        $this->allowNullAttributeBranch();

        $branchA = $this->branch('Global A');
        $branchB = $this->branch('Global B');
        $branchC = $this->branch('Global C');
        $global = $this->attribute('Laminating Glossy', null, null, null, null, [
            'price' => '3000.00',
            'cost' => '1500.00',
            'pricing_unit' => 'per_m2',
        ]);
        $productA = $this->product('Banner A', $branchA, 'm2');
        $productB = $this->product('Banner B', $branchB, 'm2');
        $this->link($productA, $global);
        $this->link($productB, $global);
        $orderB = $this->order($branchB, [$global], [$global => 2], $productB);
        $orderC = $this->order($branchC, [$global], [$global => 1]);

        $counts = (new CatalogBranchRepair)->run();

        $this->assertSame(3, $counts['global_attributes_copied']);
        $this->assertSame(0, DB::table('attributes')->whereNull('branch_id')->count());

        $copyA = $this->attributeRow('Laminating Glossy', $branchA);
        $copyB = $this->attributeRow('Laminating Glossy', $branchB);
        $copyC = $this->attributeRow('Laminating Glossy', $branchC);

        foreach ([$copyA, $copyB, $copyC] as $copy) {
            $this->assertSame('3000.00', number_format((float) $copy->price, 2, '.', ''));
            $this->assertSame('1500.00', number_format((float) $copy->cost, 2, '.', ''));
            $this->assertSame('finishing', $copy->type);
            $this->assertSame('per_m2', $copy->pricing_unit);
        }

        $this->assertSame($copyA->id, DB::table('attribute_product')->where('product_id', $productA)->value('attribute_id'));
        $this->assertSame($copyB->id, DB::table('attribute_product')->where('product_id', $productB)->value('attribute_id'));
        $this->assertSame([$copyB->id], $this->decoded($orderB, 'selected_attributes'));
        $this->assertSame([$copyB->id => 2], $this->decoded($orderB, 'attribute_quantities'));
        $this->assertSame([$copyC->id], $this->decoded($orderC, 'selected_attributes'));
        $this->assertSame([$copyC->id => 1], $this->decoded($orderC, 'attribute_quantities'));
    }

    public function test_cross_branch_pivots_are_rewired_to_a_branch_local_attribute(): void
    {
        $this->allowNullAttributeBranch();

        $sourceBranch = $this->branch('Source Branch');
        $targetBranch = $this->branch('Target Branch');
        $source = $this->attribute('Potong Custom', $sourceBranch, null, null, null, [
            'type' => 'cut',
            'price' => '1000.00',
            'cost' => '400.00',
            'pricing_unit' => 'per_sheet',
        ]);
        $existing = $this->attribute('Potong Custom', $targetBranch, null, null, null, [
            'type' => 'cut',
            'price' => '1200.00',
        ]);
        $first = $this->product('First Card', $targetBranch);
        $second = $this->product('Second Card', $targetBranch);
        $this->link($first, $source);
        $this->link($second, $source);

        $counts = (new CatalogBranchRepair)->run();

        $this->assertSame(2, $counts['cross_branch_pivots_rewired']);
        $this->assertSame([$existing, $existing], [
            DB::table('attribute_product')->where('product_id', $first)->value('attribute_id'),
            DB::table('attribute_product')->where('product_id', $second)->value('attribute_id'),
        ]);
        $this->assertSame(1, DB::table('attributes')->where('id', $source)->count());
        $this->assertSame(0, DB::table('attribute_product')->where('attribute_id', $source)->count());
    }

    public function test_duplicate_attributes_merge_into_oldest_non_deleted_with_max_count(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Duplicate Branch');
        $material = $this->material('Laminating Cair');
        $canonical = $this->attribute('Laminating Glossy', $branch, '00000000-0000-4000-8000-000000000001', '2026-01-01 00:00:00');
        $tied = $this->attribute('Laminating Glossy', $branch, '00000000-0000-4000-8000-000000000002', '2026-01-01 00:00:00', null, [
            'price' => '9999.00',
            'cost' => '8888.00',
            'type' => 'cut',
            'is_active' => false,
        ]);
        $trashed = $this->attribute('Laminating Glossy', $branch, '00000000-0000-4000-8000-000000000000', '2025-01-01 00:00:00', '2025-02-01 00:00:00');
        $newer = $this->attribute('Laminating Glossy', $branch, '00000000-0000-4000-8000-000000000003', '2026-02-01 00:00:00', null, [
            'material_id' => $material,
        ]);
        $product = $this->product('Duplicate Product', $branch);
        foreach ([$canonical, $tied, $trashed, $newer] as $attributeId) {
            $this->link($product, $attributeId);
        }
        $order = $this->order($branch, [$canonical, $tied, $trashed, $newer], [
            $canonical => 2,
            $tied => 5,
            $trashed => 1,
            $newer => 3,
        ], $product);

        Log::spy();
        $counts = (new CatalogBranchRepair)->run();

        $this->assertSame(3, $counts['duplicates_merged']);
        $this->assertSame(0, DB::table('attributes')->whereIn('id', [$tied, $trashed, $newer])->count());
        $this->assertSame($material, DB::table('attributes')->where('id', $canonical)->value('material_id'));
        $row = DB::table('attributes')->where('id', $canonical)->first();
        $this->assertSame('3000.00', number_format((float) $row->price, 2, '.', ''));
        $this->assertSame('1500.00', number_format((float) $row->cost, 2, '.', ''));
        $this->assertSame('finishing', $row->type);
        $this->assertSame(1, (int) $row->is_active);
        $this->assertSame(1, DB::table('attribute_product')->where('product_id', $product)->count());
        $this->assertSame($canonical, DB::table('attribute_product')->where('product_id', $product)->value('attribute_id'));
        $this->assertSame([$canonical], $this->decoded($order, 'selected_attributes'));
        $this->assertSame([$canonical => 5], $this->decoded($order, 'attribute_quantities'));
        Log::shouldHaveReceived('error')->atLeast()->once()->with(
            'Duplicate attributes disagree on protected fields.',
            $this->callback(static fn (array $context): bool => ($context['branch_id'] ?? null) === $branch
                && in_array($canonical, $context['attribute_ids'] ?? [], true)
                && in_array($tied, $context['attribute_ids'] ?? [], true)
                && array_key_exists('canonical_value', $context)
                && array_key_exists('duplicate_value', $context)
                && (($context['field'] ?? null) !== 'price'
                    || ((float) $context['canonical_value'] === 3000.0 && (float) $context['duplicate_value'] === 9999.0)))
        );
    }

    public function test_a_second_run_makes_no_changes(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Idempotent Branch');
        $other = $this->branch('Idempotent Other');
        $global = $this->attribute('Laminating Doff', null);
        $this->link($this->product('Global Product', $branch, 'm2'), $global);
        $foreign = $this->attribute('Mata Ayam (Eyelets)', $other);
        $this->link($this->product('Foreign Product', $branch), $foreign);
        $duplicate = $this->attribute('Mata Ayam (Eyelets)', $branch);
        $this->attribute('Mata Ayam (Eyelets)', $branch);
        $this->link($this->product('Duplicate Product', $branch), $duplicate);
        $order = $this->order($branch, [$global, $duplicate], [$global => 2, $duplicate => 3]);

        $repair = new CatalogBranchRepair;
        $first = $repair->run();
        $selectedAfterFirst = $this->decoded($order, 'selected_attributes');
        $quantitiesAfterFirst = $this->decoded($order, 'attribute_quantities');
        $second = $repair->run();

        $this->assertSame(array_fill_keys(array_keys($first), 0), $second);
        $this->assertSame($selectedAfterFirst, $this->decoded($order, 'selected_attributes'));
        $this->assertSame($quantitiesAfterFirst, $this->decoded($order, 'attribute_quantities'));
        $this->assertGreaterThan(0, $first['orders_remapped']);
    }

    public function test_duplicate_active_product_names_abort_before_schema_changes(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Duplicate Product Branch');
        $this->product('Duplicate Name', $branch);
        $this->product('Duplicate Name', $branch);

        try {
            $this->migration('2026_12_04_000005_require_attribute_branch_and_add_catalog_unique_indexes.php')->up();
            $this->fail('Expected a RuntimeException for duplicate product names.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Duplicate Name', $exception->getMessage());
            $this->assertStringContainsString($branch, $exception->getMessage());
        }

        $this->assertTrue(collect(Schema::getColumns('attributes'))->keyBy('name')->get('branch_id')['nullable']);
        $this->assertFalse(Schema::hasIndex('products', 'products_branch_id_name_unique'));
    }

    public function test_repair_does_not_rewrite_order_or_invoice_money_snapshots(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Money Branch');
        $global = $this->attribute('Selongsong', null);
        $order = $this->order($branch, [$global], [$global => 4], null, [
            'subtotal' => '444444.44',
            'cost' => '222222.22',
            'unit_price' => '111111.11',
            'profit' => '88888.88',
            'discount_amount' => '3333.33',
            'area' => '6.00',
            'quantity' => '3.00',
        ]);
        $invoiceId = DB::table('orders')->where('id', $order)->value('invoice_id');
        $beforeOrder = DB::table('orders')->where('id', $order)->first();
        $beforeInvoice = DB::table('invoices')->where('id', $invoiceId)->first();

        (new CatalogBranchRepair)->run();

        $afterOrder = DB::table('orders')->where('id', $order)->first();
        $afterInvoice = DB::table('invoices')->where('id', $invoiceId)->first();
        foreach (['subtotal', 'cost', 'unit_price', 'profit', 'discount_amount', 'area', 'quantity'] as $column) {
            $this->assertSame((string) $beforeOrder->{$column}, (string) $afterOrder->{$column}, $column);
        }
        foreach (['grand_total', 'total_cost', 'total_profit', 'discount'] as $column) {
            $this->assertSame((string) $beforeInvoice->{$column}, (string) $afterInvoice->{$column}, $column);
        }
    }

    public function test_known_units_and_laminating_pivot_overrides_are_backfilled(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Defaults Branch');
        $liquid = $this->material('Laminating Cair');
        $global = $this->attribute('Laminating Glossy', null, null, null, null, [
            'material_id' => $liquid,
            'pricing_unit' => 'per_pcs',
        ]);
        $card = $this->product('ID Card', $branch, 'pcs');
        $sheet = $this->product('Print HVS', $branch, 'lembar');
        $banner = $this->product('Banner', $branch, 'm2');
        $this->link($card, $global, 'per_m2', '0.0200');
        $this->link($sheet, $global, 'per_m2', '0.0200');
        $this->link($banner, $global);

        $cutCustom = $this->attribute('Potong Custom', $branch, null, null, null, ['type' => 'cut']);
        $cutA4 = $this->attribute('Potong A4', $branch, null, null, null, ['type' => 'cut']);
        $this->link($card, $cutCustom);
        $this->link($card, $cutA4);
        $this->link($sheet, $cutCustom);
        $selongsong = $this->attribute('Selongsong', $branch, null, null, null, ['pricing_unit' => 'per_m2']);
        $this->link($banner, $selongsong);
        $unknown = $this->attribute('Mystery Finish', $branch, null, null, null, ['pricing_unit' => 'per_pcs']);
        $this->link($banner, $unknown);

        Log::spy();
        $counts = (new CatalogBranchRepair)->run();

        $copy = $this->attributeRow('Laminating Glossy', $branch);
        $this->assertSame('per_m2', $copy->pricing_unit);
        $this->assertSame('per_pcs', DB::table('attributes')->where('id', $selongsong)->value('pricing_unit'));
        $this->assertSame('per_m2', DB::table('attributes')->where('id', $unknown)->value('pricing_unit'));

        $pivot = static fn (string $productId, string $attributeId) => DB::table('attribute_product')
            ->where('product_id', $productId)->where('attribute_id', $attributeId)->first();
        $cardLaminate = $pivot($card, $copy->id);
        $sheetLaminate = $pivot($sheet, $copy->id);
        $bannerLaminate = $pivot($banner, $copy->id);
        $this->assertSame('per_pcs', $cardLaminate->pricing_unit);
        $this->assertSame('0.0005', number_format((float) $cardLaminate->material_usage_per_unit, 4, '.', ''));
        $this->assertSame('per_sheet', $sheetLaminate->pricing_unit);
        $this->assertSame('0.0012', number_format((float) $sheetLaminate->material_usage_per_unit, 4, '.', ''));
        $this->assertNull($bannerLaminate->pricing_unit);
        $this->assertNull($bannerLaminate->material_usage_per_unit);
        $this->assertSame('per_pcs', $pivot($card, $cutCustom)->pricing_unit);
        $this->assertSame('per_pcs', $pivot($card, $cutA4)->pricing_unit);
        $this->assertNull($pivot($sheet, $cutCustom)->pricing_unit);

        $this->assertSame(4, $counts['pivot_overrides_set']);
        $this->assertGreaterThan(0, $counts['attribute_defaults_backfilled']);
        Log::shouldHaveReceived('error')->once()->with(
            'Attribute pricing unit inferred from linked products.',
            $this->callback(static fn (array $context): bool => ($context['attribute_id'] ?? null) === $unknown
                && ($context['branch_id'] ?? null) === $branch)
        );
    }

    public function test_repair_does_not_compare_the_json_column_and_ignores_empty_selections(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Empty Json Branch');
        $global = $this->attribute('Selongsong', null);
        $order = $this->order($branch, [], []);
        DB::table('orders')->where('id', $order)->update([
            'selected_attributes' => '[]',
            'attribute_quantities' => '[]',
        ]);

        $bindingsSeen = [];
        DB::listen(static function ($query) use (&$bindingsSeen): void {
            $bindingsSeen[] = $query->bindings;
        });

        $counts = (new CatalogBranchRepair)->run();

        $this->assertSame(0, $counts['orders_remapped']);
        $this->assertSame('[]', DB::table('orders')->where('id', $order)->value('selected_attributes'));
        $this->assertSame(1, DB::table('attributes')->where('branch_id', $branch)->where('name', 'Selongsong')->count());

        foreach ($bindingsSeen as $bindings) {
            $this->assertFalse(in_array('[]', $bindings, true));
        }
    }

    public function test_doff_and_uv_pivots_get_overrides_and_glossy_usage_needs_the_known_material(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Laminate Overrides Branch');
        $otherBranch = $this->branch('Other Laminate Branch');
        $liquid = $this->material('Laminating Cair');
        $otherFilm = $this->material('Other Film');
        $card = $this->product('Override Card', $branch, 'pcs');
        $sheet = $this->product('Override Sheet', $branch, 'lembar');
        $otherCard = $this->product('Other Card', $otherBranch, 'pcs');

        $doff = $this->attribute('Laminating Doff', $branch, null, null, null, ['pricing_unit' => 'per_m2']);
        $uv = $this->attribute('Laminating UV', $branch, null, null, null, ['pricing_unit' => 'per_m2']);
        $otherGlossy = $this->attribute('Laminating Glossy', $otherBranch, null, null, null, [
            'material_id' => $otherFilm,
            'pricing_unit' => 'per_m2',
        ]);
        $globalGlossy = $this->attribute('Laminating Glossy', null, null, null, null, [
            'material_id' => $liquid,
            'pricing_unit' => 'per_m2',
        ]);

        $this->link($card, $doff, 'per_m2');
        $this->link($sheet, $doff, 'per_m2');
        $this->link($card, $uv, 'per_m2');
        $this->link($sheet, $uv, 'per_m2');
        $this->link($otherCard, $otherGlossy, 'per_m2', '0.0200');
        $this->link($card, $globalGlossy, 'per_m2', '0.0200');
        $this->link($sheet, $globalGlossy, 'per_m2', '0.0200');

        Log::spy();
        (new CatalogBranchRepair)->run();

        $glossy = $this->attributeRow('Laminating Glossy', $branch);
        $pivot = static fn (string $productId, string $attributeId) => DB::table('attribute_product')
            ->where('product_id', $productId)->where('attribute_id', $attributeId)->first();

        foreach ([$doff, $uv] as $attributeId) {
            $this->assertSame('per_pcs', $pivot($card, $attributeId)->pricing_unit);
            $this->assertNull($pivot($card, $attributeId)->material_usage_per_unit);
            $this->assertSame('per_sheet', $pivot($sheet, $attributeId)->pricing_unit);
            $this->assertNull($pivot($sheet, $attributeId)->material_usage_per_unit);
        }

        $cardGlossy = $pivot($card, $glossy->id);
        $sheetGlossy = $pivot($sheet, $glossy->id);
        $this->assertSame('per_pcs', $cardGlossy->pricing_unit);
        $this->assertSame('0.0005', number_format((float) $cardGlossy->material_usage_per_unit, 4, '.', ''));
        $this->assertSame('per_sheet', $sheetGlossy->pricing_unit);
        $this->assertSame('0.0012', number_format((float) $sheetGlossy->material_usage_per_unit, 4, '.', ''));

        $otherPivot = $pivot($otherCard, $otherGlossy);
        $this->assertSame('per_pcs', $otherPivot->pricing_unit);
        $this->assertNull($otherPivot->material_usage_per_unit);
        Log::shouldHaveReceived('error')->once()->with(
            'Laminating Glossy has no known usage material.',
            $this->callback(static fn (array $context): bool => ($context['attribute_id'] ?? null) === $otherGlossy
                && ($context['branch_id'] ?? null) === $otherBranch)
        );
    }

    public function test_uppercase_historical_attribute_ids_are_lowercased_during_repair(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Uppercase Branch');
        $global = $this->attribute('Laminating Doff', null);
        $local = $this->attribute('Mata Ayam (Eyelets)', $branch);
        $product = $this->product('Uppercase Product', $branch);
        $this->link($product, $global);

        $order = $this->order($branch, [strtoupper($global), strtoupper($local)], [
            strtoupper($global) => 2,
            strtoupper($local) => 4,
        ], $product);

        (new CatalogBranchRepair)->run();

        $copy = $this->attributeRow('Laminating Doff', $branch);
        $selected = $this->decoded($order, 'selected_attributes');
        $quantities = $this->decoded($order, 'attribute_quantities');
        $this->assertEqualsCanonicalizing([$copy->id, $local], $selected);
        $this->assertSame(2, $quantities[$copy->id]);
        $this->assertSame(4, $quantities[$local]);
        $this->assertArrayNotHasKey(strtoupper($global), $quantities);
        $this->assertArrayNotHasKey(strtoupper($local), $quantities);
    }

    public function test_global_copy_fills_missing_target_fields_and_logs_differences(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Target Fill Branch');
        $liquid = $this->material('Laminating Cair');
        $target = $this->attribute('Laminating Glossy', $branch, null, null, null, [
            'price' => '100.00',
            'cost' => '50.00',
            'type' => 'cut',
            'is_active' => false,
        ]);
        $global = $this->attribute('Laminating Glossy', null, null, null, null, [
            'price' => '3000.00',
            'cost' => '1500.00',
            'type' => 'finishing',
            'is_active' => true,
            'material_id' => $liquid,
            'material_usage_per_unit' => '0.0200',
        ]);
        $product = $this->product('Target Product', $branch, 'm2');
        $this->link($product, $global);

        Log::spy();
        (new CatalogBranchRepair)->run();

        $after = DB::table('attributes')->where('id', $target)->first();
        $this->assertSame($liquid, $after->material_id);
        $this->assertSame('0.0200', number_format((float) $after->material_usage_per_unit, 4, '.', ''));
        $this->assertSame('100.00', number_format((float) $after->price, 2, '.', ''));
        $this->assertSame('50.00', number_format((float) $after->cost, 2, '.', ''));
        $this->assertSame('cut', $after->type);
        $this->assertSame(0, (int) $after->is_active);
        Log::shouldHaveReceived('error')->atLeast()->once()->with(
            'Attribute copy reuses an existing branch name; fields differ.',
            $this->callback(static fn (array $context): bool => ($context['attribute_id'] ?? null) === $target
                && ($context['field'] ?? null) === 'price'
                && (float) ($context['canonical_value'] ?? 0) === 100.0
                && (float) ($context['source_value'] ?? 0) === 3000.0)
        );
    }

    public function test_global_copy_does_not_apply_cair_usage_to_a_different_target_material(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Other Material Branch');
        $liquid = $this->material('Laminating Cair');
        $otherFilm = $this->material('Other Film');
        $target = $this->attribute('Laminating Glossy', $branch, null, null, null, [
            'material_id' => $otherFilm,
            'material_usage_per_unit' => null,
        ]);
        $global = $this->attribute('Laminating Glossy', null, null, null, null, [
            'material_id' => $liquid,
            'material_usage_per_unit' => '0.0200',
        ]);
        $product = $this->product('Large Format Product', $branch, 'm2');
        $this->link($product, $global);

        Log::spy();
        (new CatalogBranchRepair)->run();

        $after = DB::table('attributes')->where('id', $target)->first();
        $this->assertSame($otherFilm, $after->material_id);
        $this->assertNull($after->material_usage_per_unit);
        $pivot = DB::table('attribute_product')->where('product_id', $product)->first();
        $this->assertSame($target, $pivot->attribute_id);
        $this->assertNull($pivot->material_usage_per_unit);
        Log::shouldHaveReceived('error')->once()->with(
            'Attribute copy skipped incompatible material usage.',
            $this->callback(static fn (array $context): bool => ($context['attribute_id'] ?? null) === $target
                && ($context['branch_id'] ?? null) === $branch
                && ($context['target_material'] ?? null) === 'Other Film'
                && (float) ($context['global_usage'] ?? 0) === 0.02)
        );
    }

    public function test_cached_target_is_refreshed_between_same_name_globals(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Cache Refresh Branch');
        $liquid = $this->material('Laminating Cair');
        $otherFilm = $this->material('Other Film');
        $target = $this->attribute('Laminating Glossy', $branch);
        $product = $this->product('Cache Refresh Product', $branch, 'm2');
        // Fixed IDs make copyGlobals() ordering deterministic; without refreshAttributeCache() the second global would overwrite the material.
        $firstGlobal = $this->attribute('Laminating Glossy', null, '00000000-0000-4000-8000-000000000001', null, null, [
            'material_id' => $otherFilm,
            'material_usage_per_unit' => '0.0200',
        ]);
        $this->attribute('Laminating Glossy', null, '00000000-0000-4000-8000-000000000002', null, null, [
            'material_id' => $liquid,
            'material_usage_per_unit' => '0.0200',
        ]);
        $this->link($product, $firstGlobal);

        Log::spy();
        (new CatalogBranchRepair)->run();

        $after = DB::table('attributes')->where('id', $target)->first();
        $this->assertSame($otherFilm, $after->material_id);
        $this->assertNull($after->material_usage_per_unit);
        Log::shouldHaveReceived('error')->twice()->with(
            'Attribute copy skipped incompatible material usage.',
            $this->callback(static fn (array $context): bool => ($context['attribute_id'] ?? null) === $target)
        );
    }

    public function test_active_sources_do_not_reuse_soft_deleted_targets(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Trashed Target Branch');
        $sourceBranch = $this->branch('Active Source Branch');
        $trashedAt = now()->subDay()->toDateTimeString();
        $this->attribute('Laminating Doff', $branch, null, null, $trashedAt);
        $this->attribute('Selongsong', $branch, null, null, $trashedAt);
        $global = $this->attribute('Laminating Doff', null);
        $source = $this->attribute('Selongsong', $sourceBranch);

        $globalProduct = $this->product('Global Product', $branch);
        $this->link($globalProduct, $global);
        $crossBranchProduct = $this->product('Cross Branch Product', $branch);
        $this->link($crossBranchProduct, $source);

        (new CatalogBranchRepair)->run();

        foreach ([['Laminating Doff', $globalProduct], ['Selongsong', $crossBranchProduct]] as [$name, $productId]) {
            $active = DB::table('attributes')->where('branch_id', $branch)
                ->where('name', $name)->whereNull('deleted_at')->first();
            $this->assertNotNull($active);
            $this->assertSame($active->id, DB::table('attribute_product')->where('product_id', $productId)->value('attribute_id'));
        }
    }

    public function test_repair_without_active_branches_fails_fast_when_attributes_exist(): void
    {
        $branch = (string) Branch::create(['name' => 'Inactive Branch', 'is_active' => false])->id;
        $attribute = $this->attribute('Laminating Glossy', $branch, null, null, null, ['pricing_unit' => 'per_pcs']);
        $product = $this->product('Inactive Product', $branch, 'pcs');
        $this->link($product, $attribute, 'per_pcs', '0.0200');

        try {
            (new CatalogBranchRepair)->run();
            $this->fail('Expected the repair to fail fast when no active branch exists.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('active branch', $exception->getMessage());
        }

        $this->assertSame('per_pcs', DB::table('attributes')->where('id', $attribute)->value('pricing_unit'));
        $pivot = DB::table('attribute_product')->where('product_id', $product)->first();
        $this->assertSame('per_pcs', $pivot->pricing_unit);
        $this->assertSame('0.0200', number_format((float) $pivot->material_usage_per_unit, 4, '.', ''));
    }

    public function test_repair_without_active_branches_and_an_empty_catalog_is_a_no_op(): void
    {
        $counts = (new CatalogBranchRepair)->run();

        $this->assertSame(array_fill_keys([
            'global_attributes_copied',
            'cross_branch_pivots_rewired',
            'duplicates_merged',
            'orders_remapped',
            'product_duplicates_found',
            'attribute_defaults_backfilled',
            'pivot_overrides_set',
        ], 0), $counts);
    }

    public function test_migration_four_aborts_before_repair_when_product_names_duplicate(): void
    {
        $this->allowNullAttributeBranch();

        $branch = $this->branch('Migration Four Duplicates');
        $this->product('Duplicate Product', $branch);
        $this->product('Duplicate Product', $branch);
        $global = $this->attribute('Laminating Glossy', null);

        try {
            $this->migration('2026_12_04_000004_backfill_and_dedupe_attributes.php')->up();
            $this->fail('Expected migration four to abort before the repair.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Duplicate Product', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('attributes')->where('id', $global)->count());
        $this->assertNull(DB::table('attributes')->where('id', $global)->value('branch_id'));
    }

    public function test_fresh_migrated_database_enforces_branch_and_partial_unique_indexes(): void
    {
        $this->assertFalse(collect(Schema::getColumns('attributes'))->keyBy('name')->get('branch_id')['nullable']);
        $this->assertTrue(Schema::hasIndex('products', 'products_branch_id_name_unique'));
        $this->assertTrue(Schema::hasIndex('attributes', 'attributes_branch_id_name_unique'));

        $branch = $this->branch('Unique Index Branch');
        $now = now()->toDateTimeString();
        $active = (string) Str::uuid();
        DB::table('attributes')->insert([
            'id' => $active,
            'branch_id' => $branch,
            'name' => 'Laminating Glossy',
            'type' => 'finishing',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $duplicateId = (string) Str::uuid();
            DB::transaction(static function () use ($branch, $now, $duplicateId): void {
                DB::table('attributes')->insert([
                    'id' => $duplicateId,
                    'branch_id' => $branch,
                    'name' => 'Laminating Glossy',
                    'type' => 'finishing',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
            $this->fail('Expected the active duplicate to violate the partial unique index.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('attributes')->where('branch_id', $branch)->whereNull('deleted_at')->count());
        }

        DB::table('attributes')->insert([
            'id' => (string) Str::uuid(),
            'branch_id' => $branch,
            'name' => 'Laminating Glossy',
            'type' => 'finishing',
            'is_active' => true,
            'deleted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->product('Index Product', $branch);
        try {
            $duplicateProductId = (string) Str::uuid();
            DB::transaction(static function () use ($branch, $now, $duplicateProductId): void {
                DB::table('products')->insert([
                    'id' => $duplicateProductId,
                    'branch_id' => $branch,
                    'name' => 'Index Product',
                    'selling_unit' => 'pcs',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
            $this->fail('Expected the active product duplicate to violate the partial unique index.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('products')->where('branch_id', $branch)
                ->where('name', 'Index Product')->whereNull('deleted_at')->count());
        }

        DB::table('products')->insert([
            'id' => (string) Str::uuid(),
            'branch_id' => $branch,
            'name' => 'Index Product',
            'selling_unit' => 'pcs',
            'deleted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->assertSame(1, DB::table('products')->where('branch_id', $branch)
            ->where('name', 'Index Product')->whereNull('deleted_at')->count());
        $this->assertSame(2, DB::table('products')->where('branch_id', $branch)
            ->where('name', 'Index Product')->count());

        $migration = $this->migration('2026_12_04_000005_require_attribute_branch_and_add_catalog_unique_indexes.php');
        $migration->up();
        $migration->up();

        $this->assertFalse(collect(Schema::getColumns('attributes'))->keyBy('name')->get('branch_id')['nullable']);
        $this->assertTrue(Schema::hasIndex('attributes', 'attributes_branch_id_name_unique'));
    }

    private function allowNullAttributeBranch(): void
    {
        $this->migration('2026_12_04_000005_require_attribute_branch_and_add_catalog_unique_indexes.php')->down();
    }

    private function migration(string $file): Migration
    {
        $path = database_path('migrations/'.$file);
        $this->assertFileExists($path);

        return require $path;
    }

    private function branch(string $name): string
    {
        return (string) Branch::create(['name' => $name])->id;
    }

    /** @param array<string, mixed> $extra */
    private function attribute(
        string $name,
        ?string $branchId,
        ?string $id = null,
        ?string $createdAt = null,
        ?string $deletedAt = null,
        array $extra = []
    ): string {
        $id ??= (string) Str::uuid();
        $now = now()->toDateTimeString();

        DB::table('attributes')->insert(array_merge([
            'id' => $id,
            'branch_id' => $branchId,
            'name' => $name,
            'type' => 'finishing',
            'price' => '3000.00',
            'cost' => '1500.00',
            'is_active' => true,
            'material_id' => null,
            'pricing_unit' => 'per_pcs',
            'created_at' => $createdAt ?? $now,
            'updated_at' => $now,
            'deleted_at' => $deletedAt,
        ], $extra));

        return $id;
    }

    private function attributeRow(string $name, string $branchId): object
    {
        $row = DB::table('attributes')->where('name', $name)->where('branch_id', $branchId)->first();
        $this->assertNotNull($row);

        return $row;
    }

    private function product(string $name, string $branchId, string $sellingUnit = 'pcs'): string
    {
        $id = (string) Str::uuid();
        DB::table('products')->insert([
            'id' => $id,
            'branch_id' => $branchId,
            'name' => $name,
            'selling_unit' => $sellingUnit,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function link(string $productId, string $attributeId, ?string $unit = null, ?string $usage = null): void
    {
        DB::table('attribute_product')->insert([
            'product_id' => $productId,
            'attribute_id' => $attributeId,
            'pricing_unit' => $unit,
            'material_usage_per_unit' => $usage,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function material(string $name): string
    {
        $categoryId = (string) Str::uuid();
        DB::table('product_categories')->insert([
            'id' => $categoryId,
            'name' => $name.' Category',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $id = (string) Str::uuid();
        DB::table('materials')->insert([
            'id' => $id,
            'product_category_id' => $categoryId,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /**
     * @param  list<string>  $selected
     * @param  array<string, int>  $quantities
     * @param  array<string, string>  $money
     */
    private function order(
        string $branchId,
        array $selected,
        array $quantities,
        ?string $productId = null,
        array $money = []
    ): string {
        $customerId = (string) Customer::create(['name' => 'Repair Customer '.Str::uuid()])->id;
        $invoiceId = (string) Invoice::create([
            'invoice_number' => 'INV-REPAIR-'.Str::uuid(),
            'branch_id' => $branchId,
            'created_date' => now()->toDateString(),
            'customer_id' => $customerId,
            'grand_total' => '555555.55',
            'total_cost' => '222222.22',
            'total_profit' => '88888.88',
            'discount' => '4444.44',
        ])->id;
        $id = (string) Str::uuid();

        DB::table('orders')->insert(array_merge([
            'id' => $id,
            'invoice_id' => $invoiceId,
            'product_id' => $productId,
            'selected_attributes' => json_encode($selected, JSON_THROW_ON_ERROR),
            'attribute_quantities' => json_encode($quantities, JSON_THROW_ON_ERROR),
            'subtotal' => '123456.78',
            'cost' => '65432.10',
            'unit_price' => '12345.67',
            'profit' => '58024.68',
            'discount_amount' => '1111.11',
            'area' => '2.00',
            'quantity' => '1.00',
            'ordered_at' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $money));

        return $id;
    }

    /** @return mixed */
    private function decoded(string $orderId, string $column)
    {
        $raw = DB::table('orders')->where('id', $orderId)->value($column);
        $this->assertIsString($raw);

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }
}
