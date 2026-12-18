<?php

declare(strict_types=1);

namespace Database\Seeders\Builders;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductBomItem;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\Catalog\Support\ProductComposition;
use App\Modules\Catalog\Support\ProductTierRules;
use App\Services\AuditLogger;
use App\Support\AttributeTypeBackfill;
use App\Support\BranchReceiptSettings;
use App\Support\Decimal;
use Database\Seeders\PrintShopCatalog;
use Database\Seeders\SeedSimulation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Seeds branches and the full realistic percetakan catalog from
 * PrintShopCatalog, identically in every seeded branch.
 *
 * Idempotent by natural keys: soft-deletable masters (products, materials,
 * customers) are looked up withTrashed() and never resurrected. The shared
 * LedgerRecorder passed to seedCatalog() is the only writer of initial
 * stock rows and branch stock levels created here.
 */
final class CatalogBuilder
{
    private const LOW_STOCK_MATERIAL = 'Kertas Concorde 220g A3';

    public function __construct(
        private readonly ?AuditRecorder $auditRecorder = null,
        private readonly ?AuditLogger $auditLogger = null,
    ) {}

    /**
     * @param  list<string>  $branchCodes
     * @return array<string, Branch> keyed by branch code
     */
    public function seedBranches(array $branchCodes): array
    {
        $catalog = PrintShopCatalog::branches();
        $branches = [];

        foreach ($branchCodes as $code) {
            if (! isset($catalog[$code])) {
                throw new InvalidArgumentException("Unknown branch code: {$code}");
            }

            $definition = $catalog[$code];
            $existing = Branch::withTrashed()->where('code', $code)->first();
            $existingSettings = $existing !== null && is_array($existing->settings)
                ? $existing->settings
                : [];

            // The catalog stores receipt terms as a single line; the merge
            // helper expects the list shape the settings column persists.
            $settings = BranchReceiptSettings::merge($existingSettings, [
                'receipt_paper_width' => $definition['receipt_paper_width'],
                'receipt_header_note' => $definition['receipt_header_note'],
                'receipt_payment_info' => $definition['receipt_payment_info'],
                'receipt_terms' => [(string) $definition['receipt_terms']],
                'receipt_footer' => $definition['receipt_footer'],
            ]);

            $values = [
                'name' => $definition['name'],
                'address' => $definition['address'],
                'phone' => $definition['phone'],
                'is_active' => $definition['is_active'],
                'reseller_discount_percent' => $definition['reseller_discount_percent'],
                'min_dp_percent' => $definition['min_dp_percent'],
                'priority_high_fee_type' => $definition['priority_high_fee_type'],
                'priority_high_fee_value' => $definition['priority_high_fee_value'],
                'priority_urgent_fee_type' => $definition['priority_urgent_fee_type'],
                'priority_urgent_fee_value' => $definition['priority_urgent_fee_value'],
                'settings' => $settings,
            ];

            if ($existing === null) {
                $branch = Branch::create(['code' => $code, ...$values]);
            } else {
                $existing->fill($values);

                if ($existing->trashed()) {
                    $existing->forceFill(['deleted_at' => null]);
                }

                $existing->save();
                $branch = $existing;
            }

            $branches[$code] = $branch;
        }

        return $branches;
    }

