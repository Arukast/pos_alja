<?php

declare(strict_types=1);

namespace Database\Seeders;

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
use App\Support\MaterialPricing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class HugeDatasetSeeder extends Seeder
{
    public const ANCHOR_DATE = '2026-01-01';

    public const DEFAULT_SEED = 20260101;

    public function __construct(
        public readonly int $days = 30,
        public readonly string $anchorDate = self::ANCHOR_DATE,
        public readonly int $seed = self::DEFAULT_SEED,
    ) {}

    public static function fromEnvironment(): self
    {
        $days = (int) env('SEED_DAYS', 30);
        if ($days < 1 || $days > 365) {
            throw new InvalidArgumentException('SEED_DAYS must be between 1 and 365.');
        }

        $anchorDate = (string) env('SEED_ANCHOR_DATE', now()->toDateString());
        if (! Carbon::hasFormat($anchorDate, 'Y-m-d')) {
            throw new InvalidArgumentException('SEED_ANCHOR_DATE must use the Y-m-d format.');
        }

        $seed = env('SEED_RANDOM_SEED', self::DEFAULT_SEED);
        if (! ctype_digit((string) $seed)) {
            throw new InvalidArgumentException('SEED_RANDOM_SEED must be numeric.');
        }

        return new self($days, $anchorDate, (int) $seed);
    }

    public function run(): void
    {
        // Prevent event dispatching during massive seed for performance.
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();

        try {
            $simulation = new SeedSimulation($this->days, $this->anchorDate, $this->seed);
            $audit = new AuditLogger;
            $password = Hash::make('password');
            $staffNames = PrintShopCatalog::staffNames();
            $nameCount = count($staffNames);
            $globalIndex = 0;

            // firstOrCreate cannot match a soft-deleted natural key: a re-seed adds a fresh active row instead of restoring the trashed one.
            $branches = [];
            foreach (PrintShopCatalog::branches() as $code => $data) {
                $branches[$code] = Branch::firstOrCreate(
                    ['code' => $code],
                    [
                        'name' => $data['name'],
                        'address' => $data['address'],
                        'phone' => $data['phone'],
                        'reseller_discount_percent' => $data['reseller_discount_percent'],
                    ]
                );
            }

            for ($i = 1; $i <= 3; $i++) {
                User::firstOrCreate(
                    ['email' => "owner.{$i}@alja.com"],
                    [
                        'name' => $staffNames[$globalIndex++ % $nameCount],
                        'username' => "owner_{$i}",
                        'role' => 'owner',
                        'branch_id' => null,
                        'password' => $password,
                    ]
                );
            }

            $staff = [];
            foreach ($branches as $code => $branch) {
                foreach (['manager' => 3, 'cashier' => 10, 'designer' => 10, 'production' => 10] as $role => $count) {
                    for ($i = 1; $i <= $count; $i++) {
                        $staff[$code][$role][] = User::firstOrCreate(
                            ['email' => "{$role}.{$code}.{$i}@alja.com"],
                            [
                                'name' => $staffNames[$globalIndex++ % $nameCount],
                                'username' => "{$role}_{$code}_{$i}",
                                'role' => $role,
                                'branch_id' => $branch->id,
                                'password' => $password,
                            ]
                        );
                    }
                }
            }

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

            $catalogProducts = PrintShopCatalog::products();
            $branchCodes = array_keys($branches);
            $productModels = [];
            $branchCatalogProducts = array_fill_keys($branchCodes, []);
            foreach ($catalogProducts as $index => $product) {
                $code = $branchCodes[$index % count($branchCodes)];
                $productModel = Product::firstOrCreate(
                    ['branch_id' => $branches[$code]->id, 'name' => $product['name']],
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
                $branchCatalogProducts[$code][] = $product;
            }

            $materialModels = [];
            foreach (PrintShopCatalog::materials() as $material) {
                $model = Material::firstOrCreate(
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
                $materialModels[$material['name']] = $model;

                foreach ($branches as $code => $branch) {
                    MaterialBranchStock::firstOrCreate(
                        ['material_id' => $model->id, 'branch_id' => $branch->id],
                        ['current_stock' => $simulation->baseStock($code, $material['name']), 'min_stock' => $material['min_stock']]
                    );
                }
            }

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

            AttributeTypeBackfill::run();

            $attributeModels = [];
            foreach ($branches as $code => $branch) {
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
                        ['branch_id' => $branch->id, 'name' => $attribute['name']],
                        $values
                    );
                    $attributeModel->update($values);

                    if ($simulation->isDeactivatedAttribute($code, $attribute['name']) && $attributeModel->is_active) {
                        $attributeModel->update(['is_active' => false]);
                        $this->recordScenarioAudit(
                            $audit,
                            $staff[$code]['manager'][0],
                            AuditLogger::UPDATE,
                            'Atribut dinonaktifkan: '.$attribute['name'],
                            $attributeModel,
                            $simulation->startDate()->copy()->setHour(10),
                            $branch->id
                        );
                    }

                    $attributeModels[$branch->id][$attribute['name']] = $attributeModel;
                }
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

            foreach (PrintShopCatalog::quantityDiscounts() as $tier) {
                ProductQuantityDiscount::firstOrCreate(
                    [
                        'product_id' => $productModels[$tier['product']]->id,
                        'min_qty' => $tier['min_qty'],
                    ],
                    ['discount_percent' => $tier['discount_percent']]
                );
            }

            $customers = [];
            foreach (PrintShopCatalog::customers() as $customer) {
                $customers[] = Customer::firstOrCreate(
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

            $startDate = $simulation->startDate();
            $sequenceByCode = array_fill_keys($branchCodes, 0);
            $pricing = new QuotePricingService;

            $quantities = [1, 2, 5, 10, 20, 50];
            $areaQuantities = [1, 2, 3];
            $widths = [1, 2, 2.5, 3.0];
            $lengths = [2, 3, 4, 5];
            $fileNames = [
                'banner_promo.pdf', 'brosur_flyer.pdf', 'sticker_label.tiff',
                'kartu_nama_final.cdr', 'spanduk_warung.jpg', 'baliho_perumahan.png',
                'id_card_karyawan.pdf',
            ];
            $purchaseQuantities = [100, 200, 400, 1000];
            $suppliers = ['CV Sinar Abadi', 'PT Kertas Nusantara', 'Toko Bangunan Jaya'];
            $expenses = [
                ['description' => 'Pembelian kertas HVS', 'category' => 'Supplies'],
                ['description' => 'Pembayaran listrik toko', 'category' => 'Utilities'],
                ['description' => 'Perbaikan mesin cetak', 'category' => 'Maintenance'],
                ['description' => 'Transport pengiriman pesanan', 'category' => 'Transport'],
                ['description' => 'Bahan pembersih toko', 'category' => 'Office'],
            ];
            $expenseAmounts = [25000, 50000, 75000, 100000, 125000];

            // shortcut: earlier batches stay committed on failure, traded for bounded PostgreSQL locks; upgrade only if all-or-nothing seeding is required.
            for ($day = 0; $day < $this->days; $day++) {
                $simulatedDate = $startDate->copy()->addDays($day);
                $loggedAt = $simulatedDate->toDateString();

                foreach ($branchCodes as $code) {
                    DB::transaction(function () use (
                        $branches, $code, $day, $staff, $branchCatalogProducts, $productModels,
                        $materialModels, $attributeModels, $customers, $simulatedDate, $loggedAt, $pricing,
                        $quantities, $areaQuantities, $widths, $lengths, $fileNames,
                        $purchaseQuantities, $suppliers, $expenses, $expenseAmounts,
                        $simulation, $audit, &$sequenceByCode
                    ): void {
                        $branch = $branches[$code];

                        $purchase = Purchase::firstOrCreate(
                            ['branch_id' => $branch->id, 'idempotency_key' => "SEED-PUR-{$code}-{$day}"],
                            [
                                'user_id' => $staff[$code]['manager'][0]->id,
                                'purchased_at' => $simulatedDate->copy()->setHour(9)->toIso8601String(),
                                'supplier' => $simulation->pickSupplier($suppliers),
                                'total_amount' => '0.00',
                                'notes' => 'Pembelian bahan cetak berkala',
                            ]
                        );

                        $purchaseTotal = 0.0;
                        foreach ($materialModels as $material) {
                            $isPurchased = $simulation->pickIndex(3) === 0;
                            $isOverride = $day === 0
                                && $code === $simulation->costOverrideCode
                                && $material->name === $simulation->costOverrideMaterial;
                            if (! $isOverride && $code === $simulation->lowStockCode && $material->name === $simulation->lowStockMaterial) {
                                continue;
                            }
                            if (! $isOverride && ! $isPurchased) {
                                continue;
                            }

                            $quantity = $simulation->pick($purchaseQuantities);
                            $unitCost = $simulation->purchaseUnitCost($code, $material->name, (float) $material->cost);
                            $subtotal = $quantity * $unitCost;

                            PurchaseItem::firstOrCreate(
                                ['purchase_id' => $purchase->id, 'material_id' => $material->id],
                                [
                                    'quantity' => Decimal::money($quantity),
                                    'unit_cost' => Decimal::money($unitCost),
                                    'subtotal' => Decimal::money($subtotal),
                                ]
                            );

                            if ($purchase->wasRecentlyCreated) {
                                $this->recordMovement(
                                    branchId: $branch->id,
                                    material: $material,
                                    type: 'purchase',
                                    reason: 'pembelian_bahan',
                                    referenceType: 'purchase',
                                    referenceId: $purchase->id,
                                    loggedAt: $loggedAt,
                                    added: $quantity,
                                    used: 0.0,
                                    wasted: 0.0
                                );
                                $purchaseTotal += $subtotal;

                                if ($isOverride) {
                                    MaterialBranchStock::updateOrCreate(
                                        ['material_id' => $material->id, 'branch_id' => $branch->id],
                                        ['cost' => Decimal::money($simulation->purchaseUnitCost($code, $material->name, (float) $material->cost))]
                                    );
                                }
                            }
                        }
                        if ($purchase->wasRecentlyCreated) {
                            $purchase->update(['total_amount' => Decimal::money($purchaseTotal)]);
                            $this->recordScenarioAudit(
                                $audit,
                                $staff[$code]['manager'][0],
                                AuditLogger::CREATE,
                                'Pembelian bahan cetak dari '.$purchase->supplier,
                                $purchase,
                                $simulatedDate->copy()->setHour(9),
                                $branch->id
                            );
                        }

                        for ($i = 0; $i < 2; $i++) {
                            $expense = $simulation->pickExpense($expenses);
                            Expense::firstOrCreate(
                                [
                                    'branch_id' => $branch->id,
                                    'incurred_at' => $loggedAt,
                                    'description' => $expense['description'],
                                ],
                                [
                                    'amount' => Decimal::money($simulation->pick($expenseAmounts)),
                                    'cashier_name' => $staff[$code]['manager'][0]->name,
                                    'category' => $expense['category'],
                                ]
                            );
                        }

                        $invoiceCount = 18 + $simulation->random()->int(0, 7);
                        for ($inv = 1; $inv <= $invoiceCount; $inv++) {
                            $hour = 8 + $simulation->random()->int(0, 12);
                            $createdTime = $simulatedDate->copy()
                                ->setHour($hour)
                                ->setMinute($simulation->random()->int(0, 59));
                            $sequence = ++$sequenceByCode[$code];
                            $invoiceNumber = $simulation->invoiceNumber($code, $sequence, $simulatedDate->format('Ymd'));

                            $customer = $customers[$simulation->pickIndex(count($customers))];
                            $designer = $staff[$code]['designer'][$simulation->pickIndex(10)];
                            $cashier = $staff[$code]['cashier'][$simulation->pickIndex(10)];
                            $discountRate = $simulation->invoiceDiscount($code, $inv);
                            $hasFollowUp = $discountRate === 0.0 && $simulation->hasFollowUpSettlement($code, $inv);
                            $status = $simulation->pickStatus();
                            $pickupStatus = $status === 2 && $simulation->pickIndex(10) < 9 ? 1 : 0;
                            if ($hasFollowUp) {
                                $status = 1;
                                $pickupStatus = 1;
                            } elseif ($discountRate > 0.0) {
                                $status = 2;
                            }
                            $pickupDelay = $simulation->random()->int(0, 46);
                            $deadlineOffset = $simulation->random()->int(0, 2);
                            $pickupDate = $pickupStatus === 1
                                ? $createdTime->copy()->addHours(2 + $pickupDelay)->toDateString()
                                : null;

                            $invoice = Invoice::firstOrCreate(
                                ['invoice_number' => $invoiceNumber],
                                [
                                    'branch_id' => $branch->id,
                                    'created_date' => $createdTime->toDateString(),
                                    'customer_id' => $customer->id,
                                    'designer_id' => $designer->id,
                                    'status' => $status,
                                    'discount' => '0.00',
                                    'dp_amount' => '0.00',
                                    'accounts_receivable' => '0.00',
                                    'grand_total' => '0.00',
                                    'total_cost' => '0.00',
                                    'total_profit' => '0.00',
                                    'deadline' => $createdTime->copy()->addDays(1 + $deadlineOffset)->toDateString(),
                                    'pickup_status' => $pickupStatus,
                                    'pickup_date' => $pickupDate,
                                    'institution' => $customer->institution,
                                ]
                            );

                            if ($invoice->wasRecentlyCreated) {
                                $this->recordScenarioAudit(
                                    $audit,
                                    $designer,
                                    AuditLogger::CREATE,
                                    'Invoice dibuat: '.$invoice->invoice_number,
                                    $invoice,
                                    $createdTime,
                                    $branch->id
                                );
                            }

                            $invoiceGrandTotal = 0.0;
                            $invoiceTotalCost = 0.0;
                            $invoiceTotalProfit = 0.0;
                            $itemCount = 1 + $simulation->random()->int(0, 2);

                            for ($item = 1; $item <= $itemCount; $item++) {
                                $branchCatalog = array_values(array_filter(
                                    $branchCatalogProducts[$code],
                                    static fn (array $product): bool => ! $simulation->isSoftDeletedProduct($product['name'])
                                ));
                                $catalogProduct = $simulation->pickProduct($branchCatalog);
                                $product = $productModels[$catalogProduct['name']];
                                $materialNames = $catalogProduct['materials'];
                                $material = $materialNames === []
                                    ? null
                                    : $materialModels[$simulation->pick($materialNames)];

                                $isArea = $product->selling_unit === 'm2';
                                $width = $isArea ? $simulation->pick($widths) : null;
                                $length = $isArea ? $simulation->pick($lengths) : null;
                                $quantityPool = $isArea ? $areaQuantities : $quantities;
                                $quantity = $simulation->pick($quantityPool);

                                $selectedAttributes = [];
                                $attributeQuantities = [];
                                $selectedMaterials = [];

                                if ($product->uses_attributes) {
                                    $compatibleNames = array_keys(PrintShopCatalog::productAttributes()[$catalogProduct['name']]);
                                    $candidates = array_filter(
                                        $attributeModels[$branch->id],
                                        static fn (Attribute $candidate): bool => in_array($candidate->name, $compatibleNames, true)
                                            && ! $simulation->isDeactivatedAttribute($code, $candidate->name)
                                    );
                                    $attribute = $isArea && isset($candidates['Laminating Glossy'])
                                        ? $candidates['Laminating Glossy']
                                        : ($candidates === [] ? null : $simulation->pick(array_values($candidates)));

                                    if ($attribute !== null) {
                                        $selectedAttributes[] = $attribute->id;
                                        $attributeQuantities[$attribute->id] = 1 + $simulation->random()->int(0, 2);
                                        $selectedMaterials[] = $attribute;
                                    }
                                }

                                $quote = $pricing->calculate([
                                    'product_id' => $product->id,
                                    'material_id' => $material?->id,
                                    'branch_id' => $branch->id,
                                    'customer_type' => $customer->type === 'Reseller' ? 'Reseller' : 'Reguler',
                                    'quantity' => $quantity,
                                    'width' => $width ?? 0,
                                    'length' => $length ?? 0,
                                    'selected_attributes' => $selectedAttributes,
                                    'attribute_quantities' => $attributeQuantities,
                                ]);

                                $orderStatus = $status === 2
                                    ? 2
                                    : $simulation->pick([0, 1, 2]);
                                $orderPickupStatus = $pickupStatus === 1 && $orderStatus === 2 ? 1 : 0;
                                $orderPickupDate = $orderPickupStatus === 1 ? $pickupDate : null;
                                $operator = $orderStatus > 0
                                    ? $staff[$code]['production'][$simulation->pickIndex(10)]
                                    : null;

                                $requiresDesign = (bool) $product->requires_design;
                                $designStatus = ! $requiresDesign
                                    ? 2
                                    : ($orderStatus === 0 ? (int) ['0', '1', '2'][($inv + $item) % 3] : 2);
                                $designApprovedAt = $requiresDesign && $designStatus === 2 ? $createdTime : null;
                                $priority = (($inv + $item + $day) % 3) + 1;

                                $order = Order::firstOrCreate(
                                    [
                                        'invoice_id' => $invoice->id,
                                        'file_name' => $simulation->pick($fileNames).'_'.$item,
                                    ],
                                    [
                                        'product_id' => $product->id,
                                        'material_id' => $material?->id,
                                        'customer_type' => $quote['customer_type'],
                                        'reseller_discount_percent' => $quote['reseller_discount_percent'],
                                        'quantity_discount_percent' => $quote['quantity_discount_percent'],
                                        'discount_amount' => $quote['discount_amount'],
                                        'operator_id' => $operator->id ?? null,
                                        'area' => $quote['area'],
                                        'width' => $width,
                                        'length' => $length,
                                        'quantity' => $quantity,
                                        'selected_attributes' => $selectedAttributes,
                                        'attribute_quantities' => $attributeQuantities,
                                        'unit_price' => $quote['unit_price'],
                                        'subtotal' => $quote['subtotal'],
                                        'cost' => $quote['cost'],
                                        'profit' => $quote['profit'],
                                        'ordered_at' => $createdTime->toDateString(),
                                        'status' => $orderStatus,
                                        'pickup_status' => $orderPickupStatus,
                                        'pickup_date' => $orderPickupDate,
                                        'requires_design' => $requiresDesign,
                                        'design_mode' => $requiresDesign ? 'design_service' : 'file_ready',
                                        'design_fee' => '0.00',
                                        'design_status' => $designStatus,
                                        'design_approved_at' => $designApprovedAt,
                                        'priority' => $priority,
                                    ]
                                );

                                if ($order->wasRecentlyCreated && $material !== null) {
                                    $this->recordMovement(
                                        branchId: $branch->id,
                                        material: $material,
                                        type: 'usage',
                                        reason: 'bahan_cetak',
                                        referenceType: 'order',
                                        referenceId: $order->id,
                                        loggedAt: $loggedAt,
                                        added: 0.0,
                                        used: $isArea ? (float) $quote['area'] * $quantity : (float) $quantity,
                                        wasted: 0.0
                                    );
                                }

                                foreach ($selectedMaterials as $attribute) {
                                    if ($attribute->material_id === null || ! $order->wasRecentlyCreated) {
                                        continue;
                                    }

                                    $linkedMaterial = $attribute->material;
                                    $pivot = DB::table('attribute_product')
                                        ->where('product_id', $product->id)
                                        ->where('attribute_id', $attribute->id)
                                        ->first();
                                    $unit = $pivot?->pricing_unit ?? $attribute->pricing_unit;
                                    $usage = $pivot?->material_usage_per_unit ?? $attribute->material_usage_per_unit;
                                    $count = $attributeQuantities[$attribute->id];
                                    $used = $usage === null
                                        ? $count * $quantity
                                        : (float) $usage * $count * ($unit === 'per_m2' ? (float) $quote['area'] : $quantity);
                                    $this->recordMovement(
                                        branchId: $branch->id,
                                        material: $linkedMaterial,
                                        type: 'usage',
                                        reason: 'bahan_atribut',
                                        referenceType: 'order_attribute',
                                        referenceId: $order->id,
                                        loggedAt: $loggedAt,
                                        added: 0.0,
                                        used: $used,
                                        wasted: 0.0
                                    );
                                }

                                if ($material !== null && $simulation->random()->chance($simulation->wasteChance($code, $day))) {
                                    $waste = WastedMaterial::firstOrCreate(
                                        ['order_id' => $order->id],
                                        [
                                            'branch_id' => $branch->id,
                                            'logged_at' => $loggedAt,
                                            'material_id' => $material->id,
                                            'designer_id' => $designer->id,
                                            'operator_id' => $operator->id ?? null,
                                            'quantity' => 1 + $simulation->random()->int(0, 2),
                                            'unit_cost' => Decimal::money(MaterialPricing::effective($material->id, $branch->id, true)['cost']),
                                            'dimensions' => $material->dimensions,
                                            'notes' => 'Cetakan gagal, warna tidak presisi',
                                        ]
                                    );

                                    if ($waste->wasRecentlyCreated) {
                                        $this->recordMovement(
                                            branchId: $branch->id,
                                            material: $material,
                                            type: 'waste',
                                            reason: 'cetakan_gagal',
                                            referenceType: 'waste',
                                            referenceId: $waste->id,
                                            loggedAt: $loggedAt,
                                            added: 0.0,
                                            used: 0.0,
                                            wasted: (float) $waste->quantity
                                        );
                                        $this->recordScenarioAudit(
                                            $audit,
                                            $designer,
                                            AuditLogger::STOCK_USAGE,
                                            'Bahan cetak terbuang pada pesanan',
                                            $waste,
                                            $simulatedDate->copy()->setHour(15),
                                            $branch->id
                                        );
                                    }
                                }

                                $invoiceGrandTotal += (float) $quote['subtotal'];
                                $invoiceTotalCost += (float) $quote['cost'];
                                $invoiceTotalProfit += (float) $quote['profit'];
                            }

                            $discount = round($invoiceGrandTotal * $discountRate, 2);
                            $grandTotal = round($invoiceGrandTotal - $discount, 2);
                            $totalProfit = round($grandTotal - $invoiceTotalCost, 2);

                            $dpAmount = 0.0;
                            $receivable = $grandTotal;
                            $dpRate = $simulation->pick([0.3, 0.4, 0.5]);
                            $paymentMethod = $simulation->pickPaymentMethod();
                            $dpDate = null;
                            $paymentDate = null;

                            if ($hasFollowUp) {
                                $dpAmount = round($grandTotal * $dpRate, 2);
                                $receivable = round($grandTotal - $dpAmount, 2);
                                $downPayment = Payment::firstOrCreate(
                                    ['invoice_id' => $invoice->id, 'type' => 'down_payment'],
                                    [
                                        'branch_id' => $branch->id,
                                        'user_id' => $cashier->id,
                                        'amount' => Decimal::money($dpAmount),
                                        'cash_received' => $paymentMethod === 'Cash' ? Decimal::money($dpAmount) : null,
                                        'payment_method' => $paymentMethod,
                                        'type' => 'down_payment',
                                        'cashier_name' => $cashier->name,
                                    ]
                                );
                                if ($downPayment->wasRecentlyCreated) {
                                    $this->recordScenarioAudit(
                                        $audit,
                                        $cashier,
                                        AuditLogger::PAYMENT,
                                        'Pembayaran uang muka invoice '.$invoice->invoice_number,
                                        $downPayment,
                                        $createdTime,
                                        $branch->id
                                    );
                                }
                                $downPayment->forceFill([
                                    'created_at' => $createdTime,
                                    'updated_at' => $createdTime,
                                ])->saveQuietly();

                                $settlementTime = $createdTime->copy()->setTime(23, 59);
                                $settlement = Payment::firstOrCreate(
                                    ['invoice_id' => $invoice->id, 'type' => 'settlement'],
                                    [
                                        'branch_id' => $branch->id,
                                        'user_id' => $cashier->id,
                                        'amount' => Decimal::money($receivable),
                                        'cash_received' => $paymentMethod === 'Cash' ? Decimal::money($receivable) : null,
                                        'payment_method' => $paymentMethod,
                                        'type' => 'settlement',
                                        'cashier_name' => $cashier->name,
                                    ]
                                );
                                if ($settlement->wasRecentlyCreated) {
                                    $this->recordScenarioAudit(
                                        $audit,
                                        $cashier,
                                        AuditLogger::PAYMENT,
                                        'Pembayaran pelunasan invoice '.$invoice->invoice_number,
                                        $settlement,
                                        $settlementTime,
                                        $branch->id
                                    );
                                }
                                $settlement->forceFill([
                                    'created_at' => $settlementTime,
                                    'updated_at' => $settlementTime,
                                ])->saveQuietly();

                                $status = 2;
                                $receivable = 0.0;
                                $dpDate = $createdTime->toDateString();
                                $paymentDate = $createdTime->toDateString();
                            } elseif ($status === 2) {
                                $receivable = 0.0;
                                $paymentDate = $createdTime->toDateString();
                                $settlement = Payment::firstOrCreate(
                                    ['invoice_id' => $invoice->id, 'type' => 'settlement'],
                                    [
                                        'branch_id' => $branch->id,
                                        'user_id' => $cashier->id,
                                        'amount' => Decimal::money($grandTotal),
                                        'cash_received' => $paymentMethod === 'Cash' ? Decimal::money($grandTotal) : null,
                                        'payment_method' => $paymentMethod,
                                        'type' => 'settlement',
                                        'cashier_name' => $cashier->name,
                                    ]
                                );
                                if ($settlement->wasRecentlyCreated) {
                                    $this->recordScenarioAudit(
                                        $audit,
                                        $cashier,
                                        AuditLogger::PAYMENT,
                                        'Pembayaran pelunasan invoice '.$invoice->invoice_number,
                                        $settlement,
                                        $createdTime,
                                        $branch->id
                                    );
                                }
                                $settlement->forceFill([
                                    'created_at' => $createdTime,
                                    'updated_at' => $createdTime,
                                ])->saveQuietly();
                            } elseif ($status === 1) {
                                $dpAmount = round($grandTotal * $dpRate, 2);
                                $receivable = round($grandTotal - $dpAmount, 2);
                                $dpDate = $createdTime->toDateString();
                                $downPayment = Payment::firstOrCreate(
                                    ['invoice_id' => $invoice->id, 'type' => 'down_payment'],
                                    [
                                        'branch_id' => $branch->id,
                                        'user_id' => $cashier->id,
                                        'amount' => Decimal::money($dpAmount),
                                        'cash_received' => $paymentMethod === 'Cash' ? Decimal::money($dpAmount) : null,
                                        'payment_method' => $paymentMethod,
                                        'type' => 'down_payment',
                                        'cashier_name' => $cashier->name,
                                    ]
                                );
                                if ($downPayment->wasRecentlyCreated) {
                                    $this->recordScenarioAudit(
                                        $audit,
                                        $cashier,
                                        AuditLogger::PAYMENT,
                                        'Pembayaran uang muka invoice '.$invoice->invoice_number,
                                        $downPayment,
                                        $createdTime,
                                        $branch->id
                                    );
                                }
                                $downPayment->forceFill([
                                    'created_at' => $createdTime,
                                    'updated_at' => $createdTime,
                                ])->saveQuietly();
                            }

                            $invoice->update([
                                'status' => $status,
                                'discount' => Decimal::money($discount),
                                'grand_total' => Decimal::money($grandTotal),
                                'total_cost' => Decimal::money($invoiceTotalCost),
                                'total_profit' => Decimal::money($totalProfit),
                                'dp_amount' => Decimal::money($dpAmount),
                                'accounts_receivable' => Decimal::money($receivable),
                                'dp_date' => $dpDate,
                                'payment_date' => $paymentDate,
                            ]);
                        }
                    });
                }
            }

            $deletedProduct = $productModels[$simulation->softDeletedProduct];
            if ($deletedProduct->wasRecentlyCreated) {
                DB::transaction(function () use ($deletedProduct, $audit, $simulation): void {
                    $deletedProduct->delete();
                    $manager = User::query()
                        ->where('branch_id', $deletedProduct->branch_id)
                        ->where('role', 'manager')
                        ->first();
                    $this->recordScenarioAudit(
                        $audit,
                        $manager,
                        AuditLogger::DELETE,
                        'Produk dihapus: '.$deletedProduct->name,
                        $deletedProduct,
                        $simulation->startDate()->copy()->setHour(16),
                        $deletedProduct->branch_id
                    );
                });
            }
        } finally {
            if ($dispatcher !== null) {
                $connection->setEventDispatcher($dispatcher);
            }
        }
    }

    private function recordScenarioAudit(
        AuditLogger $audit,
        ?User $actor,
        string $action,
        string $description,
        ?Model $subject,
        Carbon $timestamp,
        string $branchId
    ): void {
        $audit->record($actor, $action, $description, $subject, [], $branchId)
            ->forceFill([
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])
            ->saveQuietly();
    }

    private function recordMovement(
        string $branchId,
        Material $material,
        string $type,
        string $reason,
        string $referenceType,
        string $referenceId,
        string $loggedAt,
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
                'logged_at' => $loggedAt,
            ],
            [
                'initial_stock' => Decimal::money($initialStock),
                'added_stock' => Decimal::money($added),
                'used_stock' => Decimal::money($used),
                'wasted_stock' => Decimal::money($wasted),
                'remaining_stock' => Decimal::money($remainingStock),
                'notes' => 'Stok historis percetakan',
            ]
        );

        if ($ledger->wasRecentlyCreated) {
            $stock->increment('current_stock', $added - $used - $wasted);
        }
    }
}
