<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\StockLedger;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Catalog\Support\ProductComposition;
use App\Services\AuditLogger;
use App\Services\QuotePricingService;
use App\Support\AttributeTypeBackfill;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class QaScenarioSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            if (isset($this->command)) {
                $this->command->warn('Seeding is disabled in production.');
            }

            return;
        }

        if (Invoice::query()->where('invoice_number', 'QA-BDG-0001')->exists()) {
            $this->printLoginSummary();

            return;
        }

        $anchor = now('Asia/Jakarta');
        $createdAt = $anchor->copy()->setTime(8, 0);
        $paymentTime = $anchor->copy()->setTime(10, 0);
        $audit = app(AuditLogger::class);
        $password = Hash::make('password');

        DB::transaction(function () use ($anchor, $createdAt, $paymentTime, $audit, $password): void {
            $branches = $this->seedBranches();
            $users = $this->seedUsers($branches, $password);
            $categories = $this->seedCategories();
            $materials = $this->seedMaterials($categories, $branches, $anchor);
            $attributes = $this->seedAttributes($branches, $materials);
            $products = $this->seedProducts($branches, $categories, $materials, $attributes);
            $customers = $this->seedCustomers();

            $this->seedTransactions(
                $branches['BDG'],
                $users,
                $products['BDG'],
                $materials,
                $customers,
                $attributes['BDG'],
                $anchor,
                $createdAt,
                $paymentTime,
                $audit
            );

            $this->seedExpensesAndPurchase($branches['BDG'], $users['qa.manager.bdg'], $materials['Art Carton 260gsm'], $anchor, $audit);
            $this->seedWaste($branches['BDG'], $users, $materials, $anchor, $audit);
        });

        $this->printLoginSummary();
    }

    private function printLoginSummary(): void
    {
        if (! isset($this->command)) {
            return;
        }

        $rows = User::query()->with('branch')->orderBy('email')->get()->map(
            static fn (User $user): array => [
                $user->email,
                $user->role,
                $user->branch?->code ?? '-',
                'password',
            ]
        )->all();

        $this->command->table(['Email', 'Role', 'Branch', 'Password'], $rows);
    }

    /**
     * @return array<string, Branch>
     */
    private function seedBranches(): array
    {
        $definitions = [
            'BDG' => ['name' => 'Bandung Branch', 'address' => 'Jl. Dago No. 10, Bandung', 'phone' => '087871577168', 'is_active' => true],
            'JKT' => ['name' => 'Jakarta Branch', 'address' => 'Kp. Sawah Menes, Jakarta Barat', 'phone' => '087871577167', 'is_active' => true],
            'SUB' => ['name' => 'Surabaya Branch', 'address' => 'Jl. Tunjungan No. 5, Surabaya', 'phone' => '087871577169', 'is_active' => false],
        ];

        $branches = [];
        foreach ($definitions as $code => $definition) {
            $branches[$code] = Branch::updateOrCreate(
                ['code' => $code],
                $definition + ['reseller_discount_percent' => '10.00']
            );
        }

        return $branches;
    }

    /**
     * @param  array<string, Branch>  $branches
     * @return array<string, User>
     */
    private function seedUsers(array $branches, string $password): array
    {
        $definitions = [
            ['email' => 'owner@alja.test', 'username' => 'qa.owner', 'name' => 'QA Owner', 'role' => 'owner', 'branch' => null, 'active' => true],
            ['email' => 'manager.bdg@alja.test', 'username' => 'qa.manager.bdg', 'name' => 'QA Manager Bandung', 'role' => 'manager', 'branch' => 'BDG', 'active' => true],
            ['email' => 'manager.jkt@alja.test', 'username' => 'qa.manager.jkt', 'name' => 'QA Manager Jakarta', 'role' => 'manager', 'branch' => 'JKT', 'active' => true],
            ['email' => 'designer1.bdg@alja.test', 'username' => 'qa.designer1.bdg', 'name' => 'QA Designer Satu', 'role' => 'designer', 'branch' => 'BDG', 'active' => true],
            ['email' => 'designer2.bdg@alja.test', 'username' => 'qa.designer2.bdg', 'name' => 'QA Designer Dua', 'role' => 'designer', 'branch' => 'BDG', 'active' => true],
            ['email' => 'cashier.bdg@alja.test', 'username' => 'qa.cashier.bdg', 'name' => 'QA Cashier Bandung', 'role' => 'cashier', 'branch' => 'BDG', 'active' => true],
            ['email' => 'cashier.jkt@alja.test', 'username' => 'qa.cashier.jkt', 'name' => 'QA Cashier Jakarta', 'role' => 'cashier', 'branch' => 'JKT', 'active' => true],
            ['email' => 'production.bdg@alja.test', 'username' => 'qa.production.bdg', 'name' => 'QA Production Bandung', 'role' => 'production', 'branch' => 'BDG', 'active' => true],
            ['email' => 'production.jkt@alja.test', 'username' => 'qa.production.jkt', 'name' => 'QA Production Jakarta', 'role' => 'production', 'branch' => 'JKT', 'active' => true],
            ['email' => 'inactive.sub@alja.test', 'username' => 'qa.inactive.sub', 'name' => 'QA Cashier Surabaya', 'role' => 'cashier', 'branch' => 'SUB', 'active' => false],
        ];

        $users = [];
        foreach ($definitions as $definition) {
            $username = (string) $definition['username'];
            $users[$username] = User::firstOrCreate(
                ['username' => $username],
                [
                    'name' => $definition['name'],
                    'email' => $definition['email'],
                    'role' => $definition['role'],
                    'branch_id' => $definition['branch'] === null ? null : $branches[$definition['branch']]->id,
                    'is_active' => $definition['active'],
                    'password' => $password,
                ]
            );
        }

        return $users;
    }

    /**
     * @return array<string, ProductCategory>
     */
    private function seedCategories(): array
    {
        $definitions = [
            'Large Format' => 'Cetak spanduk, baliho, dan backdrop berukuran besar.',
            'Print Kertas' => 'Cetak brosur, flyer, dan media promosi berbahan kertas.',
            'Display' => 'Media promosi berdiri seperti X-Banner dan roll up.',
        ];

        $categories = [];
        foreach ($definitions as $name => $description) {
            $categories[$name] = ProductCategory::firstOrCreate(
                ['name' => $name],
                ['description' => $description, 'is_active' => true]
            );
        }

        return $categories;
    }

    /**
     * @param  array<string, ProductCategory>  $categories
     * @param  array<string, Branch>  $branches
     * @return array<string, Material>
     */
    private function seedMaterials(array $categories, array $branches, Carbon $anchor): array
    {
        $definitions = [
            'Vinyl 440g' => ['category' => 'Large Format', 'type' => 'Outdoor', 'dimensions' => '1.52m', 'unit' => 'm2', 'cost' => '18000.00', 'price' => '32000.00', 'initial' => '100.00', 'min' => '10.00'],
            'Art Carton 260gsm' => ['category' => 'Print Kertas', 'type' => 'Kertas', 'dimensions' => 'A3+', 'unit' => 'lembar', 'cost' => '2500.00', 'price' => '5000.00', 'initial' => '1000.00', 'min' => '100.00'],
            'Laminasi Glossy' => ['category' => 'Print Kertas', 'type' => 'Finishing', 'dimensions' => 'Roll', 'unit' => 'm2', 'cost' => '15000.00', 'price' => '30000.00', 'initial' => '200.00', 'min' => '20.00'],
            'Tinta DTF' => ['category' => 'Print Kertas', 'type' => 'Tinta', 'dimensions' => '1 liter', 'unit' => 'liter', 'cost' => '350000.00', 'price' => '600000.00', 'initial' => '50.00', 'min' => '5.00'],
            'Kertas HVS 70g' => ['category' => 'Print Kertas', 'type' => 'Kertas', 'dimensions' => 'A4', 'unit' => 'lembar', 'cost' => '120.00', 'price' => '400.00', 'initial' => '2.00', 'min' => '50.00'],
        ];

        $materials = [];
        foreach ($definitions as $name => $definition) {
            $materials[$name] = Material::firstOrCreate(
                ['name' => $name],
                [
                    'product_category_id' => $categories[$definition['category']]->id,
                    'type' => $definition['type'],
                    'dimensions' => $definition['dimensions'],
                    'unit' => $definition['unit'],
                    'cost' => $definition['cost'],
                    'price' => $definition['price'],
                ]
            );
        }

        $softDefinition = ['category' => 'Print Kertas', 'type' => 'Finishing', 'dimensions' => 'Roll', 'unit' => 'm2', 'cost' => '20000.00', 'price' => '40000.00', 'initial' => '30.00', 'min' => '5.00'];
        $softDeleted = Material::withTrashed()->firstOrCreate(
            ['name' => 'Laminasi Doff QA'],
            [
                'product_category_id' => $categories[$softDefinition['category']]->id,
                'type' => $softDefinition['type'],
                'dimensions' => $softDefinition['dimensions'],
                'unit' => $softDefinition['unit'],
                'cost' => $softDefinition['cost'],
                'price' => $softDefinition['price'],
            ]
        );
        if (! $softDeleted->trashed()) {
            $softDeleted->delete();
        }
        $materials['Laminasi Doff QA'] = $softDeleted;
        $definitions['Laminasi Doff QA'] = $softDefinition;

        foreach (['BDG', 'JKT'] as $code) {
            foreach ($definitions as $name => $definition) {
                $stock = MaterialBranchStock::firstOrCreate(
                    ['material_id' => $materials[$name]->id, 'branch_id' => $branches[$code]->id],
                    [
                        'current_stock' => $definition['initial'],
                        'min_stock' => $definition['min'],
                    ]
                );

                $stock->update([
                    'min_stock' => $definition['min'],
                    'cost' => $definition['cost'],
                    'price' => $definition['price'],
                    'is_active' => true,
                ]);

                if ($stock->wasRecentlyCreated) {
                    StockLedger::firstOrCreate(
                        [
                            'branch_id' => $branches[$code]->id,
                            'material_id' => $materials[$name]->id,
                            'type' => 'initial',
                            'reason' => 'initial_stock',
                            'reference_type' => 'initial',
                            'reference_id' => $branches[$code]->id,
                            'logged_at' => $anchor->toDateString(),
                        ],
                        [
                            'initial_stock' => '0.00',
                            'added_stock' => Decimal::money($definition['initial']),
                            'used_stock' => '0.00',
                            'wasted_stock' => '0.00',
                            'remaining_stock' => Decimal::money($definition['initial']),
                            'notes' => 'Stok awal skenario QA',
                        ]
                    );
                }
            }
        }

        return $materials;
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, Material>  $materials
     * @return array<string, array<string, Attribute>>
     */
    private function seedAttributes(array $branches, array $materials): array
    {
        AttributeTypeBackfill::run();
        AttributeType::firstOrCreate(['slug' => 'finishing'], ['name' => 'Finishing', 'sort_order' => 1, 'is_active' => true]);
        AttributeType::firstOrCreate(['slug' => 'laminating'], ['name' => 'Laminating', 'sort_order' => 4, 'is_active' => true]);

        $definitions = [
            'Mata Ayam' => ['type' => 'finishing', 'price' => '2000.00', 'cost' => '900.00', 'material' => null, 'pricing_unit' => 'per_pcs', 'usage' => null],
            'Laminasi Glossy' => ['type' => 'laminating', 'price' => '3000.00', 'cost' => '1500.00', 'material' => 'Laminasi Glossy', 'pricing_unit' => 'per_m2', 'usage' => '0.1000'],
        ];

        $attributes = [];
        foreach (['BDG', 'JKT'] as $code) {
            foreach ($definitions as $name => $definition) {
                $attributes[$code][$name] = Attribute::updateOrCreate(
                    ['branch_id' => $branches[$code]->id, 'name' => $name],
                    [
                        'type' => $definition['type'],
                        'price' => $definition['price'],
                        'cost' => $definition['cost'],
                        'material_id' => $definition['material'] === null ? null : $materials[$definition['material']]->id,
                        'pricing_unit' => $definition['pricing_unit'],
                        'material_usage_per_unit' => $definition['usage'],
                        'is_active' => true,
                    ]
                );
            }
        }

        return $attributes;
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, ProductCategory>  $categories
     * @param  array<string, Material>  $materials
     * @param  array<string, array<string, Attribute>>  $attributes
     * @return array<string, array<string, Product>>
     */
    private function seedProducts(array $branches, array $categories, array $materials, array $attributes): array
    {
        $definitions = [
            'Spanduk Outdoor' => ['category' => 'Large Format', 'selling_unit' => 'm2', 'price' => '25000.00', 'cost' => '12000.00', 'requires_design' => true, 'uses_attributes' => true],
            'Brosur A5' => ['category' => 'Print Kertas', 'selling_unit' => 'lembar', 'price' => '3500.00', 'cost' => '1200.00', 'requires_design' => false, 'uses_attributes' => false],
            'X-Banner 60x160' => ['category' => 'Display', 'selling_unit' => 'pcs', 'price' => '185000.00', 'cost' => '120000.00', 'requires_design' => false, 'uses_attributes' => false],
        ];

        $composition = new ProductComposition;
        $products = [];

        foreach (['BDG', 'JKT'] as $code) {
            foreach ($definitions as $name => $definition) {
                $product = Product::updateOrCreate(
                    ['branch_id' => $branches[$code]->id, 'name' => $name],
                    [
                        'product_category_id' => $categories[$definition['category']]->id,
                        'selling_unit' => $definition['selling_unit'],
                        'price' => $definition['price'],
                        'cost' => $definition['cost'],
                        'requires_material' => true,
                        'requires_design' => $definition['requires_design'],
                        'uses_attributes' => $definition['uses_attributes'],
                    ]
                );
                $products[$code][$name] = $product;
            }

            $vinyl = $materials['Vinyl 440g'];
            $artCarton = $materials['Art Carton 260gsm'];
            $mataAyam = $attributes[$code]['Mata Ayam'];
            $glossy = $attributes[$code]['Laminasi Glossy'];

            $composition->sync($products[$code]['Spanduk Outdoor'], [
                'material_ids' => [$vinyl->id],
                'material_yields' => [
                    ['material_id' => $vinyl->id, 'yield_quantity' => '1.0000'],
                ],
                'attribute_ids' => [$mataAyam->id, $glossy->id],
                'attribute_type_ids' => [
                    AttributeType::query()->where('slug', 'finishing')->value('id'),
                    AttributeType::query()->where('slug', 'laminating')->value('id'),
                ],
                'attribute_overrides' => [
                    ['attribute_id' => $mataAyam->id, 'pricing_unit' => 'per_pcs', 'material_usage_per_unit' => null],
                    ['attribute_id' => $glossy->id, 'pricing_unit' => 'per_m2', 'material_usage_per_unit' => '0.1000'],
                ],
            ]);

            $composition->sync($products[$code]['Brosur A5'], [
                'material_ids' => [$artCarton->id],
                'material_yields' => [
                    ['material_id' => $artCarton->id, 'yield_quantity' => '1.0000'],
                ],
                'attribute_ids' => [],
                'attribute_type_ids' => [],
            ]);

            $composition->sync($products[$code]['X-Banner 60x160'], [
                'material_ids' => [$vinyl->id],
                'material_yields' => [
                    ['material_id' => $vinyl->id, 'yield_quantity' => '1.5000'],
                ],
                'attribute_ids' => [],
                'attribute_type_ids' => [],
            ]);

            ProductQuantityDiscount::firstOrCreate(
                ['product_id' => $products[$code]['Brosur A5']->id, 'min_qty' => 100],
                ['discount_percent' => '5.00']
            );
        }

        return $products;
    }

    /**
     * @return array<string, Customer>
     */
    private function seedCustomers(): array
    {
        return [
            'Umum' => Customer::firstOrCreate(
                ['phone' => '081200000001'],
                [
                    'name' => 'Umum',
                    'address' => 'Bandung',
                    'email' => 'umum@alja.test',
                    'type' => 'Reguler',
                    'institution' => 'Masyarakat/Retail',
                    'institutions' => ['Masyarakat/Retail'],
                ]
            ),
            'CV Mitra Grafika' => Customer::firstOrCreate(
                ['phone' => '081200000002'],
                [
                    'name' => 'CV Mitra Grafika',
                    'address' => 'Jakarta',
                    'email' => 'mitra@alja.test',
                    'type' => 'Reseller',
                    'institution' => 'Bisnis/Perusahaan',
                    'institutions' => ['Bisnis/Perusahaan'],
                ]
            ),
        ];
    }

    /**
     * @param  array<string, User>  $users
     * @param  array<string, Product>  $products
     * @param  array<string, Material>  $materials
     * @param  array<string, Customer>  $customers
     * @param  array<string, Attribute>  $attributes
     */
    private function seedTransactions(
        Branch $branch,
        array $users,
        array $products,
        array $materials,
        array $customers,
        array $attributes,
        Carbon $anchor,
        Carbon $createdAt,
        Carbon $paymentTime,
        AuditLogger $audit
    ): void {
        $pricing = new QuotePricingService;
        $cashier = $users['qa.cashier.bdg'];
        $designer = $users['qa.designer1.bdg'];
        $operator = $users['qa.production.bdg'];

        $specs = [
            ['number' => 'QA-BDG-0001', 'product' => 'Spanduk Outdoor', 'material' => 'Vinyl 440g', 'customer' => 'Umum', 'quantity' => 1, 'width' => 2.0, 'length' => 1.0, 'attributes' => ['Mata Ayam' => 4, 'Laminasi Glossy' => 1], 'status' => 0, 'order_status' => 0, 'pickup' => 0, 'discount' => '0.00', 'design_mode' => 'design_service', 'requires_design' => true, 'design_status' => 0, 'design_fee' => '25000.00', 'payment' => null],
            ['number' => 'QA-BDG-0002', 'product' => 'X-Banner 60x160', 'material' => 'Vinyl 440g', 'customer' => 'CV Mitra Grafika', 'quantity' => 1, 'width' => null, 'length' => null, 'attributes' => [], 'status' => 1, 'order_status' => 0, 'pickup' => 0, 'discount' => '0.00', 'design_mode' => 'design_service', 'requires_design' => true, 'design_status' => 2, 'design_fee' => '25000.00', 'payment' => 'down_payment'],
            ['number' => 'QA-BDG-0003', 'product' => 'Brosur A5', 'material' => 'Art Carton 260gsm', 'customer' => 'Umum', 'quantity' => 100, 'width' => null, 'length' => null, 'attributes' => [], 'status' => 1, 'order_status' => 0, 'pickup' => 0, 'discount' => '0.00', 'design_mode' => 'file_ready', 'requires_design' => false, 'design_status' => 2, 'design_fee' => '0.00', 'payment' => 'down_payment'],
            ['number' => 'QA-BDG-0004', 'product' => 'Spanduk Outdoor', 'material' => 'Vinyl 440g', 'customer' => 'Umum', 'quantity' => 1, 'width' => 1.0, 'length' => 1.0, 'attributes' => ['Mata Ayam' => 2], 'status' => 1, 'order_status' => 1, 'pickup' => 0, 'discount' => '0.00', 'design_mode' => 'design_service', 'requires_design' => true, 'design_status' => 2, 'design_fee' => '25000.00', 'payment' => 'down_payment'],
            ['number' => 'QA-BDG-0005', 'product' => 'Spanduk Outdoor', 'material' => 'Vinyl 440g', 'customer' => 'Umum', 'quantity' => 1, 'width' => 2.0, 'length' => 2.0, 'attributes' => ['Laminasi Glossy' => 1], 'status' => 1, 'order_status' => 3, 'pickup' => 0, 'discount' => '0.00', 'design_mode' => 'design_service', 'requires_design' => true, 'design_status' => 2, 'design_fee' => '25000.00', 'payment' => 'down_payment'],
            ['number' => 'QA-BDG-0006', 'product' => 'Brosur A5', 'material' => 'Art Carton 260gsm', 'customer' => 'Umum', 'quantity' => 200, 'width' => null, 'length' => null, 'attributes' => [], 'status' => 2, 'order_status' => 2, 'pickup' => 0, 'discount' => '0.00', 'design_mode' => 'design_service', 'requires_design' => true, 'design_status' => 2, 'design_fee' => '25000.00', 'payment' => 'settlement'],
            ['number' => 'QA-BDG-0007', 'product' => 'Brosur A5', 'material' => 'Art Carton 260gsm', 'customer' => 'CV Mitra Grafika', 'quantity' => 200, 'width' => null, 'length' => null, 'attributes' => [], 'status' => 2, 'order_status' => 2, 'pickup' => 1, 'discount' => '10000.00', 'design_mode' => 'design_service', 'requires_design' => true, 'design_status' => 2, 'design_fee' => '25000.00', 'payment' => 'settlement'],
            ['number' => 'QA-BDG-0008', 'product' => 'X-Banner 60x160', 'material' => 'Vinyl 440g', 'customer' => 'CV Mitra Grafika', 'quantity' => 1, 'width' => null, 'length' => null, 'attributes' => [], 'status' => 3, 'order_status' => 4, 'pickup' => 0, 'discount' => '0.00', 'design_mode' => 'design_service', 'requires_design' => true, 'design_status' => 2, 'design_fee' => '0.00', 'payment' => null],
        ];

        foreach ($specs as $index => $spec) {
            $product = $products[$spec['product']];
            $material = $materials[$spec['material']];
            $customer = $customers[$spec['customer']];
            $selectedAttributes = [];
            $attributeQuantities = [];

            foreach ($spec['attributes'] as $name => $count) {
                $attribute = $attributes[$name];
                $selectedAttributes[] = $attribute->id;
                $attributeQuantities[$attribute->id] = $count;
            }

            $quote = $pricing->calculate([
                'product_id' => $product->id,
                'material_id' => $material->id,
                'branch_id' => $branch->id,
                'customer_type' => $customer->type,
                'quantity' => $spec['quantity'],
                'width' => $spec['width'] ?? 0,
                'length' => $spec['length'] ?? 0,
                'selected_attributes' => $selectedAttributes,
                'attribute_quantities' => $attributeQuantities,
            ]);

            $discount = (float) $spec['discount'];
            $grandTotal = round((float) $quote['subtotal'] - $discount, 2);
            $dpRate = 0.7;
            $dpAmount = $spec['status'] === 1 ? round($grandTotal * $dpRate, 2) : 0.0;
            $receivable = $spec['status'] === 1 ? round($grandTotal - $dpAmount, 2) : 0.0;
            $pickupDate = $spec['pickup'] === 1 ? $anchor->copy()->setTime(15, 0) : null;

            $invoice = Invoice::firstOrCreate(
                ['invoice_number' => $spec['number']],
                [
                    'branch_id' => $branch->id,
                    'created_date' => $anchor->toDateString(),
                    'payment_date' => $spec['status'] === 2 ? $anchor->toDateString() : null,
                    'dp_date' => $spec['status'] === 1 ? $anchor->toDateString() : null,
                    'customer_id' => $customer->id,
                    'designer_id' => $designer->id,
                    'status' => $spec['status'],
                    'discount' => Decimal::money($discount),
                    'dp_amount' => Decimal::money($dpAmount),
                    'accounts_receivable' => Decimal::money($receivable),
                    'grand_total' => Decimal::money($grandTotal),
                    'total_cost' => $quote['cost'],
                    'total_profit' => Decimal::money($grandTotal - (float) $quote['cost']),
                    'deadline' => $anchor->copy()->addDays(2)->toDateString(),
                    'pickup_status' => $spec['pickup'],
                    'pickup_date' => $pickupDate,
                    'institution' => $customer->institution,
                    'cancelled_at' => $spec['status'] === 3 ? $anchor->copy()->setTime(17, 0) : null,
                    'cancelled_by' => $spec['status'] === 3 ? $users['qa.manager.bdg']->id : null,
                    'cancel_reason' => $spec['status'] === 3 ? 'Pelanggan membatalkan pesanan' : null,
                ]
            );

            $order = Order::firstOrCreate(
                ['invoice_id' => $invoice->id, 'file_name' => 'qa-'.$spec['number'].'.pdf'],
                [
                    'product_id' => $product->id,
                    'material_id' => $material->id,
                    'customer_type' => $quote['customer_type'],
                    'reseller_discount_percent' => $quote['reseller_discount_percent'],
                    'quantity_discount_percent' => $quote['quantity_discount_percent'],
                    'discount_amount' => $quote['discount_amount'],
                    'operator_id' => $operator->id,
                    'designer_id' => $designer->id,
                    'area' => $quote['area'],
                    'width' => $spec['width'],
                    'length' => $spec['length'],
                    'selected_attributes' => $selectedAttributes,
                    'attribute_quantities' => $attributeQuantities,
                    'quantity' => $spec['quantity'],
                    'unit_price' => $quote['unit_price'],
                    'subtotal' => $quote['subtotal'],
                    'cost' => $quote['cost'],
                    'profit' => $quote['profit'],
                    'ordered_at' => $anchor->toDateString(),
                    'status' => $spec['order_status'],
                    'pickup_status' => 0,
                    'pickup_date' => null,
                    'requires_design' => $spec['requires_design'],
                    'design_mode' => $spec['design_mode'],
                    'design_fee' => $spec['design_fee'],
                    'design_status' => $spec['design_status'],
                    'design_approved_at' => $spec['design_status'] === 2 ? $createdAt : null,
                    'priority' => ($index % 3) + 1,
                ]
            );

            if ($order->wasRecentlyCreated) {
                $used = $product->selling_unit === 'm2'
                    ? (float) $quote['area'] * (float) $spec['quantity']
                    : (float) $spec['quantity'];

                $this->recordMovement($branch->id, $material, 'usage', 'bahan_cetak', 'order', $order->id, $anchor, 0.0, $used, 0.0);

                if ($spec['order_status'] === 3) {
                    $this->recordMovement($branch->id, $material, 'usage_reversal', 'koreksi_gagal_cetak', 'order', $order->id, $anchor, $used, 0.0, 0.0);
                }
            }

            if ($spec['payment'] !== null && $invoice->wasRecentlyCreated) {
                $amount = $spec['payment'] === 'down_payment' ? $dpAmount : $grandTotal;
                $payment = Payment::firstOrCreate(
                    ['invoice_id' => $invoice->id, 'type' => $spec['payment']],
                    [
                        'branch_id' => $branch->id,
                        'user_id' => $cashier->id,
                        'amount' => Decimal::money($amount),
                        'cash_received' => Decimal::money($amount),
                        'payment_method' => 'Cash',
                        'cashier_name' => $cashier->name,
                    ]
                );

                if ($payment->wasRecentlyCreated) {
                    $payment->forceFill([
                        'created_at' => $paymentTime,
                        'updated_at' => $paymentTime,
                    ])->saveQuietly();
                }
            }

            $this->recordAuditIfMissing($audit, $designer, AuditLogger::CREATE, 'Invoice dibuat: '.$spec['number'], $invoice, $createdAt, $branch->id);

            if ($spec['status'] === 3) {
                $this->recordAuditIfMissing($audit, $users['qa.manager.bdg'], AuditLogger::UPDATE, 'Invoice dibatalkan: '.$spec['number'], $invoice, $anchor->copy()->setTime(17, 0), $branch->id);
            }
        }
    }

    /**
     * @param  array<string, User>  $users
     * @param  array<string, Material>  $materials
     */
    private function seedExpensesAndPurchase(Branch $branch, User $manager, Material $material, Carbon $anchor, AuditLogger $audit): void
    {
        $active = [
            ['description' => 'Sewa tempat QA', 'amount' => '100000.00', 'category' => 'Rent'],
            ['description' => 'Listrik toko QA', 'amount' => '50000.00', 'category' => 'Utilities'],
        ];

        foreach ($active as $expense) {
            Expense::firstOrCreate(
                ['branch_id' => $branch->id, 'incurred_at' => $anchor->toDateString(), 'description' => $expense['description']],
                [
                    'amount' => $expense['amount'],
                    'cashier_name' => $manager->name,
                    'category' => $expense['category'],
                    'payment_method' => 'Cash',
                ]
            );
        }

        Expense::firstOrCreate(
            ['branch_id' => $branch->id, 'incurred_at' => $anchor->toDateString(), 'description' => 'Iklan QA salah input'],
            [
                'amount' => '75000.00',
                'cashier_name' => $manager->name,
                'category' => 'Marketing',
                'payment_method' => 'Cash',
                'voided_at' => $anchor->copy()->setTime(16, 0),
                'voided_by' => $manager->id,
                'void_reason' => 'Salah input biaya',
            ]
        );

        $purchase = Purchase::firstOrCreate(
            ['branch_id' => $branch->id, 'idempotency_key' => 'QA-PUR-BDG-0001'],
            [
                'user_id' => $manager->id,
                'purchased_at' => $anchor->copy()->setTime(9, 0),
                'supplier' => 'CV Sumber Bahan',
                'total_amount' => '250000.00',
                'notes' => 'Pembelian bahan QA',
            ]
        );

        $item = PurchaseItem::firstOrCreate(
            ['purchase_id' => $purchase->id, 'material_id' => $material->id],
            [
                'quantity' => '100.00',
                'unit_cost' => '2500.00',
                'subtotal' => '250000.00',
            ]
        );

        if ($item->wasRecentlyCreated) {
            $this->recordMovement($branch->id, $material, 'purchase', 'pembelian_bahan', 'purchase', $purchase->id, $anchor, 100.0, 0.0, 0.0);
            $this->recordAuditIfMissing($audit, $manager, AuditLogger::CREATE, 'Pembelian bahan cetak dari '.$purchase->supplier, $purchase, $anchor->copy()->setTime(9, 0), $branch->id);
        }
    }

    /**
     * @param  array<string, User>  $users
     * @param  array<string, Material>  $materials
     */
    private function seedWaste(Branch $branch, array $users, array $materials, Carbon $anchor, AuditLogger $audit): void
    {
        $wastes = [
            [
                'material' => $materials['Vinyl 440g'],
                'quantity' => 2.0,
                'unit_cost' => '18000.00',
                'dimensions' => '1.52m',
                'notes' => 'Cetakan QA gagal',
            ],
            [
                'material' => $materials['Laminasi Doff QA'],
                'quantity' => 1.0,
                'unit_cost' => '20000.00',
                'dimensions' => 'Roll',
                'notes' => 'Laminasi doff QA terbuang',
            ],
        ];

        foreach ($wastes as $index => $waste) {
            $row = WastedMaterial::firstOrCreate(
                [
                    'branch_id' => $branch->id,
                    'logged_at' => $anchor->copy()->setTime(14, 0),
                    'material_id' => $waste['material']->id,
                    'notes' => $waste['notes'],
                ],
                [
                    'designer_id' => $users['qa.designer1.bdg']->id,
                    'operator_id' => $users['qa.production.bdg']->id,
                    'quantity' => $waste['quantity'],
                    'unit_cost' => $waste['unit_cost'],
                    'dimensions' => $waste['dimensions'],
                ]
            );

            if ($row->wasRecentlyCreated) {
                $this->recordMovement($branch->id, $waste['material'], 'waste', 'cetakan_gagal', 'waste', $row->id, $anchor, 0.0, 0.0, (float) $waste['quantity']);
                $this->recordAuditIfMissing($audit, $users['qa.manager.bdg'], AuditLogger::STOCK_USAGE, 'Bahan terbuang: '.$waste['notes'], $row, $anchor->copy()->setTime(14 + $index, 0), $branch->id);
            }
        }
    }

    private function recordMovement(
        string $branchId,
        Material $material,
        string $type,
        string $reason,
        string $referenceType,
        string $referenceId,
        Carbon $loggedAt,
        float $added,
        float $used,
        float $wasted
    ): void {
        $stock = MaterialBranchStock::firstOrCreate(
            ['material_id' => $material->id, 'branch_id' => $branchId],
            ['current_stock' => '0.00', 'min_stock' => '0.00']
        );

        $initialStock = (float) $stock->current_stock;
        $used = (float) Decimal::money($used);
        $remainingStock = $initialStock + $added - $used - $wasted;

        $ledger = StockLedger::firstOrCreate(
            [
                'branch_id' => $branchId,
                'material_id' => $material->id,
                'type' => $type,
                'reason' => $reason,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'logged_at' => $loggedAt->toDateString(),
            ],
            [
                'initial_stock' => Decimal::money($initialStock),
                'added_stock' => Decimal::money($added),
                'used_stock' => Decimal::money($used),
                'wasted_stock' => Decimal::money($wasted),
                'remaining_stock' => Decimal::money($remainingStock),
                'notes' => 'Stok historis skenario QA',
            ]
        );

        if ($ledger->wasRecentlyCreated) {
            $stock->increment('current_stock', $added - $used - $wasted);
        }
    }

    private function recordAuditIfMissing(
        AuditLogger $audit,
        User $actor,
        string $action,
        string $description,
        Model $subject,
        Carbon $timestamp,
        string $branchId
    ): void {
        if (ActivityLog::query()->where('description', $description)->exists()) {
            return;
        }

        $audit->record($actor, $action, $description, $subject, [], $branchId)
            ->forceFill([
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])
            ->saveQuietly();
    }
}
