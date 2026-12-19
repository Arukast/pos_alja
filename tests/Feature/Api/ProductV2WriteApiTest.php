<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Models\User;
use App\Modules\Catalog\Http\Resources\ProductResource;
use App\Support\CatalogNameConflict;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class ProductV2WriteApiTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    private User $owner;

    private User $manager;

    private User $cashier;

    private User $designer;

    private User $production;

    private ProductCategory $category;

    private Product $product;

    private Material $m2Material;

    private Material $pcsMaterial;

    private AttributeType $finishingType;

    private AttributeType $displayType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');

        $this->owner = $this->user('owner', null);
        $this->manager = $this->user('manager', $this->branchOne);
        $this->cashier = $this->user('cashier', $this->branchOne);
        $this->designer = $this->user('designer', $this->branchOne);
        $this->production = $this->user('production', $this->branchOne);

        $this->category = ProductCategory::create([
            'name' => 'Large Format',
        ]);

        $this->product = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Existing Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $this->m2Material = Material::create([
            'name' => 'Vinyl Roll M2',
            'product_category_id' => $this->category->id,
            'type' => 'roll',
            'unit' => 'm2',
            'cost' => 1000,
            'price' => 2000,
        ]);

        $this->pcsMaterial = Material::create([
            'name' => 'Blank Shirt',
            'product_category_id' => $this->category->id,
            'type' => 'pcs',
            'unit' => 'pcs',
            'cost' => 10000,
            'price' => 20000,
        ]);

        $this->finishingType = AttributeType::query()->where('slug', 'finishing')->firstOrFail();
        $this->displayType = AttributeType::query()->where('slug', 'display')->firstOrFail();
    }

    public function test_guest_product_writes_require_authentication(): void
    {
        $this->postJson('/api/v1/products', [])->assertUnauthorized();
        $this->putJson("/api/v1/products/{$this->product->id}", [])->assertUnauthorized();
    }

    public function test_wrong_roles_branchless_managers_and_foreign_branch_managers_are_forbidden(): void
    {
        $payload = $this->basePayload();

        foreach ([$this->cashier, $this->designer, $this->production] as $actor) {
            $this->actingAs($actor)->postJson('/api/v1/products', $payload)->assertForbidden();
            $this->actingAs($actor)->putJson("/api/v1/products/{$this->product->id}", $payload)->assertForbidden();
        }

        $branchlessManager = $this->user('manager', null);
        $this->actingAs($branchlessManager)->postJson('/api/v1/products', $payload)->assertForbidden();

        $this->actingAs($this->manager)->postJson('/api/v1/products', array_merge($payload, [
            'branch_id' => $this->branchTwo->id,
        ]))->assertForbidden();

        $foreign = Product::forceCreate([
            'branch_id' => $this->branchTwo->id,
            'name' => 'Foreign Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);

        $this->actingAs($this->manager)
            ->putJson("/api/v1/products/{$foreign->id}", $payload)
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->putJson("/api/v1/products/{$this->product->id}", array_merge($payload, [
                'branch_id' => $this->branchTwo->id,
            ]))
            ->assertForbidden();

        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($payload, [
                'branch_id' => $this->branchTwo->id,
                'sku' => 'OWNER-TWO',
            ]))
            ->assertCreated()
            ->assertJsonPath('product.branch_id', $this->branchTwo->id)
            ->json('product.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created}", array_merge($payload, [
                'name' => 'Owner Updated In Any Branch',
                'branch_id' => $this->branchTwo->id,
                'sku' => 'OWNER-TWO',
            ]))
            ->assertOk()
            ->assertJsonPath('product.branch_id', $this->branchTwo->id);
    }

    public function test_new_scalar_fields_persist_and_update_preserves_omitted_values(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Meter Lari Product',
                'selling_unit' => 'meter_lari',
                'material_ids' => [$this->pcsMaterial->id],
                'sku' => 'V2-SKU-1',
                'estimated_lead_hours' => 48,
                'fixed_roll_width' => '0.6000',
                'min_charge_unit' => '0.5000',
                'min_charge_mode' => 'per_piece',
                'min_charge_amount' => '25000',
                'setup_fee' => '10000',
                'setup_cost' => '4000',
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.5',
                'supports_pages' => true,
                'default_pages' => 40,
                'pages_per_sheet' => 2,
            ]))
            ->assertCreated()
            ->assertJsonPath('product.sku', 'V2-SKU-1')
            ->assertJsonPath('product.estimated_lead_hours', 48)
            ->assertJsonPath('product.fixed_roll_width', '0.6000')
            ->assertJsonPath('product.min_charge_unit', '0.5000')
            ->assertJsonPath('product.min_charge_mode', 'per_piece')
            ->assertJsonPath('product.min_charge_amount', '25000.00')
            ->assertJsonPath('product.setup_fee', '10000.00')
            ->assertJsonPath('product.setup_cost', '4000.00')
            ->assertJsonPath('product.supports_double_sided', true)
            ->assertJsonPath('product.double_sided_price_multiplier', '1.5000')
            ->assertJsonPath('product.supports_pages', true)
            ->assertJsonPath('product.default_pages', 40)
            ->assertJsonPath('product.pages_per_sheet', 2)
            ->json('product.id');

        $this->assertDatabaseHas('products', [
            'id' => $created,
            'sku' => 'V2-SKU-1',
            'estimated_lead_hours' => 48,
            'min_charge_mode' => 'per_piece',
            'supports_double_sided' => true,
            'supports_pages' => true,
            'default_pages' => 40,
            'pages_per_sheet' => 2,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created}", [
                'name' => 'Meter Lari Product Updated',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'meter_lari',
                'setup_fee' => '12500',
                'default_pages' => 32,
            ])
            ->assertOk()
            ->assertJsonPath('product.name', 'Meter Lari Product Updated')
            ->assertJsonPath('product.sku', 'V2-SKU-1')
            ->assertJsonPath('product.estimated_lead_hours', 48)
            ->assertJsonPath('product.fixed_roll_width', '0.6000')
            ->assertJsonPath('product.min_charge_unit', '0.5000')
            ->assertJsonPath('product.min_charge_mode', 'per_piece')
            ->assertJsonPath('product.min_charge_amount', '25000.00')
            ->assertJsonPath('product.setup_fee', '12500.00')
            ->assertJsonPath('product.setup_cost', '4000.00')
            ->assertJsonPath('product.supports_double_sided', true)
            ->assertJsonPath('product.double_sided_price_multiplier', '1.5000')
            ->assertJsonPath('product.default_pages', 32)
            ->assertJsonPath('product.pages_per_sheet', 2);

        $defaults = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', $this->basePayload())
            ->assertCreated()
            ->assertJsonPath('product.min_charge_mode', 'total')
            ->assertJsonPath('product.supports_double_sided', false)
            ->assertJsonPath('product.double_sided_price_multiplier', '1.0000')
            ->assertJsonPath('product.supports_pages', false)
            ->assertJsonPath('product.default_pages', 1)
            ->assertJsonPath('product.pages_per_sheet', 1)
            ->json('product');

        $this->assertNull($defaults['sku']);
        $this->assertNull($defaults['estimated_lead_hours']);
        $this->assertNull($defaults['fixed_roll_width']);
        $this->assertNull($defaults['min_charge_unit']);
        $this->assertSame('0.00', $defaults['min_charge_amount']);
        $this->assertSame('0.00', $defaults['setup_fee']);
        $this->assertSame('0.00', $defaults['setup_cost']);
    }

    public function test_validation_rejects_invalid_new_fields_and_accepts_meter_lari_selling_unit(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Meter Lari Valid',
                'selling_unit' => 'meter_lari',
            ]))
            ->assertCreated()
            ->assertJsonPath('product.selling_unit', 'meter_lari');

        $cases = [
            'sku' => str_repeat('a', 65),
            'selling_unit' => 'weight',
            'estimated_lead_hours' => [-1, 65536, 'abc'],
            'fixed_roll_width' => [0, -1, 20.1, 'abc'],
            'min_charge_unit' => [-1, 1000000],
            'min_charge_mode' => 'invalid',
            'min_charge_amount' => [-1, 10000000000],
            'setup_fee' => [-1, 10000000000],
            'setup_cost' => [-1, 10000000000],
            'supports_double_sided' => 'not-a-bool',
            'double_sided_price_multiplier' => [-1, 100],
            'supports_pages' => 'not-a-bool',
            'default_pages' => [0, 'abc'],
            'pages_per_sheet' => [0, 'abc'],
        ];

        foreach ($cases as $field => $values) {
            foreach ((array) $values as $value) {
                $this->assertFieldValidationError($field, $value);
            }
        }
    }

    public function test_meter_lari_requires_fixed_roll_width_for_m2_main_or_bom_materials(): void
    {
        $meterLariBase = array_merge($this->basePayload(), [
            'selling_unit' => 'meter_lari',
        ]);

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($meterLariBase, [
                'name' => 'Meter Lari M2 Main Missing Width',
                'material_ids' => [$this->m2Material->id],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('fixed_roll_width');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($meterLariBase, [
                'name' => 'Meter Lari M2 Main With Width',
                'material_ids' => [$this->m2Material->id],
                'fixed_roll_width' => '0.6',
            ]))
            ->assertCreated();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($meterLariBase, [
                'name' => 'Meter Lari M2 Bom Missing Width',
                'bom_items' => [[
                    'material_id' => $this->m2Material->id,
                    'usage_per_unit' => '1.5',
                ]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('fixed_roll_width');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($meterLariBase, [
                'name' => 'Meter Lari Non M2 Allowed',
                'material_ids' => [$this->pcsMaterial->id],
                'bom_items' => [[
                    'material_id' => $this->pcsMaterial->id,
                    'usage_per_unit' => '1',
                ]],
            ]))
            ->assertCreated();

        $withMain = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($meterLariBase, [
                'name' => 'Meter Lari Main Update Guard',
                'material_ids' => [$this->m2Material->id],
                'fixed_roll_width' => '0.6',
            ]))
            ->assertCreated()
            ->json('product.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$withMain}", [
                'name' => 'Meter Lari Main Update Guard',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'meter_lari',
                'fixed_roll_width' => null,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('fixed_roll_width');

        $withBom = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($meterLariBase, [
                'name' => 'Meter Lari Bom Update Guard',
                'fixed_roll_width' => '0.6',
                'bom_items' => [[
                    'material_id' => $this->m2Material->id,
                    'usage_per_unit' => '1',
                ]],
            ]))
            ->assertCreated()
            ->json('product.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$withBom}", [
                'name' => 'Meter Lari Bom Update Guard',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'meter_lari',
                'fixed_roll_width' => null,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('fixed_roll_width');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$withBom}", [
                'name' => 'Meter Lari Bom Kept Width',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'meter_lari',
            ])
            ->assertOk()
            ->assertJsonPath('product.fixed_roll_width', '0.6000');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$withBom}", [
                'name' => 'Meter Lari Bom Switched Unit',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                'fixed_roll_width' => null,
            ])
            ->assertOk()
            ->assertJsonPath('product.fixed_roll_width', null);

        $pcsWithM2 = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Pcs With M2 Material',
                'material_ids' => [$this->m2Material->id],
            ]))
            ->assertCreated()
            ->json('product.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$pcsWithM2}", [
                'name' => 'Pcs Switched To Meter Lari',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'meter_lari',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('fixed_roll_width');
    }

    public function test_sku_is_unique_per_branch_among_non_deleted_products(): void
    {
        $first = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'SKU Product One',
                'sku' => 'SKU-ONE',
            ]))
            ->assertCreated()
            ->assertJsonPath('product.sku', 'SKU-ONE')
            ->json('product.id');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'SKU Product Dup',
                'sku' => 'SKU-ONE',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('sku');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'SKU Product Other Branch',
                'branch_id' => $this->branchTwo->id,
                'sku' => 'SKU-ONE',
            ]))
            ->assertCreated();

        $deleted = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'SKU Deleted Source',
                'sku' => 'SKU-REUSE',
            ]))
            ->assertCreated()
            ->json('product.id');

        $this->actingAs($this->owner)->deleteJson("/api/v1/products/{$deleted}")->assertNoContent();

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'SKU Reused',
                'sku' => 'SKU-REUSE',
            ]))
            ->assertCreated();

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$first}", array_merge($this->basePayload(), [
                'name' => 'SKU Product One Updated',
                'sku' => 'SKU-ONE',
            ]))
            ->assertOk()
            ->assertJsonPath('product.sku', 'SKU-ONE');

        $second = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'SKU Product Two',
                'sku' => 'SKU-TWO',
            ]))
            ->assertCreated()
            ->json('product.id');

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$second}", array_merge($this->basePayload(), [
                'name' => 'SKU Product Two',
                'sku' => 'SKU-ONE',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('sku');

        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), ['name' => 'No Sku A']))
            ->assertCreated();
        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), ['name' => 'No Sku B']))
            ->assertCreated();
    }

    public function test_sku_conflict_mapper_reports_sku_field(): void
    {
        $exception = new QueryException(
            'sqlite',
            'insert into "products"',
            [],
            new PDOException(
                'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: products.branch_id, products.sku',
                23000
            )
        );

        try {
            CatalogNameConflict::rethrowSku($exception);
            $this->fail('Expected the SKU conflict to become a validation error.');
        } catch (ValidationException $error) {
            $this->assertSame(['sku' => ['SKU sudah digunakan di cabang ini.']], $error->errors());
        }
    }

    public function test_required_attribute_type_ids_persist_clear_omit_preserve_and_validate_subset(): void
    {
        $this->finishingType->update(['allow_multiple' => true]);

        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Required Types Product',
                'attribute_type_ids' => [$this->finishingType->id, $this->displayType->id],
                'required_attribute_type_ids' => [$this->finishingType->id],
            ]))
            ->assertCreated()
            ->assertJsonPath('product.required_attribute_type_ids', [$this->finishingType->id])
            ->json('product');

        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $created['id'],
            'attribute_type_id' => $this->finishingType->id,
            'is_required' => true,
        ]);
        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $created['id'],
            'attribute_type_id' => $this->displayType->id,
            'is_required' => false,
        ]);

        $typeRows = collect($created['attribute_types'])->keyBy('id');
        $this->assertSame($this->finishingType->slug, $typeRows[$this->finishingType->id]['slug']);
        $this->assertTrue($typeRows[$this->finishingType->id]['allow_multiple']);
        $this->assertTrue($typeRows[$this->finishingType->id]['is_required']);
        $this->assertFalse($typeRows[$this->displayType->id]['is_required']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Required Types Product Omitted',
            ]))
            ->assertOk()
            ->assertJsonPath('product.required_attribute_type_ids', [$this->finishingType->id]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Required Types Product Cleared',
                'required_attribute_type_ids' => [],
            ]))
            ->assertOk()
            ->assertJsonPath('product.required_attribute_type_ids', []);

        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $created['id'],
            'attribute_type_id' => $this->finishingType->id,
            'is_required' => false,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Required Types Product Display',
                'required_attribute_type_ids' => [$this->displayType->id],
            ]))
            ->assertOk()
            ->assertJsonPath('product.required_attribute_type_ids', [$this->displayType->id]);

        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $created['id'],
            'attribute_type_id' => $this->displayType->id,
            'is_required' => true,
        ]);
        $this->assertDatabaseHas('attribute_type_product', [
            'product_id' => $created['id'],
            'attribute_type_id' => $this->finishingType->id,
            'is_required' => false,
        ]);

        $invalidCreate = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Required Types Invalid',
                'attribute_type_ids' => [$this->finishingType->id],
                'required_attribute_type_ids' => [$this->displayType->id],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('required_attribute_type_ids');

        $this->assertContains(
            'Tipe atribut wajib harus termasuk tipe atribut produk.',
            $invalidCreate->json('errors.required_attribute_type_ids'),
        );

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Required Types Invalid Update',
                'attribute_type_ids' => [$this->finishingType->id],
                'required_attribute_type_ids' => [$this->displayType->id],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('required_attribute_type_ids');
    }

    public function test_bom_items_create_update_clear_omit_preserve_and_validate(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'BOM Product',
                'bom_items' => [
                    [
                        'material_id' => $this->m2Material->id,
                        'usage_per_unit' => '1.5',
                        'usage_basis' => 'per_unit',
                        'include_price' => true,
                    ],
                    [
                        'material_id' => $this->pcsMaterial->id,
                        'usage_per_unit' => '0.25',
                        'usage_basis' => 'per_page',
                    ],
                ],
            ]))
            ->assertCreated()
            ->json('product');

        $bomByMaterial = collect($created['bom_items'])->keyBy('material_id');
        $this->assertCount(2, $bomByMaterial);
        $this->assertSame('1.5000', $bomByMaterial[$this->m2Material->id]['usage_per_unit']);
        $this->assertSame('per_unit', $bomByMaterial[$this->m2Material->id]['usage_basis']);
        $this->assertTrue($bomByMaterial[$this->m2Material->id]['include_price']);
        $this->assertSame('0.2500', $bomByMaterial[$this->pcsMaterial->id]['usage_per_unit']);
        $this->assertSame('per_page', $bomByMaterial[$this->pcsMaterial->id]['usage_basis']);
        $this->assertFalse($bomByMaterial[$this->pcsMaterial->id]['include_price']);

        $this->assertDatabaseHas('product_bom_items', [
            'product_id' => $created['id'],
            'material_id' => $this->m2Material->id,
            'usage_basis' => 'per_unit',
            'include_price' => true,
        ]);

        $deletedMaterial = Material::create([
            'name' => 'Deleted BOM Material',
            'product_category_id' => $this->category->id,
            'unit' => 'pcs',
            'cost' => 100,
            'price' => 200,
        ]);
        $deletedMaterial->delete();

        $invalidCases = [
            [
                'bom_items' => [
                    ['material_id' => $this->m2Material->id, 'usage_per_unit' => '1'],
                    ['material_id' => $this->m2Material->id, 'usage_per_unit' => '2'],
                ],
                'field' => 'bom_items.1.material_id',
            ],
            [
                'bom_items' => [['material_id' => $deletedMaterial->id, 'usage_per_unit' => '1']],
                'field' => 'bom_items.0.material_id',
            ],
            [
                'bom_items' => [['material_id' => $this->m2Material->id, 'usage_per_unit' => '0']],
                'field' => 'bom_items.0.usage_per_unit',
            ],
            [
                'bom_items' => [['material_id' => $this->m2Material->id, 'usage_per_unit' => '-1']],
                'field' => 'bom_items.0.usage_per_unit',
            ],
            [
                'bom_items' => [['material_id' => $this->m2Material->id]],
                'field' => 'bom_items.0.usage_per_unit',
            ],
            [
                'bom_items' => [[
                    'material_id' => $this->m2Material->id,
                    'usage_per_unit' => '1',
                    'usage_basis' => 'per_ml',
                ]],
                'field' => 'bom_items.0.usage_basis',
            ],
            [
                'bom_items' => [[
                    'material_id' => $this->m2Material->id,
                    'usage_per_unit' => '1',
                    'include_price' => 'not-a-bool',
                ]],
                'field' => 'bom_items.0.include_price',
            ],
        ];

        foreach ($invalidCases as $case) {
            $this->actingAs($this->owner)
                ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                    'name' => 'BOM Invalid '.Str::random(6),
                    'bom_items' => $case['bom_items'],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors($case['field']);

            $this->actingAs($this->owner)
                ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                    'name' => 'BOM Product',
                    'bom_items' => $case['bom_items'],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors($case['field']);
        }

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'BOM Product Updated',
                'bom_items' => [[
                    'material_id' => $this->m2Material->id,
                    'usage_per_unit' => '2.75',
                    'usage_basis' => 'flat',
                    'include_price' => false,
                ]],
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'product.bom_items')
            ->assertJsonPath('product.bom_items.0.material_id', $this->m2Material->id)
            ->assertJsonPath('product.bom_items.0.usage_per_unit', '2.7500')
            ->assertJsonPath('product.bom_items.0.usage_basis', 'flat')
            ->assertJsonPath('product.bom_items.0.include_price', false);

        $this->assertDatabaseMissing('product_bom_items', [
            'product_id' => $created['id'],
            'material_id' => $this->pcsMaterial->id,
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'BOM Product Omitted',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'product.bom_items')
            ->assertJsonPath('product.bom_items.0.material_id', $this->m2Material->id);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'BOM Product Cleared',
                'bom_items' => [],
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'product.bom_items');

        $this->assertDatabaseCount('product_bom_items', 0);
    }

    public function test_variants_create_update_deactivate_delete_and_protect_ordered_variants(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Variant Product',
                'variants' => [
                    [
                        'name' => 'Biru',
                        'sku' => 'VAR-B',
                        'price_delta' => '-1000',
                        'cost_delta' => '-500',
                        'material_id' => null,
                        'sort_order' => 1,
                        'is_active' => true,
                    ],
                    [
                        'name' => 'Merah',
                        'sku' => 'VAR-M',
                        'price_delta' => '5000',
                        'cost_delta' => '2000',
                        'material_id' => $this->pcsMaterial->id,
                        'sort_order' => 2,
                        'is_active' => false,
                    ],
                ],
            ]))
            ->assertCreated()
            ->json('product');

        $this->assertCount(2, $created['variants']);
        $biru = $created['variants'][0];
        $merah = $created['variants'][1];
        $this->assertSame('Biru', $biru['name']);
        $this->assertSame('VAR-B', $biru['sku']);
        $this->assertSame('-1000.00', $biru['price_delta']);
        $this->assertSame('-500.00', $biru['cost_delta']);
        $this->assertNull($biru['material_id']);
        $this->assertSame(1, $biru['sort_order']);
        $this->assertTrue($biru['is_active']);
        $this->assertSame('Merah', $merah['name']);
        $this->assertSame($this->pcsMaterial->id, $merah['material_id']);
        $this->assertFalse($merah['is_active']);

        $deletedMaterial = Material::create([
            'name' => 'Deleted Variant Material',
            'product_category_id' => $this->category->id,
            'unit' => 'pcs',
            'cost' => 100,
            'price' => 200,
        ]);
        $deletedMaterial->delete();

        $otherProduct = Product::forceCreate([
            'branch_id' => $this->branchOne->id,
            'name' => 'Variant Other Product',
            'selling_unit' => 'pcs',
            'product_category_id' => $this->category->id,
        ]);
        $foreignVariant = ProductVariant::create([
            'product_id' => $otherProduct->id,
            'name' => 'Foreign Variant',
        ]);

        $invalidVariantCases = [
            ['variants' => [['name' => '']], 'field' => 'variants.0.name'],
            ['variants' => [['name' => str_repeat('a', 121)]], 'field' => 'variants.0.name'],
            ['variants' => [['name' => 'Dup'], ['name' => 'Dup']], 'field' => 'variants.1.name'],
            ['variants' => [['name' => 'Sku Too Long', 'sku' => str_repeat('s', 65)]], 'field' => 'variants.0.sku'],
            ['variants' => [['name' => 'Delta Low', 'price_delta' => '-10000000000']], 'field' => 'variants.0.price_delta'],
            ['variants' => [['name' => 'Delta High', 'price_delta' => '10000000000']], 'field' => 'variants.0.price_delta'],
            ['variants' => [['name' => 'Cost Delta', 'cost_delta' => '10000000000']], 'field' => 'variants.0.cost_delta'],
            ['variants' => [['name' => 'Deleted Mat', 'material_id' => $deletedMaterial->id]], 'field' => 'variants.0.material_id'],
            ['variants' => [['name' => 'Bad Sort', 'sort_order' => 'abc']], 'field' => 'variants.0.sort_order'],
            ['variants' => [['name' => 'Bad Active', 'is_active' => 'not-a-bool']], 'field' => 'variants.0.is_active'],
        ];

        foreach ($invalidVariantCases as $case) {
            $this->actingAs($this->owner)
                ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                    'name' => 'Variant Product',
                    'variants' => $case['variants'],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors($case['field']);
        }

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Variant Product',
                'variants' => [['id' => $foreignVariant->id, 'name' => 'Hijack']],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('variants.0.id');

        $customer = Customer::create(['name' => 'Variant Order Customer']);
        $invoice = Invoice::create([
            'invoice_number' => 'INV-VAR-'.Str::upper(Str::random(8)),
            'branch_id' => $this->branchOne->id,
            'created_date' => now(),
            'customer_id' => $customer->id,
        ]);
        Order::create([
            'invoice_id' => $invoice->id,
            'product_id' => $created['id'],
            'ordered_at' => now(),
            'variant_id' => $biru['id'],
            'variant_name' => $biru['name'],
        ]);

        $updated = $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Variant Product Updated',
                'variants' => [
                    [
                        'id' => $biru['id'],
                        'name' => 'Biru Updated',
                        'sku' => 'VAR-B2',
                        'price_delta' => '1500',
                        'cost_delta' => '700',
                        'material_id' => $this->pcsMaterial->id,
                        'sort_order' => 3,
                        'is_active' => false,
                    ],
                    [
                        'name' => 'Hijau',
                        'price_delta' => '0',
                    ],
                ],
            ]))
            ->assertOk()
            ->json('product');

        $updatedVariants = collect($updated['variants'])->keyBy('name');
        $this->assertArrayHasKey('Biru Updated', $updatedVariants);
        $this->assertSame($biru['id'], $updatedVariants['Biru Updated']['id']);
        $this->assertSame('1500.00', $updatedVariants['Biru Updated']['price_delta']);
        $this->assertSame('700.00', $updatedVariants['Biru Updated']['cost_delta']);
        $this->assertFalse($updatedVariants['Biru Updated']['is_active']);
        $this->assertArrayHasKey('Hijau', $updatedVariants);
        $this->assertArrayNotHasKey('Merah', $updatedVariants);
        $this->assertDatabaseMissing('product_variants', ['id' => $merah['id']]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Variant Product Omitted',
            ]))
            ->assertOk()
            ->assertJsonCount(2, 'product.variants');

        $blocked = $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Variant Product Blocked',
                'variants' => [],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('variants');

        $this->assertContains(
            'Varian yang sudah digunakan pada pesanan tidak dapat dihapus. Nonaktifkan saja.',
            $blocked->json('errors.variants'),
        );
        $this->assertDatabaseHas('product_variants', ['id' => $biru['id']]);

        $hijau = ProductVariant::query()
            ->where('product_id', $created['id'])
            ->where('name', 'Hijau')
            ->firstOrFail();

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Variant Product Blocked Omit',
                'variants' => [[
                    'id' => $hijau->id,
                    'name' => 'Hijau Kept',
                ]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('variants');

        $this->assertDatabaseHas('product_variants', [
            'id' => $biru['id'],
            'name' => 'Biru Updated',
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('product_variants', [
            'id' => $hijau->id,
            'name' => 'Hijau',
        ]);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created['id']}", array_merge($this->basePayload(), [
                'name' => 'Variant Product Delete Unreferenced',
                'variants' => [[
                    'id' => $biru['id'],
                    'name' => 'Biru Updated',
                    'is_active' => false,
                ]],
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'product.variants');

        $this->assertDatabaseMissing('product_variants', ['id' => $hijau->id]);
    }

    public function test_tiers_via_product_write_normalize_preserve_and_validate(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Tier Product',
                'tiers' => [
                    [
                        'min_qty' => 10,
                        'tier_basis' => 'quantity',
                        'pricing_mode' => 'percent_discount',
                        'discount_percent' => '5.5',
                    ],
                    [
                        'min_qty' => 50,
                        'tier_basis' => 'quantity',
                        'pricing_mode' => 'fixed_unit_price',
                        'unit_price' => '4000',
                        'discount_percent' => '99',
                    ],
                ],
            ]))
            ->assertCreated()
            ->json('product');

        $tiers = collect($created['tiers'])->keyBy('min_qty');
        $this->assertSame('5.50', $tiers[10]['discount_percent']);
        $this->assertNull($tiers[10]['unit_price']);
        $this->assertSame('quantity', $tiers[10]['tier_basis']);
        $this->assertSame('percent_discount', $tiers[10]['pricing_mode']);
        $this->assertSame('0.00', $tiers[50]['discount_percent']);
        $this->assertSame('4000.00', $tiers[50]['unit_price']);
        $this->assertSame('fixed_unit_price', $tiers[50]['pricing_mode']);

        $this->assertDatabaseHas('product_quantity_discounts', [
            'product_id' => $created['id'],
            'min_qty' => 50,
            'discount_percent' => 0,
            'tier_basis' => 'quantity',
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '4000.00',
        ]);

        $invalidCases = [
            [
                'tiers' => [['min_qty' => 10, 'pricing_mode' => 'fixed_unit_price']],
                'field' => 'tiers.0.unit_price',
            ],
            [
                'tiers' => [['min_qty' => 10, 'pricing_mode' => 'percent_discount']],
                'field' => 'tiers.0.discount_percent',
            ],
            [
                'tiers' => [['min_qty' => 10, 'pricing_mode' => 'percent_discount', 'discount_percent' => '101']],
                'field' => 'tiers.0.discount_percent',
            ],
            [
                'tiers' => [['min_qty' => 10, 'pricing_mode' => 'fixed_unit_price', 'unit_price' => '-1']],
                'field' => 'tiers.0.unit_price',
            ],
            [
                'tiers' => [[
                    'min_qty' => 10,
                    'tier_basis' => 'quantity',
                    'pricing_mode' => 'percent_discount',
                    'discount_percent' => '5',
                ], [
                    'min_qty' => 20,
                    'tier_basis' => 'charge_units',
                    'pricing_mode' => 'percent_discount',
                    'discount_percent' => '6',
                ]],
                'field' => 'tiers',
            ],
            [
                'tiers' => [['min_qty' => 10, 'tier_basis' => 'invalid']],
                'field' => 'tiers.0.tier_basis',
            ],
            [
                'tiers' => [['min_qty' => 10, 'pricing_mode' => 'invalid']],
                'field' => 'tiers.0.pricing_mode',
            ],
        ];

        foreach ($invalidCases as $case) {
            $response = $this->actingAs($this->owner)
                ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                    'name' => 'Tier Invalid '.Str::random(6),
                    'tiers' => $case['tiers'],
                ]))
                ->assertStatus(422)
                ->assertJsonValidationErrors($case['field']);

            if ($case['field'] === 'tiers') {
                $this->assertContains(
                    'Basis tier pada satu produk harus sama.',
                    $response->json('errors.tiers'),
                );
            }
        }

        $percentProduct = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Percent Preserve Product',
                'tiers' => [[
                    'min_qty' => 10,
                    'tier_basis' => 'charge_units',
                    'pricing_mode' => 'percent_discount',
                    'discount_percent' => '5',
                ]],
            ]))
            ->assertCreated()
            ->json('product');

        $existingTier = $percentProduct['tiers'][0];

        $updated = $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$percentProduct['id']}", array_merge($this->basePayload(), [
                'name' => 'Percent Preserve Product Updated',
                'tiers' => [
                    [
                        'id' => $existingTier['id'],
                        'min_qty' => 10,
                        'discount_percent' => '7.5',
                    ],
                    [
                        'min_qty' => 20,
                        'discount_percent' => '8',
                    ],
                ],
            ]))
            ->assertOk()
            ->json('product');

        $updatedTiers = collect($updated['tiers'])->keyBy('min_qty');
        $this->assertSame($existingTier['id'], $updatedTiers[10]['id']);
        $this->assertSame('charge_units', $updatedTiers[10]['tier_basis']);
        $this->assertSame('percent_discount', $updatedTiers[10]['pricing_mode']);
        $this->assertNull($updatedTiers[10]['unit_price']);
        $this->assertSame('7.50', $updatedTiers[10]['discount_percent']);
        $this->assertSame('charge_units', $updatedTiers[20]['tier_basis']);
        $this->assertSame('percent_discount', $updatedTiers[20]['pricing_mode']);
        $this->assertSame('8.00', $updatedTiers[20]['discount_percent']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$percentProduct['id']}", array_merge($this->basePayload(), [
                'name' => 'Percent Preserve Product Mixed',
                'tiers' => [
                    [
                        'min_qty' => 30,
                        'tier_basis' => 'quantity',
                        'pricing_mode' => 'percent_discount',
                        'discount_percent' => '9',
                    ],
                    [
                        'min_qty' => 40,
                        'tier_basis' => 'charge_units',
                        'pricing_mode' => 'percent_discount',
                        'discount_percent' => '10',
                    ],
                ],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('tiers');

        $fixedProduct = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Fixed Preserve Product',
                'tiers' => [[
                    'min_qty' => 10,
                    'tier_basis' => 'quantity',
                    'pricing_mode' => 'fixed_unit_price',
                    'unit_price' => '5000',
                ]],
            ]))
            ->assertCreated()
            ->json('product');

        $fixedTier = $fixedProduct['tiers'][0];

        $fixedUpdated = $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$fixedProduct['id']}", array_merge($this->basePayload(), [
                'name' => 'Fixed Preserve Product Updated',
                'tiers' => [[
                    'id' => $fixedTier['id'],
                    'min_qty' => 10,
                    'discount_percent' => '12',
                ]],
            ]))
            ->assertOk()
            ->json('product.tiers.0');

        $this->assertSame('fixed_unit_price', $fixedUpdated['pricing_mode']);
        $this->assertSame('5000.00', $fixedUpdated['unit_price']);
        $this->assertSame('0.00', $fixedUpdated['discount_percent']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$fixedProduct['id']}", array_merge($this->basePayload(), [
                'name' => 'Fixed Preserve Product New Fixed Invalid',
                'tiers' => [[
                    'min_qty' => 10,
                    'tier_basis' => 'quantity',
                    'pricing_mode' => 'fixed_unit_price',
                ]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('tiers.0.unit_price');

        $this->assertSame(
            ['charge_units'],
            ProductQuantityDiscount::query()
                ->where('product_id', $percentProduct['id'])
                ->pluck('tier_basis')
                ->unique()
                ->values()
                ->all(),
        );
        $this->assertSame(
            [10, 20],
            ProductQuantityDiscount::query()
                ->where('product_id', $percentProduct['id'])
                ->orderBy('min_qty')
                ->pluck('min_qty')
                ->all(),
        );
        $this->assertDatabaseHas('product_quantity_discounts', [
            'id' => $fixedTier['id'],
            'product_id' => $fixedProduct['id'],
            'pricing_mode' => 'fixed_unit_price',
            'unit_price' => '5000.00',
        ]);
    }

    public function test_product_resource_role_matrix(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Role Matrix Product',
                'sku' => 'ROLE-SKU',
                'price' => '150000',
                'cost' => '60000',
                'estimated_lead_hours' => 24,
                'fixed_roll_width' => '0.6000',
                'min_charge_unit' => '0.5000',
                'min_charge_mode' => 'per_piece',
                'min_charge_amount' => '25000',
                'setup_fee' => '10000',
                'setup_cost' => '4000',
                'supports_double_sided' => true,
                'double_sided_price_multiplier' => '1.5',
                'supports_pages' => true,
                'default_pages' => 40,
                'pages_per_sheet' => 2,
                'material_ids' => [$this->m2Material->id],
                'attribute_type_ids' => [$this->finishingType->id, $this->displayType->id],
                'required_attribute_type_ids' => [$this->finishingType->id],
                'bom_items' => [[
                    'material_id' => $this->m2Material->id,
                    'usage_per_unit' => '1.5',
                    'usage_basis' => 'per_unit',
                    'include_price' => true,
                ]],
                'variants' => [
                    [
                        'name' => 'Aktif',
                        'sku' => 'A',
                        'price_delta' => '5000',
                        'cost_delta' => '2000',
                        'material_id' => $this->pcsMaterial->id,
                        'sort_order' => 1,
                        'is_active' => true,
                    ],
                    [
                        'name' => 'Nonaktif',
                        'sku' => 'B',
                        'price_delta' => '1000',
                        'cost_delta' => '500',
                        'sort_order' => 2,
                        'is_active' => false,
                    ],
                ],
                'tiers' => [[
                    'min_qty' => 10,
                    'tier_basis' => 'quantity',
                    'pricing_mode' => 'fixed_unit_price',
                    'unit_price' => '4500',
                ]],
            ]))
            ->assertCreated()
            ->json('product.id');

        $ownerRow = $this->findProductRow($this->actingAs($this->owner)->getJson('/api/v1/products')->assertOk(), $created);
        $managerRow = $this->findProductRow($this->actingAs($this->manager)->getJson('/api/v1/products')->assertOk(), $created);
        $designerRow = $this->findProductRow($this->actingAs($this->designer)->getJson('/api/v1/products')->assertOk(), $created);
        $cashierRow = $this->findProductRow($this->actingAs($this->cashier)->getJson('/api/v1/products')->assertOk(), $created);
        $productionRow = $this->findProductRow($this->actingAs($this->production)->getJson('/api/v1/products')->assertOk(), $created);

        foreach ([$ownerRow, $managerRow, $designerRow, $cashierRow, $productionRow] as $row) {
            $this->assertSame('ROLE-SKU', $row['sku']);
            $this->assertSame(24, $row['estimated_lead_hours']);
            $this->assertSame('0.6000', $row['fixed_roll_width']);
            $this->assertSame('0.5000', $row['min_charge_unit']);
            $this->assertSame('per_piece', $row['min_charge_mode']);
            $this->assertTrue($row['supports_double_sided']);
            $this->assertSame('1.5000', $row['double_sided_price_multiplier']);
            $this->assertTrue($row['supports_pages']);
            $this->assertSame(40, $row['default_pages']);
            $this->assertSame(2, $row['pages_per_sheet']);
            $this->assertCount(2, $row['attribute_types']);
            foreach ($row['attribute_types'] as $typeRow) {
                $this->assertArrayHasKey('id', $typeRow);
                $this->assertArrayHasKey('name', $typeRow);
                $this->assertArrayHasKey('slug', $typeRow);
                $this->assertArrayHasKey('allow_multiple', $typeRow);
                $this->assertArrayHasKey('is_required', $typeRow);
            }
        }

        foreach ([$ownerRow, $managerRow] as $row) {
            $this->assertSame('150000.00', $row['price']);
            $this->assertSame('60000.00', $row['cost']);
            $this->assertSame('4000.00', $row['setup_cost']);
            $this->assertSame('25000.00', $row['min_charge_amount']);
            $this->assertSame('10000.00', $row['setup_fee']);
            $this->assertSame([$this->finishingType->id], $row['required_attribute_type_ids']);
            $this->assertCount(1, $row['tiers']);
            $this->assertSame('fixed_unit_price', $row['tiers'][0]['pricing_mode']);
            $this->assertSame('4500.00', $row['tiers'][0]['unit_price']);
        }

        $this->assertSame('150000.00', $designerRow['price']);
        $this->assertSame('25000.00', $designerRow['min_charge_amount']);
        $this->assertSame('10000.00', $designerRow['setup_fee']);
        $this->assertCount(1, $designerRow['tiers']);
        $this->assertArrayNotHasKey('cost', $designerRow);
        $this->assertArrayNotHasKey('setup_cost', $designerRow);
        $this->assertArrayNotHasKey('bom_items', $designerRow);
        $this->assertArrayNotHasKey('required_attribute_type_ids', $designerRow);

        $this->assertSame('150000.00', $cashierRow['price']);
        foreach ([
            'cost',
            'setup_cost',
            'min_charge_amount',
            'setup_fee',
            'tiers',
            'bom_items',
            'variants',
            'required_attribute_type_ids',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $cashierRow);
        }

        foreach ([
            'price',
            'cost',
            'setup_cost',
            'min_charge_amount',
            'setup_fee',
            'tiers',
            'bom_items',
            'variants',
            'required_attribute_type_ids',
        ] as $key) {
            $this->assertArrayNotHasKey($key, $productionRow);
        }
        $this->assertNoMoneyKeys($productionRow, [
            'price',
            'cost',
            'setup_cost',
            'min_charge_amount',
            'setup_fee',
            'tiers',
            'bom_items',
            'variants',
            'price_delta',
            'cost_delta',
        ]);

        $product = Product::query()->with([
            'branch',
            'category',
            'materials',
            'attributeTypes',
            'compatibleAttributes.typeInfo',
            'quantityDiscounts',
            'bomItems',
            'variants',
        ])->findOrFail($created);

        $ownerResource = $this->resourceFor($product, $this->owner);
        $managerResource = $this->resourceFor($product, $this->manager);
        $designerResource = $this->resourceFor($product, $this->designer);
        $cashierResource = $this->resourceFor($product, $this->cashier);
        $productionResource = $this->resourceFor($product, $this->production);

        foreach ([$ownerResource, $managerResource] as $resource) {
            $this->assertCount(1, $resource['bom_items']);
            $this->assertSame([
                'id',
                'material_id',
                'usage_per_unit',
                'usage_basis',
                'include_price',
            ], array_keys($resource['bom_items'][0]));
            $this->assertSame('1.5000', $resource['bom_items'][0]['usage_per_unit']);
            $this->assertSame('per_unit', $resource['bom_items'][0]['usage_basis']);
            $this->assertTrue($resource['bom_items'][0]['include_price']);
            $this->assertCount(2, $resource['variants']);
            foreach ($resource['variants'] as $variant) {
                foreach ([
                    'id',
                    'name',
                    'sku',
                    'price_delta',
                    'cost_delta',
                    'material_id',
                    'sort_order',
                    'is_active',
                ] as $key) {
                    $this->assertArrayHasKey($key, $variant);
                }
            }
            $this->assertSame([$this->finishingType->id], $resource['required_attribute_type_ids']);
            $this->assertArrayHasKey('id', $resource['tiers'][0]);
            $this->assertArrayHasKey('min_qty', $resource['tiers'][0]);
            $this->assertArrayHasKey('discount_percent', $resource['tiers'][0]);
            $this->assertArrayHasKey('tier_basis', $resource['tiers'][0]);
            $this->assertArrayHasKey('pricing_mode', $resource['tiers'][0]);
            $this->assertArrayHasKey('unit_price', $resource['tiers'][0]);
        }

        $this->assertCount(1, $designerResource['variants']);
        $this->assertSame('Aktif', $designerResource['variants'][0]['name']);
        $this->assertSame(['id', 'name', 'sku', 'price_delta'], array_keys($designerResource['variants'][0]));
        $this->assertSame('5000.00', $designerResource['variants'][0]['price_delta']);
        $this->assertArrayNotHasKey('cost_delta', $designerResource['variants'][0]);
        $this->assertArrayNotHasKey('cost', $designerResource);
        $this->assertArrayNotHasKey('setup_cost', $designerResource);
        $this->assertArrayNotHasKey('bom_items', $designerResource);
        $this->assertArrayNotHasKey('required_attribute_type_ids', $designerResource);
        $this->assertSame('25000.00', $designerResource['min_charge_amount']);
        $this->assertSame('10000.00', $designerResource['setup_fee']);

        $this->assertArrayNotHasKey('variants', $cashierResource);
        $this->assertArrayNotHasKey('bom_items', $cashierResource);
        $this->assertArrayNotHasKey('tiers', $cashierResource);
        $this->assertArrayNotHasKey('variants', $productionResource);
        $this->assertArrayNotHasKey('bom_items', $productionResource);
        $this->assertArrayNotHasKey('price', $productionResource);
        $this->assertNoMoneyKeys($productionResource, [
            'price',
            'cost',
            'setup_cost',
            'min_charge_amount',
            'setup_fee',
            'tiers',
            'bom_items',
            'variants',
            'price_delta',
            'cost_delta',
        ]);
    }

    public function test_audit_snapshot_includes_new_product_data(): void
    {
        $created = $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Audit V2 Product',
                'sku' => 'AUD-1',
                'setup_fee' => '10000',
                'attribute_type_ids' => [$this->finishingType->id],
                'required_attribute_type_ids' => [$this->finishingType->id],
                'bom_items' => [[
                    'material_id' => $this->m2Material->id,
                    'usage_per_unit' => '1.5',
                    'usage_basis' => 'per_unit',
                    'include_price' => true,
                ]],
                'variants' => [[
                    'name' => 'Audit Variant',
                    'price_delta' => '5000',
                    'cost_delta' => '2000',
                ]],
                'tiers' => [[
                    'min_qty' => 10,
                    'tier_basis' => 'quantity',
                    'pricing_mode' => 'fixed_unit_price',
                    'unit_price' => '4500',
                ]],
            ]))
            ->assertCreated()
            ->json('product.id');

        $createLog = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Product::class)
            ->where('model_id', $created)
            ->firstOrFail();

        $payload = $createLog->payload;
        $this->assertSame('AUD-1', $payload['sku']);
        $this->assertSame('10000.00', $payload['setup_fee']);
        $this->assertSame([$this->finishingType->id], $payload['required_attribute_type_ids']);
        $this->assertCount(1, $payload['bom_items']);
        $this->assertSame('1.5000', $payload['bom_items'][0]['usage_per_unit']);
        $this->assertSame('per_unit', $payload['bom_items'][0]['usage_basis']);
        $this->assertTrue($payload['bom_items'][0]['include_price']);
        $this->assertCount(1, $payload['variants']);
        $this->assertSame('Audit Variant', $payload['variants'][0]['name']);
        $this->assertSame('5000.00', $payload['variants'][0]['price_delta']);
        $this->assertSame('2000.00', $payload['variants'][0]['cost_delta']);
        $this->assertSame('quantity', $payload['tiers'][0]['tier_basis']);
        $this->assertSame('fixed_unit_price', $payload['tiers'][0]['pricing_mode']);
        $this->assertSame('4500.00', $payload['tiers'][0]['unit_price']);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$created}", array_merge($this->basePayload(), [
                'name' => 'Audit V2 Product Updated',
                'sku' => 'AUD-1',
                'setup_fee' => '12000',
                'attribute_type_ids' => [$this->finishingType->id],
                'required_attribute_type_ids' => [],
                'bom_items' => [[
                    'material_id' => $this->m2Material->id,
                    'usage_per_unit' => '2',
                    'usage_basis' => 'per_sheet',
                ]],
                'variants' => [[
                    'name' => 'Audit Variant Updated',
                    'price_delta' => '6000',
                ]],
                'tiers' => [[
                    'min_qty' => 10,
                    'tier_basis' => 'quantity',
                    'pricing_mode' => 'percent_discount',
                    'discount_percent' => '10',
                ]],
            ]))
            ->assertOk();

        $updateLog = ActivityLog::query()
            ->where('action', 'UPDATE')
            ->where('model_type', Product::class)
            ->where('model_id', $created)
            ->firstOrFail();

        foreach (['before', 'after'] as $side) {
            foreach ([
                'required_attribute_type_ids',
                'bom_items',
                'variants',
                'tiers',
            ] as $key) {
                $this->assertArrayHasKey($key, $updateLog->payload[$side]);
            }
        }

        $this->assertSame('AUD-1', $updateLog->payload['after']['sku']);
        $this->assertSame('12000.00', $updateLog->payload['after']['setup_fee']);
        $this->assertSame([], $updateLog->payload['after']['required_attribute_type_ids']);
        $this->assertSame('2.0000', $updateLog->payload['after']['bom_items'][0]['usage_per_unit']);
        $this->assertSame('per_sheet', $updateLog->payload['after']['bom_items'][0]['usage_basis']);
        $this->assertSame('Audit Variant Updated', $updateLog->payload['after']['variants'][0]['name']);
        $this->assertSame('10.00', $updateLog->payload['after']['tiers'][0]['discount_percent']);
        $this->assertSame('percent_discount', $updateLog->payload['after']['tiers'][0]['pricing_mode']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function basePayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Product '.Str::random(8),
            'branch_id' => $this->branchOne->id,
            'product_category_id' => $this->category->id,
            'selling_unit' => 'pcs',
        ], $overrides);
    }

    private function assertFieldValidationError(string $field, mixed $value): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/v1/products', array_merge($this->basePayload(), [
                'name' => 'Validation '.Str::random(8),
                $field => $value,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);

        $this->actingAs($this->owner)
            ->putJson("/api/v1/products/{$this->product->id}", [
                'name' => 'Validation Update',
                'product_category_id' => $this->category->id,
                'selling_unit' => 'pcs',
                $field => $value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors($field);
    }

    /**
     * @return array<string, mixed>
     */
    private function findProductRow(TestResponse $response, string $id): array
    {
        $row = collect($response->json('data'))->firstWhere('id', $id);
        $this->assertNotNull($row, "Product {$id} was not present in the response.");

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceFor(Product $product, User $user): array
    {
        $request = Request::create('/api/v1/products', 'GET');
        $request->setUserResolver(static fn (): User => $user);

        return (new ProductResource($product))->toArray($request);
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $forbiddenKeys
     */
    private function assertNoMoneyKeys(array $data, array $forbiddenKeys): void
    {
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, $forbiddenKeys, "Unexpected money key [{$key}] in response.");
            }

            if (is_array($value)) {
                $this->assertNoMoneyKeys($value, $forbiddenKeys);
            }
        }
    }
}
