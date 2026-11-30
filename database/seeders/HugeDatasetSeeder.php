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
use App\Services\QuotePricingService;
use App\Support\AttributeTypeBackfill;
use App\Support\Decimal;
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

        $anchorDate = (string) env('SEED_ANCHOR_DATE', self::ANCHOR_DATE);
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
                $categoriesMap[$key] = ProductCategory::firstOrCreate(
                    ['name' => $category['name']],
                    ['calculation_archetype' => $category['calculation_archetype']]
                );
            }

            $catalogProducts = PrintShopCatalog::products();
            $branchCodes = array_keys($branches);
            $productModels = [];
            $branchCatalogProducts = array_fill_keys($branchCodes, []);
            foreach ($catalogProducts as $index => $product) {
                $code = $branchCodes[$index % count($branchCodes)];
                $productModels[$product['name']] = Product::firstOrCreate(
                    ['name' => $product['name']],
                    [
                        'branch_id' => $branches[$code]->id,
                        'selling_unit' => $product['selling_unit'],
                        'product_category_id' => $categoriesMap[$product['category']]->id,
                        'price' => $product['price'],
                        'cost' => $product['cost'],
                        'requires_material' => $product['requires_material'],
                        'uses_attributes' => $product['uses_attributes'],
                    ]
                );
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

                foreach ($branches as $branch) {
                    MaterialBranchStock::firstOrCreate(
                        ['material_id' => $model->id, 'branch_id' => $branch->id],
                        ['current_stock' => $material['current_stock'], 'min_stock' => $material['min_stock']]
                    );
                }
            }

            foreach ($catalogProducts as $product) {
                $materialIds = array_map(
                    static fn (string $name): string => $materialModels[$name]->id,
                    $product['materials']
                );
                $productModels[$product['name']]->materials()->sync($materialIds);
            }

            AttributeTypeBackfill::run();

            $attributeModels = [];
            foreach ($branches as $code => $branch) {
                foreach (PrintShopCatalog::attributes() as $attribute) {
                    $attributeModels[$code][$attribute['name']] = Attribute::firstOrCreate(
                        ['branch_id' => $branch->id, 'name' => $attribute['name']],
                        [
                            'type' => $attribute['type'],
                            'price' => $attribute['price'],
                            'cost' => $attribute['cost'],
                            'material_id' => $attribute['material'] === null
                                ? null
                                : $materialModels[$attribute['material']]->id,
                            'is_active' => true,
                        ]
                    );
                }
            }

            $attributeTypeIds = AttributeType::query()
                ->whereIn('slug', ['finishing', 'cut', 'display'])
                ->pluck('id')
                ->all();

            foreach ($productModels as $product) {
                if (! $product->uses_attributes) {
                    continue;
                }

                $product->attributeTypes()->sync($attributeTypeIds);
                foreach ($attributeModels as $branchAttributes) {
                    $attributeIds = array_map(
                        static fn (Attribute $attribute): string => $attribute->id,
                        array_values($branchAttributes)
                    );
                    $product->compatibleAttributes()->syncWithoutDetaching($attributeIds);
                }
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

            $startDate = Carbon::parse(self::ANCHOR_DATE)->subDays($this->days - 1);
            $pricing = new QuotePricingService;

            $statuses = [2, 2, 2, 2, 2, 2, 2, 2, 1, 1, 0];
            $quantities = [1, 2, 5, 10, 20, 50];
            $areaQuantities = [1, 2, 3];
            $widths = [1, 2, 2.5, 3.0];
            $lengths = [2, 3, 4, 5];
            $fileNames = [
                'banner_promo.pdf', 'brosur_flyer.pdf', 'sticker_label.tiff',
                'kartu_nama_final.cdr', 'spanduk_warung.jpg', 'baliho_perumahan.png',
                'id_card_karyawan.pdf',
            ];
            $paymentMethods = ['Cash', 'Transfer', 'QRIS'];
            $purchaseQuantities = [100, 200, 400, 1000];
            $suppliers = ['CV Sinar Abadi', 'PT Kertas Nusantara', 'Toko Bangunan Jaya'];
            $expenses = [
                ['description' => 'Pembelian kertas HVS', 'category' => 'Bahan Baku'],
                ['description' => 'Pembayaran listrik toko', 'category' => 'Listrik & Air'],
                ['description' => 'Perbaikan mesin cetak', 'category' => 'Maintenance'],
                ['description' => 'Transport pengiriman pesanan', 'category' => 'Transport'],
                ['description' => 'Bahan pembersih toko', 'category' => 'Operasional'],
            ];
            $expenseAmounts = [25000, 50000, 75000, 100000, 125000];

            // shortcut: earlier batches stay committed on failure, traded for bounded PostgreSQL locks; upgrade only if all-or-nothing seeding is required.
            for ($day = 0; $day < $this->days; $day++) {
                $simulatedDate = $startDate->copy()->addDays($day);
                $loggedAt = $simulatedDate->toDateString();

                foreach ($branchCodes as $branchIndex => $code) {
                    DB::transaction(function () use (
                        $branches, $code, $branchIndex, $day, $staff, $branchCatalogProducts, $productModels,
                        $materialModels, $attributeModels, $customers, $simulatedDate, $loggedAt, $pricing,
                        $statuses, $quantities, $areaQuantities, $widths, $lengths, $fileNames,
                        $paymentMethods, $purchaseQuantities, $suppliers, $expenses, $expenseAmounts
                    ): void {
                        $branch = $branches[$code];

                        $purchase = Purchase::firstOrCreate(
                            ['branch_id' => $branch->id, 'idempotency_key' => "SEED-PUR-{$code}-{$day}"],
                            [
                                'user_id' => $staff[$code]['manager'][0]->id,
                                'purchased_at' => $simulatedDate->copy()->setHour(9)->toIso8601String(),
                                'supplier' => $suppliers[$day % count($suppliers)],
                                'total_amount' => '0.00',
                                'notes' => 'Pembelian bahan cetak berkala',
                            ]
                        );

                        $purchaseTotal = 0.0;
                        foreach (array_values($materialModels) as $materialIndex => $material) {
                            if (($materialIndex + $day + $branchIndex) % 3 !== 0) {
                                continue;
                            }

                            $quantity = $purchaseQuantities[($materialIndex + $day * 3 + $branchIndex) % count($purchaseQuantities)];
                            $unitCost = (float) $material->cost;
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
                            }
                        }
                        if ($purchase->wasRecentlyCreated) {
                            $purchase->update(['total_amount' => Decimal::money($purchaseTotal)]);
                        }

                        for ($exp = 1; $exp <= 2; $exp++) {
                            $expenseIndex = ($day * 2 + $branchIndex + $exp - 1) % count($expenses);
                            $expense = $expenses[$expenseIndex];
                            Expense::firstOrCreate(
                                [
                                    'branch_id' => $branch->id,
                                    'incurred_at' => $loggedAt,
                                    'description' => $expense['description'],
                                ],
                                [
                                    'amount' => Decimal::money($expenseAmounts[($day + $branchIndex + $exp) % count($expenseAmounts)]),
                                    'cashier_name' => $staff[$code]['manager'][0]->name,
                                    'type' => 'modal',
                                    'category' => $expense['category'],
                                ]
                            );
                        }

                        $invoiceCount = 18 + (($day * 3 + $branchIndex) % 8);
                        for ($inv = 1; $inv <= $invoiceCount; $inv++) {
                            $hour = 8 + (($day + $inv + $branchIndex) % 13);
                            $createdTime = $simulatedDate->copy()
                                ->setHour($hour)
                                ->setMinute(($day * 7 + $inv * 3 + $branchIndex) % 60);
                            $invoiceNumber = 'INV-'.$code.'-'.$createdTime->format('Ymd').'-'.str_pad((string) $inv, 4, '0', STR_PAD_LEFT);

                            if (Invoice::query()->where('invoice_number', $invoiceNumber)->exists()) {
                                continue;
                            }

                            $customer = $customers[($day * 11 + $inv * 5 + $branchIndex * 3) % count($customers)];
                            $designer = $staff[$code]['designer'][($day * 3 + $inv + $branchIndex) % 10];
                            $cashier = $staff[$code]['cashier'][($day + $inv * 2 + $branchIndex) % 10];
                            $status = $statuses[($day * 7 + $inv * 3 + $branchIndex) % count($statuses)];
                            $pickupStatus = $status === 2 && ($day + $inv + $branchIndex) % 10 < 9 ? 1 : 0;
                            $pickupDate = $pickupStatus === 1
                                ? $createdTime->copy()->addHours(2 + (($day + $inv) % 47))->toDateString()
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
                                    'deadline' => $createdTime->copy()->addDays(1 + (($day + $inv) % 3))->toDateString(),
                                    'pickup_status' => $pickupStatus,
                                    'pickup_date' => $pickupDate,
                                    'institution' => $customer->institution,
                                ]
                            );

                            $invoiceGrandTotal = 0.0;
                            $invoiceTotalCost = 0.0;
                            $invoiceTotalProfit = 0.0;
                            $itemCount = 1 + (($day + $inv * 2 + $branchIndex) % 3);

                            for ($item = 1; $item <= $itemCount; $item++) {
                                $branchCatalog = $branchCatalogProducts[$code];
                                $catalogProduct = $branchCatalog[($day * 7 + $inv * 5 + $item * 3 + $branchIndex) % count($branchCatalog)];
                                $product = $productModels[$catalogProduct['name']];
                                $materialNames = $catalogProduct['materials'];
                                $material = $materialNames === []
                                    ? null
                                    : $materialModels[$materialNames[($day + $inv + $item + $branchIndex) % count($materialNames)]];

                                $isArea = $product->selling_unit === 'm2';
                                $width = $isArea ? $widths[($day + $inv + $item) % count($widths)] : null;
                                $length = $isArea ? $lengths[($day + $inv + $item) % count($lengths)] : null;
                                $quantityPool = $isArea ? $areaQuantities : $quantities;
                                $quantity = $quantityPool[($day * 2 + $inv + $item + $branchIndex) % count($quantityPool)];

                                $selectedAttributes = [];
                                $attributeQuantities = [];
                                $selectedMaterials = [];

                                if ($product->uses_attributes) {
                                    if ($isArea) {
                                        $attribute = $attributeModels[$code]['Laminating Glossy'];
                                    } else {
                                        $branchAttributes = array_values($attributeModels[$code]);
                                        $attribute = $branchAttributes[($day * 3 + $inv * 2 + $item + $branchIndex) % count($branchAttributes)];
                                    }

                                    $selectedAttributes[] = $attribute->id;
                                    $attributeQuantities[$attribute->id] = 1 + (($day + $inv + $item + $branchIndex) % 3);
                                    $selectedMaterials[] = $attribute;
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
                                    : [0, 1, 2][($day + $inv + $item + $branchIndex) % 3];
                                $operator = $orderStatus > 0
                                    ? $staff[$code]['production'][($day + $inv + $item) % 10]
                                    : null;

                                $order = Order::firstOrCreate(
                                    [
                                        'invoice_id' => $invoice->id,
                                        'file_name' => $fileNames[($day * 3 + $inv * 2 + $item) % count($fileNames)].'_'.$item,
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
                                        'pickup_status' => $pickupStatus,
                                        'pickup_date' => $pickupDate,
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
                                    $this->recordMovement(
                                        branchId: $branch->id,
                                        material: $linkedMaterial,
                                        type: 'usage',
                                        reason: 'bahan_atribut',
                                        referenceType: 'order_attribute',
                                        referenceId: $order->id,
                                        loggedAt: $loggedAt,
                                        added: 0.0,
                                        used: $attributeQuantities[$attribute->id] * $quantity,
                                        wasted: 0.0
                                    );
                                }

                                if ($material !== null && ($day * 5 + $inv * 3 + $item + $branchIndex) % 37 === 0) {
                                    $waste = WastedMaterial::firstOrCreate(
                                        ['order_id' => $order->id],
                                        [
                                            'branch_id' => $branch->id,
                                            'logged_at' => $loggedAt,
                                            'material_id' => $material->id,
                                            'designer_id' => $designer->id,
                                            'operator_id' => $operator->id ?? null,
                                            'quantity' => 1 + (($day + $item) % 3),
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
                                    }
                                }

                                $invoiceGrandTotal += (float) $quote['subtotal'];
                                $invoiceTotalCost += (float) $quote['cost'];
                                $invoiceTotalProfit += (float) $quote['profit'];
                            }

                            $dpAmount = 0.0;
                            $receivable = $invoiceGrandTotal;
                            if ($status === 2) {
                                $receivable = 0.0;
                                Payment::firstOrCreate(
                                    ['invoice_id' => $invoice->id, 'type' => 'settlement'],
                                    [
                                        'branch_id' => $branch->id,
                                        'user_id' => $cashier->id,
                                        'amount' => Decimal::money($invoiceGrandTotal),
                                        'payment_method' => $paymentMethods[($day + $inv + $branchIndex) % count($paymentMethods)],
                                        'type' => 'settlement',
                                        'cashier_name' => $cashier->name,
                                    ]
                                )->forceFill([
                                    'created_at' => $createdTime,
                                    'updated_at' => $createdTime,
                                ])->saveQuietly();
                            } elseif ($status === 1) {
                                $dpRate = [0.3, 0.4, 0.5][($day + $inv + $branchIndex) % 3];
                                $dpAmount = round($invoiceGrandTotal * $dpRate, 2);
                                $receivable = round($invoiceGrandTotal - $dpAmount, 2);
                                Payment::firstOrCreate(
                                    ['invoice_id' => $invoice->id, 'type' => 'down_payment'],
                                    [
                                        'branch_id' => $branch->id,
                                        'user_id' => $cashier->id,
                                        'amount' => Decimal::money($dpAmount),
                                        'payment_method' => $paymentMethods[($day + $inv + $branchIndex) % count($paymentMethods)],
                                        'type' => 'down_payment',
                                        'cashier_name' => $cashier->name,
                                    ]
                                )->forceFill([
                                    'created_at' => $createdTime,
                                    'updated_at' => $createdTime,
                                ])->saveQuietly();
                            }

                            $invoice->update([
                                'grand_total' => Decimal::money($invoiceGrandTotal),
                                'total_cost' => Decimal::money($invoiceTotalCost),
                                'total_profit' => Decimal::money($invoiceTotalProfit),
                                'dp_amount' => Decimal::money($dpAmount),
                                'accounts_receivable' => Decimal::money($receivable),
                                'dp_date' => $status === 1 ? $createdTime->toDateString() : null,
                                'payment_date' => $status === 2 ? $createdTime->toDateString() : null,
                            ]);
                        }
                    });
                }
            }
        } finally {
            if ($dispatcher !== null) {
                $connection->setEventDispatcher($dispatcher);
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