    /**
     * @param  list<string>  $branchCodes
     * @return array{branches: array<string, Branch>, categories: array<string, ProductCategory>, materials: array<string, Material>, products: array<string, array<string, Product>>, attributes: array<string, array<string, Attribute>>, suppliers: array<string, Supplier>, customers: list<Customer>}
     */
    public function seedCatalog(array $branchCodes, Carbon $initialStockAt, LedgerRecorder $ledger, ?SeedSimulation $simulation = null): array
    {
        $branches = $this->seedBranches($branchCodes);
        $categories = $this->seedCategories();
        $materials = $this->seedMaterials($categories);
        $this->seedAttributeTypes();
        $attributes = $this->seedAttributes($branches, $materials, $initialStockAt, $simulation);
        $this->seedInitialStocks($branches, $materials, $ledger, $initialStockAt, $simulation);

        $softMaterialDefinition = PrintShopCatalog::softDeletedMaterial();
        $this->softDeleteWithAudit(
            $materials[$softMaterialDefinition['name']],
            'Bahan dihapus: '.$softMaterialDefinition['name'],
            $initialStockAt->copy()->setHour(9),
            null,
            null
        );

        $suppliers = $this->seedSuppliers();
        $customers = $this->seedCustomers($initialStockAt);
        $products = $this->seedProducts($branches, $categories, $materials, $attributes, $initialStockAt, $simulation);

        return [
            'branches' => $branches,
            'categories' => $categories,
            'materials' => $materials,
            'products' => $products,
            'attributes' => $attributes,
            'suppliers' => $suppliers,
            'customers' => $customers,
        ];
    }

    /**
     * @return array<string, ProductCategory> keyed by category name
     */
    private function seedCategories(): array
    {
        $categories = [];

        foreach (PrintShopCatalog::categories() as $definition) {
            $values = [
                'calculation_archetype' => $definition['calculation_archetype'],
                'description' => $definition['description'],
                'is_active' => true,
            ];
            $category = ProductCategory::firstOrCreate(
                ['name' => $definition['name']],
                $values
            );

            if (! $category->wasRecentlyCreated) {
                $category->update($values);
            }

            $categories[$definition['name']] = $category;
        }

        return $categories;
    }

    /**
     * @param  array<string, ProductCategory>  $categories
     * @return array<string, Material> keyed by material name, including the soft-deleted legacy material
     */
    private function seedMaterials(array $categories): array
    {
        $materials = [];
        $definitions = [...PrintShopCatalog::materials(), PrintShopCatalog::softDeletedMaterial()];

        foreach ($definitions as $definition) {
            $values = [
                'product_category_id' => $categories[$definition['category']]->id,
                'type' => $definition['type'],
                'dimensions' => $definition['dimensions'],
                'unit' => $definition['unit'],
                'purchase_unit' => $definition['purchase_unit'],
                'conversion_factor' => $definition['conversion_factor'],
                'cost' => $definition['cost'],
                'price' => $definition['price'],
                'is_active' => true,
            ];

            $material = Material::withTrashed()->where('name', $definition['name'])->first();

            if ($material === null) {
                $material = Material::create(['name' => $definition['name'], ...$values]);
            } elseif (! $material->trashed()) {
                $material->update($values);
            }

            $materials[$definition['name']] = $material;
        }

        return $materials;
    }

