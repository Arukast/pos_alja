<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\StockLedger;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Reporting\Queries\NetProfitQuery;
use App\Services\QuotePricingService;
use App\Support\Decimal;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HugeDatasetSeeder;
use Database\Seeders\MinimalUserSeeder;
use Database\Seeders\PrintShopCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_huge_dataset_seeder_with_capped_days_produces_valid_structure(): void
    {
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();

        try {
            (new HugeDatasetSeeder(days: 3))->run();

            $roles = User::query()->distinct()->pluck('role')->all();
            foreach ($roles as $role) {
                $this->assertContains($role, ['owner', 'manager', 'cashier', 'designer', 'production']);
            }

            $this->assertSame(3, User::query()->where('role', 'owner')->count());
            $this->assertSame(3, User::query()->where('role', 'owner')->whereNull('branch_id')->count());

            $branchIds = Branch::query()->pluck('id')->all();
            $this->assertCount(3, $branchIds);
            foreach (User::query()->where('role', '!=', 'owner')->get() as $user) {
                $this->assertContains($user->branch_id, $branchIds);
            }

            foreach (Product::query()->inRandomOrder()->limit(5)->get() as $product) {
                $this->assertSame(1, preg_match('/^\d+\.\d{2}$/', Decimal::money($product->price)));
                $this->assertSame(1, preg_match('/^\d+\.\d{2}$/', Decimal::money($product->cost)));
                $this->assertIsBool($product->requires_material);
                $this->assertIsBool($product->uses_attributes);
            }

            foreach (Product::query()->where('requires_material', true)->get() as $product) {
                $this->assertTrue($product->materials()->exists());
            }

            foreach (Product::query()->where('uses_attributes', true)->inRandomOrder()->limit(7)->get() as $product) {
                $linkedBranchIds = $product->compatibleAttributes()->pluck('branch_id')->unique()->all();
                foreach ($branchIds as $branchId) {
                    $this->assertContains($branchId, $linkedBranchIds);
                }
            }

            foreach (Branch::query()->inRandomOrder()->limit(3)->get() as $branch) {
                $this->assertSame('10.00', Decimal::money($branch->reseller_discount_percent));
            }

            foreach (Customer::query()->inRandomOrder()->limit(5)->get() as $customer) {
                $this->assertIsArray($customer->institutions);
                $this->assertNotEmpty($customer->institutions);
                $this->assertSame($customer->institutions[0], $customer->institution);
                $this->assertContains($customer->institution, Customer::INSTITUTIONS);
            }

            foreach (Invoice::query()->inRandomOrder()->limit(5)->get() as $invoice) {
                $this->assertContains($invoice->institution, Customer::INSTITUTIONS);
            }

            $selectedOrder = Order::query()->whereNotNull('width')->whereNotNull('length')->first();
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

            foreach (Order::query()->whereNotNull('selected_attributes')->inRandomOrder()->limit(5)->get() as $order) {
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
            foreach (Invoice::query()->inRandomOrder()->limit(5)->get() as $invoice) {
                foreach ([$invoice->created_date, $invoice->deadline, $invoice->pickup_date, $invoice->dp_date, $invoice->payment_date] as $date) {
                    if ($date !== null) {
                        $dates[] = $date;
                    }
                }
            }

            foreach (Order::query()->inRandomOrder()->limit(5)->get() as $order) {
                foreach ([$order->ordered_at, $order->pickup_date] as $date) {
                    if ($date !== null) {
                        $dates[] = $date;
                    }
                }
            }

            foreach (Expense::query()->inRandomOrder()->limit(5)->get() as $expense) {
                $dates[] = $expense->incurred_at;
            }

            foreach (WastedMaterial::query()->inRandomOrder()->limit(5)->get() as $waste) {
                $dates[] = $waste->logged_at;
            }

            foreach (StockLedger::query()->inRandomOrder()->limit(5)->get() as $ledger) {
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
}
