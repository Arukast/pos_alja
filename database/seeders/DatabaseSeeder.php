<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\User;
use App\Modules\Catalog\Support\ProductComposition;
use App\Services\QuotePricingService;
use App\Support\AttributeTypeBackfill;
use App\Support\Decimal;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            if (isset($this->command)) {
                $this->command->warn('Seeding is disabled in production.');
            }

            return;
        }

        $type = env('SEED_MODE');
        $valid = ['minimal', 'original', 'qa', 'huge'];

        if (! is_string($type) || ! in_array($type, $valid, true)) {
            $type = 'minimal';

            if (isset($this->command)) {
                $type = $this->command->choice(
                    'Which seeder type would you like to run?',
                    [
                        'minimal' => 'Minimal (1 user per role, 1 branch)',
                        'huge' => 'Huge Dataset (3 branches, larger team, 1,000+ invoices/payments/expenses/waste logs)',
                        'original' => 'Original Standard (Jakarta & Bandung, 1 user per role, some demo data)',
                        'qa' => 'QA Scenario (multi-role, deterministic)',
                    ],
                    'minimal'
                );
            }
        }

        if ($type === 'huge') {
            HugeDatasetSeeder::fromEnvironment()->run();
        } elseif ($type === 'original') {
            $this->seedOriginal();
        } elseif ($type === 'qa') {
            $this->call(QaScenarioSeeder::class);
        } else {
            $this->call(MinimalUserSeeder::class);
        }
    }

    public function seedOriginal(): void
    {
        $referenceDay = now();

        // 1. Branches
        $branchModels = [];
        foreach (PrintShopCatalog::branches() as $code => $branch) {
            $branchModels[$code] = Branch::firstOrCreate(
                ['code' => $code],
                [
                    'name' => $branch['name'],
                    'address' => $branch['address'],
                    'phone' => $branch['phone'],
                    'reseller_discount_percent' => $branch['reseller_discount_percent'],
                ]
            );
        }
        $branchMain = $branchModels['JKT'];

        // 2. Users (Staff)
        foreach (PrintShopCatalog::users() as $user) {
            User::firstOrCreate(
                ['email' => $user['email']],
                [
                    'name' => $user['name'],
                    'username' => $user['username'],
                    'role' => $user['role'],
                    'branch_id' => $user['branch_code'] === null ? null : $branchModels[$user['branch_code']]->id,
                    'password' => bcrypt('password123'),
                ]
            );
        }

        // 3a. Product Categories
        $categoriesMap = [];
        foreach (PrintShopCatalog::categories() as $key => $category) {
            $categoryModel = ProductCategory::firstOrCreate(
                ['name' => $category['name']],
                [
                    'calculation_archetype' => $category['calculation_archetype'],
                    'description' => $category['description'],
                ]
            );
            if (trim((string) $categoryModel->description) === '') {
                $categoryModel->update(['description' => $category['description']]);
            }
            $categoriesMap[$key] = $categoryModel;
        }

        // 3. Products
        $catalogProducts = PrintShopCatalog::products();
        $productModels = [];
        foreach ($catalogProducts as $product) {
            $productModel = Product::firstOrCreate(
                ['branch_id' => $branchMain->id, 'name' => $product['name']],
                [
                    'selling_unit' => $product['selling_unit'],
                    'product_category_id' => $categoriesMap[$product['category']]->id,
                    'price' => $product['price'],
                    'cost' => $product['cost'],
                    'requires_material' => $product['requires_material'],
                    'requires_design' => PrintShopCatalog::productRequiresDesign($product),
                    'uses_attributes' => $product['uses_attributes'],
                ]
            );
            $productModel->update(['uses_attributes' => $product['uses_attributes']]);
            $productModels[$product['name']] = $productModel;
        }

        // 4. Materials and their stock in every branch
        $materialModels = [];
        foreach (PrintShopCatalog::materials() as $material) {
            $mat = Material::firstOrCreate(
                ['name' => $material['name']],
                [
                    'product_category_id' => $categoriesMap[$material['category']]->id,
                    'type' => $material['type'],
                    'dimensions' => $material['dimensions'],
                    'unit' => $material['unit'],
                    'cost' => $material['cost'],
                    'price' => $material['price'],
                ]
            );
            $materialModels[$material['name']] = $mat;

            foreach ($branchModels as $branch) {
                MaterialBranchStock::firstOrCreate(
                    ['material_id' => $mat->id, 'branch_id' => $branch->id],
                    [
                        'current_stock' => $material['current_stock'],
                        'min_stock' => $material['min_stock'],
                    ]
                );
            }
        }

        // Each product carries only the materials named by the catalog.
        $composition = new ProductComposition;
        $yields = PrintShopCatalog::materialYields();
        foreach ($catalogProducts as $product) {
            $materialIds = [];
            $materialYields = [];
            foreach ($product['materials'] as $materialName) {
                $materialIds[] = $materialModels[$materialName]->id;
                $materialYields[] = [
                    'material_id' => $materialModels[$materialName]->id,
                    'yield_quantity' => $yields[$product['name']][$materialName] ?? '1.0000',
                ];
            }

            $composition->sync($productModels[$product['name']], [
                'material_ids' => $materialIds,
                'material_yields' => $materialYields,
            ]);
        }

        // 5. Attributes (Finishing, Cuts, Displays)
        AttributeTypeBackfill::run();

        $attributeModels = [];
        foreach (PrintShopCatalog::attributes() as $attribute) {
            $values = [
                'type' => $attribute['type'],
                'price' => $attribute['price'],
                'cost' => $attribute['cost'],
                'material_id' => $attribute['material'] === null
                    ? null
                    : $materialModels[$attribute['material']]->id,
                'pricing_unit' => $attribute['pricing_unit'],
                'material_usage_per_unit' => $attribute['material_usage_per_unit'],
                'is_active' => true,
            ];
            $attributeModel = Attribute::firstOrCreate(
                ['branch_id' => $branchMain->id, 'name' => $attribute['name']],
                $values
            );
            $attributeModel->update($values);
            $attributeModels[$branchMain->id][$attribute['name']] = $attributeModel;
        }

        foreach ($catalogProducts as $product) {
            $productModel = $productModels[$product['name']];
            $mapping = PrintShopCatalog::productAttributes()[$product['name']];
            $localAttributes = $attributeModels[$productModel->branch_id];
            $attributeIds = [];
            $attributeOverrides = [];
            $typeSlugs = [];

            foreach ($mapping as $attributeName => $overrides) {
                $localAttribute = $localAttributes[$attributeName];
                $attributeIds[] = $localAttribute->id;
                $attributeOverrides[] = ['attribute_id' => $localAttribute->id] + $overrides;
                $typeSlugs[] = $localAttribute->type;
            }

            $typeIds = AttributeType::query()
                ->whereIn('slug', array_values(array_unique($typeSlugs)))
                ->pluck('id')
                ->all();
            $productModel->attributeTypes()->sync($typeIds);

            $composition->sync($productModel, [
                'attribute_ids' => $attributeIds,
                'attribute_type_ids' => $typeIds,
                'attribute_overrides' => $attributeOverrides,
            ]);
        }

        // 6. Customers
        $customerModels = [];
        foreach (PrintShopCatalog::customers() as $customer) {
            $customerModels[$customer['name']] = Customer::firstOrCreate(
                ['phone' => $customer['phone']],
                [
                    'name' => $customer['name'],
                    'address' => $customer['address'],
                    'email' => $customer['email'],
                    'type' => $customer['type'],
                    'institutions' => $customer['institutions'],
                    'institution' => $customer['institution'],
                ]
            );
        }

        // 7. Product quantity tiers
        foreach (PrintShopCatalog::quantityDiscounts() as $tier) {
            ProductQuantityDiscount::firstOrCreate(
                [
                    'product_id' => $productModels[$tier['product']]->id,
                    'min_qty' => $tier['min_qty'],
                ],
                ['discount_percent' => $tier['discount_percent']]
            );
        }

        // 8. Sample Transactions
        $designerUser = User::where('role', 'designer')->first();
        $cashierUser = User::where('role', 'cashier')->first();
        $pricing = new QuotePricingService;
        $glossyAttribute = $attributeModels[$branchMain->id]['Laminating Glossy'];
        $eyeletAttribute = $attributeModels[$branchMain->id]['Mata Ayam (Eyelets)'];

        $samples = [
            [
                'invoice_number' => 'INV-MN-'.$referenceDay->format('Ymd').'-0001',
                'customer' => $customerModels['Sekolah Cendekia'],
                'status' => 2,
                'product' => 'Spanduk Flexi China 280g',
                'material' => 'Flexi China 280g',
                'customer_type' => 'Reguler',
                'quantity' => 1,
                'width' => 2.5,
                'length' => 2.0,
                'selected_attributes' => [$glossyAttribute->id, $eyeletAttribute->id],
                'attribute_quantities' => [$glossyAttribute->id => 1, $eyeletAttribute->id => 4],
                'file_name' => 'spanduk_toko.pdf',
            ],
            [
                'invoice_number' => 'INV-MN-'.$referenceDay->format('Ymd').'-0002',
                'customer' => $customerModels['PT Nusantara Jaya'],
                'status' => 1,
                'product' => 'Kartu Nama 4x6 Full Colour',
                'material' => 'Art Paper 260g A3+',
                'customer_type' => 'Reseller',
                'quantity' => 200,
                'width' => null,
                'length' => null,
                'selected_attributes' => [],
                'attribute_quantities' => [],
                'file_name' => 'kartu_nama_nusantara.pdf',
            ],
        ];

        foreach ($samples as $index => $sample) {
            $quote = $pricing->calculate([
                'product_id' => $productModels[$sample['product']]->id,
                'material_id' => $materialModels[$sample['material']]->id,
                'branch_id' => $branchMain->id,
                'customer_type' => $sample['customer_type'],
                'quantity' => $sample['quantity'],
                'width' => $sample['width'] ?? 0,
                'length' => $sample['length'] ?? 0,
                'selected_attributes' => $sample['selected_attributes'],
                'attribute_quantities' => $sample['attribute_quantities'],
            ]);

            $dpAmount = $sample['status'] === 1
                ? Decimal::money(round((float) $quote['subtotal'] * 0.25, 2))
                : '0.00';
            $receivable = $sample['status'] === 1
                ? Decimal::money((float) $quote['subtotal'] - (float) $dpAmount)
                : '0.00';

            $invoice = Invoice::firstOrCreate(
                ['invoice_number' => $sample['invoice_number']],
                [
                    'branch_id' => $branchMain->id,
                    'created_date' => $referenceDay->toDateString(),
                    'payment_date' => $sample['status'] === 2 ? $referenceDay->toDateString() : null,
                    'dp_date' => $sample['status'] === 1 ? $referenceDay->toDateString() : null,
                    'customer_id' => $sample['customer']->id,
                    'designer_id' => $designerUser->id,
                    'status' => $sample['status'],
                    'discount' => 0,
                    'dp_amount' => $dpAmount,
                    'accounts_receivable' => $receivable,
                    'grand_total' => $quote['subtotal'],
                    'total_cost' => $quote['cost'],
                    'total_profit' => $quote['profit'],
                    'deadline' => $referenceDay->copy()->addDay()->toDateString(),
                    'pickup_status' => $sample['status'] === 2 ? 1 : 0,
                    'pickup_date' => $sample['status'] === 2 ? $referenceDay->toDateString() : null,
                    'institution' => $sample['customer']->institution,
                ]
            );

            Order::firstOrCreate(
                ['invoice_id' => $invoice->id, 'file_name' => $sample['file_name']],
                [
                    'product_id' => $productModels[$sample['product']]->id,
                    'material_id' => $materialModels[$sample['material']]->id,
                    'customer_type' => $sample['customer_type'],
                    'reseller_discount_percent' => $quote['reseller_discount_percent'],
                    'quantity_discount_percent' => $quote['quantity_discount_percent'],
                    'discount_amount' => $quote['discount_amount'],
                    'area' => $quote['area'],
                    'width' => $sample['width'],
                    'length' => $sample['length'],
                    'selected_attributes' => $sample['selected_attributes'],
                    'attribute_quantities' => $sample['attribute_quantities'],
                    'quantity' => $sample['quantity'],
                    'unit_price' => $quote['unit_price'],
                    'subtotal' => $quote['subtotal'],
                    'cost' => $quote['cost'],
                    'profit' => $quote['profit'],
                    'ordered_at' => $referenceDay->toDateString(),
                    'status' => 2,
                    'requires_design' => $productModels[$sample['product']]->requires_design,
                    'design_status' => 2,
                    'design_approved_at' => $productModels[$sample['product']]->requires_design ? $referenceDay : null,
                    'priority' => ($index % 3) + 1,
                ]
            );

            if ($sample['status'] === 1) {
                Payment::firstOrCreate(
                    ['invoice_id' => $invoice->id, 'type' => 'down_payment'],
                    [
                        'branch_id' => $branchMain->id,
                        'user_id' => $cashierUser->id,
                        'amount' => $dpAmount,
                        'payment_method' => 'Cash',
                        'cashier_name' => $cashierUser->name,
                    ]
                );
            }

            if ($sample['status'] === 2) {
                Payment::firstOrCreate(
                    ['invoice_id' => $invoice->id, 'type' => 'settlement'],
                    [
                        'branch_id' => $branchMain->id,
                        'user_id' => $cashierUser->id,
                        'amount' => $quote['subtotal'],
                        'payment_method' => 'Cash',
                        'cashier_name' => $cashierUser->name,
                    ]
                );
            }
        }
    }
}