    private function seedAttributeTypes(): void
    {
        AttributeTypeBackfill::run();

        foreach (PrintShopCatalog::attributeTypes() as $definition) {
            AttributeType::updateOrCreate(
                ['slug' => $definition['slug']],
                [
                    'name' => $definition['name'],
                    'sort_order' => $definition['sort_order'],
                    'allow_multiple' => $definition['allow_multiple'],
                    'is_active' => $definition['is_active'],
                ]
            );
        }
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, Material>  $materials
     * @return array<string, array<string, Attribute>> branch code -> attribute name -> Attribute
     */
    private function seedAttributes(array $branches, array $materials, Carbon $initialStockAt, ?SeedSimulation $simulation): array
    {
        $attributes = [];

        foreach ($branches as $code => $branch) {
            foreach (PrintShopCatalog::attributes() as $definition) {
                $values = [
                    'type' => $definition['type'],
                    'price' => $definition['price'],
                    'cost' => $definition['cost'],
                    'material_id' => $definition['material'] === null
                        ? null
                        : $materials[$definition['material']]->id,
                    'pricing_unit' => $definition['pricing_unit'],
                    'material_usage_per_unit' => $definition['material_usage_per_unit'],
                    'is_active' => true,
                ];

                $attribute = Attribute::withTrashed()
                    ->where('branch_id', $branch->id)
                    ->where('name', $definition['name'])
                    ->first();

                if ($attribute === null) {
                    $attribute = Attribute::create([
                        'branch_id' => $branch->id,
                        'name' => $definition['name'],
                        ...$values,
                    ]);
                } elseif (! $attribute->trashed()) {
                    $attribute->update($values);
                }

                if ($simulation !== null
                    && $simulation->isDeactivatedAttribute($code, $definition['name'])
                    && ! $attribute->trashed()
                    && $attribute->is_active
                ) {
                    $branchId = $branch->id;
                    $timestamp = $initialStockAt->copy()->setHour(10);
                    $actor = $this->actorForBranch($branchId);
                    DB::transaction(function () use ($attribute, $actor, $timestamp, $branchId, $definition): void {
                        $attribute->update(['is_active' => false]);
                        $this->recordAudit(
                            $actor,
                            AuditLogger::UPDATE,
                            'Atribut dinonaktifkan: '.$definition['name'],
                            $attribute,
                            $timestamp,
                            $branchId
                        );
                    });
                }

                $attributes[$code][$definition['name']] = $attribute;
            }
        }

        return $attributes;
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, Material>  $materials
     */
    private function seedInitialStocks(array $branches, array $materials, LedgerRecorder $ledger, Carbon $initialStockAt, ?SeedSimulation $simulation): void
    {
        $definitions = [...PrintShopCatalog::materials(), PrintShopCatalog::softDeletedMaterial()];

        foreach ($branches as $code => $branch) {
            foreach ($definitions as $definition) {
                $material = $materials[$definition['name']];

                if ($material->trashed()) {
                    continue;
                }

                // Pre-create the stock row with the catalog minimum and null
                // cost/price overrides; LedgerRecorder only increments
                // current_stock (by the initial quantity) on the freshly
                // created ledger row, so re-runs stay no-ops and later WAC
                // blends on existing rows are never reset here.
                $stock = MaterialBranchStock::firstOrCreate(
                    ['material_id' => $material->id, 'branch_id' => $branch->id],
                    [
                        'current_stock' => '0.00',
                        'min_stock' => (string) $definition['min_stock'],
                        'cost' => null,
                        'price' => null,
                        'is_active' => true,
                    ]
                );

                if (! $stock->wasRecentlyCreated
                    && Decimal::money($stock->min_stock) !== Decimal::money($definition['min_stock'])
                ) {
                    $stock->update(['min_stock' => (string) $definition['min_stock']]);
                }

                $ledger->recordInitial(
                    $branch->id,
                    $material->id,
                    $this->initialQuantity($definition, $code, $simulation),
                    $initialStockAt
                );
            }
        }
    }

    /**
     * @param  array{name: string, min_stock: int, current_stock: int}  $definition
     */
    private function initialQuantity(array $definition, string $branchCode, ?SeedSimulation $simulation): float
    {
        if ($simulation !== null
            && $branchCode === $simulation->lowStockCode
            && $definition['name'] === $simulation->lowStockMaterial
        ) {
            return $simulation->baseStock($branchCode, $definition['name']);
        }

        // Guaranteed below-min pair in every seeded branch.
        if ($definition['name'] === self::LOW_STOCK_MATERIAL) {
            return (float) $definition['min_stock'] - 1.0;
        }

        return (float) $definition['current_stock'];
    }

    /**
     * @return array<string, Supplier> keyed by supplier name
     */
    private function seedSuppliers(): array
    {
        $suppliers = [];

        foreach (PrintShopCatalog::suppliers() as $definition) {
            $values = [
                'name' => $definition['name'],
                'phone' => $definition['phone'],
                'email' => $definition['email'],
                'address' => $definition['address'],
                'payment_terms_days' => $definition['payment_terms_days'],
                'notes' => $definition['notes'],
                'is_active' => $definition['is_active'],
            ];

            $supplier = Supplier::withTrashed()->where('code', $definition['code'])->first();

            if ($supplier === null) {
                $supplier = Supplier::create(['code' => $definition['code'], ...$values]);
            } elseif (! $supplier->trashed()) {
                $supplier->update($values);
            }

            $suppliers[$definition['name']] = $supplier;
        }

        return $suppliers;
    }

    /**
     * @return list<Customer> active customers only, in catalog order
     */
    private function seedCustomers(Carbon $initialStockAt): array
    {
        $customers = [];

        foreach (PrintShopCatalog::customers() as $definition) {
            $values = [
                'name' => $definition['name'],
                'address' => $definition['address'],
                'email' => $definition['email'],
                'type' => $definition['type'],
                'institution' => $definition['institution'],
                'institutions' => $definition['institutions'],
            ];

            $customer = Customer::withTrashed()->where('phone', $definition['phone'])->first();

            if ($customer === null) {
                $customer = Customer::create(['phone' => $definition['phone'], ...$values]);
            } elseif (! $customer->trashed()) {
                $customer->update($values);
            }

            if (! $customer->trashed()) {
                $customers[] = $customer;
            }
        }

        $softDefinition = PrintShopCatalog::softDeletedCustomer();
        $softCustomer = Customer::withTrashed()->where('phone', $softDefinition['phone'])->first();

        if ($softCustomer === null) {
            $softCustomer = Customer::create([
                'phone' => $softDefinition['phone'],
                'name' => $softDefinition['name'],
                'address' => $softDefinition['address'],
                'email' => $softDefinition['email'],
                'type' => $softDefinition['type'],
                'institution' => $softDefinition['institution'],
                'institutions' => $softDefinition['institutions'],
            ]);
        }

        $this->softDeleteWithAudit(
            $softCustomer,
            'Pelanggan dihapus: '.$softDefinition['name'],
            $initialStockAt->copy()->setHour(9),
            null,
            null
        );

        return $customers;
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, ProductCategory>  $categories
     * @param  array<string, Material>  $materials
     * @param  array<string, array<string, Attribute>>  $attributes
     * @return array<string, array<string, Product>> branch code -> product name -> Product
     */
    private function seedProducts(array $branches, array $categories, array $materials, array $attributes, Carbon $initialStockAt, ?SeedSimulation $simulation): array
    {
        $composition = new ProductComposition;
        $productAttributes = PrintShopCatalog::productAttributes();
        $typeIdBySlug = AttributeType::query()->pluck('id', 'slug')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();
        $products = [];

        foreach ($branches as $code => $branch) {
            foreach (PrintShopCatalog::products() as $definition) {
                $sku = $code.'-'.$definition['sku_code'];
                $product = Product::withTrashed()
                    ->where('branch_id', $branch->id)
                    ->where('name', $definition['name'])
                    ->where('sku', $sku)
                    ->first();

                $values = [
                    'selling_unit' => $definition['selling_unit'],
                    'product_category_id' => $categories[$definition['category']]->id,
                    'price' => $definition['price'],
                    'cost' => $definition['cost'],
                    'is_active' => true,
                    'requires_material' => $definition['requires_material'],
                    'requires_design' => $definition['requires_design'],
                    'uses_attributes' => $definition['uses_attributes'],
                    'estimated_lead_hours' => $definition['estimated_lead_hours'],
                    'fixed_roll_width' => $definition['fixed_roll_width'],
                    'min_charge_unit' => $definition['min_charge_unit'],
                    // These columns are NOT NULL with DB defaults; the
                    // catalog's null means "use the default".
                    'min_charge_mode' => $definition['min_charge_mode'] ?? 'total',
                    'min_charge_amount' => $definition['min_charge_amount'] ?? '0.00',
                    'setup_fee' => $definition['setup_fee'],
                    'setup_cost' => $definition['setup_cost'],
                    'supports_double_sided' => $definition['supports_double_sided'],
                    'double_sided_price_multiplier' => $definition['double_sided_price_multiplier'] ?? '1.0000',
                    'supports_pages' => $definition['supports_pages'],
                    'default_pages' => $definition['default_pages'] ?? 1,
                    'pages_per_sheet' => $definition['pages_per_sheet'] ?? 1,
                ];

                if ($product === null) {
                    $product = Product::create([
                        'branch_id' => $branch->id,
                        'name' => $definition['name'],
                        'sku' => $sku,
                        ...$values,
                    ]);
                } elseif ($product->trashed()) {
                    // Never resurrect or mutate a trashed master on re-runs.
                    $products[$code][$definition['name']] = $product;

                    continue;
                } else {
                    $product->update($values);
                }

                $products[$code][$definition['name']] = $product;

                $variantData = $this->seedVariants($product, $definition['variants'], $materials);
                $bomData = $this->seedBomItems($product, $definition['bom'], $materials);
                $this->seedTiers($product, $definition['tiers']);

                $materialIds = [];
                $materialYields = [];
                foreach ($definition['materials'] as $materialName) {
                    $materialId = $materials[$materialName]->id;
                    $materialIds[] = $materialId;
                    $materialYields[] = [
                        'material_id' => $materialId,
                        'yield_quantity' => $definition['material_yields'][$materialName] ?? '1.0000',
                    ];
                }

                $attributeIds = [];
                $attributeOverrides = [];
                $typeSlugs = [];
                foreach ($productAttributes[$definition['name']] ?? [] as $attributeName => $overrides) {
                    $localAttribute = $attributes[$code][$attributeName];
                    $attributeIds[] = $localAttribute->id;
                    $attributeOverrides[] = [
                        'attribute_id' => $localAttribute->id,
                        'pricing_unit' => $overrides['pricing_unit'] ?? null,
                        'material_usage_per_unit' => $overrides['material_usage_per_unit'] ?? null,
                    ];
                    $typeSlugs[] = $localAttribute->type;
                }

                $requiredSlugs = $definition['required_attribute_types'] ?? [];
                $allTypeSlugs = array_values(array_unique([...$typeSlugs, ...$requiredSlugs]));
                $typeIds = [];
                foreach ($allTypeSlugs as $slug) {
                    if (isset($typeIdBySlug[$slug])) {
                        $typeIds[] = $typeIdBySlug[$slug];
                    }
                }
                $requiredTypeIds = [];
                foreach ($requiredSlugs as $slug) {
                    if (isset($typeIdBySlug[$slug])) {
                        $requiredTypeIds[] = $typeIdBySlug[$slug];
                    }
                }

                // BOM and variant materials are seeded even when
                // requires_material is false; that flag only suppresses the
                // primary order-line material selection at quote time.
                $composition->sync($product, [
                    'material_ids' => $materialIds,
                    'material_yields' => $materialYields,
                    'attribute_ids' => $attributeIds,
                    'attribute_type_ids' => $typeIds,
                    'required_attribute_type_ids' => $requiredTypeIds,
                    'attribute_overrides' => $attributeOverrides,
                    'bom_items' => $bomData,
                    'variants' => $variantData,
                ]);

                if ($simulation !== null && $simulation->isSoftDeletedProduct($definition['name'], $code)) {
                    $this->softDeleteWithAudit(
                        $product,
                        'Produk dihapus: '.$definition['name'],
                        $initialStockAt->copy()->setHour(16),
                        $branch->id,
                        $this->actorForBranch($branch->id)
                    );
                }
            }
        }

        return $products;
    }

    /**
     * @param  list<array{name: string, price_delta: string, cost_delta: string, material: ?string}>  $variantDefinitions
     * @param  array<string, Material>  $materials
     * @return list<array{id: string, name: string, price_delta: string, cost_delta: string, material_id: ?string, sort_order: int, is_active: bool}>
     */
    private function seedVariants(Product $product, array $variantDefinitions, array $materials): array
    {
        $variantData = [];

        foreach ($variantDefinitions as $index => $definition) {
            $values = [
                'price_delta' => Decimal::money($definition['price_delta']),
                'cost_delta' => Decimal::money($definition['cost_delta']),
                'material_id' => $definition['material'] === null
                    ? null
                    : $materials[$definition['material']]->id,
                'sort_order' => $index + 1,
                'is_active' => true,
            ];

            $variant = ProductVariant::firstOrCreate(
                ['product_id' => $product->id, 'name' => $definition['name']],
                ['product_id' => $product->id, 'name' => $definition['name'], ...$values]
            );

            if (! $variant->wasRecentlyCreated) {
                $variant->update($values);
            }

            $variantData[] = [
                'id' => (string) $variant->id,
                'name' => $definition['name'],
                ...$values,
            ];
        }

        return $variantData;
    }

    /**
     * @param  list<array{material: string, usage_per_unit: string, usage_basis: string, include_price: bool}>  $bomDefinitions
     * @param  array<string, Material>  $materials
     * @return list<array{material_id: string, usage_per_unit: string, usage_basis: string, include_price: bool}>
     */
    private function seedBomItems(Product $product, array $bomDefinitions, array $materials): array
    {
        $bomData = [];

        foreach ($bomDefinitions as $definition) {
            $materialId = $materials[$definition['material']]->id;
            $values = [
                'usage_per_unit' => number_format((float) $definition['usage_per_unit'], 4, '.', ''),
                'usage_basis' => $definition['usage_basis'],
                'include_price' => $definition['include_price'],
            ];

            $bomItem = ProductBomItem::firstOrCreate(
                ['product_id' => $product->id, 'material_id' => $materialId],
                ['product_id' => $product->id, 'material_id' => $materialId, ...$values]
            );

            if (! $bomItem->wasRecentlyCreated) {
                $bomItem->update($values);
            }

            $bomData[] = ['material_id' => $materialId, ...$values];
        }

        return $bomData;
    }

    /**
     * @param  list<array{min_qty: int, tier_basis: string, pricing_mode: string, discount_percent: string, unit_price: ?string}>  $tierDefinitions
     */
    private function seedTiers(Product $product, array $tierDefinitions): void
    {
        $defaultBasis = ProductTierRules::defaultBasis($product);

        foreach ($tierDefinitions as $definition) {
            $existing = ProductQuantityDiscount::query()
                ->where('product_id', $product->id)
                ->where('min_qty', $definition['min_qty'])
                ->first();

            $normalized = ProductTierRules::normalizeForStorage($definition, $existing, $defaultBasis);
            $values = [
                'tier_basis' => $normalized['tier_basis'],
                'pricing_mode' => $normalized['pricing_mode'],
                'discount_percent' => $normalized['discount_percent'],
                'unit_price' => $normalized['unit_price'],
            ];

            if ($existing !== null) {
                $existing->update($values);

                continue;
            }

            ProductQuantityDiscount::firstOrCreate(
                [
                    'product_id' => $product->id,
                    'min_qty' => $normalized['min_qty'],
                    'tier_basis' => $normalized['tier_basis'],
                    'pricing_mode' => $normalized['pricing_mode'],
                ],
                ['product_id' => $product->id, ...$values]
            );
        }
    }

    private function softDeleteWithAudit(Model $subject, string $description, Carbon $timestamp, ?string $branchId, ?User $actor): void
    {
        if (! method_exists($subject, 'trashed') || $subject->trashed()) {
            return;
        }

        DB::transaction(function () use ($subject, $description, $timestamp, $branchId, $actor): void {
            $subject->delete();
            $this->recordAudit($actor, AuditLogger::DELETE, $description, $subject, $timestamp, $branchId);
        });
    }

    private function recordAudit(?User $actor, string $action, string $description, Model $subject, Carbon $timestamp, ?string $branchId): void
    {
        ($this->auditRecorder ?? new AuditRecorder)->recordIfMissing(
            $this->auditLogger ?? new AuditLogger,
            $actor,
            $action,
            $description,
            $subject,
            $timestamp,
            $branchId
        );
    }

    private function actorForBranch(string $branchId): ?User
    {
        return User::query()
            ->where('branch_id', $branchId)
            ->where('role', 'manager')
            ->orderBy('username')
            ->first();
    }
}
