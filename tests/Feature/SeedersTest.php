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
use App\Models\Purchase;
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
use Database\Seeders\QaScenarioSeeder;
use Database\Seeders\SeededRandom;
use Database\Seeders\SeedSimulation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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

            foreach (Product::query()->where('uses_attributes', true)->orderBy('name')->get() as $product) {
                $expectedNames = array_keys(PrintShopCatalog::productAttributes()[$product->name]);
                $this->assertEqualsCanonicalizing(
                    $expectedNames,
                    $product->compatibleAttributes()->pluck('attributes.name')->all()
                );
                foreach ($product->compatibleAttributes as $attribute) {
                    $this->assertSame($product->branch_id, $attribute->branch_id);
                }
            }

            $this->assertSame(0, DB::table('attribute_product')
                ->join('products', 'products.id', '=', 'attribute_product.product_id')
                ->join('attributes', 'attributes.id', '=', 'attribute_product.attribute_id')
                ->whereColumn('products.branch_id', '!=', 'attributes.branch_id')
                ->count());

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
                ->whereHas('product', fn (Builder $query) => $query->where('uses_attributes', true))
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

    public function test_seeded_categories_have_unique_names(): void
    {
        $this->app->make(DatabaseSeeder::class)->seedOriginal();

        $duplicates = ProductCategory::query()
            ->pluck('name')
            ->map(static fn (string $name): string => mb_strtolower($name))
            ->duplicates();

        $this->assertTrue($duplicates->isEmpty());
    }

    public function test_catalog_declares_canonical_categories_units_and_yields(): void
    {
        $categories = PrintShopCatalog::categories();
        $this->assertCount(11, $categories);
        $this->assertArrayHasKey('Nota', $categories);
        $this->assertArrayNotHasKey('NOTA', $categories);

        foreach ($categories as $name => $category) {
            $this->assertSame($name, $category['name']);
            $this->assertNotSame('', trim($category['description']));
        }

        $attributes = collect(PrintShopCatalog::attributes())->keyBy('name')->all();
        $this->assertArrayHasKey('Lipat', $attributes);
        $this->assertArrayHasKey('Selongsong', $attributes);
        $this->assertArrayNotHasKey('Potong A5', $attributes);

        foreach ($attributes as $name => $attribute) {
            $this->assertContains($attribute['pricing_unit'], ['per_pcs', 'per_m2', 'per_sheet', 'flat']);
            if (str_starts_with($name, 'Laminating')) {
                $this->assertSame('per_m2', $attribute['pricing_unit']);
            }
            if (in_array($name, ['Mata Ayam (Eyelets)', 'X-Banner Stand', 'Roll Up Stand', 'Tripod Stand', 'Lipat', 'Selongsong'], true)) {
                $this->assertSame('per_pcs', $attribute['pricing_unit']);
            }
            if (in_array($name, ['Half Cut (Stiker)', 'Die Cut (Stiker)', 'Potong A3', 'Potong A4', 'Potong Custom'], true)) {
                $this->assertSame('per_sheet', $attribute['pricing_unit']);
            }
        }

        $this->assertSame('0.0200', $attributes['Laminating Glossy']['material_usage_per_unit']);
        $this->assertNull($attributes['Lipat']['material_usage_per_unit']);
        $this->assertSame('2.0000', PrintShopCatalog::materialYields()['Brosur A5 Full Colour']['Art Paper 150g A4']);
        $this->assertSame('2.0000', PrintShopCatalog::materialYields()['Flyer A5']['Art Paper 150g A4']);
    }

    public function test_catalog_product_attributes_are_compatible_and_unit_aware(): void
    {
        $mapping = PrintShopCatalog::productAttributes();

        foreach (PrintShopCatalog::products() as $product) {
            $this->assertArrayHasKey($product['name'], $mapping);
            if (! $product['uses_attributes']) {
                $this->assertSame([], $mapping[$product['name']]);
            }
            if ($product['category'] === 'Print Kertas') {
                $paperFinishing = array_intersect(
                    array_keys($mapping[$product['name']]),
                    ['Lipat', 'Laminating Glossy', 'Laminating Doff', 'Laminating UV', 'Potong Custom', 'Half Cut (Stiker)', 'Die Cut (Stiker)']
                );
                $this->assertNotEmpty($paperFinishing, "{$product['name']} must have paper finishing or cutting");
                $this->assertArrayNotHasKey('X-Banner Stand', $mapping[$product['name']]);
            }
        }

        $brosurA5 = $mapping['Brosur A5 Full Colour'];
        $this->assertNotContains('X-Banner Stand', array_keys($brosurA5));
        $this->assertSame('per_pcs', $brosurA5['Potong Custom']['pricing_unit']);
        $this->assertSame('per_pcs', $brosurA5['Laminating Glossy']['pricing_unit']);
        $this->assertSame('0.0006', $brosurA5['Laminating Glossy']['material_usage_per_unit']);
        $this->assertSame('per_pcs', $brosurA5['Laminating Doff']['pricing_unit']);
        $this->assertSame('per_pcs', $brosurA5['Laminating UV']['pricing_unit']);

        $this->assertSame('0.0012', $mapping['Brosur A4 Full Colour']['Laminating Glossy']['material_usage_per_unit']);
        $this->assertSame('0.0003', $mapping['Kartu Pos A6']['Laminating Glossy']['material_usage_per_unit']);
        $this->assertSame('per_sheet', $mapping['Poster A3']['Potong Custom']['pricing_unit']);
        $this->assertSame('0.0025', $mapping['Poster A3']['Laminating Glossy']['material_usage_per_unit']);
        $this->assertSame('per_sheet', $mapping['Stiker A4']['Laminating Glossy']['pricing_unit']);
        $this->assertArrayHasKey('Half Cut (Stiker)', $mapping['Stiker A4']);
        $this->assertArrayHasKey('Die Cut (Stiker)', $mapping['Stiker A4']);

        foreach (['Print HVS A4 Hitam Putih', 'Print HVS A4 Full Colour'] as $name) {
            $this->assertArrayHasKey('Lipat', $mapping[$name]);
            $this->assertSame('per_sheet', $mapping[$name]['Laminating Glossy']['pricing_unit']);
            $this->assertSame('0.0012', $mapping[$name]['Laminating Glossy']['material_usage_per_unit']);
        }

        foreach ($mapping as $productName => $attributes) {
            $this->assertArrayNotHasKey('Potong A4', $attributes, "{$productName} must not use Potong A4");
            if ($productName !== 'X-Banner') {
                $this->assertArrayNotHasKey('X-Banner Stand', $attributes, "{$productName} must not use X-Banner Stand");
            }
            foreach ($attributes as $attributeName => $overrides) {
                if (in_array($attributeName, ['X-Banner Stand', 'Roll Up Stand', 'Tripod Stand', 'Selongsong'], true)) {
                    $this->assertSame('per_pcs', $overrides['pricing_unit'] ?? null, "{$productName}/{$attributeName} must charge per piece");
                }
            }
        }

        $this->assertSame(['X-Banner Stand' => ['pricing_unit' => 'per_pcs']], $mapping['X-Banner']);
        $this->assertSame(['Roll Up Stand' => ['pricing_unit' => 'per_pcs']], $mapping['Roll Up Banner']);
        $this->assertSame([], $mapping['Display Rack']);

        foreach (['Spanduk Flexi China 280g', 'Spanduk Flexi Korea 440g', 'Baliho Vinyl'] as $name) {
            $this->assertArrayHasKey('Mata Ayam (Eyelets)', $mapping[$name]);
            $this->assertArrayHasKey('Selongsong', $mapping[$name]);
            $this->assertSame('per_pcs', $mapping[$name]['Selongsong']['pricing_unit']);
            $this->assertArrayHasKey('Laminating Glossy', $mapping[$name]);
            $this->assertSame('0.0200', $mapping[$name]['Laminating Glossy']['material_usage_per_unit']);
            $this->assertSame('per_pcs', $mapping[$name]['Potong Custom']['pricing_unit']);
        }
        $this->assertArrayNotHasKey('Laminating Glossy', $mapping['Backdrop Spandex']);
        $this->assertArrayHasKey('Selongsong', $mapping['Backdrop Spandex']);
        $this->assertArrayNotHasKey('Selongsong', $mapping['Papan Tanda']);
        $this->assertArrayHasKey('Mata Ayam (Eyelets)', $mapping['Papan Tanda']);
        $this->assertSame('per_pcs', $mapping['Papan Tanda']['Potong Custom']['pricing_unit']);

        foreach (['ID Card PVC Full Colour', 'ID Card + Lanyard', 'Kartu Nama 4x6 Full Colour', 'Kartu Nama 5x7', 'Kartu Nama Premium 260g'] as $name) {
            foreach (['Laminating Glossy', 'Laminating Doff', 'Laminating UV', 'Potong Custom'] as $attributeName) {
                $this->assertArrayHasKey($attributeName, $mapping[$name]);
            }
            $this->assertSame('per_pcs', $mapping[$name]['Laminating Glossy']['pricing_unit']);
            $this->assertSame('0.0005', $mapping[$name]['Laminating Glossy']['material_usage_per_unit']);
            $this->assertSame('per_pcs', $mapping[$name]['Potong Custom']['pricing_unit']);
        }
    }

    public function test_original_seeder_writes_mapped_branch_local_attributes_and_pivots(): void
    {
        $this->app->make(DatabaseSeeder::class)->seedOriginal();
        $this->assertSeededCatalogIsBranchConsistent();

        $this->assertTrue(ProductCategory::query()->where('name', 'Nota')->exists());
        $this->assertFalse(ProductCategory::query()->where('name', 'NOTA')->exists());
        foreach (ProductCategory::query()->get() as $category) {
            $this->assertNotSame('', trim((string) $category->description));
        }

        $brosur = Product::query()->where('name', 'Brosur A5 Full Colour')->sole();
        $glossy = Attribute::query()->where('branch_id', $brosur->branch_id)->where('name', 'Laminating Glossy')->sole();
        $this->assertSame('0.0006', $this->pivotValue($brosur->id, $glossy->id, 'material_usage_per_unit'));

        foreach (['Brosur A5 Full Colour', 'Flyer A5'] as $name) {
            $product = Product::query()->where('name', $name)->sole();
            $material = Material::query()->where('name', 'Art Paper 150g A4')->sole();
            $yield = DB::table('material_product')
                ->where('product_id', $product->id)
                ->where('material_id', $material->id)
                ->value('yield_quantity');
            $this->assertSame('2.0000', number_format((float) $yield, 4, '.', ''));
        }

        $sampleOrder = Order::query()->whereNotNull('width')->sole();
        $branchId = $sampleOrder->product->branch_id;
        $glossyId = Attribute::query()->where('branch_id', $branchId)->where('name', 'Laminating Glossy')->sole()->id;
        $eyeletId = Attribute::query()->where('branch_id', $branchId)->where('name', 'Mata Ayam (Eyelets)')->sole()->id;
        $this->assertContains($eyeletId, $sampleOrder->selected_attributes);
        $this->assertSame(4, $sampleOrder->attribute_quantities[$eyeletId]);
        $this->assertSame(1, $sampleOrder->attribute_quantities[$glossyId]);
    }

    public function test_original_reseed_preserves_custom_descriptions_and_refreshes_new_columns(): void
    {
        $seeder = $this->app->make(DatabaseSeeder::class);
        $seeder->seedOriginal();

        $category = ProductCategory::query()->where('name', 'Nota')->sole();
        $category->update(['description' => 'Deskripsi kustom pemilik']);
        $categoryId = $category->id;
        $product = Product::query()->where('name', 'Brosur A5 Full Colour')->sole();
        $categoryReference = $product->product_category_id;
        $glossy = Attribute::query()->where('branch_id', $product->branch_id)->where('name', 'Laminating Glossy')->sole();
        $glossy->update(['pricing_unit' => 'per_pcs', 'material_usage_per_unit' => '0.0005']);
        DB::table('attribute_product')->where('product_id', $product->id)->where('attribute_id', $glossy->id)
            ->update(['pricing_unit' => 'per_m2', 'material_usage_per_unit' => '0.0200']);
        DB::table('material_product')->where('product_id', $product->id)->update(['yield_quantity' => '1.0000']);
        Product::query()->where('name', 'Display Rack')->sole()->update(['uses_attributes' => true]);

        $seeder->seedOriginal();

        $this->assertSame('Deskripsi kustom pemilik', ProductCategory::query()->findOrFail($categoryId)->description);
        $this->assertSame($categoryId, ProductCategory::query()->where('name', 'Nota')->sole()->id);
        $this->assertSame($categoryReference, Product::query()->findOrFail($product->id)->product_category_id);
        $this->assertSame('per_m2', $glossy->fresh()->pricing_unit);
        $this->assertSame('0.0200', number_format((float) $glossy->fresh()->material_usage_per_unit, 4, '.', ''));
        $this->assertSame('per_pcs', $this->pivotValue($product->id, $glossy->id, 'pricing_unit'));
        $this->assertSame('0.0006', $this->pivotValue($product->id, $glossy->id, 'material_usage_per_unit'));
        $material = Material::query()->where('name', 'Art Paper 150g A4')->sole();
        $yield = DB::table('material_product')->where('product_id', $product->id)->where('material_id', $material->id)->value('yield_quantity');
        $this->assertSame('2.0000', number_format((float) $yield, 4, '.', ''));
        $this->assertSeededCatalogIsBranchConsistent();
    }

    public function test_huge_reseed_preserves_custom_descriptions_and_refreshes_new_columns(): void
    {
        $args = ['days' => 1, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        (new HugeDatasetSeeder(...$args))->run();

        $category = ProductCategory::query()->where('name', 'Nota')->sole();
        $category->update(['description' => 'Catatan kustom cabang']);
        $categoryId = $category->id;
        $product = Product::query()->where('name', 'Brosur A5 Full Colour')->sole();
        $categoryReference = $product->product_category_id;
        $glossy = Attribute::query()->where('branch_id', $product->branch_id)->where('name', 'Laminating Glossy')->sole();
        $glossy->update(['pricing_unit' => 'per_pcs', 'material_usage_per_unit' => '0.0005']);
        DB::table('attribute_product')->where('product_id', $product->id)->where('attribute_id', $glossy->id)
            ->update(['pricing_unit' => 'per_m2', 'material_usage_per_unit' => '0.0200']);

        (new HugeDatasetSeeder(...$args))->run();

        $this->assertSame('Catatan kustom cabang', ProductCategory::query()->findOrFail($categoryId)->description);
        $this->assertSame($categoryId, ProductCategory::query()->where('name', 'Nota')->sole()->id);
        $this->assertSame($categoryReference, Product::query()->findOrFail($product->id)->product_category_id);
        $this->assertSame('per_m2', $glossy->fresh()->pricing_unit);
        $this->assertSame('0.0200', number_format((float) $glossy->fresh()->material_usage_per_unit, 4, '.', ''));
        $this->assertSame('per_pcs', $this->pivotValue($product->id, $glossy->id, 'pricing_unit'));
        $this->assertSame('0.0006', $this->pivotValue($product->id, $glossy->id, 'material_usage_per_unit'));
        $this->assertSeededCatalogIsBranchConsistent();
    }

    private function pivotValue(string $productId, string $attributeId, string $column): ?string
    {
        $value = DB::table('attribute_product')
            ->where('product_id', $productId)
            ->where('attribute_id', $attributeId)
            ->value($column);

        return $value === null ? null : (string) $value;
    }

    private function assertSeededCatalogIsBranchConsistent(): void
    {
        $crossBranch = DB::table('attribute_product')
            ->join('products', 'products.id', '=', 'attribute_product.product_id')
            ->join('attributes', 'attributes.id', '=', 'attribute_product.attribute_id')
            ->whereColumn('products.branch_id', '!=', 'attributes.branch_id')
            ->count();
        $this->assertSame(0, $crossBranch, 'attribute_product must never cross branches');

        $mapping = PrintShopCatalog::productAttributes();
        foreach (Product::query()->get() as $product) {
            $expected = $mapping[$product->name] ?? [];
            $localAttributes = Attribute::query()->where('branch_id', $product->branch_id)->get()->keyBy('name');
            $linked = $product->compatibleAttributes()->get();

            $this->assertEqualsCanonicalizing(array_keys($expected), $linked->pluck('name')->all());
            $expectedTypes = [];
            foreach ($expected as $attributeName => $overrides) {
                $attribute = $localAttributes->get($attributeName);
                $this->assertNotNull($attribute, "Missing local attribute {$attributeName} for {$product->name}");
                $expectedTypes[] = $attribute->type;
            }

            $this->assertEqualsCanonicalizing(array_values(array_unique($expectedTypes)), $product->attributeTypes()->pluck('slug')->all());
            $this->assertSame($expected !== [], $product->uses_attributes);

            foreach ($linked as $attribute) {
                $this->assertSame($product->branch_id, $attribute->branch_id);
                $this->assertContains($attribute->type, $product->attributeTypes()->pluck('slug')->all());
                $overrides = $expected[$attribute->name] ?? [];
                $this->assertSame($overrides['pricing_unit'] ?? null, $attribute->pivot->pricing_unit);
                $usage = $attribute->pivot->material_usage_per_unit;
                $this->assertSame(
                    $overrides['material_usage_per_unit'] ?? null,
                    $usage === null ? null : number_format((float) $usage, 4, '.', '')
                );
            }
        }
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

    public function test_huge_attribute_linked_material_consumption_uses_fractional_usage_per_unit(): void
    {
        (new HugeDatasetSeeder(days: 3, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $expected = 0.0;
        $nonAreaOrders = 0;

        foreach (Order::query()->get() as $order) {
            $isArea = $order->product->selling_unit === 'm2';

            foreach ($order->attribute_quantities as $attributeId => $count) {
                $attribute = Attribute::query()->findOrFail($attributeId);
                if ($attribute->name !== 'Laminating Glossy') {
                    continue;
                }

                $pivot = DB::table('attribute_product')
                    ->where('product_id', $order->product_id)
                    ->where('attribute_id', $attributeId)
                    ->sole();
                $unit = $pivot->pricing_unit ?? $attribute->pricing_unit;
                $usage = $pivot->material_usage_per_unit ?? $attribute->material_usage_per_unit;
                $used = (float) $usage * $count * ($unit === 'per_m2' ? (float) $order->area : $order->quantity);
                $expected += (float) number_format($used, 2, '.', '');
                if (! $isArea) {
                    $nonAreaOrders++;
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

        $before = [Branch::sole()->id, User::query()->orderBy('username')->pluck('id', 'username')->all()];
        $this->seed(MinimalUserSeeder::class);

        $this->assertSame($before, [Branch::sole()->id, User::query()->orderBy('username')->pluck('id', 'username')->all()]);
        $this->assertSame(1, Branch::query()->count());
        $this->assertSame(5, User::query()->count());
        $this->assertSame('MAIN', Branch::sole()->code);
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

        $logs = ActivityLog::query()->whereIn('action', ['CREATE', 'PAYMENT', 'STOCK_USAGE', 'UPDATE', 'DELETE'])->get();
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

        foreach (['CREATE', 'PAYMENT', 'STOCK_USAGE', 'UPDATE', 'DELETE'] as $action) {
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

    public function test_database_seeder_honours_seed_mode_env_without_a_command(): void
    {
        foreach (['original', 'minimal', 'bogus'] as $mode) {
            $this->clearSeededTables();
            $this->withSeedMode($mode, function (): void {
                $this->app->make(DatabaseSeeder::class)->run();
            });

            if ($mode === 'original') {
                $this->assertTrue(Branch::query()->where('code', 'JKT')->exists());
            } else {
                $this->assertSame('MAIN', Branch::sole()->code);
                $this->assertSame(5, User::query()->count());
            }
        }
    }

    public function test_database_seeder_does_not_seed_in_production(): void
    {
        $this->withSeedMode('original', function (): void {
            $previous = $this->app['env'];
            $this->app['env'] = 'production';
            try {
                $this->app->make(DatabaseSeeder::class)->run();
            } finally {
                $this->app['env'] = $previous;
            }
        });

        $this->assertSame(0, Branch::query()->count());
        $this->assertSame(0, User::query()->count());
    }

    public function test_qa_seeder_is_idempotent_and_creates_login_scenario(): void
    {
        (new QaScenarioSeeder)->run();
        $before = $this->qaSnapshot();
        (new QaScenarioSeeder)->run();

        $this->assertSame($before, $this->qaSnapshot());

        $this->travel(1)->days();
        (new QaScenarioSeeder)->run();

        $this->assertSame($before, $this->qaSnapshot());
        $this->assertSame(3, Branch::query()->count());
        $this->assertSame(10, User::query()->count());
        $this->assertSame(8, Invoice::query()->count());
        $this->assertSame('10.00', Decimal::money(Branch::query()->where('code', 'BDG')->sole()->reseller_discount_percent));
        $this->assertFalse((bool) Branch::query()->where('code', 'SUB')->sole()->is_active);
        $this->assertNull(User::query()->where('email', 'owner@alja.test')->sole()->branch_id);
        foreach (User::query()->get() as $user) {
            $this->assertTrue(Hash::check('password', $user->password), $user->email);
        }
    }

    public function test_qa_seeder_populates_order_and_financial_states(): void
    {
        (new QaScenarioSeeder)->run();

        $this->assertSame([0, 1, 2, 3], Invoice::query()->pluck('status')->unique()->sort()->values()->all());
        $this->assertSame(8, Invoice::query()->count());
        foreach (['QA-BDG-0001', 'QA-BDG-0002', 'QA-BDG-0003', 'QA-BDG-0004', 'QA-BDG-0005', 'QA-BDG-0006', 'QA-BDG-0007', 'QA-BDG-0008'] as $number) {
            $this->assertTrue(Invoice::query()->where('invoice_number', $number)->exists());
        }
        $unpaid = Invoice::query()->where('invoice_number', 'QA-BDG-0001')->sole();
        $this->assertSame(0, $unpaid->status);
        $this->assertSame('25000.00', Decimal::money($unpaid->orders()->sole()->design_fee));
        $this->assertSame('design_service', $unpaid->orders()->sole()->design_mode);
        $this->assertSame(0, $unpaid->orders()->sole()->design_status);

        $fileReady = Invoice::query()->where('invoice_number', 'QA-BDG-0003')->sole()->orders()->sole();
        $this->assertSame('file_ready', $fileReady->design_mode);
        $this->assertFalse((bool) $fileReady->requires_design);
        $this->assertSame(2, $fileReady->design_status);
        $this->assertSame('0.00', Decimal::money($fileReady->design_fee));

        $this->assertSame(1, Order::query()->where('status', 1)->count());
        $this->assertSame(1, Order::query()->where('status', 3)->count());
        $this->assertSame(1, Invoice::query()->where('status', 2)->where('pickup_status', 0)->count());
        $settled = Invoice::query()->where('invoice_number', 'QA-BDG-0007')->sole();
        $this->assertSame(2, $settled->status);
        $this->assertSame(1, $settled->pickup_status);
        $this->assertGreaterThan(0.0, (float) $settled->discount);
        $this->assertNotNull($settled->payment_date);
        $this->assertNotNull($settled->pickup_date);

        $cancelled = Invoice::query()->where('invoice_number', 'QA-BDG-0008')->sole();
        $this->assertSame(3, $cancelled->status);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertNotNull($cancelled->cancel_reason);

        $dp = Payment::query()->where('type', 'down_payment')->get();
        $this->assertNotEmpty($dp);
        foreach ($dp as $payment) {
            $this->assertNotNull($payment->cash_received);
        }
        $this->assertGreaterThan(0, StockLedger::query()->where('type', 'usage')->count());
        $this->assertGreaterThan(0, StockLedger::query()->where('type', 'usage_reversal')->count());
        $this->assertSame(1, Expense::query()->whereNotNull('voided_at')->count());
        $this->assertGreaterThan(0, Expense::query()->whereNull('voided_at')->count());
        $this->assertSame(1, Purchase::query()->count());
        $this->assertSame(2, WastedMaterial::query()->count());
        $this->assertTrue(WastedMaterial::query()->whereHas('material', fn ($q) => $q->whereNotNull('materials.deleted_at'))->exists());
        $this->assertTrue(Material::withTrashed()->whereNotNull('deleted_at')->exists());
        $this->assertTrue(MaterialBranchStock::query()->whereColumn('current_stock', '<', 'min_stock')->exists());
        $this->assertSame(0, DB::table('attribute_product')
            ->join('products', 'products.id', '=', 'attribute_product.product_id')
            ->join('attributes', 'attributes.id', '=', 'attribute_product.attribute_id')
            ->whereColumn('products.branch_id', '!=', 'attributes.branch_id')->count());
    }

    public function test_qa_seeder_report_totals_and_exclusions(): void
    {
        (new QaScenarioSeeder)->run();
        $branch = Branch::query()->where('code', 'BDG')->sole();
        $today = now()->toDateString();
        $report = (new NetProfitQuery)->get($branch->id, $today, $today);

        $this->assertGreaterThan(0.0, $report['revenue']);
        $this->assertGreaterThan(0.0, $report['cash_collected']);
        $this->assertGreaterThan(0.0, $report['total_hpp']);
        $this->assertGreaterThan(0.0, $report['net_profit']);
        $this->assertFalse($report['invoices']->pluck('id')->contains(Invoice::query()->where('status', 3)->sole()->id));
        $this->assertFalse($report['expenses']->pluck('id')->contains(Expense::query()->whereNotNull('voided_at')->sole()->id));
    }

    public function test_database_seeder_honours_seed_mode_qa(): void
    {
        $this->withSeedMode('qa', function (): void {
            $this->app->make(DatabaseSeeder::class)->run();
        });

        $this->assertTrue(User::query()->where('email', 'cashier.jkt@alja.test')->exists());
        $this->assertTrue(Invoice::query()->where('invoice_number', 'QA-BDG-0007')->exists());
    }

    public function test_qa_seeder_reuses_masters_created_by_original_seeder(): void
    {
        $this->app->make(DatabaseSeeder::class)->seedOriginal();
        $branchesBefore = Branch::query()->count();
        $productsBefore = Product::query()->count();

        (new QaScenarioSeeder)->run();
        (new QaScenarioSeeder)->run();

        $this->assertSame($branchesBefore, Branch::query()->count());
        $this->assertSame($productsBefore + 6, Product::query()->count());
        $this->assertSame(8, Invoice::query()->where('invoice_number', 'LIKE', 'QA-BDG-%')->count());
    }

    public function test_huge_seeded_orders_and_payments_populate_design_and_cash_fields(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        foreach (Order::query()->get() as $order) {
            $this->assertSame($order->requires_design ? 'design_service' : 'file_ready', $order->design_mode);
            $this->assertSame('0.00', Decimal::money($order->design_fee));
        }
        $this->assertGreaterThan(0, Payment::query()->where('payment_method', 'Cash')->whereNotNull('cash_received')->count());
        foreach (Payment::query()->get() as $payment) {
            if ($payment->payment_method === 'Cash') {
                $this->assertSame(Decimal::money($payment->amount), Decimal::money($payment->cash_received));
            } else {
                $this->assertNull($payment->cash_received);
            }
        }
    }

    private function qaSnapshot(): array
    {
        $rows = static fn (iterable $rows): array => array_map(
            static fn (object $row): array => (array) $row,
            is_array($rows) ? $rows : $rows->all()
        );

        return [
            'branches' => $rows(DB::table('branches')->orderBy('id')->get(['code', 'name', 'is_active', 'reseller_discount_percent'])),
            'users' => $rows(DB::table('users')->orderBy('id')->get(['username', 'email', 'role', 'branch_id'])),
            'invoices' => $rows(DB::table('invoices')->orderBy('id')->get(['invoice_number', 'status', 'discount', 'grand_total', 'pickup_status', 'cancelled_at'])),
            'orders' => $rows(DB::table('orders')
                ->join('invoices', 'invoices.id', '=', 'orders.invoice_id')
                ->orderBy('orders.id')
                ->get(['invoices.invoice_number', 'orders.file_name', 'orders.status', 'orders.design_mode', 'orders.design_fee', 'orders.design_status'])),
            'payments' => $rows(DB::table('payments')->orderBy('id')->get(['type', 'amount', 'cash_received'])),
            'material_branch_stock' => $rows(DB::table('material_branch_stock')->orderBy('id')->get(['material_id', 'branch_id', 'current_stock', 'min_stock', 'cost', 'price'])),
            'stock_ledgers' => $rows(DB::table('stock_ledgers')->orderBy('id')->get(['type', 'used_stock', 'added_stock', 'initial_stock', 'remaining_stock'])),
            'expenses' => $rows(DB::table('expenses')->orderBy('id')->get(['description', 'amount', 'voided_at'])),
            'wastes' => $rows(DB::table('wasted_materials')->orderBy('id')->get(['material_id', 'unit_cost'])),
            'purchases' => $rows(DB::table('purchases')->orderBy('id')->get(['idempotency_key'])),
            'activity_logs' => $rows(DB::table('activity_logs')->orderBy('id')->get(['description', 'model_id', 'created_at'])),
        ];
    }

    private function withSeedMode(?string $mode, callable $callback): void
    {
        $original = [$_SERVER['SEED_MODE'] ?? null, $_ENV['SEED_MODE'] ?? null, getenv('SEED_MODE')];

        $apply = static function (?string $value): void {
            if ($value === null) {
                unset($_SERVER['SEED_MODE'], $_ENV['SEED_MODE']);
                putenv('SEED_MODE');

                return;
            }

            $_SERVER['SEED_MODE'] = $value;
            $_ENV['SEED_MODE'] = $value;
            putenv('SEED_MODE='.$value);
        };

        $apply($mode);

        try {
            $callback();
        } finally {
            [$server, $env, $process] = $original;

            if ($server === null) {
                unset($_SERVER['SEED_MODE']);
            } else {
                $_SERVER['SEED_MODE'] = $server;
            }

            if ($env === null) {
                unset($_ENV['SEED_MODE']);
            } else {
                $_ENV['SEED_MODE'] = $env;
            }

            putenv($process === false ? 'SEED_MODE' : 'SEED_MODE='.$process);
        }
    }
}
