<?php

declare(strict_types=1);

namespace Tests\Feature;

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
use App\Models\StockLedger;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Queries\NetProfitQuery;
use App\Services\QuotePricingService;
use App\Support\Decimal;
use App\Support\ExpenseCategory;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HugeDatasetSeeder;
use Database\Seeders\MinimalUserSeeder;
use Database\Seeders\PrintShopCatalog;
use Database\Seeders\SeededRandom;
use Database\Seeders\SeedSimulation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use ReflectionMethod;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_original_path_produces_current_catalog_and_dated_transactions(): void
    {
        $today = now()->toDateString();

        $this->app->make(DatabaseSeeder::class)->seedOriginal();

        $this->assertSame(count(PrintShopCatalog::categories()), ProductCategory::query()->count());
        $this->assertSame(count(PrintShopCatalog::products()), Product::query()->count());
        $this->assertSame(count(PrintShopCatalog::materials()), Material::query()->count());
        $this->assertSame(count(PrintShopCatalog::attributes()), Attribute::query()->count());
        $this->assertTrue(Product::query()->where('selling_unit', 'm2')->exists());

        foreach (Product::query()->get() as $product) {
            $this->assertSame(1, preg_match('/^\d+\.\d{2}$/', Decimal::money($product->price)));
            $this->assertSame(1, preg_match('/^\d+\.\d{2}$/', Decimal::money($product->cost)));
            $this->assertIsBool($product->requires_material);
            $this->assertIsBool($product->uses_attributes);
            $this->assertGreaterThan(0.0, (float) $product->price);
            $this->assertNotSame(Decimal::money($product->price), Decimal::money($product->cost));
        }

        $this->assertFalse(Product::query()->where('name', 'Jasa Desain Logo')->sole()->requires_material);
        $this->assertTrue(Product::query()->where('name', 'DTF Print 60cm')->sole()->requires_material);
        $this->assertFalse(Product::query()->where('name', 'NOTA 1 Ply')->sole()->uses_attributes);

        $this->assertGreaterThan(0, DB::table('material_product')->count());
        $this->assertGreaterThan(0, DB::table('attribute_type_product')->count());
        $this->assertGreaterThan(0, DB::table('attribute_product')->count());
        $this->assertTrue(Attribute::query()->whereNotNull('material_id')->exists());

        foreach (Product::query()->where('requires_material', true)->get() as $product) {
            $this->assertTrue($product->materials()->exists());
        }

        $typeSlugs = AttributeType::query()->pluck('slug')->all();
        foreach (Attribute::query()->pluck('type')->all() as $type) {
            $this->assertContains($type, $typeSlugs);
        }

        foreach (DB::table('attribute_product')->get() as $link) {
            $product = Product::query()->findOrFail($link->product_id);
            $attribute = Attribute::query()->findOrFail($link->attribute_id);

            $this->assertContains($attribute->type, $product->attributeTypes()->pluck('slug')->all());
        }

        foreach (Customer::query()->get() as $customer) {
            $this->assertIsArray($customer->institutions);
            $this->assertNotEmpty($customer->institutions);
            $this->assertSame($customer->institutions[0], $customer->institution);
            $this->assertContains($customer->institution, Customer::INSTITUTIONS);
        }

        foreach (Invoice::query()->get() as $invoice) {
            $this->assertContains($invoice->institution, Customer::INSTITUTIONS);
        }

        foreach (Branch::query()->get() as $branch) {
            $this->assertSame('10.00', Decimal::money($branch->reseller_discount_percent));
        }

        $selectedOrder = Order::query()
            ->whereNotNull('width')
            ->whereNotNull('length')
            ->first();
        $this->assertNotNull($selectedOrder);
        $this->assertIsArray($selectedOrder->selected_attributes);
        $this->assertNotEmpty($selectedOrder->selected_attributes);
        $this->assertIsArray($selectedOrder->attribute_quantities);
        $this->assertNotEmpty($selectedOrder->attribute_quantities);

        foreach ($selectedOrder->selected_attributes as $attributeId) {
            $this->assertIsString($attributeId);
            $this->assertTrue(Attribute::query()->whereKey($attributeId)->exists());
        }

        foreach ($selectedOrder->attribute_quantities as $attributeId => $count) {
            $this->assertIsString($attributeId);
            $this->assertContains($attributeId, $selectedOrder->selected_attributes);
            $this->assertIsInt($count);
            $this->assertGreaterThan(0, $count);
        }

        $completedInvoice = Invoice::query()->where('status', 2)->sole();
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $completedInvoice->payment_date);
        $this->assertSame($today, $completedInvoice->payment_date);

        $downPaymentInvoices = Invoice::query()->where('status', 1)->get();
        $this->assertNotEmpty($downPaymentInvoices);
        foreach ($downPaymentInvoices as $invoice) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $invoice->dp_date);
            $this->assertSame($today, $invoice->dp_date);
        }

        foreach ([$completedInvoice->created_date, $completedInvoice->deadline, $completedInvoice->pickup_date, $selectedOrder->ordered_at] as $date) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $date);
        }

        $rawPaymentCreatedAt = DB::table('payments')->value('created_at');
        $this->assertNotNull($rawPaymentCreatedAt);
        $this->assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $rawPaymentCreatedAt);

        $branchMain = Branch::query()->where('name', 'Main Branch (Jakarta)')->sole();
        $report = (new NetProfitQuery)->get($branchMain->id, $today, $today);
        $this->assertTrue($report['invoices']->pluck('id')->contains($completedInvoice->id));
    }

    public function test_original_seeded_order_money_matches_quote_pricing_service(): void
    {
        $this->app->make(DatabaseSeeder::class)->seedOriginal();

        foreach (Order::query()->get() as $order) {
            $quote = (new QuotePricingService)->calculate([
                'product_id' => $order->product_id,
                'material_id' => $order->material_id,
                'branch_id' => $order->invoice->branch_id,
                'customer_type' => $order->customer_type,
                'quantity' => $order->quantity,
                'width' => $order->width ?? 0,
                'length' => $order->length ?? 0,
                'selected_attributes' => $order->selected_attributes,
                'attribute_quantities' => $order->attribute_quantities,
            ]);

            $this->assertSame($quote['unit_price'], Decimal::money($order->unit_price));
            $this->assertSame($quote['subtotal'], Decimal::money($order->subtotal));
            $this->assertSame($quote['cost'], Decimal::money($order->cost));
            $this->assertSame($quote['profit'], Decimal::money($order->profit));
        }

        foreach (Invoice::query()->get() as $invoice) {
            $this->assertEqualsWithDelta(
                (float) $invoice->orders()->sum('subtotal'),
                (float) $invoice->grand_total,
                0.01
            );
        }
    }

    public function test_original_seeder_reuses_masters_on_second_run(): void
    {
        $seeder = $this->app->make(DatabaseSeeder::class);
        $seeder->seedOriginal();

        $counts = fn (): array => [
            'categories' => ProductCategory::query()->count(),
            'products' => Product::query()->count(),
            'materials' => Material::query()->count(),
            'attributes' => Attribute::query()->count(),
            'customers' => Customer::query()->count(),
            'branches' => Branch::query()->count(),
            'stocks' => MaterialBranchStock::query()->count(),
            'tiers' => ProductQuantityDiscount::query()->count(),
        ];

        $before = $counts();
        $seeder->seedOriginal();

        $this->assertSame($before, $counts());
    }

    public function test_original_seeded_down_payment_invoice_has_matching_payment_row(): void
    {
        $this->app->make(DatabaseSeeder::class)->seedOriginal();

        $downPaymentInvoice = Invoice::query()->where('status', 1)->sole();
        $paidInvoice = Invoice::query()->where('status', 2)->sole();

        $this->assertSame(1, $downPaymentInvoice->payments()->where('type', 'down_payment')->count());
        $this->assertSame(
            Decimal::money($downPaymentInvoice->dp_amount),
            Decimal::money($downPaymentInvoice->payments()->where('type', 'down_payment')->sole()->amount)
        );
        $this->assertSame(1, $paidInvoice->payments()->where('type', 'settlement')->count());
        $this->assertSame(0, $paidInvoice->payments()->where('type', 'down_payment')->count());

        $dpBefore = Decimal::money($downPaymentInvoice->dp_amount);
        $receivableBefore = Decimal::money($downPaymentInvoice->accounts_receivable);
        $downPaymentInvoice->recalculatePayments();

        $this->assertSame($dpBefore, Decimal::money($downPaymentInvoice->dp_amount));
        $this->assertSame($receivableBefore, Decimal::money($downPaymentInvoice->accounts_receivable));
    }

    public function test_huge_seeder_default_days_is_thirty(): void
    {
        $constructor = new ReflectionMethod(HugeDatasetSeeder::class, '__construct');

        $this->assertSame(30, $constructor->getParameters()[0]->getDefaultValue());
    }

    public function test_from_environment_defaults_anchor_to_today(): void
    {
        $set = static function (string $key, string $value): void {
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        };
        $restore = static function (string $key, ?string $server, ?string $env, string|false $process): void {
            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }
            putenv($process === false ? $key : "{$key}={$process}");
        };

        $keys = ['SEED_DAYS', 'SEED_ANCHOR_DATE', 'SEED_RANDOM_SEED'];
        $originals = [];
        foreach ($keys as $key) {
            $originals[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        }

        $set('SEED_DAYS', '30');
        $set('SEED_RANDOM_SEED', (string) HugeDatasetSeeder::DEFAULT_SEED);
        unset($_SERVER['SEED_ANCHOR_DATE'], $_ENV['SEED_ANCHOR_DATE']);
        putenv('SEED_ANCHOR_DATE');

        try {
            $seeder = HugeDatasetSeeder::fromEnvironment();
            $this->assertSame(now()->toDateString(), $seeder->anchorDate);
            $this->assertSame(30, $seeder->days);
            $this->assertSame(HugeDatasetSeeder::DEFAULT_SEED, $seeder->seed);
        } finally {
            foreach ($keys as $key) {
                [$server, $env, $process] = $originals[$key];
                $restore($key, $server, $env, $process);
            }
        }
    }

    public function test_from_environment_rejects_invalid_seed_configuration(): void
    {
        $set = static function (string $key, string $value): void {
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        };
        $restore = static function (string $key, ?string $server, ?string $env, string|false $process): void {
            if ($server === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $server;
            }
            if ($env === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $env;
            }
            putenv($process === false ? $key : "{$key}={$process}");
        };

        foreach ([
            'SEED_DAYS' => '0',
            'SEED_ANCHOR_DATE' => 'not-a-date',
            'SEED_RANDOM_SEED' => 'abc',
        ] as $key => $value) {
            $server = $_SERVER[$key] ?? null;
            $env = $_ENV[$key] ?? null;
            $process = getenv($key);
            $set($key, $value);
            try {
                HugeDatasetSeeder::fromEnvironment();
                $this->fail("Expected InvalidArgumentException for {$key}");
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString($key, $exception->getMessage());
            } finally {
                $restore($key, $server, $env, $process);
            }
        }

        $keys = [
            'SEED_DAYS' => '2',
            'SEED_ANCHOR_DATE' => HugeDatasetSeeder::ANCHOR_DATE,
            'SEED_RANDOM_SEED' => (string) HugeDatasetSeeder::DEFAULT_SEED,
        ];
        $originals = [];
        foreach ($keys as $key => $value) {
            $originals[$key] = [
                $_SERVER[$key] ?? null,
                $_ENV[$key] ?? null,
                getenv($key),
            ];
            $set($key, $value);
        }
        try {
            $seeder = HugeDatasetSeeder::fromEnvironment();
            $this->assertSame(2, $seeder->days);
            $this->assertSame(HugeDatasetSeeder::ANCHOR_DATE, $seeder->anchorDate);
            $this->assertSame(HugeDatasetSeeder::DEFAULT_SEED, $seeder->seed);
        } finally {
            foreach (array_keys($keys) as $key) {
                [$server, $env, $process] = $originals[$key];
                $restore($key, $server, $env, $process);
            }
        }
    }

    public function test_huge_dataset_seeder_with_capped_days_produces_valid_structure(): void
    {
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();

        try {
            (new HugeDatasetSeeder(days: 3, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

            $roles = User::query()->distinct()->pluck('role')->all();
            foreach ($roles as $role) {
                $this->assertContains($role, ['owner', 'manager', 'cashier', 'designer', 'production']);
            }

            $this->assertSame(3, User::query()->where('role', 'owner')->count());
            $this->assertSame(3, User::query()->where('role', 'owner')->whereNull('branch_id')->count());
            $this->assertSame(count(PrintShopCatalog::branches()) * 3, User::query()->where('role', 'manager')->count());
            foreach (['cashier', 'designer', 'production'] as $role) {
                $this->assertSame(
                    count(PrintShopCatalog::branches()) * 10,
                    User::query()->where('role', $role)->count()
                );
            }

            $branchIds = Branch::query()->orderBy('code')->pluck('id')->all();
            $this->assertCount(count(PrintShopCatalog::branches()), $branchIds);
            foreach (User::query()->where('role', '!=', 'owner')->orderBy('email')->get() as $user) {
                $this->assertContains($user->branch_id, $branchIds);
            }

            $this->assertSame(count(PrintShopCatalog::products()) - 1, Product::query()->count());
            $this->assertSame(count(PrintShopCatalog::materials()), Material::query()->count());
            $this->assertSame(
                count(PrintShopCatalog::attributes()) * count(PrintShopCatalog::branches()),
                Attribute::query()->count()
            );
            $this->assertSame(count(PrintShopCatalog::customers()), Customer::query()->count());

            foreach (Product::query()->orderBy('name')->limit(5)->get() as $product) {
                $this->assertSame(1, preg_match('/^\d+\.\d{2}$/', Decimal::money($product->price)));
                $this->assertSame(1, preg_match('/^\d+\.\d{2}$/', Decimal::money($product->cost)));
                $this->assertIsBool($product->requires_material);
                $this->assertIsBool($product->uses_attributes);
            }

            foreach (Product::query()->where('requires_material', true)->orderBy('name')->get() as $product) {
                $this->assertTrue($product->materials()->exists());
            }

            foreach (Product::query()->where('uses_attributes', true)->orderBy('name')->limit(7)->get() as $product) {
                $linkedBranchIds = $product->compatibleAttributes()->pluck('branch_id')->unique()->all();
                foreach ($branchIds as $branchId) {
                    $this->assertContains($branchId, $linkedBranchIds);
                }
            }

            foreach (Branch::query()->orderBy('code')->get() as $branch) {
                $this->assertSame('10.00', Decimal::money($branch->reseller_discount_percent));
            }

            foreach (Customer::query()->orderBy('phone')->limit(5)->get() as $customer) {
                $this->assertIsArray($customer->institutions);
                $this->assertNotEmpty($customer->institutions);
                $this->assertSame($customer->institutions[0], $customer->institution);
                $this->assertContains($customer->institution, Customer::INSTITUTIONS);
            }

            foreach (Invoice::query()->orderBy('invoice_number')->limit(5)->get() as $invoice) {
                $this->assertContains($invoice->institution, Customer::INSTITUTIONS);
            }

            $firstOrders = Order::query()
                ->join('invoices', 'invoices.id', '=', 'orders.invoice_id')
                ->orderBy('invoices.invoice_number')
                ->limit(5)
                ->get(['orders.*']);
            $this->assertCount(5, $firstOrders);

            foreach ($firstOrders as $order) {
                $quote = (new QuotePricingService)->calculate([
                    'product_id' => $order->product_id,
                    'material_id' => $order->material_id,
                    'branch_id' => $order->invoice->branch_id,
                    'customer_type' => $order->customer_type,
                    'quantity' => $order->quantity,
                    'width' => $order->width ?? 0,
                    'length' => $order->length ?? 0,
                    'selected_attributes' => $order->selected_attributes,
                    'attribute_quantities' => $order->attribute_quantities,
                ]);

                $this->assertSame($quote['unit_price'], Decimal::money($order->unit_price));
                $this->assertSame($quote['subtotal'], Decimal::money($order->subtotal));
                $this->assertSame($quote['cost'], Decimal::money($order->cost));
                $this->assertSame($quote['profit'], Decimal::money($order->profit));
            }

            $selectedOrder = Order::query()
                ->join('invoices', 'invoices.id', '=', 'orders.invoice_id')
                ->whereNotNull('orders.width')
                ->whereNotNull('orders.length')
                ->orderBy('invoices.invoice_number')
                ->get(['orders.*'])
                ->first();
            $this->assertNotNull($selectedOrder);
            $this->assertIsArray($selectedOrder->selected_attributes);
            $this->assertNotEmpty($selectedOrder->selected_attributes);
            $this->assertIsArray($selectedOrder->attribute_quantities);
            $this->assertNotEmpty($selectedOrder->attribute_quantities);

            foreach ($selectedOrder->selected_attributes as $attributeId) {
                $this->assertIsString($attributeId);
                $this->assertTrue(Attribute::query()->whereKey($attributeId)->exists());
            }

            foreach ($selectedOrder->attribute_quantities as $attributeId => $count) {
                $this->assertIsString($attributeId);
                $this->assertContains($attributeId, $selectedOrder->selected_attributes);
                $this->assertIsInt($count);
                $this->assertGreaterThan(0, $count);
            }

            foreach (Order::query()->whereNotNull('selected_attributes')->orderBy('id')->limit(5)->get() as $order) {
                $allowedIds = $order->product
                    ->compatibleAttributes()
                    ->where('attributes.branch_id', $order->invoice->branch_id)
                    ->pluck('attributes.id')
                    ->all();

                foreach ($order->selected_attributes as $attributeId) {
                    $this->assertContains($attributeId, $allowedIds);
                }
            }

            $dates = [];
            foreach (Invoice::query()->orderBy('invoice_number')->limit(5)->get() as $invoice) {
                foreach ([$invoice->created_date, $invoice->deadline, $invoice->pickup_date, $invoice->dp_date, $invoice->payment_date] as $date) {
                    if ($date !== null) {
                        $dates[] = $date;
                    }
                }
            }

            foreach (Order::query()->orderBy('id')->limit(5)->get() as $order) {
                foreach ([$order->ordered_at, $order->pickup_date] as $date) {
                    if ($date !== null) {
                        $dates[] = $date;
                    }
                }
            }

            foreach (Expense::query()->orderBy('id')->limit(5)->get() as $expense) {
                $dates[] = $expense->incurred_at;
            }

            foreach (WastedMaterial::query()->orderBy('id')->limit(5)->get() as $waste) {
                $dates[] = $waste->logged_at;
            }

            foreach (StockLedger::query()->orderBy('id')->limit(5)->get() as $ledger) {
                $dates[] = $ledger->logged_at;
            }

            $this->assertNotEmpty($dates);
            foreach ($dates as $date) {
                $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $date);
            }

            $rawPaymentCreatedAt = DB::table('payments')->value('created_at');
            $this->assertNotNull($rawPaymentCreatedAt);
            $this->assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $rawPaymentCreatedAt);
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }

        $this->assertSame($dispatcher, $connection->getEventDispatcher());
    }

    private function clearSeededTables(): void
    {
        foreach ([
            'stock_ledgers', 'wasted_materials', 'purchase_items', 'purchases', 'payments',
            'orders', 'invoices', 'expenses', 'material_branch_stock', 'attribute_product',
            'attribute_type_product', 'material_product', 'attributes',
            'product_quantity_discounts', 'products', 'materials', 'product_categories',
            'customers', 'users', 'attribute_types', 'branches',
        ] as $table) {
            DB::table($table)->delete();
        }
    }

    private function snapshotBusinessFields(): array
    {
        return [
            'branches' => Branch::query()->orderBy('code')->orderBy('id')->get(['code', 'name', 'phone'])->toArray(),
            'users' => User::query()->orderBy('email')->orderBy('id')->get(['email', 'role'])->toArray(),
            'products' => Product::query()->orderBy('name')->orderBy('id')->get(['name', 'selling_unit', 'price', 'cost'])->toArray(),
            'materials' => Material::query()->orderBy('name')->orderBy('id')->get(['name', 'unit', 'price', 'cost'])->toArray(),
            'attributes' => Attribute::query()->orderBy('name')->orderBy('id')->get(['name', 'type', 'price'])->toArray(),
            'customers' => Customer::query()->orderBy('phone')->orderBy('id')->get(['name', 'phone', 'institution'])->toArray(),
            'invoices' => Invoice::query()->orderBy('invoice_number')->orderBy('id')->get(['invoice_number', 'status', 'grand_total', 'total_cost', 'total_profit'])->toArray(),
            'orders' => Order::query()
                ->join('invoices', 'invoices.id', '=', 'orders.invoice_id')
                ->orderBy('invoices.invoice_number')
                ->orderBy('orders.id')
                ->get([
                    'invoices.invoice_number', 'orders.unit_price', 'orders.subtotal', 'orders.cost',
                    'orders.profit', 'orders.reseller_discount_percent', 'orders.quantity_discount_percent',
                    'orders.discount_amount', 'orders.quantity', 'orders.status',
                ])->toArray(),
            'payments' => Payment::query()->orderBy('amount')->orderBy('id')->get(['amount', 'payment_method', 'type'])->toArray(),
            'ledgers' => StockLedger::query()->orderBy('logged_at')->orderBy('id')->get(['logged_at', 'type', 'added_stock', 'used_stock', 'wasted_stock'])->toArray(),
        ];
    }

    public function test_huge_seeder_second_run_is_a_no_op(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $this->clearSeededTables();
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $before = $this->snapshotBusinessFields();
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $this->assertSame($before, $this->snapshotBusinessFields());
        $this->assertSame(3, User::query()->where('role', 'owner')->count());
    }

    public function test_huge_seeder_business_fields_are_deterministic_for_same_days(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $first = $this->snapshotBusinessFields();

        $this->clearSeededTables();

        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $this->assertSame($first, $this->snapshotBusinessFields());
    }

    public function test_huge_same_seed_reproduces_snapshot_and_different_seed_diverges(): void
    {
        $base = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        $wipe = static function (): void {
            foreach ([
                'stock_ledgers', 'wasted_materials', 'purchase_items', 'purchases', 'payments',
                'orders', 'invoices', 'expenses', 'material_branch_stock', 'attribute_product',
                'attribute_type_product', 'material_product', 'attributes', 'activity_logs',
                'product_quantity_discounts', 'products', 'materials', 'product_categories',
                'customers', 'users', 'attribute_types', 'branches',
            ] as $table) {
                DB::table($table)->delete();
            }
        };

        (new HugeDatasetSeeder(...$base))->run();
        $first = $this->snapshotBusinessFields();
        $wipe();
        (new HugeDatasetSeeder(...$base))->run();
        $this->assertSame($first, $this->snapshotBusinessFields());

        $wipe();
        (new HugeDatasetSeeder(...['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => 20260202]))->run();
        $this->assertNotSame($first, $this->snapshotBusinessFields());
    }

    public function test_huge_seeder_uses_fixed_anchor_date(): void
    {
        (new HugeDatasetSeeder(days: 1, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $invoice = Invoice::query()->orderBy('invoice_number')->firstOrFail();
        $anchor = Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE);

        $this->assertSame($anchor->toDateString(), $invoice->created_date);
        $this->assertStringContainsString($anchor->format('Ymd'), $invoice->invoice_number);
    }

    public function test_huge_invoice_numbers_continue_across_days(): void
    {
        $args = [
            'days' => 2,
            'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE,
            'seed' => HugeDatasetSeeder::DEFAULT_SEED,
        ];
        (new HugeDatasetSeeder(...$args))->run();

        foreach (Branch::query()->pluck('code') as $code) {
            $sequences = Invoice::query()
                ->join('branches', 'branches.id', '=', 'invoices.branch_id')
                ->where('branches.code', $code)
                ->orderBy('invoices.created_date')
                ->pluck('invoices.invoice_number')
                ->map(static fn (string $number): int => (int) substr($number, -4))
                ->all();

            $this->assertGreaterThan(1, count($sequences));
            sort($sequences);
            $this->assertSame(range(1, count($sequences)), $sequences);
        }
    }

    public function test_huge_seeder_named_anchor_date_shifts_transaction_dates(): void
    {
        $anchor = '2024-06-15';
        (new HugeDatasetSeeder(days: 1, anchorDate: $anchor, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $this->assertSame([$anchor], Invoice::query()->pluck('created_date')->unique()->values()->all());
        $this->assertSame([$anchor], Expense::query()->pluck('incurred_at')->unique()->values()->all());
        $this->assertStringContainsString(
            '20240615',
            Invoice::query()->orderBy('invoice_number')->firstOrFail()->invoice_number
        );
    }

    public function test_huge_seeded_reseller_lines_use_exact_reseller_string(): void
    {
        (new HugeDatasetSeeder(days: 3, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $resellerOrders = Order::query()->where('customer_type', 'Reseller')->get();
        $this->assertNotEmpty($resellerOrders);
        foreach ($resellerOrders as $order) {
            $this->assertSame('10.00', Decimal::money($order->reseller_discount_percent));
        }
        $this->assertSame(0, Order::query()->where('customer_type', 'Mitra')->count());
    }

    public function test_seeded_expenses_use_canonical_categories(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $this->assertGreaterThan(0, Expense::query()->count());
        $this->assertSame(0, Expense::query()->whereNotIn('category', ExpenseCategory::VALUES)->count());
    }

    public function test_huge_attribute_linked_material_consumption_uses_count_times_quantity_for_all_units(): void
    {
        (new HugeDatasetSeeder(days: 3, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $expected = 0.0;
        $nonAreaOrders = 0;

        foreach (Order::query()->get() as $order) {
            $isArea = $order->product->selling_unit === 'm2';

            foreach ($order->attribute_quantities as $attributeId => $count) {
                $attribute = Attribute::query()->findOrFail($attributeId);
                if ($attribute->name === 'Laminating Glossy') {
                    $expected += $count * $order->quantity;
                    if (! $isArea) {
                        $nonAreaOrders++;
                    }
                }
            }
        }
        $this->assertGreaterThan(0.0, $expected);
        $this->assertGreaterThan(0, $nonAreaOrders);

        $linkedMaterialId = Material::query()->where('name', 'Laminating Cair')->sole()->id;
        $actual = (float) StockLedger::query()
            ->where('material_id', $linkedMaterialId)
            ->where('type', 'usage')
            ->sum('used_stock');

        $this->assertEqualsWithDelta($expected, $actual, 0.01);
    }

    public function test_huge_seeded_ledger_reference_ids_are_uuids(): void
    {
        (new HugeDatasetSeeder(days: 3, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $referenceIds = StockLedger::query()->whereNotNull('reference_id')->pluck('reference_id')->all();
        $this->assertNotEmpty($referenceIds);

        foreach ($referenceIds as $referenceId) {
            $this->assertTrue(Uuid::isValid((string) $referenceId), "Invalid UUID: {$referenceId}");
        }
    }

    public function test_huge_seeded_payment_created_at_uses_anchor_date(): void
    {
        $days = 3;
        (new HugeDatasetSeeder(days: $days, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $anchor = Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE);
        $start = $anchor->copy()->subDays($days - 1)->toDateString();
        $end = $anchor->toDateString();
        $payments = Payment::query()->with('invoice')->get();
        $this->assertNotEmpty($payments);

        foreach ($payments as $payment) {
            $paymentDate = Carbon::parse($payment->created_at)->toDateString();

            $this->assertSame($payment->invoice->created_date, $paymentDate);
            $this->assertGreaterThanOrEqual($start, $paymentDate);
            $this->assertLessThanOrEqual($end, $paymentDate);
        }
    }

    public function test_huge_ledger_rows_reconcile_with_branch_stock(): void
    {
        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        foreach (MaterialBranchStock::query()->get() as $stock) {
            $materialName = Material::query()->findOrFail($stock->material_id)->name;
            $branchCode = Branch::query()->findOrFail($stock->branch_id)->code;
            $baseStock = $simulation->baseStock($branchCode, $materialName);
            $ledgers = StockLedger::query()
                ->where('branch_id', $stock->branch_id)
                ->where('material_id', $stock->material_id);

            $this->assertEqualsWithDelta(
                $baseStock + (float) $ledgers->sum('added_stock')
                    - (float) $ledgers->sum('used_stock') - (float) $ledgers->sum('wasted_stock'),
                (float) $stock->current_stock,
                0.01
            );
        }
    }

    public function test_huge_cost_override_purchase_diverges_without_changing_global_cost(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(...$args))->run();

        $material = Material::query()->where('name', $simulation->costOverrideMaterial)->sole();
        $branch = Branch::query()->where('code', $simulation->costOverrideCode)->sole();
        $stock = MaterialBranchStock::query()->where('material_id', $material->id)->where('branch_id', $branch->id)->sole();

        $this->assertSame(Decimal::money(round((float) $material->cost * 1.12, 2)), Decimal::money($stock->cost));
        $this->assertSame(Decimal::money(PrintShopCatalog::materials()[array_search($simulation->costOverrideMaterial, array_column(PrintShopCatalog::materials(), 'name'), true)]['cost']), Decimal::money($material->cost));
    }

    public function test_huge_low_stock_pair_starts_below_minimum_and_ledger_reconciles(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(...$args))->run();

        $material = Material::query()->where('name', $simulation->lowStockMaterial)->sole();
        $branch = Branch::query()->where('code', $simulation->lowStockCode)->sole();
        $stock = MaterialBranchStock::query()->where('material_id', $material->id)->where('branch_id', $branch->id)->sole();
        $ledger = StockLedger::query()->where('material_id', $material->id)->where('branch_id', $branch->id);

        $this->assertLessThan((float) $stock->min_stock, (float) $stock->current_stock);
        $this->assertGreaterThanOrEqual(0.0, (float) $stock->current_stock);
        $this->assertEqualsWithDelta(
            $simulation->baseStock($simulation->lowStockCode, $simulation->lowStockMaterial)
                + (float) $ledger->sum('added_stock') - (float) $ledger->sum('used_stock') - (float) $ledger->sum('wasted_stock'),
            (float) $stock->current_stock,
            0.01
        );
    }

    public function test_huge_deactivated_attribute_is_never_selected_by_orders(): void
    {
        $simulation = new SeedSimulation(3, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(...['days' => 3, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED]))->run();

        $attribute = Attribute::query()
            ->select('attributes.*')
            ->join('branches', 'branches.id', '=', 'attributes.branch_id')
            ->where('branches.code', $simulation->deactivatedAttributeCode)
            ->where('attributes.name', $simulation->deactivatedAttributeName)
            ->sole();

        $this->assertFalse($attribute->is_active);
        foreach (Order::query()->pluck('selected_attributes') as $selected) {
            $this->assertNotContains($attribute->id, $selected ?? []);
        }
    }

    public function test_huge_soft_deleted_product_is_never_ordered_and_reseed_accumulates_trash(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(...$args))->run();

        $product = Product::withTrashed()->where('name', $simulation->softDeletedProduct)->sole();
        $this->assertNotNull($product->deleted_at);
        $this->assertSame(0, Order::query()->where('product_id', $product->id)->count());

        $active = Product::query()->count();
        $trashed = Product::onlyTrashed()->where('name', $simulation->softDeletedProduct)->count();
        (new HugeDatasetSeeder(...$args))->run();

        $this->assertSame($active, Product::query()->count());
        $this->assertSame($trashed + 1, Product::onlyTrashed()->where('name', $simulation->softDeletedProduct)->count());
    }

    public function test_huge_seeded_stock_never_falls_below_zero(): void
    {
        (new HugeDatasetSeeder(anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $negativeStocks = [];
        foreach (MaterialBranchStock::query()->get() as $stock) {
            if ((float) $stock->current_stock < 0.0) {
                $materialName = Material::query()->findOrFail($stock->material_id)->name;
                $negativeStocks[] = $materialName.'@'.$stock->branch_id.'='.$stock->current_stock;
            }
        }

        $this->assertSame([], $negativeStocks);
    }

    public function test_huge_ledger_remaining_stock_tracks_running_balance(): void
    {
        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $checked = 0;

        foreach (MaterialBranchStock::query()->get() as $stock) {
            $materialName = Material::query()->findOrFail($stock->material_id)->name;
            $branchCode = Branch::query()->findOrFail($stock->branch_id)->code;
            $running = $simulation->baseStock($branchCode, $materialName);

            $ledgers = StockLedger::query()
                ->where('branch_id', $stock->branch_id)
                ->where('material_id', $stock->material_id)
                ->orderBy('id')
                ->get();
            if ($ledgers->isEmpty()) {
                continue;
            }
            $checked++;

            foreach ($ledgers as $ledger) {
                $this->assertEqualsWithDelta($running, (float) $ledger->initial_stock, 0.01);

                $running += (float) $ledger->added_stock
                    - (float) $ledger->used_stock
                    - (float) $ledger->wasted_stock;

                $this->assertEqualsWithDelta($running, (float) $ledger->remaining_stock, 0.01);
            }

            $this->assertEqualsWithDelta($running, (float) $stock->current_stock, 0.01);
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_huge_reseed_does_not_reuse_soft_deleted_natural_key(): void
    {
        $args = ['days' => 1, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        $simulation = new SeedSimulation(1, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        $active = count(PrintShopCatalog::products()) - 1;

        (new HugeDatasetSeeder(...$args))->run();
        $this->assertSame($active, Product::query()->count());
        $this->assertSame(0, Product::query()->where('name', $simulation->softDeletedProduct)->count());

        (new HugeDatasetSeeder(...$args))->run();
        $this->assertSame($active, Product::query()->count());
        $this->assertSame(0, Product::query()->where('name', $simulation->softDeletedProduct)->count());
    }

    public function test_minimal_user_seeder_creates_one_user_per_valid_role_with_branch_scope(): void
    {
        $this->seed(MinimalUserSeeder::class);

        $this->assertSame(5, User::query()->count());

        $roles = User::query()->pluck('role')->all();
        $expectedRoles = ['owner', 'manager', 'cashier', 'designer', 'production'];
        sort($roles);
        sort($expectedRoles);
        $this->assertSame($expectedRoles, $roles);

        $this->assertNull(User::query()->where('role', 'owner')->sole()->branch_id);

        $branchId = Branch::sole()->id;
        foreach (['manager', 'cashier', 'designer', 'production'] as $role) {
            $user = User::query()->where('role', $role)->sole();
            $this->assertNotNull($user->branch_id);
            $this->assertSame($branchId, $user->branch_id);
        }
    }

    public function test_print_shop_catalog_data_is_realistic_and_pricing_safe(): void
    {
        $units = ['m2', 'pcs', 'lembar', 'roll', 'kg', 'liter', 'batang'];

        $this->assertCount(11, PrintShopCatalog::categories());
        $this->assertSame('surface_area', PrintShopCatalog::categories()['Large Format']['calculation_archetype']);

        $products = PrintShopCatalog::products();
        $this->assertGreaterThanOrEqual(30, count($products));
        foreach ($products as $product) {
            $this->assertContains($product['selling_unit'], $units);
            $this->assertArrayHasKey($product['category'], PrintShopCatalog::categories());
            $this->assertGreaterThan((float) $product['cost'], (float) $product['price']);
            $this->assertSame(1, preg_match('/^\d+\.\d{2}$/', Decimal::money($product['price'])));
            if ($product['requires_material']) {
                $this->assertNotEmpty($product['materials']);
            } else {
                $this->assertSame([], $product['materials']);
            }
        }

        $materials = PrintShopCatalog::materials();
        $this->assertGreaterThanOrEqual(13, count($materials));
        foreach ($materials as $material) {
            $this->assertContains($material['unit'], $units);
            $this->assertNotSame('', $material['dimensions']);
            $this->assertGreaterThan((float) $material['cost'], (float) $material['price']);
        }
        $materialNames = array_column($materials, 'name');

        $attributes = PrintShopCatalog::attributes();
        $this->assertGreaterThanOrEqual(12, count($attributes));
        foreach ($attributes as $attribute) {
            $this->assertContains($attribute['type'], ['finishing', 'cut', 'display']);
            if ($attribute['type'] === 'finishing') {
                $this->assertGreaterThan(0.0, (float) $attribute['price']);
            }
            if ($attribute['material'] !== null) {
                $this->assertContains($attribute['material'], $materialNames);
            }
        }

        $tiers = PrintShopCatalog::quantityDiscounts();
        foreach ([
            ['product' => 'Kartu Nama 4x6 Full Colour', 'min_qty' => 100, 'discount_percent' => 5],
            ['product' => 'Kartu Nama 4x6 Full Colour', 'min_qty' => 500, 'discount_percent' => 10],
            ['product' => 'Kartu Nama 4x6 Full Colour', 'min_qty' => 1000, 'discount_percent' => 15],
            ['product' => 'Brosur A5 Full Colour', 'min_qty' => 100, 'discount_percent' => 5],
            ['product' => 'Brosur A5 Full Colour', 'min_qty' => 500, 'discount_percent' => 10],
        ] as $tier) {
            $this->assertContains($tier, $tiers);
        }

        foreach (PrintShopCatalog::customers() as $customer) {
            $this->assertStringNotContainsString('Example', $customer['name'].' '.$customer['address']);
            $this->assertStringStartsNotWith('Customer ', $customer['name']);
            $this->assertContains($customer['institution'], Customer::INSTITUTIONS);
            $this->assertSame($customer['institutions'][0], $customer['institution']);
        }
        $this->assertTrue(collect(PrintShopCatalog::customers())->pluck('name')->contains('PT Nusantara Jaya'));
        $this->assertTrue(collect(PrintShopCatalog::customers())->pluck('name')->contains('Sekolah Cendekia'));

        $this->assertArrayHasKey('JKT', PrintShopCatalog::branches());
        $this->assertSame('Main Branch (Jakarta)', PrintShopCatalog::branches()['JKT']['name']);
        $this->assertStringContainsString('Kp. Sawah Menes', PrintShopCatalog::branches()['JKT']['address']);
        $this->assertSame('087871577167', PrintShopCatalog::branches()['JKT']['phone']);

        foreach (PrintShopCatalog::users() as $user) {
            $this->assertStringEndsWith('@alja.com', $user['email']);
            $this->assertContains($user['role'], ['owner', 'manager', 'cashier', 'designer', 'production']);
        }
        $this->assertNotEmpty(PrintShopCatalog::staffNames());
    }

    public function test_seeded_random_is_reproducible_and_rejects_invalid_input(): void
    {
        $first = new SeededRandom(20260101);
        $second = new SeededRandom(20260101);
        $drawsA = array_map(static fn (): int => $first->int(1, 100), range(1, 20));
        $drawsB = array_map(static fn (): int => $second->int(1, 100), range(1, 20));
        $this->assertSame($drawsA, $drawsB);

        $this->assertSame('b', (new SeededRandom(7))->weighted(['a' => 0, 'b' => 1]));
        $this->assertTrue((new SeededRandom(7))->chance(100));
        $this->assertFalse((new SeededRandom(7))->chance(0));

        foreach ([
            static fn () => (new SeededRandom(1))->pick([]),
            static fn () => (new SeededRandom(1))->chance(101),
            static fn () => (new SeededRandom(1))->weighted([]),
            static fn () => (new SeededRandom(1))->weighted(['a' => -1]),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_seeded_random_interleaved_instances_advance_independent_streams(): void
    {
        $single = new SeededRandom(7);
        $sequential = array_map(static fn (): int => $single->int(1, 100), range(1, 6));

        $first = new SeededRandom(7);
        $second = new SeededRandom(7);
        $interleaved = [];
        for ($i = 0; $i < 3; $i++) {
            $interleaved[] = $first->int(1, 100);
            $interleaved[] = $second->int(1, 100);
        }

        $this->assertSame([
            $sequential[0], $sequential[0],
            $sequential[1], $sequential[1],
            $sequential[2], $sequential[2],
        ], $interleaved);
    }

    public function test_huge_simulation_targets_are_stable_per_seed_and_cover_all_scenarios(): void
    {
        $args = [2, HugeDatasetSeeder::ANCHOR_DATE, 20260101];
        $a = new SeedSimulation(...$args);
        $b = new SeedSimulation(...$args);

        foreach (['costOverrideCode', 'costOverrideMaterial', 'lowStockCode', 'lowStockMaterial',
            'deactivatedAttributeCode', 'deactivatedAttributeName', 'softDeletedProduct',
            'discountCode', 'wasteSpikeCode', 'wasteSpikeDay'] as $property) {
            $this->assertSame($a->{$property}, $b->{$property});
        }

        $this->assertSame('INV-JKT-20260101-0007', $a->invoiceNumber('JKT', 7, '20260101'));
        $this->assertSame('INV-JKT-20260101-0007', $a->invoiceNumber('JKT', 7));
        $this->assertSame('2025-12-31', $a->startDate()->toDateString());
        $this->assertNotSame('Laminating Glossy', $a->deactivatedAttributeName);
        $this->assertSame(35, $a->wasteChance($a->wasteSpikeCode, $a->wasteSpikeDay));
        $this->assertSame(3, $a->wasteChance('ZZZ', 99));
        $this->assertSame(0.10, $a->invoiceDiscount($a->discountCode, 1));
        $this->assertFalse($a->hasFollowUpSettlement($a->discountCode, 1));
    }

    public function test_huge_discounted_invoice_math_and_payment_match(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        (new HugeDatasetSeeder(...$args))->run();
        $invoice = Invoice::query()->where('discount', '>', 0)->firstOrFail();

        $this->assertEqualsWithDelta(0.10 * (float) $invoice->orders()->sum('subtotal'), (float) $invoice->discount, 0.01);
        $this->assertEqualsWithDelta((float) $invoice->orders()->sum('subtotal') - (float) $invoice->discount, (float) $invoice->grand_total, 0.01);
        $this->assertEqualsWithDelta((float) $invoice->grand_total - (float) $invoice->total_cost, (float) $invoice->total_profit, 0.01);
        $this->assertEqualsWithDelta((float) $invoice->grand_total, (float) $invoice->payments()->sum('amount'), 0.01);
    }

    public function test_huge_down_payment_then_settlement_reaches_paid_state(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        (new HugeDatasetSeeder(...$args))->run();
        $invoice = Invoice::query()->whereHas('payments', null, '=', 2)->firstOrFail();

        $downPayment = $invoice->payments()->where('type', 'down_payment')->sole();
        $settlement = $invoice->payments()->where('type', 'settlement')->sole();

        $this->assertSame(2, $invoice->status);
        $this->assertSame(1, $invoice->pickup_status);
        $this->assertEqualsWithDelta((float) $downPayment->amount, (float) $invoice->dp_amount, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $invoice->accounts_receivable, 0.01);
        $this->assertNotNull($invoice->payment_date);
        $this->assertSame($invoice->created_date, Carbon::parse($downPayment->created_at)->toDateString());
        $this->assertSame($invoice->created_date, Carbon::parse($settlement->created_at)->toDateString());
        $this->assertLessThanOrEqual($settlement->created_at, $downPayment->created_at);

        $invoice->recalculatePayments();
        $this->assertEqualsWithDelta((float) $downPayment->amount, (float) $invoice->dp_amount, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $invoice->accounts_receivable, 0.01);
        $this->assertSame(2, $invoice->status);
    }

    public function test_huge_waste_spike_day_has_higher_probability_than_ordinary_days(): void
    {
        $simulation = new SeedSimulation(3, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(...['days' => 3, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED]))->run();

        $branch = Branch::query()->where('code', $simulation->wasteSpikeCode)->sole();
        $countsByDay = [];
        for ($day = 0; $day < 3; $day++) {
            $date = $simulation->startDate()->copy()->addDays($day)->toDateString();
            $countsByDay[$day] = WastedMaterial::query()
                ->where('branch_id', $branch->id)
                ->where('logged_at', $date)
                ->count();
        }

        $spikeCount = $countsByDay[$simulation->wasteSpikeDay];
        unset($countsByDay[$simulation->wasteSpikeDay]);
        foreach ($countsByDay as $day => $ordinaryCount) {
            $this->assertGreaterThan(
                $ordinaryCount,
                $spikeCount,
                "Spike day {$simulation->wasteSpikeDay} must exceed ordinary day {$day}"
            );
        }
    }

    public function test_huge_scenario_audit_rows_are_backdated_and_branch_scoped(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        (new HugeDatasetSeeder(...$args))->run();

        $logs = ActivityLog::query()->whereIn('action', ['PURCHASE', 'INVOICE', 'PAYMENT', 'WASTE', 'UPDATE', 'DELETE'])->get();
        $this->assertNotEmpty($logs);

        foreach ($logs as $log) {
            $this->assertNotNull($log->user_id);
            $this->assertNotNull($log->branch_id);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} /', (string) $log->created_at);
            $this->assertContains(Carbon::parse($log->created_at)->toDateString(), [
                HugeDatasetSeeder::ANCHOR_DATE,
                Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE)->subDay()->toDateString(),
            ]);
        }

        foreach (['PURCHASE', 'INVOICE', 'PAYMENT', 'WASTE', 'UPDATE', 'DELETE'] as $action) {
            $this->assertTrue($logs->pluck('action')->contains($action), "Missing {$action} audit row");
        }
    }

    public function test_huge_cost_override_survives_collision_with_the_low_stock_pair(): void
    {
        $seed = 13;
        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, $seed);
        $this->assertSame($simulation->lowStockCode, $simulation->costOverrideCode);
        $this->assertSame($simulation->lowStockMaterial, $simulation->costOverrideMaterial);

        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: $seed))->run();

        $material = Material::query()->where('name', $simulation->costOverrideMaterial)->sole();
        $branch = Branch::query()->where('code', $simulation->costOverrideCode)->sole();
        $stock = MaterialBranchStock::query()
            ->where('material_id', $material->id)
            ->where('branch_id', $branch->id)
            ->sole();

        $this->assertSame(Decimal::money(round((float) $material->cost * 1.12, 2)), Decimal::money($stock->cost));
    }

    public function test_huge_settlement_audit_uses_the_settlement_payment_timestamp(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $invoice = Invoice::query()->whereHas('payments', null, '=', 2)->firstOrFail();
        $settlement = $invoice->payments()->where('type', 'settlement')->sole();
        $audit = ActivityLog::query()
            ->where('action', 'PAYMENT')
            ->where('model_id', $settlement->id)
            ->sole();

        $this->assertSame(
            Carbon::parse($settlement->created_at)->toDateTimeString(),
            Carbon::parse($audit->created_at)->toDateTimeString()
        );
        $this->assertSame('23:59:00', Carbon::parse($audit->created_at)->toTimeString());
    }

    public function test_huge_follow_up_invoice_orders_are_picked_up_only_when_completed(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $invoice = Invoice::query()->whereHas('payments', null, '=', 2)->firstOrFail();
        $this->assertSame(1, $invoice->pickup_status);

        $incomplete = $invoice->orders()->where('status', '!=', 2)->get();
        $this->assertNotEmpty($incomplete);
        foreach ($incomplete as $order) {
            $this->assertSame(0, $order->pickup_status);
            $this->assertNull($order->pickup_date);
        }

        foreach ($invoice->orders()->where('status', 2)->get() as $order) {
            $this->assertSame(1, $order->pickup_status);
            $this->assertNotNull($order->pickup_date);
        }
    }

    public function test_original_seeded_products_and_orders_obey_design_and_priority_rules(): void
    {
        $this->app->make(DatabaseSeeder::class)->seedOriginal();

        $this->assertSeededDesignAndPriorityRules('original');
    }

    public function test_huge_seeded_products_and_orders_obey_design_and_priority_rules(): void
    {
        (new HugeDatasetSeeder(days: 3, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $this->assertSeededDesignAndPriorityRules('huge');

        $orders = Order::query()->get();
        $this->assertEqualsCanonicalizing(
            [0, 1, 2],
            $orders->pluck('design_status')->unique()->values()->all(),
            'huge: pending orders must showcase every design status'
        );
        $this->assertGreaterThan(1, $orders->pluck('priority')->unique()->count(), 'huge: priority must vary');
    }

    private function assertSeededDesignAndPriorityRules(string $context): void
    {
        $this->assertGreaterThanOrEqual(
            2,
            Product::withTrashed()->where('requires_design', false)->count(),
            "{$context}: at least two seeded products must not require design"
        );

        $orders = Order::query()->with('invoice')->get();
        $this->assertNotEmpty($orders);
        $this->assertSame(
            0,
            DB::table('orders')->whereNull('requires_design')->count(),
            "{$context}: requires_design must be set on every order"
        );

        foreach ($orders as $order) {
            $this->assertContains($order->design_status, [0, 1, 2], "{$context}: design_status out of range");
            $this->assertContains($order->priority, range(1, 3), "{$context}: priority out of range");

            if (! $order->requires_design) {
                $this->assertSame(2, $order->design_status, "{$context}: no-design order must be approved");
            }

            if (in_array($order->status, [1, 2], true) && $order->invoice?->status === 2) {
                $this->assertSame(
                    2,
                    $order->design_status,
                    "{$context}: processing/completed order on a paid invoice must be design approved"
                );
            }
        }
    }

    public function test_huge_soft_delete_and_its_audit_commit_together(): void
    {
        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        DB::statement(
            'CREATE TRIGGER fail_product_delete_audit BEFORE INSERT ON activity_logs '
            ."WHEN NEW.description LIKE 'Produk dihapus:%' "
            ."BEGIN SELECT RAISE(ABORT, 'audit failure'); END"
        );

        try {
            (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
            $this->fail('Expected the injected audit failure to abort the seeder');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('audit failure', $exception->getMessage());
        }

        $this->assertSame(0, Product::onlyTrashed()->where('name', $simulation->softDeletedProduct)->count());
        $this->assertSame(0, ActivityLog::query()->where('description', 'Produk dihapus: '.$simulation->softDeletedProduct)->count());
    }
}
