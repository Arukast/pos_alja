<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class MultiBranchCopyApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $sourceBranch;

    private Branch $targetBranch;

    private Branch $thirdBranch;

    private User $owner;

    private User $manager;

    private User $branchlessManager;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    private Material $material;

    private Material $secondMaterial;

    private AttributeType $finishingType;

    private AttributeType $displayType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sourceBranch = $this->branch('Branch One');
        $this->targetBranch = $this->branch('Branch Two');
        $this->thirdBranch = $this->branch('Branch Three');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->sourceBranch);
        $this->branchlessManager = $this->user('manager', null);
        $this->cashier = $this->user('cashier', $this->sourceBranch);
        $this->designer = $this->user('designer', $this->sourceBranch);
        $this->production = $this->user('production', $this->sourceBranch);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
        ]);

        $this->material = Material::create([
            'name' => 'Vinyl Roll',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $this->secondMaterial = Material::create([
            'name' => 'Ink Bottle',
            'product_category_id' => $this->category->id,
            'type' => 'pcs',
            'unit' => 'pcs',
            'cost' => 500,
            'price' => 1000,
        ]);

        $this->finishingType = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $this->displayType = AttributeType::query()->where('slug', 'display')->firstOrFail();
    }

    public function test_product_copy_multi_guest_and_non_owner_are_rejected(): void
    {
        $product = $this->createProduct($this->sourceBranch);
        $payload = ['branch_ids' => [$this->targetBranch->id]];
        $url = "/api/v1/products/{$product->id}/copy-multi";

        $this->postJson($url, $payload)->assertUnauthorized();

        foreach ([
            $this->manager,
            $this->branchlessManager,
            $this->cashier,
            $this->designer,
            $this->production,
        ] as $actor) {
            $response = $this->actingAs($actor)->postJson($url, $payload);
            $response->assertForbidden();

            if ($actor === $this->production) {
                $this->assertStringNotContainsString('"price"', $response->getContent());
                $this->assertStringNotContainsString('"cost"', $response->getContent());
            }
        }

        $this->assertDatabaseMissing('products', [
            'branch_id' => $this->targetBranch->id,
            'name' => $product->name,
        ]);
    }

    public function test_product_copy_multi_validates_branch_ids_and_options(): void
    {
        $product = $this->createProduct($this->sourceBranch);
        $url = "/api/v1/products/{$product->id}/copy-multi";

        $inactive = $this->branch('Inactive Branch');
        $inactive->update(['is_active' => false]);
        $deleted = $this->branch('Deleted Branch');
        $deleted->delete();

        $cases = [
            'missing' => [],
            'empty' => ['branch_ids' => []],
            'too many' => ['branch_ids' => array_map(static fn (): string => (string) Str::uuid(), range(1, 51))],
            'duplicate' => ['branch_ids' => [$this->targetBranch->id, $this->targetBranch->id]],
            'inactive' => ['branch_ids' => [$inactive->id]],
            'deleted' => ['branch_ids' => [$deleted->id]],
            'source branch' => ['branch_ids' => [$this->sourceBranch->id]],
            'unknown' => ['branch_ids' => [(string) Str::uuid()]],
            'non-uuid' => ['branch_ids' => ['not-a-uuid']],
        ];

        foreach ($cases as $payload) {
            $response = $this->actingAs($this->owner)->postJson($url, $payload);
            $this->assertBranchIdsValidationError($response);
        }

        $this->actingAs($this->owner)
            ->postJson($url, [
                'branch_ids' => [$this->targetBranch->id],
                'on_duplicate' => 'overwrite',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('on_duplicate');

        $this->actingAs($this->owner)
            ->postJson($url, [
                'branch_ids' => [$this->targetBranch->id],
                'auto_copy_attributes' => 'not-a-boolean',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('auto_copy_attributes');
    }

    public function test_product_copy_multi_copies_v2_metadata_relations_tiers_and_audits_each_branch(): void
    {
        Event::fake([OrderUpdated::class]);

        $sourceAttribute = $this->createAttribute($this->sourceBranch, 'Glossy', 'finishing');

        $source = $this->createProduct($this->sourceBranch, [
            'name' => 'Banner V2',
            'sku' => 'SHARED-SKU',
            'selling_unit' => 'meter_lari',
            'price' => '175000.00',
            'cost' => '70000.00',
            'is_active' => true,
            'requires_material' => true,
            'requires_design' => false,
            'uses_attributes' => true,
            'estimated_lead_hours' => 36,
            'fixed_roll_width' => '0.6000',
            'min_charge_unit' => '0.5000',
            'min_charge_mode' => 'per_piece',
            'min_charge_amount' => '25000.00',
            'setup_fee' => '15000.00',
            'setup_cost' => '5000.00',
            'supports_double_sided' => true,
            'double_sided_price_multiplier' => '1.8000',
            'supports_pages' => true,
            'default_pages' => 20,
            'pages_per_sheet' => 2,
        ]);

        $source->materials()->sync([$this->material->id]);
        $source->materials()->updateExistingPivot($this->material->id, [
            'yield_quantity' => '2.5000',
        ]);
        $source->attributeTypes()->sync([
            $this->finishingType->id => ['is_required' => true],
            $this->displayType->id => ['is_required' => false],
        ]);
        $source->compatibleAttributes()->sync([$sourceAttribute->id]);
        $source->compatibleAttributes()->updateExistingPivot($sourceAttribute->id, [
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.1250',
        ]);

        $sourceBom = ProductBomItem::query()->create([
            'product_id' => $source->id,
            'material_id' => $this->secondMaterial->id,
            'usage_per_unit' => '0.5000',
            'usage_basis' => 'per_sheet',
            'include_price' => true,
        ]);

        $activeVariant = ProductVariant::query()->create([
            'product_id' => $source->id,
            'name' => 'XL',
            'sku' => 'VAR-XL',
            'price_delta' => '5000.00',
            'cost_delta' => '2000.00',
            'material_id' => $this->secondMaterial->id,
            'sort_order' => 2,
            'is_active' => true,
        ]);

        $inactiveVariant = ProductVariant::query()->create([
            'product_id' => $source->id,
            'name' => 'Retired Size',
            'sku' => null,
            'price_delta' => '-1500.00',
            'cost_delta' => '-500.00',
            'material_id' => null,
            'sort_order' => 1,
            'is_active' => false,
        ]);

        $percentTier = ProductQuantityDiscount::query()->create([
            'product_id' => $source->id,
            'min_qty' => 10,
            'discount_percent' => '5.50',
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'percent_discount',
            'unit_price' => null,
        ]);

        $fixedTier = ProductQuantityDiscount::query()->create([
            'product_id' => $source->id,
            'min_qty' => 50,
            'discount_percent' => '0.00',
            'tier_basis' => 'charge_units',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '4500.00',
        ]);

        $this->createProduct($this->targetBranch, [
            'name' => 'Other Product With Conflicting SKU',
            'sku' => 'SHARED-SKU',
        ]);

        $targetOneAttribute = $this->createAttribute($this->targetBranch, 'Glossy', 'finishing');
        $targetTwoAttribute = $this->createAttribute($this->thirdBranch, 'Glossy', 'finishing');

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->targetBranch->id, $this->thirdBranch->id],
            ]);

        $response->assertCreated()
            ->assertJsonCount(2, 'products')
            ->assertJsonPath('skipped', []);

        $products = $response->json('products');
        $this->assertIsArray($products);
        $this->assertSame($this->targetBranch->id, $products[0]['branch_id']);
        $this->assertSame($this->thirdBranch->id, $products[1]['branch_id']);
        $this->assertNull($products[0]['sku']);
        $this->assertSame('SHARED-SKU', $products[1]['sku']);

        $sourceVariantIds = [$activeVariant->id, $inactiveVariant->id];

        foreach ([[$this->targetBranch, $targetOneAttribute], [$this->thirdBranch, $targetTwoAttribute]] as $index => [$branch, $targetAttribute]) {
            $product = $products[$index];

            $this->assertSame($branch->id, $product['branch_id']);
            $this->assertSame($this->category->id, $product['category']['id']);
            $this->assertSame('Banner V2', $product['name']);
            $this->assertSame('meter_lari', $product['selling_unit']);
            $this->assertSame('175000.00', $product['price']);
            $this->assertSame('70000.00', $product['cost']);
            $this->assertTrue($product['is_active']);
            $this->assertTrue($product['requires_material']);
            $this->assertFalse($product['requires_design']);
            $this->assertTrue($product['uses_attributes']);
            $this->assertSame(36, $product['estimated_lead_hours']);
            $this->assertSame('0.6000', $product['fixed_roll_width']);
            $this->assertSame('0.5000', $product['min_charge_unit']);
            $this->assertSame('per_piece', $product['min_charge_mode']);
            $this->assertSame('25000.00', $product['min_charge_amount']);
            $this->assertSame('15000.00', $product['setup_fee']);
            $this->assertSame('5000.00', $product['setup_cost']);
            $this->assertTrue($product['supports_double_sided']);
            $this->assertSame('1.8000', $product['double_sided_price_multiplier']);
            $this->assertTrue($product['supports_pages']);
            $this->assertSame(20, $product['default_pages']);
            $this->assertSame(2, $product['pages_per_sheet']);

            $this->assertSame([$this->material->id], $product['material_ids']);
            $this->assertSame([[
                'material_id' => $this->material->id,
                'yield_quantity' => '2.5000',
            ]], $product['material_yields']);

            $this->assertSame([$targetAttribute->id], $product['attribute_ids']);
            $this->assertSame([[
                'attribute_id' => $targetAttribute->id,
                'pricing_unit' => 'per_m2',
                'material_usage_per_unit' => '0.1250',
            ]], $product['attribute_overrides']);

            $types = collect($product['attribute_types'])->keyBy('id');
            $this->assertTrue($types[$this->finishingType->id]['is_required']);
            $this->assertFalse($types[$this->displayType->id]['is_required']);
            $this->assertSame([$this->finishingType->id], array_values($product['required_attribute_type_ids']));

            $this->assertCount(1, $product['bom_items']);
            $this->assertNotSame($sourceBom->id, $product['bom_items'][0]['id']);
            $this->assertSame($this->secondMaterial->id, $product['bom_items'][0]['material_id']);
            $this->assertSame('0.5000', $product['bom_items'][0]['usage_per_unit']);
            $this->assertSame('per_sheet', $product['bom_items'][0]['usage_basis']);
            $this->assertTrue($product['bom_items'][0]['include_price']);

            $variants = collect($product['variants'])->keyBy('name');
            $this->assertCount(2, $variants);
            $this->assertNotSame($activeVariant->id, $variants['XL']['id']);
            $this->assertNotSame($inactiveVariant->id, $variants['Retired Size']['id']);
            $this->assertNotContains($variants['XL']['id'], $sourceVariantIds);
            $this->assertNotContains($variants['Retired Size']['id'], $sourceVariantIds);
            $this->assertSame('VAR-XL', $variants['XL']['sku']);
            $this->assertSame('5000.00', $variants['XL']['price_delta']);
            $this->assertSame('2000.00', $variants['XL']['cost_delta']);
            $this->assertSame($this->secondMaterial->id, $variants['XL']['material_id']);
            $this->assertSame(2, $variants['XL']['sort_order']);
            $this->assertTrue($variants['XL']['is_active']);
            $this->assertNull($variants['Retired Size']['sku']);
            $this->assertSame('-1500.00', $variants['Retired Size']['price_delta']);
            $this->assertSame('-500.00', $variants['Retired Size']['cost_delta']);
            $this->assertNull($variants['Retired Size']['material_id']);
            $this->assertSame(1, $variants['Retired Size']['sort_order']);
            $this->assertFalse($variants['Retired Size']['is_active']);

            $tiers = collect($product['tiers'])->keyBy('min_qty');
            $this->assertCount(2, $tiers);
            $this->assertSame('5.50', $tiers[10]['discount_percent']);
            $this->assertSame('charge_units', $tiers[10]['tier_basis']);
            $this->assertSame('percent_discount', $tiers[10]['pricing_mode']);
            $this->assertNull($tiers[10]['unit_price']);
            $this->assertSame('0.00', $tiers[50]['discount_percent']);
            $this->assertSame('charge_units', $tiers[50]['tier_basis']);
            $this->assertSame('fixed_unit_price', $tiers[50]['pricing_mode']);
            $this->assertSame('4500.00', $tiers[50]['unit_price']);
            $this->assertNotSame($percentTier->id, $tiers[10]['id']);
            $this->assertNotSame($fixedTier->id, $tiers[50]['id']);
        }

        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->targetBranch->id,
        ]);
        $this->assertDatabaseMissing('material_branch_stock', [
            'material_id' => $this->material->id,
            'branch_id' => $this->thirdBranch->id,
        ]);

        $targetOneProduct = Product::query()
            ->where('branch_id', $this->targetBranch->id)
            ->where('name', 'Banner V2')
            ->sole();
        $targetTwoProduct = Product::query()
            ->where('branch_id', $this->thirdBranch->id)
            ->where('name', 'Banner V2')
            ->sole();

        $productLogs = ActivityLog::query()
            ->where('model_type', Product::class)
            ->where('description', 'Menyalin produk: Banner V2')
            ->get()
            ->keyBy('branch_id');

        $this->assertCount(2, $productLogs);
        foreach ([$this->targetBranch, $this->thirdBranch] as $branch) {
            $log = $productLogs[$branch->id];
            $this->assertSame('CREATE', $log->action);
            $this->assertSame($branch->id, $log->branch_id);
            $this->assertSame($this->owner->username, $log->username);
            $this->assertSame('owner', $log->role);
            $this->assertSame($source->id, $log->payload['source_id']);
            $this->assertSame('Banner V2', $log->payload['before']['name']);
            $this->assertSame($branch->id, $log->payload['after']['branch_id']);
        }

        $this->assertNotNull($targetOneProduct);
        $this->assertNotNull($targetTwoProduct);

        Event::assertDispatchedTimes(OrderUpdated::class, 2);
        $dispatchedBranches = Event::dispatched(OrderUpdated::class)
            ->map(static function (array $arguments): ?string {
                $event = $arguments[0] ?? null;

                return $event instanceof OrderUpdated ? $event->branchId : null;
            })
            ->values()
            ->all();
        $this->assertSame([$this->targetBranch->id, $this->thirdBranch->id], $dispatchedBranches);
    }

    public function test_product_copy_multi_duplicate_fail_rolls_back_all_and_names_conflicting_branches(): void
    {
        Event::fake([OrderUpdated::class]);

        $sourceAttribute = $this->createAttribute($this->sourceBranch, 'Glossy', 'finishing');
        $source = $this->createProduct($this->sourceBranch, ['name' => 'Duplicate Product']);
        $source->compatibleAttributes()->sync([$sourceAttribute->id]);

        $cleanBranch = $this->branch('Branch Four');
        $this->createProduct($this->targetBranch, ['name' => 'Duplicate Product']);
        $this->createProduct($this->thirdBranch, ['name' => 'Duplicate Product']);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$cleanBranch->id, $this->targetBranch->id, $this->thirdBranch->id],
                'on_duplicate' => 'fail',
            ]);

        $response->assertStatus(422)->assertJsonValidationErrors('branch_ids');
        $message = (string) $response->json('errors.branch_ids.0');
        $this->assertStringContainsString($this->targetBranch->name, $message);
        $this->assertStringContainsString($this->thirdBranch->name, $message);

        $this->assertDatabaseMissing('products', [
            'branch_id' => $cleanBranch->id,
            'name' => 'Duplicate Product',
        ]);
        $this->assertDatabaseMissing('attributes', [
            'branch_id' => $cleanBranch->id,
            'name' => 'Glossy',
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_product_copy_multi_duplicate_skip_skips_only_conflicting_branch(): void
    {
        Event::fake([OrderUpdated::class]);

        $sourceAttribute = $this->createAttribute($this->sourceBranch, 'Glossy', 'finishing');
        $source = $this->createProduct($this->sourceBranch, ['name' => 'Skippable Product']);
        $source->compatibleAttributes()->sync([$sourceAttribute->id]);

        $this->createProduct($this->targetBranch, ['name' => 'Skippable Product']);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->targetBranch->id, $this->thirdBranch->id],
                'on_duplicate' => 'skip',
            ]);

        $response->assertCreated()
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.branch_id', $this->thirdBranch->id)
            ->assertJsonPath('skipped', [[
                'branch_id' => $this->targetBranch->id,
                'branch_name' => $this->targetBranch->name,
            ]]);

        $this->assertSame(1, Product::query()
            ->where('branch_id', $this->targetBranch->id)
            ->where('name', 'Skippable Product')
            ->count());
        $this->assertDatabaseMissing('attributes', [
            'branch_id' => $this->targetBranch->id,
            'name' => 'Glossy',
        ]);
        $this->assertDatabaseHas('products', [
            'branch_id' => $this->thirdBranch->id,
            'name' => 'Skippable Product',
        ]);
        $this->assertDatabaseHas('attributes', [
            'branch_id' => $this->thirdBranch->id,
            'name' => 'Glossy',
        ]);

        $productLogs = ActivityLog::query()
            ->where('model_type', Product::class)
            ->where('description', 'Menyalin produk: Skippable Product')
            ->get();
        $this->assertCount(1, $productLogs);
        $this->assertSame($this->thirdBranch->id, $productLogs[0]->branch_id);

        $attributeLogs = ActivityLog::query()->where('model_type', Attribute::class)->get();
        $this->assertCount(1, $attributeLogs);
        $this->assertSame($this->thirdBranch->id, $attributeLogs[0]->branch_id);

        $thirdBranchId = $this->thirdBranch->id;
        Event::assertDispatchedTimes(OrderUpdated::class, 1);
        Event::assertDispatched(
            OrderUpdated::class,
            static fn (OrderUpdated $event): bool => $event->branchId === $thirdBranchId
        );
    }

    public function test_product_copy_multi_auto_copies_missing_attributes_reuses_active_and_audits_clones(): void
    {
        Event::fake([OrderUpdated::class]);

        $existingTargetAttribute = $this->createAttribute($this->targetBranch, 'Glossy', 'finishing', [
            'price' => '7777.00',
        ]);
        $glossySource = $this->createAttribute($this->sourceBranch, 'Glossy', 'finishing');
        $softSource = $this->createAttribute($this->sourceBranch, 'Soft Touch', 'finishing', [
            'price' => '8000.00',
            'cost' => '3000.00',
            'material_id' => $this->secondMaterial->id,
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.2500',
            'is_active' => true,
        ]);
        $retiredSource = $this->createAttribute($this->sourceBranch, 'Retired Display', 'display', [
            'price' => '9000.00',
            'cost' => '4000.00',
            'material_id' => null,
            'pricing_unit' => 'flat',
            'material_usage_per_unit' => null,
            'is_active' => false,
        ]);

        $source = $this->createProduct($this->sourceBranch, ['name' => 'Attribute Copy Product']);
        $source->attributeTypes()->sync([$this->finishingType->id, $this->displayType->id]);
        $source->compatibleAttributes()->sync([$glossySource->id, $softSource->id, $retiredSource->id]);
        $source->compatibleAttributes()->updateExistingPivot($softSource->id, [
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.2500',
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->targetBranch->id],
                'auto_copy_attributes' => true,
            ]);

        $response->assertCreated()->assertJsonCount(1, 'products');
        $product = $response->json('products.0');

        $softTarget = Attribute::query()
            ->where('branch_id', $this->targetBranch->id)
            ->where('name', 'Soft Touch')
            ->sole();
        $retiredTarget = Attribute::query()
            ->where('branch_id', $this->targetBranch->id)
            ->where('name', 'Retired Display')
            ->sole();

        $this->assertNotSame($softSource->id, $softTarget->id);
        $this->assertNotSame($retiredSource->id, $retiredTarget->id);
        $this->assertSame('8000.00', (string) $softTarget->price);
        $this->assertSame('3000.00', (string) $softTarget->cost);
        $this->assertSame($this->secondMaterial->id, $softTarget->material_id);
        $this->assertSame('per_m2', $softTarget->pricing_unit);
        $this->assertSame('0.2500', (string) $softTarget->material_usage_per_unit);
        $this->assertTrue((bool) $softTarget->is_active);
        $this->assertSame('display', $retiredTarget->type);
        $this->assertSame('9000.00', (string) $retiredTarget->price);
        $this->assertSame('4000.00', (string) $retiredTarget->cost);
        $this->assertNull($retiredTarget->material_id);
        $this->assertSame('flat', $retiredTarget->pricing_unit);
        $this->assertNull($retiredTarget->material_usage_per_unit);
        $this->assertFalse((bool) $retiredTarget->is_active);
        $this->assertSame('7777.00', (string) $existingTargetAttribute->fresh()?->price);

        $this->assertEqualsCanonicalizing(
            [$existingTargetAttribute->id, $softTarget->id, $retiredTarget->id],
            $product['attribute_ids']
        );

        $overrides = collect($product['attribute_overrides'])->keyBy('attribute_id');
        $this->assertCount(1, $overrides);
        $this->assertSame('per_m2', $overrides[$softTarget->id]['pricing_unit']);
        $this->assertSame('0.2500', $overrides[$softTarget->id]['material_usage_per_unit']);

        $attributeLogs = ActivityLog::query()->where('model_type', Attribute::class)->get();
        $this->assertCount(2, $attributeLogs);
        foreach (([
            [$softSource, $softTarget],
            [$retiredSource, $retiredTarget],
        ]) as [$sourceAttribute, $targetAttribute]) {
            $log = $attributeLogs->firstWhere('model_id', $targetAttribute->id);
            $this->assertNotNull($log);
            $this->assertSame('CREATE', $log->action);
            $this->assertSame($this->targetBranch->id, $log->branch_id);
            $this->assertSame("Menyalin atribut: {$targetAttribute->name}", $log->description);
            $this->assertSame($sourceAttribute->id, $log->payload['source_id']);
            $this->assertSame($sourceAttribute->name, $log->payload['before']['name']);
            $this->assertSame($this->targetBranch->id, $log->payload['after']['branch_id']);
        }

        $productLog = ActivityLog::query()->where('model_type', Product::class)->sole();
        $this->assertSame($this->targetBranch->id, $productLog->branch_id);
        $this->assertSame($source->id, $productLog->payload['source_id']);

        $targetBranchId = $this->targetBranch->id;
        Event::assertDispatchedTimes(OrderUpdated::class, 1);
        Event::assertDispatched(
            OrderUpdated::class,
            static fn (OrderUpdated $event): bool => $event->branchId === $targetBranchId
        );
    }

    public function test_product_copy_multi_rejects_inactive_target_attribute_naming_branch(): void
    {
        Event::fake([OrderUpdated::class]);

        $sourceAttribute = $this->createAttribute($this->sourceBranch, 'Matte', 'finishing');
        $targetAttribute = $this->createAttribute($this->targetBranch, 'Matte', 'finishing', [
            'is_active' => false,
        ]);
        $source = $this->createProduct($this->sourceBranch, ['name' => 'Inactive Target Product']);
        $source->attributeTypes()->sync([$this->finishingType->id]);
        $source->compatibleAttributes()->sync([$sourceAttribute->id]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->targetBranch->id],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids')
            ->assertJsonPath(
                'errors.attribute_ids.0',
                "Atribut tidak aktif di cabang tujuan {$this->targetBranch->name}: Matte."
            );

        $this->assertDatabaseMissing('products', [
            'branch_id' => $this->targetBranch->id,
            'name' => 'Inactive Target Product',
        ]);
        $this->assertFalse((bool) $targetAttribute->fresh()?->is_active);
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_product_copy_multi_rejects_target_attribute_type_conflict_naming_branch(): void
    {
        Event::fake([OrderUpdated::class]);

        $sourceAttribute = $this->createAttribute($this->sourceBranch, 'Glossy', 'finishing');
        $this->createAttribute($this->targetBranch, 'Glossy', 'display');
        $source = $this->createProduct($this->sourceBranch, ['name' => 'Type Conflict Product']);
        $source->attributeTypes()->sync([$this->finishingType->id]);
        $source->compatibleAttributes()->sync([$sourceAttribute->id]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->targetBranch->id],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids')
            ->assertJsonPath(
                'errors.attribute_ids.0',
                "Tipe atribut tidak cocok di cabang tujuan {$this->targetBranch->name}: Glossy (finishing vs display)."
            );

        $this->assertDatabaseMissing('products', [
            'branch_id' => $this->targetBranch->id,
            'name' => 'Type Conflict Product',
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_product_copy_multi_without_auto_copy_uses_existing_rule_and_message(): void
    {
        $sourceAttribute = $this->createAttribute($this->sourceBranch, 'Glossy', 'finishing');
        $source = $this->createProduct($this->sourceBranch, ['name' => 'Manual Attribute Product']);
        $source->attributeTypes()->sync([$this->finishingType->id]);
        $source->compatibleAttributes()->sync([$sourceAttribute->id]);

        $missingResponse = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->targetBranch->id],
                'auto_copy_attributes' => false,
            ]);

        $missingResponse->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids')
            ->assertJsonPath(
                'errors.attribute_ids.0',
                'Atribut tidak ditemukan atau tidak aktif di cabang tujuan: Glossy.'
            );

        $this->assertDatabaseMissing('attributes', [
            'branch_id' => $this->targetBranch->id,
            'name' => 'Glossy',
        ]);
        $this->assertDatabaseMissing('products', [
            'branch_id' => $this->targetBranch->id,
            'name' => 'Manual Attribute Product',
        ]);

        $this->createAttribute($this->thirdBranch, 'Glossy', 'finishing', ['is_active' => false]);

        $inactiveResponse = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->thirdBranch->id],
                'auto_copy_attributes' => false,
            ]);

        $inactiveResponse->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids')
            ->assertJsonPath(
                'errors.attribute_ids.0',
                'Atribut tidak ditemukan atau tidak aktif di cabang tujuan: Glossy.'
            );

        $existingTargetAttribute = $this->createAttribute($this->targetBranch, 'Glossy', 'finishing');

        $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->targetBranch->id],
                'auto_copy_attributes' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('products.0.branch_id', $this->targetBranch->id)
            ->assertJsonPath('products.0.attribute_ids.0', $existingTargetAttribute->id);

        $this->assertSame(1, Attribute::query()
            ->where('branch_id', $this->targetBranch->id)
            ->where('name', 'Glossy')
            ->count());
        $this->assertSame(0, ActivityLog::query()->where('model_type', Attribute::class)->count());
    }

    public function test_product_copy_multi_later_branch_failure_rolls_back_earlier_branch(): void
    {
        Event::fake([OrderUpdated::class]);

        $sourceAttribute = $this->createAttribute($this->sourceBranch, 'Matte', 'finishing');
        $this->createAttribute($this->thirdBranch, 'Matte', 'finishing', ['is_active' => false]);
        $source = $this->createProduct($this->sourceBranch, ['name' => 'Rollback Product']);
        $source->attributeTypes()->sync([$this->finishingType->id]);
        $source->compatibleAttributes()->sync([$sourceAttribute->id]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/products/{$source->id}/copy-multi", [
                'branch_ids' => [$this->targetBranch->id, $this->thirdBranch->id],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('attribute_ids')
            ->assertJsonPath(
                'errors.attribute_ids.0',
                "Atribut tidak aktif di cabang tujuan {$this->thirdBranch->name}: Matte."
            );

        $this->assertDatabaseMissing('products', [
            'branch_id' => $this->targetBranch->id,
            'name' => 'Rollback Product',
        ]);
        $this->assertDatabaseMissing('attributes', [
            'branch_id' => $this->targetBranch->id,
            'name' => 'Matte',
        ]);
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    public function test_attribute_copy_multi_guest_and_non_owner_are_rejected(): void
    {
        $attribute = $this->createAttribute($this->sourceBranch, 'Glossy');
        $payload = ['branch_ids' => [$this->targetBranch->id]];
        $url = "/api/v1/attributes/{$attribute->id}/copy-multi";

        $this->postJson($url, $payload)->assertUnauthorized();

        foreach ([
            $this->manager,
            $this->branchlessManager,
            $this->cashier,
            $this->designer,
            $this->production,
        ] as $actor) {
            $response = $this->actingAs($actor)->postJson($url, $payload);
            $response->assertForbidden();

            if ($actor === $this->production) {
                $this->assertStringNotContainsString('"price"', $response->getContent());
                $this->assertStringNotContainsString('"cost"', $response->getContent());
            }
        }

        $this->assertDatabaseMissing('attributes', [
            'branch_id' => $this->targetBranch->id,
            'name' => 'Glossy',
        ]);
    }

    public function test_attribute_copy_multi_validates_branch_ids(): void
    {
        $attribute = $this->createAttribute($this->sourceBranch, 'Glossy');
        $url = "/api/v1/attributes/{$attribute->id}/copy-multi";

        $inactive = $this->branch('Inactive Branch');
        $inactive->update(['is_active' => false]);
        $deleted = $this->branch('Deleted Branch');
        $deleted->delete();

        $cases = [
            'missing' => [],
            'empty' => ['branch_ids' => []],
            'too many' => ['branch_ids' => array_map(static fn (): string => (string) Str::uuid(), range(1, 51))],
            'duplicate' => ['branch_ids' => [$this->targetBranch->id, $this->targetBranch->id]],
            'inactive' => ['branch_ids' => [$inactive->id]],
            'deleted' => ['branch_ids' => [$deleted->id]],
            'source branch' => ['branch_ids' => [$this->sourceBranch->id]],
            'unknown' => ['branch_ids' => [(string) Str::uuid()]],
            'non-uuid' => ['branch_ids' => ['not-a-uuid']],
        ];

        foreach ($cases as $payload) {
            $response = $this->actingAs($this->owner)->postJson($url, $payload);
            $this->assertBranchIdsValidationError($response);
        }
    }

    public function test_attribute_copy_multi_clones_all_fields_across_branches_with_audit_and_broadcast(): void
    {
        Event::fake([OrderUpdated::class]);

        $source = $this->createAttribute($this->sourceBranch, 'Emboss', 'finishing', [
            'price' => '12500.00',
            'cost' => '4500.00',
            'material_id' => $this->secondMaterial->id,
            'pricing_unit' => 'per_m2',
            'material_usage_per_unit' => '0.3333',
            'is_active' => false,
        ]);

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/attributes/{$source->id}/copy-multi", [
                'branch_ids' => [$this->thirdBranch->id, $this->targetBranch->id],
            ]);

        $response->assertCreated()->assertJsonCount(2, 'attributes');
        $attributes = $response->json('attributes');
        $this->assertIsArray($attributes);
        $this->assertSame($this->thirdBranch->id, $attributes[0]['branch_id']);
        $this->assertSame($this->targetBranch->id, $attributes[1]['branch_id']);

        foreach ([[$this->thirdBranch, $attributes[0]], [$this->targetBranch, $attributes[1]]] as [$branch, $row]) {
            $this->assertNotSame($source->id, $row['id']);
            $this->assertSame($branch->id, $row['branch_id']);
            $this->assertSame('Emboss', $row['name']);
            $this->assertSame('finishing', $row['type']);
            $this->assertSame('12500.00', $row['price']);
            $this->assertSame('4500.00', $row['cost']);
            $this->assertSame($this->secondMaterial->id, $row['material_id']);
            $this->assertSame('per_m2', $row['pricing_unit']);
            $this->assertSame('0.3333', $row['material_usage_per_unit']);
            $this->assertFalse($row['is_active']);

            $log = ActivityLog::query()->where('model_id', $row['id'])->sole();
            $this->assertSame('CREATE', $log->action);
            $this->assertSame($branch->id, $log->branch_id);
            $this->assertSame('Menyalin atribut: Emboss', $log->description);
            $this->assertSame(Attribute::class, $log->model_type);
            $this->assertSame($source->id, $log->payload['source_id']);
            $this->assertSame('Emboss', $log->payload['before']['name']);
            $this->assertSame($branch->id, $log->payload['after']['branch_id']);
        }

        $this->assertNotSame($attributes[0]['id'], $attributes[1]['id']);
        $this->assertSame('12500.00', (string) $source->fresh()?->price);
        $this->assertFalse((bool) $source->fresh()?->is_active);

        Event::assertDispatchedTimes(OrderUpdated::class, 2);
        $dispatchedBranches = Event::dispatched(OrderUpdated::class)
            ->map(static function (array $arguments): ?string {
                $event = $arguments[0] ?? null;

                return $event instanceof OrderUpdated ? $event->branchId : null;
            })
            ->values()
            ->all();
        $this->assertSame([$this->thirdBranch->id, $this->targetBranch->id], $dispatchedBranches);
    }

    public function test_attribute_copy_multi_duplicate_rejects_and_rolls_back_naming_conflicting_branches(): void
    {
        Event::fake([OrderUpdated::class]);

        $source = $this->createAttribute($this->sourceBranch, 'Glossy');
        $this->createAttribute($this->targetBranch, 'Glossy');
        $this->createAttribute($this->thirdBranch, 'Glossy');
        $cleanBranch = $this->branch('Branch Four');

        $response = $this->actingAs($this->owner)
            ->postJson("/api/v1/attributes/{$source->id}/copy-multi", [
                'branch_ids' => [$cleanBranch->id, $this->targetBranch->id, $this->thirdBranch->id],
            ]);

        $response->assertStatus(422)->assertJsonValidationErrors('branch_ids');
        $message = (string) $response->json('errors.branch_ids.0');
        $this->assertStringContainsString($this->targetBranch->name, $message);
        $this->assertStringContainsString($this->thirdBranch->name, $message);

        $this->assertDatabaseMissing('attributes', [
            'branch_id' => $cleanBranch->id,
            'name' => 'Glossy',
        ]);
        $this->assertDatabaseCount('attributes', 3);
        $this->assertDatabaseCount('activity_logs', 0);
        Event::assertNotDispatched(OrderUpdated::class);
    }

    private function assertBranchIdsValidationError(TestResponse $response): void
    {
        $response->assertStatus(422);
        $errors = $response->json('errors');
        $this->assertIsArray($errors);

        $hasBranchIdsError = false;
        foreach (array_keys($errors) as $key) {
            $key = (string) $key;
            if ($key === 'branch_ids' || str_starts_with($key, 'branch_ids.')) {
                $hasBranchIdsError = true;
                break;
            }
        }

        $this->assertTrue(
            $hasBranchIdsError,
            'Expected a branch_ids validation error, got keys: '.implode(', ', array_keys($errors))
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createProduct(Branch $branch, array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'branch_id' => $branch->id,
            'name' => 'Source Product',
            'sku' => null,
            'selling_unit' => 'm2',
            'product_category_id' => $this->category->id,
            'price' => '150000.00',
            'cost' => '60000.00',
            'is_active' => true,
            'requires_material' => true,
            'requires_design' => true,
            'uses_attributes' => true,
            'estimated_lead_hours' => null,
            'fixed_roll_width' => null,
            'min_charge_unit' => null,
            'min_charge_mode' => 'total',
            'min_charge_amount' => '0.00',
            'setup_fee' => '0.00',
            'setup_cost' => '0.00',
            'supports_double_sided' => false,
            'double_sided_price_multiplier' => '1.0000',
            'supports_pages' => false,
            'default_pages' => 1,
            'pages_per_sheet' => 1,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createAttribute(
        Branch $branch,
        string $name = 'Glossy',
        string $type = 'finishing',
        array $overrides = []
    ): Attribute {
        return Attribute::create(array_merge([
            'branch_id' => $branch->id,
            'name' => $name,
            'type' => $type,
            'price' => '5000.00',
            'cost' => '2000.00',
            'material_id' => $this->material->id,
            'pricing_unit' => 'per_pcs',
            'material_usage_per_unit' => '0.0005',
            'is_active' => true,
        ], $overrides));
    }
}
