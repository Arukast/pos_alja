<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Attribute;
use App\Models\AttributeType;
use App\Models\Backup;
use App\Models\BackupSetting;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuantityDiscount;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\StockLedger;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WastedMaterial;
use App\Modules\Inventory\Queries\InventoryValuationQuery;
use App\Modules\Reporting\Queries\BaseCostQuery;
use App\Modules\Reporting\Queries\CashflowQuery;
use App\Modules\Reporting\Queries\GrossRevenueQuery;
use App\Modules\Reporting\Queries\LeaderboardQuery;
use App\Modules\Reporting\Queries\NetProfitQuery;
use App\Modules\Reporting\Queries\ReceivablesAgingQuery;
use App\Modules\Reporting\Queries\WasteReportQuery;
use App\Modules\Sales\Support\CashierShiftSummary;
use App\Services\AuditLogger;
use App\Services\ProductionMaterialUsage;
use App\Services\QuotePricingService;
use App\Support\Decimal;
use App\Support\ExpenseCategory;
use App\Support\MaterialPricing;
use App\Support\WeightedAverageCost;
use Database\Seeders\Builders\AuditRecorder;
use Database\Seeders\Builders\BackupHistoryBuilder;
use Database\Seeders\Builders\CashierShiftBuilder;
use Database\Seeders\Builders\CatalogBuilder;
use Database\Seeders\Builders\InventoryOpsBuilder;
use Database\Seeders\Builders\LedgerRecorder;
use Database\Seeders\Builders\SalesInvoiceBuilder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HugeDatasetSeeder;
use Database\Seeders\MinimalUserSeeder;
use Database\Seeders\PrintShopCatalog;
use Database\Seeders\QaScenarioSeeder;
use Database\Seeders\SeededRandom;
use Database\Seeders\SeedSimulation;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Ramsey\Uuid\Uuid;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

#[Group('seeders')]
class SeedersTest extends TestCase
{
    use RefreshDatabase;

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

            $this->assertSame(40, User::query()->count());
            $this->assertSame(2, User::query()->where('role', 'owner')->count());
            $this->assertSame(2, User::query()->where('role', 'owner')->whereNull('branch_id')->count());
            $this->assertSame(4, User::query()->where('role', 'manager')->count());
            foreach (['JKT' => 2, 'BDG' => 1, 'SUB' => 1] as $code => $expectedManagers) {
                $branchId = Branch::query()->where('code', $code)->sole()->id;
                $this->assertSame($expectedManagers, User::query()->where('role', 'manager')->where('branch_id', $branchId)->count(), $code);
            }
            // 9 active cashiers + 1 inactive ex-cashier; 12 designers; 12 production.
            $this->assertSame(9, User::query()->where('role', 'cashier')->where('is_active', true)->count());
            $this->assertSame(10, User::query()->where('role', 'cashier')->count());
            $this->assertSame(12, User::query()->where('role', 'designer')->count());
            $this->assertSame(12, User::query()->where('role', 'production')->count());
            $inactive = User::query()->where('username', 'eks.kasir.sub')->sole();
            $this->assertFalse((bool) $inactive->is_active);
            $this->assertSame('SUB', Branch::query()->whereKey($inactive->branch_id)->sole()->code);
            $this->assertNull($inactive->last_login_at);
            $mustChange = User::query()->where('must_change_password', true)->get();
            $this->assertCount(1, $mustChange);
            $this->assertSame('produksi4.sub', $mustChange->sole()->username);
            $this->assertSame(
                4,
                User::query()->where('role', 'production')
                    ->where('branch_id', Branch::query()->where('code', 'SUB')->sole()->id)->count()
            );
            $usernames = User::query()->pluck('username')->all();
            $this->assertSame($usernames, array_unique($usernames));
            $this->assertSame(
                User::query()->pluck('name')->count(),
                User::query()->pluck('name')->unique()->count()
            );
            $this->assertSame(
                User::query()->pluck('phone')->count(),
                User::query()->pluck('phone')->unique()->count()
            );
            foreach (User::query()->get() as $user) {
                $this->assertSame($user->username, explode('@', (string) $user->email)[0], $user->username);
                $this->assertTrue(Hash::check('password', $user->password), $user->username);
                if ((bool) $user->is_active) {
                    $this->assertNotNull($user->last_login_at, $user->username);
                }
            }

            $branchIds = Branch::query()->orderBy('code')->pluck('id')->all();
            $this->assertCount(count(PrintShopCatalog::branches()), $branchIds);
            foreach (User::query()->where('role', '!=', 'owner')->orderBy('email')->get() as $user) {
                $this->assertContains($user->branch_id, $branchIds);
            }

            $simulation = new SeedSimulation(3, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
            $catalogProductCount = count(PrintShopCatalog::products());
            $this->assertSame(29, $catalogProductCount);
            // Full catalog in every branch except the single soft-deleted product.
            $this->assertSame($catalogProductCount * 3 - 1, Product::query()->count());
            $this->assertSame($catalogProductCount * 3, Product::withTrashed()->count());
            foreach (Branch::query()->orderBy('code')->get() as $branch) {
                $expected = $branch->code === $simulation->softDeletedProductBranchCode
                    ? $catalogProductCount - 1
                    : $catalogProductCount;
                $this->assertSame($expected, Product::query()->where('branch_id', $branch->id)->count(), $branch->code);
            }
            $trashedProduct = Product::onlyTrashed()->sole();
            $this->assertSame($simulation->softDeletedProduct, $trashedProduct->name);
            $this->assertSame(
                $simulation->softDeletedProductBranchCode,
                Branch::query()->whereKey($trashedProduct->branch_id)->sole()->code
            );
            $this->assertSame(0, Order::query()->where('product_id', $trashedProduct->id)->count());
            $this->assertSame(22, Material::query()->count());
            $this->assertSame(23, Material::withTrashed()->count());
            $this->assertTrue(Material::withTrashed()->where('name', 'Flexi Frontlite 240g (Diskontinu)')->sole()->trashed());
            $this->assertSame(
                count(PrintShopCatalog::attributes()) * count(PrintShopCatalog::branches()),
                Attribute::query()->count()
            );
            $this->assertSame(30, Customer::query()->count());
            $this->assertSame(31, Customer::withTrashed()->count());
            $this->assertGreaterThanOrEqual(80, Invoice::query()->count());
            $this->assertLessThanOrEqual(160, Invoice::query()->count());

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
                $this->assertTrue((bool) $branch->is_active, $branch->code);
                $expectedReseller = $branch->code === 'SUB' ? '12.00' : '10.00';
                $this->assertSame($expectedReseller, Decimal::money($branch->reseller_discount_percent), $branch->code);
                $expectedMinDp = $branch->code === 'SUB' ? '60.00' : '50.00';
                $this->assertSame($expectedMinDp, Decimal::money($branch->min_dp_percent), $branch->code);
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
                ->where('orders.is_manual_price', false)
                ->where('orders.is_outsourced', false)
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
                    'variant_id' => $order->variant_id,
                    'sides' => $order->sides,
                    'page_count' => $order->page_count,
                ]);

                $this->assertSame(Decimal::money($quote['unit_price']), Decimal::money($order->unit_price));
                $this->assertSame(
                    Decimal::money($quote['subtotal']),
                    Decimal::money((float) $order->subtotal - (float) $order->design_fee)
                );
                $this->assertSame(Decimal::money($quote['cost']), Decimal::money($order->cost));
                $this->assertSame(
                    Decimal::money((float) $quote['profit'] + (float) $order->design_fee),
                    Decimal::money($order->profit)
                );
            }

            $selectedOrder = Order::query()
                ->join('invoices', 'invoices.id', '=', 'orders.invoice_id')
                ->whereNotNull('orders.width')
                ->whereNotNull('orders.length')
                ->whereNotNull('orders.selected_attributes')
                ->whereHas('product', fn (Builder $query) => $query->where('uses_attributes', true))
                ->orderBy('invoices.invoice_number')
                ->get(['orders.*'])
                ->first(static fn (Order $order): bool => is_array($order->selected_attributes) && $order->selected_attributes !== []);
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
                $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}/', (string) $date);
            }

            $rawPaymentCreatedAt = DB::table('payments')->value('created_at');
            $this->assertNotNull($rawPaymentCreatedAt);
            $this->assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $rawPaymentCreatedAt);
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }

        $this->assertSame($dispatcher, $connection->getEventDispatcher());
    }

    public function test_huge_guaranteed_showcases_exist_per_branch(): void
    {
        $simulation = new SeedSimulation(3, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(days: 3, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $anchor = Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE);
        $branches = Branch::query()->orderBy('code')->get()->keyBy('code');

        // WAC setup: day-0 override purchase at global x1.12 + received transfer
        // to the next branch, both before any invoice pricing (aged orders
        // below write zero ledger rows).
        $wacMaterial = Material::query()->where('name', $simulation->costOverrideMaterial)->sole();
        $globalCost = (float) $wacMaterial->cost;
        $wacPurchase = Purchase::query()->where('idempotency_key', 'HUGE-WAC-PUR-'.$simulation->costOverrideCode)->sole();
        $this->assertSame(
            Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE)->subDays(2)->toDateString(),
            Carbon::parse($wacPurchase->purchased_at)->toDateString()
        );
        $this->assertSame(
            Decimal::money($simulation->purchaseUnitCost($simulation->costOverrideCode, $simulation->costOverrideMaterial, $globalCost)),
            Decimal::money($wacPurchase->items()->sole()->unit_cost)
        );
        $codes = ['JKT', 'BDG', 'SUB'];
        $overrideIndex = array_search($simulation->costOverrideCode, $codes, true);
        $destCode = $codes[(int) $overrideIndex + 1 >= 3 ? 0 : (int) $overrideIndex + 1];
        $wacTransfer = StockTransfer::query()->where('transfer_number', 'HUGE-WAC-TRF-01')->sole();
        $this->assertSame('received', $wacTransfer->status);
        $this->assertSame($simulation->costOverrideCode, $wacTransfer->sourceBranch->code);
        $this->assertSame($destCode, $wacTransfer->destinationBranch->code);
        foreach ([$simulation->costOverrideCode, $destCode] as $code) {
            $stock = MaterialBranchStock::query()
                ->where('branch_id', $branches[$code]->id)
                ->where('material_id', $wacMaterial->id)
                ->sole();
            $this->assertGreaterThan($globalCost, (float) $stock->cost, $code);
        }

        foreach ($branches as $branch) {
            $invoices = Invoice::query()->where('branch_id', $branch->id);

            // Aged receivables in all three buckets, pending + follow-up.
            foreach ([15 => '8_30', 42 => '31_60', 68 => 'over_60'] as $daysAgo => $bucket) {
                $aged = (clone $invoices)
                    ->where('created_date', $anchor->copy()->subDays($daysAgo)->toDateString())
                    ->where('status', 0)
                    ->get()
                    ->firstWhere('follow_up', true);
                $this->assertNotNull($aged, "{$branch->code} aged {$bucket}");
                $this->assertNotEmpty($aged->follow_up_note);
                $this->assertLessThan($anchor->toDateString(), (string) $aged->deadline);
                $agedOrder = $aged->orders()->sole();
                $this->assertSame(0, (int) $agedOrder->status);
                $this->assertSame(0, StockLedger::query()->where('reference_type', 'order')->where('reference_id', $agedOrder->id)->count());
            }
            $this->travelTo($anchor->copy()->setTime(12, 0));
            try {
                $aging = (new ReceivablesAgingQuery)->get($branch->id);
            } finally {
                $this->travelBack();
            }
            foreach (['8_30', '31_60', 'over_60'] as $bucket) {
                $this->assertGreaterThanOrEqual(1, $aging['summary']['buckets'][$bucket]['count'], "{$branch->code} {$bucket}");
            }

            // DP overrides: unpaid at 0.00% and at 30.00%.
            $dp0 = (clone $invoices)->where('status', 0)->where('min_dp_override_percent', '0.00')->first();
            $this->assertNotNull($dp0, $branch->code.' DP 0%');
            $this->assertNotNull($dp0->min_dp_override_by);
            $this->assertTrue($dp0->isPaymentClearedForProduction());
            $this->assertTrue(
                (clone $invoices)->where('status', 0)->where('min_dp_override_percent', '30.00')->exists(),
                $branch->code.' DP 30%'
            );

            // Outsource trio.
            $orders = Order::query()->whereHas('invoice', fn (Builder $q) => $q->where('branch_id', $branch->id));
            $atVendor = (clone $orders)->where('is_outsourced', true)->where('outsource_status', 'at_vendor')->first();
            $this->assertNotNull($atVendor, $branch->code.' at_vendor');
            $this->assertSame(1, (int) $atVendor->status);
            $received = (clone $orders)->where('is_outsourced', true)->where('outsource_status', 'received')->first();
            $this->assertNotNull($received, $branch->code.' received');
            $this->assertSame(2, (int) $received->status);
            $this->assertNotSame(Decimal::money($received->outsource_cost), Decimal::money($received->outsource_original_cost));
            $cancelledOutsource = (clone $orders)->where('is_outsourced', true)->where('outsource_status', 'cancelled')->first();
            $this->assertNotNull($cancelledOutsource, $branch->code.' cancelled outsource');
            $this->assertSame(4, (int) $cancelledOutsource->status);
            $cancelledInvoice = $cancelledOutsource->invoice;
            $this->assertSame(3, (int) $cancelledInvoice->status);
            // Pre-cancellation clearance evidence: 0.00% DP override (the
            // model method itself reports false once status is cancelled).
            $this->assertSame('0.00', Decimal::money($cancelledInvoice->min_dp_override_percent));

            // Cancellation trio (+ Transfer shop-fault refund).
            $this->assertTrue((clone $invoices)->where('status', 3)->whereNull('cancel_fault')->where('dp_amount', '0.00')->exists(), $branch->code.' unpaid cancel');
            $customerFault = (clone $invoices)->where('status', 3)->where('cancel_fault', 'customer_fault')->first();
            $this->assertNotNull($customerFault, $branch->code.' customer_fault');
            $this->assertGreaterThan(0.0, (float) $customerFault->forfeited_amount);
            $this->assertSame(0, $customerFault->refunds()->count());
            $shopFaults = (clone $invoices)->where('status', 3)->where('cancel_fault', 'shop_fault')->get();
            $this->assertGreaterThanOrEqual(2, $shopFaults->count(), $branch->code.' shop_fault');
            $refundMethods = $shopFaults->flatMap(static fn (Invoice $inv) => $inv->refunds()->pluck('refund_method'))->unique()->all();
            $this->assertContains('Cash', $refundMethods);
            $this->assertContains('Transfer', $refundMethods);
            foreach ($shopFaults as $shopFault) {
                $this->assertGreaterThan(0.0, (float) $shopFault->refunded_amount);
                $this->assertGreaterThanOrEqual(1, $shopFault->refunds()->count());
            }

            // Failed order with reversal + waste; standalone waste.
            $failed = (clone $orders)->where('status', 3)->first();
            $this->assertNotNull($failed, $branch->code.' failed');
            $usageCount = StockLedger::query()->where('reference_type', 'order')->where('reference_id', $failed->id)->where('type', 'usage')->count();
            $this->assertGreaterThanOrEqual(1, $usageCount);
            $this->assertSame($usageCount, StockLedger::query()->where('reference_type', 'order')->where('reference_id', $failed->id)->where('type', 'usage_reversal')->count());
            $this->assertTrue(WastedMaterial::query()->where('order_id', $failed->id)->exists());
            $this->assertTrue(WastedMaterial::query()->where('branch_id', $branch->id)->whereNull('order_id')->exists(), $branch->code.' standalone waste');

            // Manual price + audit.
            $manual = (clone $orders)->where('is_manual_price', true)->first();
            $this->assertNotNull($manual, $branch->code.' manual');
            $this->assertSame(1, ActivityLog::query()->where('action', 'MANUAL_PRICE')->where('model_id', $manual->id)->count());

            // Purchases: Tempo states, return, void, conversions, no double count.
            $purchases = Purchase::query()->where('branch_id', $branch->id);
            $this->assertTrue((clone $purchases)->where('payment_method', 'Tempo')->where('payment_status', 'unpaid')->where('due_date', '<', $anchor->toDateString())->exists(), $branch->code.' tempo overdue');
            $partial = (clone $purchases)->where('payment_method', 'Tempo')->where('payment_status', 'partial')->first();
            $this->assertNotNull($partial, $branch->code.' tempo partial');
            $this->assertGreaterThanOrEqual(1, $partial->payments()->count());
            $this->assertTrue(PurchaseReturn::query()->where('purchase_id', $partial->id)->exists());
            $paidTempo = (clone $purchases)->where('payment_method', 'Tempo')->where('payment_status', 'paid')->first();
            $this->assertNotNull($paidTempo, $branch->code.' tempo paid');
            $this->assertGreaterThanOrEqual(1, $paidTempo->payments()->count());
            $this->assertTrue((clone $purchases)->whereNotNull('voided_at')->exists(), $branch->code.' voided purchase');
            $purchaseUnits = Purchase::query()->where('branch_id', $branch->id)->with('items')->get()
                ->flatMap(static fn (Purchase $p) => $p->items->pluck('purchase_unit'))->unique()->all();
            foreach (['roll', 'rim', 'pack', 'box'] as $unit) {
                $this->assertContains($unit, $purchaseUnits, $branch->code.' conversion '.$unit);
            }

            // Opnames: one of each status.
            foreach (['finalized', 'draft', 'cancelled'] as $status) {
                $this->assertTrue(StockOpname::query()->where('branch_id', $branch->id)->where('status', $status)->exists(), $branch->code.' opname '.$status);
            }
            $finalized = StockOpname::query()->where('branch_id', $branch->id)->where('status', 'finalized')->first();
            $this->assertNotSame('0.00', Decimal::money($finalized->total_variance_value));
            $this->assertTrue(StockLedger::query()->where('type', 'opname')->where('reference_id', $finalized->id)->exists());

            // Expenses: voided >=2, multiple categories/methods.
            $this->assertGreaterThanOrEqual(2, Expense::query()->where('branch_id', $branch->id)->whereNotNull('voided_at')->count(), $branch->code.' voided expenses');
            $liveExpenses = Expense::query()->where('branch_id', $branch->id)->whereNull('voided_at')->get();
            $this->assertGreaterThanOrEqual(6, $liveExpenses->pluck('category')->unique()->count(), $branch->code.' expense categories');
            foreach (['Cash', 'Transfer', 'QRIS'] as $method) {
                $this->assertContains($method, $liveExpenses->pluck('payment_method')->unique()->all(), $branch->code.' expense '.$method);
            }

            // Shifts: min(14, days-1) = 2 closed (Cash refund inside the
            // anchor-1 window) + 1 open at anchor 08:00 / 500000.
            $closedShifts = CashierShift::query()->where('branch_id', $branch->id)->where('status', 'closed')->get();
            $this->assertCount(2, $closedShifts, $branch->code.' closed shifts');
            $windowShift = $closedShifts->firstWhere(
                static fn (CashierShift $s): bool => Carbon::parse($s->opened_at)->toDateString() === $anchor->copy()->subDay()->toDateString()
            );
            $this->assertNotNull($windowShift);
            $this->assertGreaterThan(0.0, (float) $windowShift->cash_refunds_total, $branch->code.' cash refund in closed window');
            $totals = (new CashierShiftSummary)->summarize(
                $branch->id,
                Carbon::parse($windowShift->opened_at)->format('Y-m-d H:i:s'),
                Carbon::parse($windowShift->closed_at),
                (string) $windowShift->opening_cash
            );
            foreach (['cash_payments_total', 'transfer_payments_total', 'qris_payments_total', 'cash_expenses_total', 'cash_refunds_total', 'expected_cash'] as $field) {
                $this->assertSame(Decimal::money($totals[$field]), Decimal::money($windowShift->{$field}), $branch->code.' '.$field);
            }
            $openShift = CashierShift::query()->where('branch_id', $branch->id)->where('status', 'open')->sole();
            $this->assertSame($anchor->toDateString().' 08:00:00', Carbon::parse($openShift->opened_at)->format('Y-m-d H:i:s'));
            $this->assertSame('500000.00', Decimal::money($openShift->opening_cash));

            // Low-stock target below minimum in every branch.
            $concorde = Material::query()->where('name', 'Kertas Concorde 220g A3')->sole();
            $concordeStock = MaterialBranchStock::query()->where('branch_id', $branch->id)->where('material_id', $concorde->id)->sole();
            $this->assertLessThan((float) $concordeStock->min_stock, (float) $concordeStock->current_stock, $branch->code);
        }

        // Direct purchases never create PurchasePayment rows (globally).
        $directIds = Purchase::query()->whereIn('payment_method', ['Cash', 'Transfer', 'QRIS'])->pluck('id')->all();
        $this->assertSame(0, PurchasePayment::query()->whereIn('purchase_id', $directIds)->count());

        // Transfers cover all statuses; cancelled carries a reversal.
        $this->assertSame(['cancelled', 'in_transit', 'received'], StockTransfer::query()->pluck('status')->unique()->sort()->values()->all());
        $cancelledTransfer = StockTransfer::query()->where('status', 'cancelled')->first();
        $this->assertTrue(StockLedger::query()->where('type', 'transfer_reversal')->where('reference_id', $cancelledTransfer->id)->exists());

        // Waste on the soft-deleted legacy material.
        $this->assertTrue(WastedMaterial::query()->whereHas('material', fn (Builder $q) => $q->whereNotNull('materials.deleted_at'))->exists());

        // Ledger chronology: logged_at non-decreasing in insertion (id) order
        // per (branch, material); final balance equals branch stock; no negatives.
        $previousByPair = [];
        foreach (StockLedger::query()->orderBy('branch_id')->orderBy('material_id')->orderBy('id')->get() as $ledger) {
            $key = $ledger->branch_id.'|'.$ledger->material_id;
            if (isset($previousByPair[$key])) {
                $this->assertGreaterThanOrEqual($previousByPair[$key], (string) $ledger->logged_at, $key);
            }
            $previousByPair[$key] = (string) $ledger->logged_at;
            $this->assertGreaterThanOrEqual(0.0, (float) $ledger->remaining_stock, $key);
        }
        foreach (MaterialBranchStock::query()->get() as $stock) {
            $this->assertGreaterThanOrEqual(0.0, (float) $stock->current_stock, $stock->material_id);
            $last = StockLedger::query()->where('branch_id', $stock->branch_id)->where('material_id', $stock->material_id)
                ->orderBy('logged_at')->orderBy('id')->get()->last();
            if ($last !== null) {
                $this->assertSame(Decimal::money($last->remaining_stock), Decimal::money($stock->current_stock));
            }
        }

        // OrderStatusLog on every order; backups seeded.
        $this->assertSame(0, Order::query()->whereDoesntHave('statusLogs')->count());
        $this->assertSame(1, BackupSetting::query()->count());
        $this->assertSame(3, Backup::query()->count());
        $this->assertSame(0, Backup::query()->whereNotNull('local_path')->count());
    }

    public function test_huge_login_table_username_first_and_days_one_works(): void
    {
        (new HugeDatasetSeeder(days: 1, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $this->assertSame(40, User::query()->count());
        $this->assertGreaterThanOrEqual(42, Invoice::query()->count());
        foreach (Branch::query()->get() as $branch) {
            $this->assertSame(1, CashierShift::query()->where('branch_id', $branch->id)->where('status', 'open')->count());
            $this->assertSame(0, CashierShift::query()->where('branch_id', $branch->id)->where('status', 'closed')->count());
        }

        $command = new class extends Command
        {
            /** @var list<string> */
            public array $headers = [];

            /** @var list<array<int, string>> */
            public array $rows = [];

            public function table($headers, $rows, $tableStyle = 'default', array $columnStyles = []): void
            {
                $this->headers = $headers;
                $this->rows = $rows;
            }
        };

        $seeder = new HugeDatasetSeeder(days: 1, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED);
        $seeder->setCommand($command);
        $seeder->run();

        $this->assertSame(['Username', 'Email', 'Role', 'Branch', 'Password'], $command->headers);
        $this->assertCount(40, $command->rows);
        $usernames = array_map(static fn (array $row): string => $row[0], $command->rows);
        $sorted = $usernames;
        sort($sorted);
        $this->assertSame($sorted, $usernames);
        foreach ($command->rows as $row) {
            $this->assertStringNotContainsString('@', $row[0]);
            $this->assertStringContainsString('@alja.co.id', $row[1]);
            $this->assertSame('password', $row[4]);
        }
        $this->assertContains('owner', $usernames);
        $this->assertContains('produksi4.sub', $usernames);
        $this->assertContains('eks.kasir.sub', $usernames);
    }

    public function test_seeded_categories_have_unique_names(): void
    {
        (new QaScenarioSeeder)->run();

        $duplicates = ProductCategory::query()
            ->pluck('name')
            ->map(static fn (string $name): string => mb_strtolower($name))
            ->duplicates();

        $this->assertTrue($duplicates->isEmpty());
    }

    public function test_catalog_declares_canonical_categories_units_and_yields(): void
    {
        $categories = PrintShopCatalog::categories();
        $this->assertCount(10, $categories);
        $this->assertArrayHasKey('Nota & Administrasi', $categories);
        $this->assertArrayNotHasKey('Nota', $categories);
        $this->assertArrayNotHasKey('NOTA', $categories);

        foreach ($categories as $name => $category) {
            $this->assertSame($name, $category['name']);
            $this->assertNotSame('', trim($category['description']));
        }

        $attributes = collect(PrintShopCatalog::attributes())->keyBy('name')->all();
        $this->assertArrayHasKey('Lipat 2/3', $attributes);
        $this->assertArrayHasKey('Selongsong', $attributes);
        $this->assertArrayNotHasKey('Potong A5', $attributes);

        foreach ($attributes as $name => $attribute) {
            $this->assertContains($attribute['pricing_unit'], ['per_pcs', 'per_m2', 'per_sheet', 'flat']);
            if (str_starts_with($name, 'Laminasi')) {
                $this->assertSame('per_m2', $attribute['pricing_unit']);
            }
            if (in_array($name, ['Mata Ayam', 'Selongsong', 'Lipat 2/3'], true)) {
                $this->assertSame('per_pcs', $attribute['pricing_unit']);
            }
            if (in_array($name, ['Kiss Cut (Half Cut Stiker)', 'Die Cut (Putus Bentuk)', 'Potong Jadi / Sisir'], true)) {
                $this->assertSame('per_sheet', $attribute['pricing_unit']);
            }
        }

        $this->assertSame('1.1000', $attributes['Laminasi Glossy']['material_usage_per_unit']);
        $this->assertNull($attributes['Lipat 2/3']['material_usage_per_unit']);
        $this->assertSame('Plastik Laminasi Roll Glossy/Doff', $attributes['Laminasi Glossy']['material']);
        $this->assertSame('4.0000', PrintShopCatalog::materialYields()['Cetak Brosur A5 Art Paper 150g']['Art Paper 150g A3+']);
        $this->assertSame('2.0000', PrintShopCatalog::materialYields()['Cetak Brosur A4 Art Paper 150g']['Art Paper 150g A3+']);
    }

    public function test_catalog_product_attributes_are_compatible_and_unit_aware(): void
    {
        $mapping = PrintShopCatalog::productAttributes();
        $catalogAttributeNames = array_column(PrintShopCatalog::attributes(), 'name');

        foreach (PrintShopCatalog::products() as $product) {
            $this->assertArrayHasKey($product['name'], $mapping);
            if (! $product['uses_attributes']) {
                $this->assertSame([], $mapping[$product['name']]);
            }
            foreach ($mapping[$product['name']] as $attributeName => $overrides) {
                $this->assertContains($attributeName, $catalogAttributeNames, "{$product['name']}/{$attributeName} must be a catalog attribute");
                if (isset($overrides['pricing_unit'])) {
                    $this->assertContains($overrides['pricing_unit'], ['per_pcs', 'per_m2', 'per_sheet', 'flat'], "{$product['name']}/{$attributeName}");
                }
                if (isset($overrides['material_usage_per_unit'])) {
                    $this->assertGreaterThan(0.0, (float) $overrides['material_usage_per_unit'], "{$product['name']}/{$attributeName}");
                }
            }
            if ($product['category'] === 'Print Digital A3+') {
                $paperFinishing = array_intersect(
                    array_keys($mapping[$product['name']]),
                    ['Lipat 2/3', 'Laminasi Glossy', 'Laminasi Doff', 'Laminasi Spot UV', 'Potong Jadi / Sisir', 'Kiss Cut (Half Cut Stiker)', 'Die Cut (Putus Bentuk)']
                );
                $this->assertNotEmpty($paperFinishing, "{$product['name']} must have paper finishing or cutting");
            }
        }

        $brosurA5 = $mapping['Cetak Brosur A5 Art Paper 150g'];
        $this->assertNotContains('Rangka X-Banner Fiber 60x160', array_keys($brosurA5));
        $this->assertSame('per_pcs', $brosurA5['Potong Jadi / Sisir']['pricing_unit']);
        $this->assertSame('per_pcs', $brosurA5['Laminasi Glossy']['pricing_unit']);
        $this->assertSame('0.0350', $brosurA5['Laminasi Glossy']['material_usage_per_unit']);
        $this->assertSame('per_pcs', $brosurA5['Laminasi Doff']['pricing_unit']);
        $this->assertSame('per_pcs', $brosurA5['Laminasi Spot UV']['pricing_unit']);

        $this->assertSame('0.0350', $mapping['Cetak Brosur A4 Art Paper 150g']['Laminasi Glossy']['material_usage_per_unit']);
        $this->assertSame('0.0055', $mapping['Kartu Nama 9x5.5cm (Box Isi 100)']['Laminasi Glossy']['material_usage_per_unit']);
        $this->assertSame('per_sheet', $mapping['Cetak Poster A3+ Art Carton 260g']['Potong Jadi / Sisir']['pricing_unit']);
        $this->assertSame('0.1600', $mapping['Cetak Poster A3+ Art Carton 260g']['Laminasi Glossy']['material_usage_per_unit']);
        $this->assertSame('per_sheet', $mapping['Stiker Chromo A3+ Print & Cut']['Laminasi Glossy']['pricing_unit']);
        $this->assertArrayHasKey('Kiss Cut (Half Cut Stiker)', $mapping['Stiker Chromo A3+ Print & Cut']);
        $this->assertArrayHasKey('Die Cut (Putus Bentuk)', $mapping['Stiker Chromo A3+ Print & Cut']);

        foreach (['Print Dokumen HVS A4 Hitam Putih', 'Print Dokumen HVS A4 Full Colour'] as $name) {
            $this->assertArrayHasKey('Lipat 2/3', $mapping[$name]);
            $this->assertSame('per_sheet', $mapping[$name]['Laminasi Glossy']['pricing_unit']);
            $this->assertSame('0.1600', $mapping[$name]['Laminasi Glossy']['material_usage_per_unit']);
        }

        foreach ($mapping as $productName => $attributes) {
            foreach ($attributes as $attributeName => $overrides) {
                if (in_array($attributeName, ['Selongsong', 'Rangka X-Banner Fiber 60x160', 'Rangka X-Banner Aluminium 80x180', 'Rangka Roll Up Aluminium 60x160', 'Rangka Roll Up Aluminium 80x200'], true)) {
                    $this->assertSame('per_pcs', $overrides['pricing_unit'] ?? null, "{$productName}/{$attributeName} must charge per piece");
                }
                if (str_starts_with($attributeName, 'Rangka ')) {
                    $this->assertTrue(
                        str_contains($productName, 'X-Banner') && str_contains($attributeName, 'X-Banner')
                        || str_contains($productName, 'Roll Up') && str_contains($attributeName, 'Roll Up'),
                        "{$productName} must not use {$attributeName}",
                    );
                }
            }
        }

        $this->assertSame(
            ['Rangka X-Banner Fiber 60x160' => ['pricing_unit' => 'per_pcs'], 'Rangka X-Banner Aluminium 80x180' => ['pricing_unit' => 'per_pcs']],
            $mapping['X-Banner Standar + Cetak'],
        );
        $this->assertSame(
            ['Rangka Roll Up Aluminium 60x160' => ['pricing_unit' => 'per_pcs'], 'Rangka Roll Up Aluminium 80x200' => ['pricing_unit' => 'per_pcs']],
            $mapping['Roll Up Banner Aluminium + Cetak'],
        );
        $this->assertSame([], $mapping['Stempel Flash Otomatis']);
        $this->assertSame([], $mapping['Mug Keramik Custom Press']);

        foreach (['Spanduk Flexi China 280g', 'Spanduk Flexi Korea 440g', 'Poster & Banner Albatros Indoor'] as $name) {
            $this->assertArrayHasKey('Mata Ayam', $mapping[$name]);
            $this->assertArrayHasKey('Selongsong', $mapping[$name]);
            $this->assertSame('per_pcs', $mapping[$name]['Selongsong']['pricing_unit']);
            $this->assertArrayHasKey('Laminasi Glossy', $mapping[$name]);
            $this->assertSame('per_m2', $mapping[$name]['Laminasi Glossy']['pricing_unit']);
            $this->assertSame('1.1000', $mapping[$name]['Laminasi Glossy']['material_usage_per_unit']);
            $this->assertSame('per_pcs', $mapping[$name]['Potong Jadi / Sisir']['pricing_unit']);
        }
        $this->assertArrayNotHasKey('Laminasi Glossy', $mapping['Backdrop Kain Satin / Spandex']);
        $this->assertArrayHasKey('Selongsong', $mapping['Backdrop Kain Satin / Spandex']);
        $this->assertArrayNotHasKey('Selongsong', $mapping['Neon Box Akrilik Custom']);
        $this->assertArrayHasKey('Mata Ayam', $mapping['Backdrop Kain Satin / Spandex']);

        foreach (['ID Card PVC + Tali Lanyard Printing', 'Kartu Nama 9x5.5cm (Box Isi 100)'] as $name) {
            foreach (['Laminasi Glossy', 'Laminasi Doff', 'Potong Jadi / Sisir'] as $attributeName) {
                $this->assertArrayHasKey($attributeName, $mapping[$name]);
            }
            $this->assertSame('per_pcs', $mapping[$name]['Laminasi Glossy']['pricing_unit']);
            $this->assertSame('0.0055', $mapping[$name]['Laminasi Glossy']['material_usage_per_unit']);
            $this->assertSame('per_pcs', $mapping[$name]['Potong Jadi / Sisir']['pricing_unit']);
        }
    }

    public function test_huge_reseed_converges_custom_category_description_and_refreshes_new_columns(): void
    {
        $args = ['days' => 1, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        (new HugeDatasetSeeder(...$args))->run();

        $category = ProductCategory::query()->where('name', 'Nota & Administrasi')->sole();
        $category->update(['description' => 'Catatan kustom cabang']);
        $categoryId = $category->id;
        $product = Product::query()->where('name', 'Cetak Brosur A5 Art Paper 150g')->firstOrFail();
        $categoryReference = $product->product_category_id;
        $glossy = Attribute::query()->where('branch_id', $product->branch_id)->where('name', 'Laminasi Glossy')->sole();
        $glossy->update(['pricing_unit' => 'per_pcs', 'material_usage_per_unit' => '0.0005']);
        DB::table('attribute_product')->where('product_id', $product->id)->where('attribute_id', $glossy->id)
            ->update(['pricing_unit' => 'per_m2', 'material_usage_per_unit' => '0.0200']);

        (new HugeDatasetSeeder(...$args))->run();

        // CatalogBuilder converges category values on re-run: the custom
        // description is replaced by the catalog description, but the row
        // identity (and therefore product references) is preserved.
        $this->assertSame(
            PrintShopCatalog::categories()['Nota & Administrasi']['description'],
            ProductCategory::query()->findOrFail($categoryId)->description,
        );
        $this->assertSame($categoryId, ProductCategory::query()->where('name', 'Nota & Administrasi')->sole()->id);
        $this->assertSame($categoryReference, Product::query()->findOrFail($product->id)->product_category_id);
        $this->assertSame('per_m2', $glossy->fresh()->pricing_unit);
        $this->assertSame('1.1000', number_format((float) $glossy->fresh()->material_usage_per_unit, 4, '.', ''));
        $this->assertSame('per_pcs', $this->pivotValue($product->id, $glossy->id, 'pricing_unit'));
        $this->assertSame('0.0350', number_format((float) $this->pivotValue($product->id, $glossy->id, 'material_usage_per_unit'), 4, '.', ''));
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
            'activity_logs', 'order_status_logs', 'invoice_refunds',
            'purchase_return_items', 'purchase_returns', 'purchase_payments',
            'stock_transfer_items', 'stock_transfers', 'stock_opname_items', 'stock_opnames',
            'stock_ledgers', 'wasted_materials', 'cashier_shifts',
            'purchase_items', 'purchases', 'payments',
            'orders', 'invoices', 'expenses', 'material_branch_stock',
            'product_bom_items', 'product_variants',
            'attribute_product', 'attribute_type_product', 'material_product', 'attributes',
            'product_quantity_discounts', 'products', 'materials', 'product_categories',
            'customers', 'suppliers', 'backups', 'backup_settings',
            'users', 'attribute_types', 'branches',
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
                ->join('products', 'products.id', '=', 'orders.product_id')
                ->orderBy('invoices.invoice_number')
                ->orderBy('products.name')
                ->orderBy('orders.quantity')
                ->orderBy('orders.unit_price')
                ->orderBy('orders.subtotal')
                ->get([
                    'invoices.invoice_number', 'products.name as product_name', 'orders.unit_price', 'orders.subtotal', 'orders.cost',
                    'orders.profit', 'orders.reseller_discount_percent', 'orders.quantity_discount_percent',
                    'orders.discount_amount', 'orders.quantity', 'orders.status',
                ])->toArray(),
            'payments' => Payment::query()
                ->orderBy('amount')->orderBy('payment_method')->orderBy('type')->orderBy('cash_received')
                ->get(['amount', 'payment_method', 'type', 'cash_received'])->toArray(),
            'ledgers' => StockLedger::query()
                ->join('branches', 'branches.id', '=', 'stock_ledgers.branch_id')
                ->join('materials', 'materials.id', '=', 'stock_ledgers.material_id')
                ->orderBy('stock_ledgers.logged_at')
                ->orderBy('branches.code')
                ->orderBy('materials.name')
                ->orderBy('stock_ledgers.type')
                ->orderBy('stock_ledgers.initial_stock')
                ->orderBy('stock_ledgers.remaining_stock')
                ->orderBy('stock_ledgers.added_stock')
                ->orderBy('stock_ledgers.used_stock')
                ->orderBy('stock_ledgers.wasted_stock')
                ->get([
                    'stock_ledgers.logged_at', 'branches.code as branch_code', 'materials.name as material_name',
                    'stock_ledgers.type', 'stock_ledgers.initial_stock', 'stock_ledgers.remaining_stock',
                    'stock_ledgers.added_stock', 'stock_ledgers.used_stock', 'stock_ledgers.wasted_stock',
                ])->toArray(),
        ];
    }

    public function test_huge_seeder_second_run_is_a_no_op(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $this->clearSeededTables();
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $before = $this->snapshotBusinessFields();
        $countsBefore = [
            'users' => User::query()->count(),
            'products' => Product::withTrashed()->count(),
            'trashed_products' => Product::onlyTrashed()->count(),
            'invoices' => Invoice::query()->count(),
            'ledgers' => StockLedger::query()->count(),
            'payments' => Payment::query()->count(),
        ];
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $this->assertSame($before, $this->snapshotBusinessFields());
        $this->assertSame($countsBefore, [
            'users' => User::query()->count(),
            'products' => Product::withTrashed()->count(),
            'trashed_products' => Product::onlyTrashed()->count(),
            'invoices' => Invoice::query()->count(),
            'ledgers' => StockLedger::query()->count(),
            'payments' => Payment::query()->count(),
        ]);
        $this->assertSame(2, User::query()->where('role', 'owner')->count());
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

        $orderHash = static fn (array $snapshot): string => md5((string) json_encode(array_map(
            static fn (array $order): array => [$order['invoice_number'], $order['product_name'], $order['quantity']],
            $snapshot['orders'],
        )));

        (new HugeDatasetSeeder(...$base))->run();
        $first = $this->snapshotBusinessFields();
        $this->clearSeededTables();
        (new HugeDatasetSeeder(...$base))->run();
        $second = $this->snapshotBusinessFields();
        $this->assertSame($first, $second);
        $this->assertSame($orderHash($first), $orderHash($second));

        $this->clearSeededTables();
        (new HugeDatasetSeeder(...['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => 20260202]))->run();
        $diverged = $this->snapshotBusinessFields();
        $this->assertNotSame($first, $diverged);
        $this->assertNotSame($orderHash($first), $orderHash($diverged));
    }

    public function test_huge_seeder_uses_fixed_anchor_date(): void
    {
        (new HugeDatasetSeeder(days: 1, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $anchor = Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE);

        // Daily/showcase invoices sit on the anchor; only the aged
        // receivable showcases predate it.
        $this->assertSame($anchor->toDateString(), Carbon::parse((string) Invoice::query()->max('created_date'))->toDateString());
        $anchorInvoice = Invoice::query()
            ->where('created_date', $anchor->toDateString())
            ->where('invoice_number', 'like', 'INV-%')
            ->firstOrFail();
        $this->assertStringContainsString($anchor->format('Ymd'), $anchorInvoice->invoice_number);
    }

    public function test_huge_invoice_numbers_continue_across_days(): void
    {
        $args = [
            'days' => 2,
            'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE,
            'seed' => HugeDatasetSeeder::DEFAULT_SEED,
        ];
        (new HugeDatasetSeeder(...$args))->run();

        // Daily invoices (INV-{code}-{Ymd}-{seq}) share one per-branch
        // sequence across days; aged/showcase HUGE-* numbers are excluded.
        foreach (Branch::query()->pluck('code') as $code) {
            $sequences = Invoice::query()
                ->join('branches', 'branches.id', '=', 'invoices.branch_id')
                ->where('branches.code', $code)
                ->where('invoices.invoice_number', 'like', 'INV-'.$code.'-%')
                ->pluck('invoices.invoice_number')
                ->map(static fn (string $number): int => (int) substr($number, -4))
                ->all();

            $this->assertGreaterThan(1, count($sequences), $code);
            sort($sequences);
            $this->assertSame(range(1, count($sequences)), $sequences, $code);
        }
    }

    public function test_huge_seeder_named_anchor_date_shifts_transaction_dates(): void
    {
        $anchor = '2024-06-15';
        (new HugeDatasetSeeder(days: 1, anchorDate: $anchor, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $anchorDate = Carbon::parse($anchor);

        // Every seeded transaction date shifts with the anchor: nothing is
        // after it, daily invoices/expenses sit on it, and the aged
        // receivable showcases reach back exactly 68 days.
        $this->assertSame($anchor, Carbon::parse((string) Invoice::query()->max('created_date'))->toDateString());
        $this->assertSame(
            $anchorDate->copy()->subDays(68)->toDateString(),
            Carbon::parse((string) Invoice::query()->min('created_date'))->toDateString(),
        );
        $this->assertSame($anchor, Carbon::parse((string) Expense::query()->max('incurred_at'))->toDateString());
        $this->assertStringContainsString(
            '20240615',
            Invoice::query()
                ->where('created_date', $anchor)
                ->where('invoice_number', 'like', 'INV-%')
                ->firstOrFail()
                ->invoice_number,
        );
    }

    public function test_huge_seeded_reseller_lines_use_exact_reseller_string(): void
    {
        (new HugeDatasetSeeder(days: 3, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $resellerOrders = Order::query()->with('invoice.branch')->where('customer_type', 'Reseller')->get();
        $this->assertNotEmpty($resellerOrders);
        foreach ($resellerOrders as $order) {
            $expected = $order->invoice->branch->code === 'SUB' ? '12.00' : '10.00';
            $this->assertSame($expected, Decimal::money($order->reseller_discount_percent), (string) $order->invoice->branch->code);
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

        $linkedMaterialId = Material::query()->where('name', 'Plastik Laminasi Roll Glossy/Doff')->sole()->id;
        $laminatingAttributeIds = Attribute::query()
            ->where('material_id', $linkedMaterialId)
            ->pluck('id')
            ->map(static fn (string $id): string => strtolower($id))
            ->all();
        $this->assertNotEmpty($laminatingAttributeIds);

        // The builder deducts ProductionMaterialUsage quantities for every
        // processing/completed/failed non-outsourced order; the lamination
        // roll portion must land in usage ledgers exactly.
        $usageService = app(ProductionMaterialUsage::class);
        $expected = 0.0;
        $ordersWithLamination = 0;
        $sawFractionalUsage = false;

        foreach (Order::query()->with('invoice')->whereIn('status', [1, 2, 3])->where('is_outsourced', false)->get() as $order) {
            $selected = array_map('strtolower', array_map('strval', (array) $order->selected_attributes));
            if (array_intersect($laminatingAttributeIds, $selected) === []) {
                continue;
            }
            $ordersWithLamination++;

            foreach ($usageService->usageLines($order, (string) $order->invoice->branch_id) as $usageLine) {
                if ((string) $usageLine['material_id'] !== (string) $linkedMaterialId) {
                    continue;
                }
                $quantity = (float) $usageLine['quantity'];
                $sawFractionalUsage = $sawFractionalUsage || abs($quantity - round($quantity)) > 0.001;
                $expected += (float) Decimal::money($quantity);
            }
        }

        $this->assertGreaterThan(0, $ordersWithLamination);
        $this->assertGreaterThan(0.0, $expected);
        $this->assertTrue($sawFractionalUsage, 'lamination usage must use fractional per-unit quantities');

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
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        // Opening stock is itself the first ledger movement (initial_stock
        // 0.00), so the net sum of movements must equal current stock.
        foreach (MaterialBranchStock::query()->get() as $stock) {
            $ledgers = StockLedger::query()
                ->where('branch_id', $stock->branch_id)
                ->where('material_id', $stock->material_id);
            $first = (clone $ledgers)->orderBy('logged_at')->orderBy('id')->first();
            $this->assertNotNull($first, $stock->branch_id.'|'.$stock->material_id);
            $this->assertSame('0.00', Decimal::money($first->initial_stock), $stock->material_id);

            $this->assertEqualsWithDelta(
                (float) $ledgers->sum('added_stock')
                    - (float) $ledgers->sum('used_stock') - (float) $ledgers->sum('wasted_stock'),
                (float) $stock->current_stock,
                0.01,
                $stock->material_id,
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

        // The day-0 WAC purchase is priced at global cost x1.12; the branch
        // stock cost is the WAC blend with opening stock, so it diverges
        // from (but stays above) the global cost instead of equalling it.
        $purchase = Purchase::query()->where('idempotency_key', 'HUGE-WAC-PUR-'.$simulation->costOverrideCode)->sole();
        $this->assertSame(
            Decimal::money($simulation->purchaseUnitCost($simulation->costOverrideCode, $simulation->costOverrideMaterial, (float) $material->cost)),
            Decimal::money($purchase->items()->sole()->unit_cost),
        );
        $this->assertGreaterThan((float) $material->cost, (float) $stock->cost);
        $catalogMaterial = collect(PrintShopCatalog::materials())->firstWhere('name', $simulation->costOverrideMaterial);
        $this->assertSame(Decimal::money($catalogMaterial['cost']), Decimal::money($material->cost));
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
        // Opening stock is written as the initial ledger movement, so the
        // movement net (without re-adding a simulated base) reconciles.
        $this->assertEqualsWithDelta(
            (float) $ledger->sum('added_stock') - (float) $ledger->sum('used_stock') - (float) $ledger->sum('wasted_stock'),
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

    public function test_huge_soft_deleted_product_is_never_ordered_and_reseed_is_no_op(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(...$args))->run();

        $branchId = Branch::query()->where('code', $simulation->softDeletedProductBranchCode)->sole()->id;
        $product = Product::withTrashed()
            ->where('branch_id', $branchId)
            ->where('name', $simulation->softDeletedProduct)
            ->sole();
        $this->assertTrue($product->trashed());
        $this->assertSame(0, Order::query()->where('product_id', $product->id)->count());

        $active = Product::query()->count();
        $trashed = Product::onlyTrashed()->count();
        (new HugeDatasetSeeder(...$args))->run();

        $this->assertSame($active, Product::query()->count());
        $this->assertSame($trashed, Product::onlyTrashed()->count());
    }

    #[Group('seeders-heavy-a')]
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

    #[Group('seeders-heavy-b')]
    public function test_huge_seeder_completes_for_december_anchor(): void
    {
        // Regression: with the default 30-day window ending 2026-12-18 the
        // SUB Kain Satin balance ran out mid-window (routine replenishment
        // could not match Backdrop consumption) and seeding threw.
        (new HugeDatasetSeeder(days: 30, anchorDate: '2026-12-18', seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $this->assertGreaterThan(0, Invoice::query()->count());
        foreach (MaterialBranchStock::query()->get() as $stock) {
            $this->assertGreaterThanOrEqual(0.0, (float) $stock->current_stock);
        }
    }

    public function test_huge_ledger_remaining_stock_tracks_running_balance(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        // UUID ids randomize same-date ties, so insertion order is recovered
        // by chaining initial/remaining balances (DFS) with non-decreasing
        // logged_at dates, ending exactly at current stock.
        $this->assertGreaterThan(0, StockLedger::query()->count());
        $this->assertLedgerChains();
    }

    public function test_huge_reseed_does_not_reuse_soft_deleted_natural_key(): void
    {
        $args = ['days' => 1, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        $simulation = new SeedSimulation(1, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        // Full catalog in every branch except the one soft-deleted copy.
        $active = count(PrintShopCatalog::products()) * count(PrintShopCatalog::branches()) - 1;

        (new HugeDatasetSeeder(...$args))->run();
        $this->assertSame($active, Product::query()->count());
        $this->assertSame(count(PrintShopCatalog::branches()) - 1, Product::query()->where('name', $simulation->softDeletedProduct)->count());

        (new HugeDatasetSeeder(...$args))->run();
        $this->assertSame($active, Product::query()->count());
        $this->assertSame(count(PrintShopCatalog::branches()) - 1, Product::query()->where('name', $simulation->softDeletedProduct)->count());
        $this->assertSame(1, Product::onlyTrashed()->count());
    }

    public function test_minimal_user_seeder_creates_one_user_per_valid_role_with_branch_scope(): void
    {
        $this->seed(MinimalUserSeeder::class);

        $branch = Branch::sole();
        $this->assertSame('JKT', $branch->code);
        $this->assertSame('Alja Digital Printing - Pusat Jakarta', $branch->name);
        $this->assertSame('Jl. Palmerah Barat No. 48, Jakarta Barat', $branch->address);
        $this->assertSame('021-53661280', $branch->phone);
        $this->assertTrue((bool) $branch->is_active);
        $this->assertSame('10.00', Decimal::money($branch->reseller_discount_percent));
        $this->assertSame('50.00', Decimal::money($branch->min_dp_percent));
        $this->assertSame('percent', $branch->priority_high_fee_type);
        $this->assertSame('15.00', Decimal::money($branch->priority_high_fee_value));
        $this->assertSame('percent', $branch->priority_urgent_fee_type);
        $this->assertSame('30.00', Decimal::money($branch->priority_urgent_fee_value));

        $settings = $branch->settings;
        $this->assertIsArray($settings);
        $this->assertSame('80mm', $settings['receipt_paper_width'] ?? null);
        $this->assertSame('Terima kasih telah berbelanja di Alja Digital Printing.', $settings['receipt_header_note'] ?? null);
        $this->assertSame('Transfer BCA 1234567890 / Mandiri 1370012345678 a.n. Alja Digital Printing, atau QRIS di kasir.', $settings['receipt_payment_info'] ?? null);
        $this->assertSame(['Barang yang sudah dibayar lunas dapat diambil dengan menunjukan nota. Komplain maksimal 3 hari sejak pengambilan.'], $settings['receipt_terms'] ?? null);
        $this->assertSame('Alja Digital Printing - Cetak Cepat, Hasil Hebat.', $settings['receipt_footer'] ?? null);

        $this->assertSame(5, User::query()->count());

        // username => [name, email, role, branch_id, phone]
        $expected = [
            'owner' => ['Bambang Setiawan', 'owner@alja.co.id', 'owner', null, '081210000001'],
            'manager' => ['Rangga Prasetyo', 'manager@alja.co.id', 'manager', $branch->id, '081210000002'],
            'cashier' => ['Siti Rahayu', 'cashier@alja.co.id', 'cashier', $branch->id, '081210000003'],
            'designer' => ['Ayu Lestari', 'designer@alja.co.id', 'designer', $branch->id, '081210000004'],
            'production' => ['Dedi Kurniawan', 'production@alja.co.id', 'production', $branch->id, '081210000005'],
        ];

        foreach ($expected as $username => [$name, $email, $role, $branchId, $phone]) {
            $user = User::query()->where('username', $username)->sole();
            $this->assertSame($name, $user->name);
            $this->assertSame($email, $user->email);
            $this->assertSame($role, $user->role);
            $this->assertSame($branchId, $user->branch_id);
            $this->assertSame($phone, $user->phone);
            $this->assertTrue((bool) $user->is_active);
            $this->assertFalse((bool) $user->must_change_password);
            $this->assertTrue(Hash::check('password', $user->password), $username);
        }

        $this->assertSame(0, Product::query()->count());
        $this->assertSame(0, Material::query()->count());
        $this->assertSame(0, Customer::query()->count());
        $this->assertSame(0, Invoice::query()->count());

        $before = [$branch->id, User::query()->orderBy('username')->pluck('id', 'username')->all()];
        $this->seed(MinimalUserSeeder::class);

        $this->assertSame($before, [$branch->id, User::query()->orderBy('username')->pluck('id', 'username')->all()]);
        $this->assertSame(1, Branch::query()->count());
        $this->assertSame(5, User::query()->count());

        // Existing non-owner with null branch is repaired to JKT on re-run.
        User::query()->where('username', 'manager')->sole()->update(['branch_id' => null]);
        $this->seed(MinimalUserSeeder::class);
        $this->assertSame($branch->id, User::query()->where('username', 'manager')->sole()->branch_id);
        $this->assertSame($before[1], User::query()->orderBy('username')->pluck('id', 'username')->all());

        // Login table: Username first (login is by username, not email).
        $command = new class extends Command
        {
            /** @var list<string> */
            public array $headers = [];

            /** @var list<array<int, string>> */
            public array $rows = [];

            public function table($headers, $rows, $tableStyle = 'default', array $columnStyles = []): void
            {
                $this->headers = $headers;
                $this->rows = $rows;
            }
        };

        $seeder = new MinimalUserSeeder;
        $seeder->setCommand($command);
        $seeder->run();

        $this->assertSame(['Username', 'Email', 'Role', 'Branch', 'Password'], $command->headers);
        $this->assertCount(5, $command->rows);

        $rowByUsername = [];
        foreach ($command->rows as $row) {
            $this->assertStringNotContainsString('@', $row[0]);
            $this->assertSame('password', $row[4]);
            $rowByUsername[$row[0]] = $row;
        }

        $this->assertSame(['cashier', 'designer', 'manager', 'owner', 'production'], array_keys($rowByUsername));
        $this->assertSame('-', $rowByUsername['owner'][3]);
        foreach (['manager', 'cashier', 'designer', 'production'] as $username) {
            $this->assertSame('JKT', $rowByUsername[$username][3]);
        }
    }

    public function test_print_shop_catalog_data_is_realistic_and_pricing_safe(): void
    {
        $money = '/^-?\d+\.\d{2}$/';

        // Categories: exactly the 10 canonical percetakan categories.
        $this->assertSame([
            'Large Format & Spanduk' => 'surface_area',
            'Print Digital A3+' => 'per_piece',
            'Buku & Katalog' => 'per_piece',
            'Stiker & Cutting' => 'surface_area',
            'Display & Promosi' => 'per_piece',
            'DTF & Sablon Tekstil' => 'surface_area',
            'Nota & Administrasi' => 'per_piece',
            'ID Card & Stempel' => 'per_piece',
            'Merchandise Custom' => 'per_piece',
            'Jasa Desain & Pracetak' => 'per_piece',
        ], collect(PrintShopCatalog::categories())->map(
            static fn (array $category): string => $category['calculation_archetype']
        )->all());

        // Attribute types: exactly 4, allow_multiple only on finishing.
        $attributeTypes = PrintShopCatalog::attributeTypes();
        $this->assertSame(['finishing', 'laminating', 'cut', 'display'], array_column($attributeTypes, 'slug'));
        $this->assertSame([true, false, false, false], array_map(
            static fn (array $type): bool => (bool) $type['allow_multiple'],
            $attributeTypes
        ));

        // Materials: exactly 22 active (lamination roll counted ONCE) + 1 soft-deleted legacy.
        $materials = PrintShopCatalog::materials();
        $materialNames = array_column($materials, 'name');
        $this->assertCount(22, $materials);
        $this->assertSame(1, count(array_filter(
            $materialNames,
            static fn (string $name): bool => $name === 'Plastik Laminasi Roll Glossy/Doff'
        )));
        $this->assertSame([
            'Albatros 180g',
            'Art Carton 260g A3+',
            'Art Paper 150g A3+',
            'DTF PET Film 60cm',
            'Flexi China 280g',
            'Flexi Korea 440g',
            'HVS 80g A4',
            'Ivory 310g A3+',
            'Kain Satin / Spandex Backdrop',
            'Kaos Polos Cotton Combed 30s',
            'Kertas Concorde 220g A3',
            'Kertas NCR 55g Folio',
            'Mug Keramik Coating Polos',
            'PVC ID Card Sheet 0.76mm',
            'Plastik Laminasi Roll Glossy/Doff',
            'Spiral Kawat Jilid',
            'Stiker Chromo Bontax A3+',
            'Stiker Vinyl A3+ Anti Air',
            'Stiker Vinyl Ritrama Glossy',
            'Tali Lanyard Tissue 2cm + Kait',
            'Tinta DTF CMYK+White',
            'Tinta Solvent CMYK Outdoor',
        ], collect($materialNames)->sort()->values()->all());
        foreach ($materials as $material) {
            $this->assertArrayHasKey($material['category'], PrintShopCatalog::categories(), $material['name']);
            $this->assertNotSame('', $material['purchase_unit'], $material['name']);
            $this->assertGreaterThan(0.0, (float) $material['conversion_factor'], $material['name']);
            $this->assertGreaterThan(0.0, (float) $material['cost'], $material['name']);
            $this->assertGreaterThan((float) $material['cost'], (float) $material['price'], $material['name']);
            $this->assertSame(1, preg_match($money, $material['cost']), $material['name']);
            $this->assertSame(1, preg_match($money, $material['price']), $material['name']);
            $this->assertNotSame('', $material['dimensions'], $material['name']);
        }
        $this->assertSame('Flexi Frontlite 240g (Diskontinu)', PrintShopCatalog::softDeletedMaterial()['name']);
        $this->assertNotContains('Flexi Frontlite 240g (Diskontinu)', $materialNames);

        // Attributes reference the 4 types; laminating is linked to the lamination roll material.
        $attributes = PrintShopCatalog::attributes();
        foreach ($attributes as $attribute) {
            $this->assertContains($attribute['type'], ['finishing', 'laminating', 'cut', 'display']);
            if ($attribute['material'] !== null) {
                $this->assertContains($attribute['material'], $materialNames);
            }
        }
        foreach (['finishing', 'laminating', 'cut', 'display'] as $slug) {
            $this->assertNotEmpty(array_filter(
                $attributes,
                static fn (array $attribute): bool => $attribute['type'] === $slug
            ), "Missing {$slug} attributes");
        }
        $this->assertContains('Plastik Laminasi Roll Glossy/Doff', array_column(array_filter(
            $attributes,
            static fn (array $attribute): bool => $attribute['type'] === 'laminating'
        ), 'material'));

        // Products: exactly the 29 enumerated products, unique sku_code, positive catalog margins.
        $products = PrintShopCatalog::products();
        $this->assertSame([
            'Backdrop Kain Satin / Spandex',
            'Buku Modul / Laporan A5',
            'Cetak Brosur A4 Art Paper 150g',
            'Cetak Brosur A5 Art Paper 150g',
            'Cetak DTF Meter Lari 60cm',
            'Cetak Poster A3+ Art Carton 260g',
            'Company Profile / Katalog A4',
            'ID Card PVC + Tali Lanyard Printing',
            'Jasa Desain Logo & Branding',
            'Jasa Desain Spanduk / Brosur',
            'Kalender Meja Spiral A5 (7 Lembar)',
            'Kaos Custom Sablon DTF',
            'Kartu Nama 9x5.5cm (Box Isi 100)',
            'Map Folder Perusahaan A4 (Ivory 310g)',
            'Mug Keramik Custom Press',
            'Neon Box Akrilik Custom',
            'Nota NCR 2 Ply (Buku Isi 50 Set)',
            'Nota NCR 3 Ply (Buku Isi 50 Set)',
            'Poster & Banner Albatros Indoor',
            'Print Dokumen HVS A4 Full Colour',
            'Print Dokumen HVS A4 Hitam Putih',
            'Roll Up Banner Aluminium + Cetak',
            'Spanduk Flexi China 280g',
            'Spanduk Flexi Korea 440g',
            'Stempel Flash Otomatis',
            'Stiker Chromo A3+ Print & Cut',
            'Stiker Vinyl A3+ Anti Air',
            'Stiker Vinyl Ritrama Meter Lari (1.27m)',
            'X-Banner Standar + Cetak',
        ], collect($products)->pluck('name')->sort()->values()->all());
        $this->assertSame(
            collect($products)->pluck('sku_code')->count(),
            collect($products)->pluck('sku_code')->unique()->count()
        );

        $tierModes = [];
        $hasMeterLari = $hasMinCharge = $hasSetup = $hasPages = $hasDoubleSided = false;
        $hasVariantMaterial = $hasBomIncludePrice = false;
        foreach ($products as $product) {
            $this->assertArrayHasKey($product['category'], PrintShopCatalog::categories(), $product['name']);
            $this->assertContains($product['selling_unit'], ['m2', 'meter_lari', 'pcs', 'lembar'], $product['name']);
            $this->assertGreaterThan((float) $product['cost'], (float) $product['price'], $product['name']);
            $this->assertSame(1, preg_match($money, $product['price']), $product['name']);
            $this->assertSame(1, preg_match($money, $product['cost']), $product['name']);
            $this->assertIsBool($product['requires_design'], $product['name']);
            if ($product['requires_material']) {
                $this->assertNotEmpty($product['materials'], $product['name']);
            } else {
                // requires_material=false only means no primary material_id on the order
                // line; BOM/variant-linked materials may still exist (no bom=[] assertion).
                $this->assertSame([], $product['materials'], $product['name']);
            }
            foreach ($product['materials'] as $name) {
                $this->assertContains($name, $materialNames, $product['name']);
            }
            foreach ($product['material_yields'] as $name => $yield) {
                $this->assertContains($name, $materialNames, $product['name']);
                $this->assertGreaterThan(0.0, (float) $yield, $product['name']);
            }
            foreach ($product['bom'] as $bom) {
                $this->assertContains($bom['material'], $materialNames, $product['name']);
                $this->assertGreaterThan(0.0, (float) $bom['usage_per_unit'], $product['name']);
                $this->assertContains($bom['usage_basis'], ['per_unit', 'per_page', 'per_sheet', 'flat']);
                $hasBomIncludePrice = $hasBomIncludePrice || $bom['include_price'] === true;
            }
            foreach ($product['variants'] as $variant) {
                $this->assertSame(1, preg_match($money, $variant['price_delta']), $product['name']);
                $this->assertSame(1, preg_match($money, $variant['cost_delta']), $product['name']);
                if (($variant['material'] ?? null) !== null) {
                    $this->assertContains($variant['material'], $materialNames, $product['name']);
                    $hasVariantMaterial = true;
                }
            }
            $bases = [];
            foreach ($product['tiers'] as $tier) {
                $tierModes[] = $tier['pricing_mode'];
                $bases[] = $tier['tier_basis'];
                $this->assertContains($tier['tier_basis'], ['quantity', 'charge_units']);
                if ($tier['pricing_mode'] === 'fixed_unit_price') {
                    $this->assertSame('0.00', $tier['discount_percent'], $product['name']);
                    $this->assertNotNull($tier['unit_price'], $product['name']);
                    $this->assertSame(1, preg_match($money, $tier['unit_price']), $product['name']);
                } else {
                    $this->assertSame('percent_discount', $tier['pricing_mode'], $product['name']);
                    $this->assertNull($tier['unit_price'], $product['name']);
                    $this->assertSame(1, preg_match($money, $tier['discount_percent']), $product['name']);
                }
            }
            $this->assertLessThanOrEqual(1, count(array_unique($bases)), $product['name']);
            $hasMeterLari = $hasMeterLari || ($product['selling_unit'] === 'meter_lari' && $product['fixed_roll_width'] !== null);
            $hasMinCharge = $hasMinCharge || ($product['min_charge_amount'] !== null && (float) $product['min_charge_amount'] > 0);
            $hasSetup = $hasSetup || ((float) $product['setup_fee'] > 0 && (float) $product['setup_cost'] > 0);
            $hasPages = $hasPages || $product['supports_pages'] === true;
            $hasDoubleSided = $hasDoubleSided || ($product['supports_double_sided'] === true
                && $product['double_sided_price_multiplier'] !== null
                && (float) $product['double_sided_price_multiplier'] > 1);
        }
        $this->assertTrue($hasMeterLari, 'meter_lari + fixed_roll_width must be represented');
        $this->assertTrue($hasMinCharge, 'min_charge_amount must be represented');
        $this->assertTrue($hasSetup, 'setup fee/cost must be represented');
        $this->assertTrue($hasPages, 'supports_pages must be represented');
        $this->assertTrue($hasDoubleSided, 'double-sided multiplier must be represented');
        $this->assertTrue($hasVariantMaterial, 'a variant-linked material must be represented');
        $this->assertTrue($hasBomIncludePrice, 'a BOM item with include_price must be represented');
        $this->assertContains('fixed_unit_price', $tierModes);
        $this->assertContains('percent_discount', $tierModes);

        $productsByName = collect($products)->keyBy('name');
        $this->assertNotEmpty($productsByName['Kaos Custom Sablon DTF']['bom']);
        $this->assertSame([], $productsByName['Kaos Custom Sablon DTF']['materials']);
        $this->assertNotEmpty($productsByName['Mug Keramik Custom Press']['bom']);
        $this->assertContains('display', $productsByName['X-Banner Standar + Cetak']['required_attribute_types']);
        $this->assertContains('display', $productsByName['Roll Up Banner Aluminium + Cetak']['required_attribute_types']);

        // Suppliers: 5 active material + 2 active maklon + 1 inactive.
        $suppliers = PrintShopCatalog::suppliers();
        $this->assertCount(8, $suppliers);
        $this->assertSame(5, count(array_filter(
            $suppliers,
            static fn (array $supplier): bool => $supplier['kind'] === 'material' && $supplier['is_active'] === true
        )));
        $maklonNames = collect($suppliers)->where('kind', 'maklon')->where('is_active', true)->pluck('name')->all();
        $this->assertEqualsCanonicalizing(
            ['Percetakan Offset Mitra Grafika', 'Bengkel Reklame & Akrilik Jaya'],
            $maklonNames
        );
        $inactiveSuppliers = array_values(array_filter(
            $suppliers,
            static fn (array $supplier): bool => $supplier['is_active'] === false
        ));
        $this->assertCount(1, $inactiveSuppliers);
        $this->assertSame('CV Kertas Lama Sejahtera', $inactiveSuppliers[0]['name']);
        $materialTerms = collect($suppliers)
            ->where('kind', 'material')->where('is_active', true)
            ->pluck('payment_terms_days')->unique()->all();
        foreach ([0, 7, 14, 30] as $term) {
            $this->assertContains($term, $materialTerms);
        }

        // Customers: 30 active covering every institution + 1 soft-deleted.
        $customers = PrintShopCatalog::customers();
        $this->assertCount(30, $customers);
        $coveredInstitutions = [];
        $customerTypes = [];
        $multiInstitution = 0;
        foreach ($customers as $customer) {
            $this->assertStringNotContainsString('Example', $customer['name'].' '.$customer['address']);
            $this->assertContains($customer['institution'], Customer::INSTITUTIONS);
            $this->assertSame($customer['institutions'][0], $customer['institution']);
            $coveredInstitutions[] = $customer['institution'];
            $customerTypes[] = $customer['type'];
            $multiInstitution += count($customer['institutions']) > 1 ? 1 : 0;
        }
        $this->assertEqualsCanonicalizing(Customer::INSTITUTIONS, array_values(array_unique($coveredInstitutions)));
        $this->assertEqualsCanonicalizing(['Reguler', 'Reseller'], array_unique($customerTypes));
        $this->assertSame(2, $multiInstitution);
        $this->assertSame(
            count($customers),
            collect($customers)->pluck('phone')->unique()->count()
        );
        $this->assertTrue(collect($customers)->pluck('name')->contains('PT Nusantara Jaya'));
        $this->assertTrue(collect($customers)->pluck('name')->contains('Sekolah Cendekia'));
        $softDeleted = PrintShopCatalog::softDeletedCustomer()['name'];
        $this->assertNotContains($softDeleted, collect($customers)->pluck('name')->all());

        // Expense templates cover all 9 canonical categories exactly once.
        $expenseTemplates = PrintShopCatalog::expenseTemplates();
        $this->assertEqualsCanonicalizing(
            ExpenseCategory::VALUES,
            collect($expenseTemplates)->pluck('category')->all()
        );
        foreach ($expenseTemplates as $template) {
            $this->assertNotSame('', $template['description']);
            $this->assertGreaterThan(0.0, (float) $template['amount']);
            $this->assertContains($template['payment_method'], ['Cash', 'Transfer', 'QRIS']);
        }

        // Branches: exact approved settings per spec §5.3.
        $branches = PrintShopCatalog::branches();
        $this->assertSame([
            'name' => 'Alja Digital Printing - Pusat Jakarta',
            'phone' => '021-53661280',
            'reseller_discount_percent' => '10.00',
            'min_dp_percent' => '50.00',
            'priority_high_fee_type' => 'percent',
            'priority_high_fee_value' => '15.00',
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => '30.00',
            'receipt_paper_width' => '80mm',
        ], array_intersect_key($branches['JKT'], array_flip([
            'name', 'phone', 'reseller_discount_percent', 'min_dp_percent',
            'priority_high_fee_type', 'priority_high_fee_value',
            'priority_urgent_fee_type', 'priority_urgent_fee_value', 'receipt_paper_width',
        ])));
        $this->assertStringContainsString('Palmerah', $branches['JKT']['address']);
        $this->assertSame([
            'name' => 'Alja Digital Printing - Cabang Bandung',
            'phone' => '022-6014420',
            'reseller_discount_percent' => '10.00',
            'min_dp_percent' => '50.00',
            'priority_high_fee_type' => 'flat',
            'priority_high_fee_value' => '25000.00',
            'priority_urgent_fee_type' => 'flat',
            'priority_urgent_fee_value' => '50000.00',
            'receipt_paper_width' => '80mm',
        ], array_intersect_key($branches['BDG'], array_flip([
            'name', 'phone', 'reseller_discount_percent', 'min_dp_percent',
            'priority_high_fee_type', 'priority_high_fee_value',
            'priority_urgent_fee_type', 'priority_urgent_fee_value', 'receipt_paper_width',
        ])));
        $this->assertStringContainsString('Pagarsih', $branches['BDG']['address']);
        $this->assertSame([
            'name' => 'Alja Digital Printing - Cabang Surabaya',
            'phone' => '031-5348810',
            'reseller_discount_percent' => '12.00',
            'min_dp_percent' => '60.00',
            'priority_high_fee_type' => 'percent',
            'priority_high_fee_value' => '10.00',
            'priority_urgent_fee_type' => 'percent',
            'priority_urgent_fee_value' => '25.00',
            'receipt_paper_width' => '58mm',
        ], array_intersect_key($branches['SUB'], array_flip([
            'name', 'phone', 'reseller_discount_percent', 'min_dp_percent',
            'priority_high_fee_type', 'priority_high_fee_value',
            'priority_urgent_fee_type', 'priority_urgent_fee_value', 'receipt_paper_width',
        ])));
        $this->assertStringContainsString('Semarang', $branches['SUB']['address']);

        // User rosters: minimal 5 (@alja.co.id), QA 11, huge exactly 40 (2/4/9/12/12 + inactive ex-staff).
        $minimalUsers = PrintShopCatalog::users();
        $this->assertCount(5, $minimalUsers);
        foreach ($minimalUsers as $user) {
            $this->assertStringEndsWith('@alja.co.id', $user['email']);
            $this->assertContains($user['role'], ['owner', 'manager', 'cashier', 'designer', 'production']);
        }
        $this->assertSame($minimalUsers, PrintShopCatalog::minimalUsers());

        $qaUsers = PrintShopCatalog::qaUsers();
        $this->assertCount(11, $qaUsers);
        $this->assertContains('qa.owner', collect($qaUsers)->pluck('username')->all());
        $this->assertContains('qa.inactive.sub', collect($qaUsers)->pluck('username')->all());
        $inactiveQa = collect($qaUsers)->firstWhere('username', 'qa.inactive.sub');
        $this->assertFalse($inactiveQa['is_active']);

        $hugeUsers = PrintShopCatalog::hugeUsers();
        $this->assertCount(40, $hugeUsers);
        $roleCounts = collect($hugeUsers)->countBy('role');
        $this->assertSame(2, $roleCounts['owner']);
        $this->assertSame(4, $roleCounts['manager']);
        $this->assertSame(9, collect($hugeUsers)->where('role', 'cashier')->where('is_active', true)->count());
        $this->assertSame(12, $roleCounts['designer']);
        $this->assertSame(12, $roleCounts['production']);
        $this->assertSame(40, collect($hugeUsers)->pluck('username')->unique()->count());
        $this->assertSame(40, collect($hugeUsers)->pluck('email')->unique()->count());
        $this->assertSame(40, collect($hugeUsers)->pluck('name')->unique()->count());
        $inactiveHuge = collect($hugeUsers)->firstWhere('username', 'eks.kasir.sub');
        $this->assertNotNull($inactiveHuge);
        $this->assertFalse($inactiveHuge['is_active']);
        $newProduction = collect($hugeUsers)->firstWhere('username', 'produksi4.sub');
        $this->assertNotNull($newProduction);
        $this->assertSame('production', $newProduction['role']);
        $this->assertTrue($newProduction['must_change_password']);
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
            'softDeletedProductBranchCode',
            'discountCode', 'wasteSpikeCode', 'wasteSpikeDay'] as $property) {
            $this->assertSame($a->{$property}, $b->{$property});
        }

        $this->assertSame('INV-JKT-20260101-0007', $a->invoiceNumber('JKT', 7, '20260101'));
        $this->assertSame('INV-JKT-20260101-0007', $a->invoiceNumber('JKT', 7));
        $this->assertSame('2025-12-31', $a->startDate()->toDateString());
        $this->assertSame('Kertas Concorde 220g A3', $a->lowStockMaterial);
        $this->assertNotSame('Laminasi Glossy', $a->deactivatedAttributeName);
        $this->assertTrue($a->isSoftDeletedProduct($a->softDeletedProduct));
        $this->assertTrue($a->isSoftDeletedProduct($a->softDeletedProduct, $a->softDeletedProductBranchCode));
        $otherBranch = collect(['JKT', 'BDG', 'SUB'])
            ->first(static fn (string $code): bool => $code !== $a->softDeletedProductBranchCode);
        $this->assertFalse($a->isSoftDeletedProduct($a->softDeletedProduct, $otherBranch));
        $this->assertNotContains($a->softDeletedProduct, [
            'Stiker Vinyl Ritrama Meter Lari (1.27m)',
            'Cetak DTF Meter Lari 60cm',
            'Company Profile / Katalog A4',
            'Buku Modul / Laporan A5',
            'Kalender Meja Spiral A5 (7 Lembar)',
            'X-Banner Standar + Cetak',
            'Roll Up Banner Aluminium + Cetak',
            'Kaos Custom Sablon DTF',
            'Stempel Flash Otomatis',
            'Mug Keramik Custom Press',
            'ID Card PVC + Tali Lanyard Printing',
            'Neon Box Akrilik Custom',
            'Spanduk Flexi China 280g',
        ]);
        $this->assertSame(35, $a->wasteChance($a->wasteSpikeCode, $a->wasteSpikeDay));
        $this->assertSame(3, $a->wasteChance('ZZZ', 99));
        $this->assertSame(0.10, $a->invoiceDiscount($a->discountCode, 1));
        $this->assertFalse($a->hasFollowUpSettlement($a->discountCode, 1));
    }

    public function test_huge_discounted_invoice_math_and_payment_match(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        (new HugeDatasetSeeder(...$args))->run();
        $invoice = Invoice::query()->where('discount', '>', 0)->where('status', 2)->firstOrFail();

        $itemsSubtotal = (float) $invoice->orders()->sum('subtotal');
        $this->assertEqualsWithDelta(0.10 * $itemsSubtotal, (float) $invoice->discount, 0.01);
        $this->assertEqualsWithDelta(
            $itemsSubtotal + (float) $invoice->priority_fee + (float) $invoice->delivery_fee - (float) $invoice->discount,
            (float) $invoice->grand_total,
            0.01,
        );
        $this->assertEqualsWithDelta((float) $invoice->grand_total - (float) $invoice->total_cost, (float) $invoice->total_profit, 0.01);
        $this->assertEqualsWithDelta((float) $invoice->grand_total, (float) $invoice->payments()->sum('amount'), 0.01);
    }

    public function test_huge_down_payment_then_settlement_reaches_paid_state(): void
    {
        $invoice = $this->hugeDpSettlementInvoice();

        $downPayment = $invoice->payments()->where('type', 'down_payment')->sole();
        $settlement = $invoice->payments()->where('type', 'settlement')->sole();

        $this->assertSame(2, $invoice->status);
        $this->assertEqualsWithDelta((float) $invoice->grand_total, (float) $invoice->payments()->sum('amount'), 0.01);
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

    public function test_huge_waste_spike_probability_and_guaranteed_waste_rows_exist(): void
    {
        $simulation = new SeedSimulation(3, HugeDatasetSeeder::ANCHOR_DATE, HugeDatasetSeeder::DEFAULT_SEED);
        (new HugeDatasetSeeder(...['days' => 3, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED]))->run();

        // The new builders write waste only through guaranteed showcases
        // (failed orders, standalone and legacy-material waste), so the
        // spike is a simulation probability, not a daily row count.
        $this->assertSame(35, $simulation->wasteChance($simulation->wasteSpikeCode, $simulation->wasteSpikeDay));
        for ($day = 0; $day < 3; $day++) {
            if ($day !== $simulation->wasteSpikeDay) {
                $this->assertSame(3, $simulation->wasteChance($simulation->wasteSpikeCode, $day));
            }
            $this->assertSame(3, $simulation->wasteChance('ZZZ', $day));
        }
        $this->assertGreaterThan(
            $simulation->wasteChance($simulation->wasteSpikeCode, ($simulation->wasteSpikeDay + 1) % 3),
            $simulation->wasteChance($simulation->wasteSpikeCode, $simulation->wasteSpikeDay),
        );

        foreach (Branch::query()->get() as $branch) {
            $this->assertGreaterThanOrEqual(3, WastedMaterial::query()->where('branch_id', $branch->id)->count(), $branch->code);
        }
    }

    public function test_huge_scenario_audit_rows_are_backdated_and_branch_scoped(): void
    {
        $args = ['days' => 2, 'anchorDate' => HugeDatasetSeeder::ANCHOR_DATE, 'seed' => HugeDatasetSeeder::DEFAULT_SEED];
        (new HugeDatasetSeeder(...$args))->run();

        $logs = ActivityLog::query()->whereIn('action', ['CREATE', 'PAYMENT', 'STOCK_USAGE', 'UPDATE', 'DELETE'])->get();
        $this->assertNotEmpty($logs);

        // Backdated to the seeded timeline: initial stock is written at
        // anchor-71d and aged receivables reach anchor-68d, so every audit
        // sits inside [anchor-75d, anchor] and none after the anchor.
        $windowStart = Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE)->subDays(75)->toDateString();
        foreach ($logs as $log) {
            // The two global catalog soft-deletes (legacy material/customer)
            // are system audits with no actor/branch; every branch-scoped
            // scenario audit carries both.
            $isGlobalCatalogDelete = str_starts_with((string) $log->description, 'Bahan dihapus:')
                || str_starts_with((string) $log->description, 'Pelanggan dihapus:');
            if ($isGlobalCatalogDelete) {
                $this->assertNull($log->user_id, $log->description);
                $this->assertNull($log->branch_id, $log->description);
            } else {
                $this->assertNotNull($log->user_id, $log->description);
                $this->assertNotNull($log->branch_id, $log->description);
            }
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} /', (string) $log->created_at);
            $logDate = Carbon::parse($log->created_at)->toDateString();
            $this->assertGreaterThanOrEqual($windowStart, $logDate);
            $this->assertLessThanOrEqual(HugeDatasetSeeder::ANCHOR_DATE, $logDate);
        }
        $this->assertTrue($logs->contains(
            static fn (ActivityLog $log): bool => Carbon::parse($log->created_at)->toDateString() === HugeDatasetSeeder::ANCHOR_DATE
        ));

        foreach (['CREATE', 'PAYMENT', 'STOCK_USAGE', 'UPDATE', 'DELETE'] as $action) {
            $this->assertTrue($logs->pluck('action')->contains($action), "Missing {$action} audit row");
        }
    }

    public function test_huge_cost_override_survives_collision_with_the_low_stock_pair(): void
    {
        // Replay the pre-fix first three draws (cost-override code, cost-
        // override material, low-stock code) to find a seed that used to
        // collide with the fixed low-stock pair; the fix must keep that
        // seed's designated low stock below its minimum.
        $branchCodes = array_keys(PrintShopCatalog::branches());
        $materialNames = array_column(PrintShopCatalog::materials(), 'name');
        $seed = null;
        for ($candidate = 1; $candidate <= 1000; $candidate++) {
            $random = new SeededRandom($candidate);
            $costOverrideCode = (string) $random->pick($branchCodes);
            $costOverrideMaterial = (string) $random->pick($materialNames);
            $lowStockCode = (string) $random->pick($branchCodes);
            if ($costOverrideCode === $lowStockCode
                && $costOverrideMaterial === 'Kertas Concorde 220g A3') {
                $seed = $candidate;
                break;
            }
        }
        $this->assertNotNull($seed, 'No pre-fix colliding seed found in 1..1000');

        $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, $seed);
        $this->assertNotSame($simulation->lowStockMaterial, $simulation->costOverrideMaterial);

        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: $seed))->run();

        $material = Material::query()->where('name', $simulation->costOverrideMaterial)->sole();
        $branch = Branch::query()->where('code', $simulation->costOverrideCode)->sole();
        $stock = MaterialBranchStock::query()
            ->where('material_id', $material->id)
            ->where('branch_id', $branch->id)
            ->sole();

        // The x1.12 purchase still lands and blends the branch stock cost
        // above the global cost for the (non-Concorde) override material.
        $purchase = Purchase::query()->where('idempotency_key', 'HUGE-WAC-PUR-'.$simulation->costOverrideCode)->sole();
        $this->assertSame(
            Decimal::money($simulation->purchaseUnitCost($simulation->costOverrideCode, $simulation->costOverrideMaterial, (float) $material->cost)),
            Decimal::money($purchase->items()->sole()->unit_cost),
        );
        $this->assertGreaterThan((float) $material->cost, (float) $stock->cost);

        // The designated low-stock pair stays below its minimum despite the
        // seed that used to route the WAC purchase/transfer into Concorde.
        $lowMaterial = Material::query()->where('name', $simulation->lowStockMaterial)->sole();
        $lowBranch = Branch::query()->where('code', $simulation->lowStockCode)->sole();
        $lowStock = MaterialBranchStock::query()
            ->where('material_id', $lowMaterial->id)
            ->where('branch_id', $lowBranch->id)
            ->sole();
        $this->assertLessThan((float) $lowStock->min_stock, (float) $lowStock->current_stock);
        $this->assertGreaterThanOrEqual(0.0, (float) $lowStock->current_stock);
    }

    public function test_huge_transfer_refund_showcase_survives_soft_deleted_kartu_nama(): void
    {
        // Scan simulation seeds (cheap, no DB writes) for one that
        // soft-deletes Kartu Nama in some branch, then run a capped huge
        // seed to completion: the transfer-refund showcase must fall
        // back to an active product instead of pricing the trashed one.
        $seed = null;
        $simulation = null;
        for ($candidate = 1; $candidate <= 1000; $candidate++) {
            $candidateSimulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, $candidate);
            if ($candidateSimulation->softDeletedProduct === 'Kartu Nama 9x5.5cm (Box Isi 100)') {
                $seed = $candidate;
                $simulation = $candidateSimulation;
                break;
            }
        }
        $this->assertNotNull($seed, 'No seed soft-deleting Kartu Nama found in 1..1000');
        $this->assertNotNull($simulation);

        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: $seed))->run();

        $branch = Branch::query()->where('code', $simulation->softDeletedProductBranchCode)->sole();
        $trashedProduct = Product::withTrashed()
            ->where('branch_id', $branch->id)
            ->where('name', 'Kartu Nama 9x5.5cm (Box Isi 100)')
            ->sole();
        $this->assertTrue($trashedProduct->trashed());

        $invoice = Invoice::query()
            ->where('invoice_number', 'HUGE-'.$simulation->softDeletedProductBranchCode.'-CAN-SHOP-TRANSFER')
            ->sole();
        $this->assertSame(3, (int) $invoice->status);

        $order = $invoice->orders()->sole();
        $this->assertNotSame($trashedProduct->id, $order->product_id);
        $this->assertNotNull($order->product);
        $this->assertFalse($order->product->trashed());
        $this->assertSame($branch->id, $order->product->branch_id);
    }

    public function test_huge_settlement_audit_uses_the_settlement_payment_timestamp(): void
    {
        $invoice = $this->hugeDpSettlementInvoice();
        $settlement = $invoice->payments()->where('type', 'settlement')->sole();
        $audit = ActivityLog::query()
            ->where('action', 'PAYMENT')
            ->where('model_id', $settlement->id)
            ->sole();

        $this->assertSame(
            Carbon::parse($settlement->created_at)->toDateTimeString(),
            Carbon::parse($audit->created_at)->toDateTimeString()
        );
    }

    public function test_huge_picked_up_invoices_have_only_completed_picked_up_orders(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $pickedInvoices = Invoice::query()->where('pickup_status', 1)->get();
        $this->assertNotEmpty($pickedInvoices);
        foreach ($pickedInvoices as $invoice) {
            $this->assertSame(2, (int) $invoice->status, $invoice->invoice_number);
            foreach ($invoice->orders()->get() as $order) {
                $this->assertSame(2, (int) $order->status, $invoice->invoice_number);
                $this->assertSame(1, (int) $order->pickup_status, $invoice->invoice_number);
                $this->assertNotNull($order->pickup_date, $invoice->invoice_number);
            }
        }

        foreach (Order::query()->where('pickup_status', 1)->get() as $order) {
            $this->assertSame(2, (int) $order->status);
            $this->assertNotNull($order->pickup_date);
        }
        foreach (Order::query()->where('status', '!=', 2)->get() as $order) {
            $this->assertSame(0, (int) $order->pickup_status);
            $this->assertNull($order->pickup_date);
        }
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

    public function test_qa_seeded_products_and_orders_obey_design_and_priority_rules(): void
    {
        (new QaScenarioSeeder)->run();

        $this->assertSeededDesignAndPriorityRules('qa');

        $orders = Order::query()->get();
        $this->assertEqualsCanonicalizing(
            [0, 1, 2],
            $orders->pluck('design_status')->unique()->values()->all(),
            'qa: orders must showcase every design status'
        );
        $this->assertGreaterThan(1, $orders->pluck('priority')->unique()->count(), 'qa: priority must vary');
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
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION fail_product_delete_audit() RETURNS trigger AS $$ BEGIN IF NEW.description LIKE 'Produk dihapus:%' THEN RAISE EXCEPTION 'audit failure'; END IF; RETURN NEW; END; $$ LANGUAGE plpgsql
SQL);
            DB::statement('CREATE TRIGGER fail_product_delete_audit BEFORE INSERT ON activity_logs FOR EACH ROW EXECUTE FUNCTION fail_product_delete_audit()');
        } else {
            DB::statement(
                'CREATE TRIGGER fail_product_delete_audit BEFORE INSERT ON activity_logs '
                ."WHEN NEW.description LIKE 'Produk dihapus:%' "
                ."BEGIN SELECT RAISE(ABORT, 'audit failure'); END"
            );
        }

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
        $this->assertFalse(method_exists(DatabaseSeeder::class, 'seedOriginal'));

        foreach (['minimal', 'qa', 'huge', 'bogus', 'original'] as $mode) {
            $this->clearSeededTables();

            if ($mode === 'huge') {
                $this->withEnvValues([
                    'SEED_MODE' => 'huge',
                    'SEED_DAYS' => '1',
                    'SEED_ANCHOR_DATE' => HugeDatasetSeeder::ANCHOR_DATE,
                    'SEED_RANDOM_SEED' => (string) HugeDatasetSeeder::DEFAULT_SEED,
                ], function (): void {
                    $this->app->make(DatabaseSeeder::class)->run();
                });
            } else {
                $this->withSeedMode($mode, function (): void {
                    $this->app->make(DatabaseSeeder::class)->run();
                });
            }

            if ($mode === 'qa') {
                $this->assertSame(11, User::query()->count());
                $this->assertSame(18, Invoice::query()->count());
                $this->assertTrue(Invoice::query()->where('invoice_number', 'QA-BDG-0001')->exists());
            } elseif ($mode === 'huge') {
                $this->assertSame(40, User::query()->count());
                $this->assertSame(3, Branch::query()->count());
                $this->assertGreaterThan(0, Invoice::query()->count());
            } else {
                // minimal, plus bogus/original falling back to minimal.
                $this->assertSame('JKT', Branch::sole()->code);
                $this->assertSame(5, User::query()->count());
                $this->assertTrue(User::query()->where('username', 'owner')->exists());
                $this->assertSame(0, Invoice::query()->count());
            }
        }
    }

    public function test_database_seeder_does_not_seed_in_production(): void
    {
        foreach (['minimal', 'qa', 'huge', 'bogus', 'original'] as $mode) {
            $this->withSeedMode($mode, function (): void {
                $this->inProduction(function (): void {
                    $this->app->make(DatabaseSeeder::class)->run();
                });
            });

            $this->assertSame(0, Branch::query()->count(), $mode);
            $this->assertSame(0, User::query()->count(), $mode);
        }
    }

    public function test_all_seeders_are_noops_in_production(): void
    {
        $this->inProduction(function (): void {
            (new QaScenarioSeeder)->run();
            (new HugeDatasetSeeder(days: 1, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
            (new MinimalUserSeeder)->run();
        });

        $this->assertSame(0, Branch::query()->count());
        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, Product::query()->count());
        $this->assertSame(0, Invoice::query()->count());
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
        $this->assertSame(11, User::query()->count());
        $this->assertSame(18, Invoice::query()->count());
        $this->assertSame('50.00', Decimal::money(Branch::query()->where('code', 'BDG')->sole()->min_dp_percent));
        $this->assertFalse((bool) Branch::query()->where('code', 'SUB')->sole()->is_active);
        $this->assertSame(0, Product::query()->where('branch_id', Branch::query()->where('code', 'SUB')->sole()->id)->count());
        $this->assertNull(User::query()->where('email', 'owner@alja.test')->sole()->branch_id);
        $this->assertFalse((bool) User::query()->where('username', 'qa.inactive.sub')->sole()->is_active);
        foreach (User::query()->get() as $user) {
            $this->assertTrue(Hash::check('password', $user->password), $user->email);
            $this->assertFalse((bool) $user->must_change_password, $user->username);
        }
    }

    public function test_qa_seeder_populates_order_and_financial_states(): void
    {
        (new QaScenarioSeeder)->run();

        $anchor = now('Asia/Jakarta');
        $yesterday = $anchor->copy()->subDay();
        $bdg = Branch::query()->where('code', 'BDG')->sole();
        $jkt = Branch::query()->where('code', 'JKT')->sole();

        $this->assertSame([0, 1, 2, 3], Invoice::query()->pluck('status')->unique()->sort()->values()->all());
        $this->assertSame(18, Invoice::query()->count());
        $numbers = [
            'QA-BDG-0001', 'QA-BDG-0002', 'QA-BDG-0003', 'QA-BDG-0004', 'QA-BDG-0005', 'QA-BDG-0006',
            'QA-BDG-0007', 'QA-BDG-0008', 'QA-BDG-0009', 'QA-BDG-0010', 'QA-BDG-0011', 'QA-BDG-0012',
            'QA-BDG-0013', 'QA-BDG-0014', 'QA-BDG-0015', 'QA-BDG-0016', 'QA-BDG-0017', 'QA-JKT-0001',
        ];
        foreach ($numbers as $number) {
            $this->assertTrue(Invoice::query()->where('invoice_number', $number)->exists(), $number);
        }

        $invoice = static fn (string $number): Invoice => Invoice::query()->where('invoice_number', $number)->sole();
        $orderOf = static fn (Invoice $inv): Order => $inv->orders()->sole();

        // QA-BDG-0001: unpaid design_service pending, Spanduk Flexi China.
        $unpaid = $invoice('QA-BDG-0001');
        $this->assertSame(0, (int) $unpaid->status);
        $this->assertSame('35000.00', Decimal::money($orderOf($unpaid)->design_fee));
        $this->assertSame('design_service', $orderOf($unpaid)->design_mode);
        $this->assertSame(0, (int) $orderOf($unpaid)->design_status);
        $this->assertSame('Spanduk Flexi China 280g', $orderOf($unpaid)->product->name);
        $this->assertSame(0, (int) $orderOf($unpaid)->status);

        // Post-seed quote parity for the flagship line (WAC-final costs).
        $quote = (new QuotePricingService)->calculate([
            'product_id' => $orderOf($unpaid)->product_id,
            'material_id' => $orderOf($unpaid)->material_id,
            'branch_id' => $bdg->id,
            'customer_type' => $orderOf($unpaid)->customer_type,
            'quantity' => (float) $orderOf($unpaid)->quantity,
            'width' => (float) ($orderOf($unpaid)->width ?? 0),
            'length' => (float) ($orderOf($unpaid)->length ?? 0),
            'selected_attributes' => $orderOf($unpaid)->selected_attributes,
            'attribute_quantities' => $orderOf($unpaid)->attribute_quantities,
        ]);
        $this->assertSame(Decimal::money($quote['unit_price']), Decimal::money($orderOf($unpaid)->unit_price));
        $this->assertSame(
            Decimal::money((float) $quote['subtotal']),
            Decimal::money((float) $orderOf($unpaid)->subtotal - (float) $orderOf($unpaid)->design_fee)
        );
        $this->assertSame(Decimal::money($quote['cost']), Decimal::money($orderOf($unpaid)->cost));

        // QA-BDG-0002: unpaid DP-override 0.00%, in design, multi-page.
        $override = $invoice('QA-BDG-0002');
        $this->assertSame(0, (int) $override->status);
        $this->assertSame('0.00', Decimal::money($override->min_dp_override_percent));
        $this->assertTrue($override->isPaymentClearedForProduction());
        $this->assertSame(1, (int) $orderOf($override)->design_status);
        $this->assertSame('Company Profile / Katalog A4', $orderOf($override)->product->name);
        $this->assertGreaterThan(1, (int) ($orderOf($override)->page_count ?? 1));

        // QA-BDG-0003: DP pending, X-Banner display frame, Kilat flat.
        $xbanner = $invoice('QA-BDG-0003');
        $this->assertSame(1, (int) $xbanner->status);
        $this->assertSame(0, (int) $orderOf($xbanner)->status);
        $this->assertSame(2, (int) $orderOf($xbanner)->priority);
        $this->assertSame('flat', $xbanner->priority_fee_type);
        $this->assertSame('25000.00', Decimal::money($xbanner->priority_fee));
        $displayAttributeId = Attribute::query()->where('branch_id', $bdg->id)->where('name', 'Rangka X-Banner Fiber 60x160')->value('id');
        $this->assertContains($displayAttributeId, array_map('strval', (array) $orderOf($xbanner)->selected_attributes));

        // QA-BDG-0004: DP pending file_ready, Brosur A5 double-sided.
        $brosur = $orderOf($invoice('QA-BDG-0004'));
        $this->assertSame('file_ready', $brosur->design_mode);
        $this->assertSame(2, (int) $brosur->design_status);
        $this->assertSame('0.00', Decimal::money($brosur->design_fee));
        $this->assertSame(2, (int) $brosur->sides);
        $this->assertSame('Cetak Brosur A5 Art Paper 150g', $brosur->product->name);
        $this->assertSame(0, (int) $brosur->status);

        // QA-BDG-0005: DP processing meter-lari sticker with kiss cut.
        $stiker = $orderOf($invoice('QA-BDG-0005'));
        $this->assertSame(1, (int) $stiker->status);
        $this->assertSame('Stiker Vinyl Ritrama Meter Lari (1.27m)', $stiker->product->name);
        $kissCutId = Attribute::query()->where('branch_id', $bdg->id)->where('name', 'Kiss Cut (Half Cut Stiker)')->value('id');
        $this->assertContains($kissCutId, array_map('strval', (array) $stiker->selected_attributes));
        $laminasiIds = Attribute::query()->where('branch_id', $bdg->id)->where('type', 'laminating')->pluck('id')->map('strval')->all();
        $this->assertNotEmpty(array_intersect($laminasiIds, array_map('strval', (array) $stiker->selected_attributes)));

        // QA-BDG-0006: DP failed DTF with usage reversal + waste.
        $failed = $orderOf($invoice('QA-BDG-0006'));
        $this->assertSame(3, (int) $failed->status);
        $this->assertSame('Cetak DTF Meter Lari 60cm', $failed->product->name);
        $usageCount = StockLedger::query()->where('reference_type', 'order')->where('reference_id', $failed->id)->where('type', 'usage')->count();
        $this->assertGreaterThanOrEqual(1, $usageCount);
        $this->assertSame($usageCount, StockLedger::query()->where('reference_type', 'order')->where('reference_id', $failed->id)->where('type', 'usage_reversal')->count());
        $this->assertTrue(WastedMaterial::query()->where('order_id', $failed->id)->exists());

        // QA-BDG-0007: DP outsource at_vendor to Bengkel Reklame.
        $atVendor = $orderOf($invoice('QA-BDG-0007'));
        $this->assertSame(1, (int) $invoice('QA-BDG-0007')->status);
        $this->assertTrue((bool) $atVendor->is_outsourced);
        $this->assertSame('at_vendor', $atVendor->outsource_status);
        $this->assertSame(1, (int) $atVendor->status);
        $this->assertStringContainsString('Bengkel Reklame', (string) $atVendor->outsource_vendor_name);
        $this->assertSame(0, StockLedger::query()->where('reference_type', 'order')->where('reference_id', $atVendor->id)->count());

        // QA-BDG-0008: paid outsource received, ready for pickup.
        $received = $invoice('QA-BDG-0008');
        $this->assertSame(2, (int) $received->status);
        $this->assertSame(0, (int) $received->pickup_status);
        $this->assertTrue((bool) $orderOf($received)->is_outsourced);
        $this->assertSame('received', $orderOf($received)->outsource_status);
        $this->assertSame(2, (int) $orderOf($received)->status);
        $this->assertStringContainsString('Mitra Grafika', (string) $orderOf($received)->outsource_vendor_name);

        // QA-BDG-0009: paid direct, completed ready-pickup, Kaos variant, Express.
        $kaos = $invoice('QA-BDG-0009');
        $this->assertSame(2, (int) $kaos->status);
        $this->assertSame(0, (int) $kaos->pickup_status);
        $this->assertSame(3, (int) $kaos->priority);
        $this->assertSame('50000.00', Decimal::money($kaos->priority_fee));
        $this->assertSame($yesterday->toDateString(), $kaos->created_date);
        $kaosOrder = $orderOf($kaos);
        $this->assertSame(2, (int) $kaosOrder->status);
        $this->assertSame('Ukuran L / XL', $kaosOrder->variant?->name);
        $this->assertSame(1, $kaos->payments()->count());

        // QA-BDG-0010: paid DP+settlement, picked up, GoSend delivery, discount.
        $delivered = $invoice('QA-BDG-0010');
        $this->assertSame(2, (int) $delivered->status);
        $this->assertSame(1, (int) $delivered->pickup_status);
        $this->assertSame('delivery', $delivered->delivery_method);
        $this->assertSame('25000.00', Decimal::money($delivered->delivery_fee));
        $this->assertSame('GoSend Instant', $delivered->delivery_courier);
        $this->assertNotEmpty($delivered->delivery_tracking_number);
        $this->assertGreaterThan(0.0, (float) $delivered->discount);
        $this->assertSame(2, $delivered->payments()->count());
        $settlement = $delivered->payments()->where('type', 'settlement')->sole();
        $this->assertSame('Transfer', $settlement->payment_method);
        $this->assertNull($settlement->cash_received);
        $this->assertSame($yesterday->toDateString(), Carbon::parse($settlement->created_at)->toDateString());
        $productNames = $delivered->orders()->with('product')->get()->pluck('product.name')->all();
        $this->assertContains('Kartu Nama 9x5.5cm (Box Isi 100)', $productNames);
        $this->assertContains('Stempel Flash Otomatis', $productNames);
        $stempel = $delivered->orders()->with('product')->get()->firstWhere('product.name', 'Stempel Flash Otomatis');
        $this->assertSame('Sedang', $stempel->variant?->name);

        // QA-BDG-0011: paid picked-up manual-price Mug line.
        $manual = $invoice('QA-BDG-0011');
        $this->assertSame(2, (int) $manual->status);
        $this->assertSame(1, (int) $manual->pickup_status);
        $this->assertTrue((bool) $orderOf($manual)->is_manual_price);
        $this->assertSame('Mug Keramik Custom Press', $orderOf($manual)->product->name);
        $this->assertSame(1, ActivityLog::query()->where('action', 'MANUAL_PRICE')->where('model_id', $orderOf($manual)->id)->count());

        // QA-BDG-0012: cancelled unpaid outsourced line with 0.00% override.
        $cancelledOutsource = $invoice('QA-BDG-0012');
        $this->assertSame(3, (int) $cancelledOutsource->status);
        $this->assertSame('0.00', Decimal::money($cancelledOutsource->min_dp_override_percent));
        $this->assertSame('0.00', Decimal::money($cancelledOutsource->accounts_receivable));
        $this->assertTrue((bool) $orderOf($cancelledOutsource)->is_outsourced);
        $this->assertSame('cancelled', $orderOf($cancelledOutsource)->outsource_status);
        $this->assertSame(4, (int) $orderOf($cancelledOutsource)->status);
        $this->assertSame(0, $cancelledOutsource->payments()->count());

        // QA-BDG-0013: cancelled customer_fault, DP forfeited, no refund.
        $customerFault = $invoice('QA-BDG-0013');
        $this->assertSame(3, (int) $customerFault->status);
        $this->assertSame('customer_fault', $customerFault->cancel_fault);
        $this->assertGreaterThan(0.0, (float) $customerFault->forfeited_amount);
        $this->assertSame('0.00', Decimal::money($customerFault->refunded_amount));
        $this->assertSame('0.00', Decimal::money($customerFault->accounts_receivable));
        $this->assertSame(0, $customerFault->refunds()->count());
        $this->assertSame(Decimal::money($customerFault->dp_amount), Decimal::money($customerFault->forfeited_amount));

        // QA-BDG-0014: cancelled shop_fault, Cash DP refund inside yesterday window.
        $shopFault = $invoice('QA-BDG-0014');
        $this->assertSame(3, (int) $shopFault->status);
        $this->assertSame('shop_fault', $shopFault->cancel_fault);
        $this->assertGreaterThan(0.0, (float) $shopFault->refunded_amount);
        $this->assertSame('0.00', Decimal::money($shopFault->accounts_receivable));
        $refund = $shopFault->refunds()->sole();
        $this->assertSame('Cash', $refund->refund_method);
        $this->assertSame($yesterday->toDateString(), Carbon::parse($refund->refunded_at)->toDateString());
        $refundTime = Carbon::parse($refund->refunded_at)->format('H:i:s');
        $this->assertGreaterThanOrEqual('08:00:00', $refundTime);
        $this->assertLessThanOrEqual('21:00:00', $refundTime);
        $shopPayment = $shopFault->payments()->sole();
        $this->assertSame('Cash', $shopPayment->payment_method);
        $this->assertSame(Decimal::money($shopPayment->amount), Decimal::money($shopPayment->cash_received));
        $this->assertSame($yesterday->toDateString(), Carbon::parse($shopPayment->created_at)->toDateString());

        // Aged receivables: dates, follow-up flags, deadlines, aging buckets.
        $aged15 = $invoice('QA-BDG-0015');
        $this->assertSame(0, (int) $aged15->status);
        $this->assertSame($anchor->copy()->subDays(15)->toDateString(), $aged15->created_date);
        $this->assertTrue((bool) $aged15->follow_up);
        $this->assertNotEmpty($aged15->follow_up_note);
        $this->assertSame('Nota NCR 2 Ply (Buku Isi 50 Set)', $orderOf($aged15)->product->name);

        $aged42 = $invoice('QA-BDG-0016');
        $this->assertSame($anchor->copy()->subDays(42)->toDateString(), $aged42->created_date);
        $this->assertTrue((bool) $aged42->follow_up);
        $this->assertSame('Buku Modul / Laporan A5', $orderOf($aged42)->product->name);

        $aged70 = $invoice('QA-BDG-0017');
        $this->assertSame($anchor->copy()->subDays(70)->toDateString(), $aged70->created_date);
        $this->assertSame('ID Card PVC + Tali Lanyard Printing', $orderOf($aged70)->product->name);

        foreach ([$aged15, $aged42, $aged70] as $aged) {
            $this->assertSame(0, (int) $aged->status);
            $this->assertSame(0, (int) $orderOf($aged)->status);
            $this->assertNotNull($aged->deadline);
            $this->assertLessThan($anchor->toDateString(), (string) $aged->deadline);
        }

        $aging = (new ReceivablesAgingQuery)->get($bdg->id);
        $this->assertGreaterThanOrEqual(1, $aging['summary']['buckets']['8_30']['count']);
        $this->assertGreaterThanOrEqual(1, $aging['summary']['buckets']['31_60']['count']);
        $this->assertGreaterThanOrEqual(1, $aging['summary']['buckets']['over_60']['count']);
        $bucket15 = (new ReceivablesAgingQuery)->get($bdg->id, ['bucket' => '8_30']);
        $this->assertContains('QA-BDG-0015', collect($bucket15['invoices']->items())->pluck('invoice_number')->all());

        // QA-JKT-0001: paid JKT with percent Kilat fee.
        $jktInvoice = $invoice('QA-JKT-0001');
        $this->assertSame($jkt->id, $jktInvoice->branch_id);
        $this->assertSame(2, (int) $jktInvoice->status);
        $this->assertSame(2, (int) $jktInvoice->priority);
        $this->assertSame('percent', $jktInvoice->priority_fee_type);
        $itemsSubtotal = (float) $jktInvoice->orders()->sum('subtotal');
        $this->assertEqualsWithDelta(round($itemsSubtotal * 15 / 100, 2), (float) $jktInvoice->priority_fee, 0.01);

        // Every invoice reconciles; every payment obeys the cash invariant.
        foreach (Invoice::query()->with('orders')->get() as $inv) {
            $expected = (float) $inv->orders->sum('subtotal') + (float) $inv->priority_fee + (float) $inv->delivery_fee - (float) $inv->discount;
            $this->assertEqualsWithDelta($expected, (float) $inv->grand_total, 0.01, $inv->invoice_number);
        }
        foreach (Payment::query()->get() as $payment) {
            if ($payment->payment_method === 'Cash') {
                $this->assertSame(Decimal::money($payment->amount), Decimal::money($payment->cash_received));
            } else {
                $this->assertNull($payment->cash_received);
            }
        }

        // OrderStatusLog trail on every order.
        $this->assertSame(0, Order::query()->whereDoesntHave('statusLogs')->count());
        $this->assertSame(Order::query()->count(), DB::table('order_status_logs')->distinct()->count('order_id'));

        // Purchases: BDG x4 + JKT x1, conversions, Tempo states, void, return.
        $this->assertSame(5, Purchase::query()->count());
        $this->assertSame(4, Purchase::query()->where('branch_id', $bdg->id)->count());
        $this->assertSame(1, Purchase::query()->where('branch_id', $jkt->id)->count());
        $this->assertSame(1, Purchase::query()->whereNotNull('voided_at')->count());
        $this->assertTrue(StockLedger::query()->where('type', 'purchase_void')->exists());

        $direct = Purchase::query()->where('idempotency_key', 'QA-PUR-BDG-0001')->sole();
        $this->assertSame('paid', $direct->payment_status);
        $this->assertSame(0, $direct->payments()->count());
        $flexiItem = $direct->items()->whereHas('material', fn ($q) => $q->where('name', 'Flexi China 280g'))->sole();
        $this->assertSame('224.00', Decimal::money($flexiItem->quantity));
        $hvsItem = $direct->items()->whereHas('material', fn ($q) => $q->where('name', 'HVS 80g A4'))->sole();
        $this->assertSame('1000.00', Decimal::money($hvsItem->quantity));

        $tempoUnpaid = Purchase::query()->where('payment_method', 'Tempo')->where('payment_status', 'unpaid')->sole();
        $this->assertGreaterThan($anchor->toDateString(), (string) $tempoUnpaid->due_date);
        $this->assertSame(0, $tempoUnpaid->payments()->count());

        $tempoPartial = Purchase::query()->where('payment_method', 'Tempo')->where('payment_status', 'partial')->sole();
        $this->assertSame(1, $tempoPartial->payments()->count());
        $this->assertSame(1, PurchasePayment::query()->count());
        $this->assertSame(1, PurchaseReturn::query()->where('purchase_id', $tempoPartial->id)->count());
        $this->assertTrue(StockLedger::query()->where('type', 'purchase_return')->exists());

        // All purchases + the received transfer predate every invoice deduction
        // date and blend BDG Flexi China WAC before any invoice was priced.
        foreach (Purchase::query()->get() as $purchase) {
            $this->assertLessThanOrEqual($anchor->toDateString(), Carbon::parse($purchase->purchased_at)->toDateString());
        }
        $receivedTransfer = StockTransfer::query()->where('transfer_number', 'QA-TRF-0001')->sole();
        $this->assertSame('received', $receivedTransfer->status);
        $this->assertSame('JKT', $receivedTransfer->sourceBranch->code);
        $this->assertSame('BDG', $receivedTransfer->destinationBranch->code);
        $this->assertSame($yesterday->toDateString(), Carbon::parse($receivedTransfer->received_at)->toDateString());

        $flexiMaterial = Material::query()->where('name', 'Flexi China 280g')->sole();
        $flexiStock = MaterialBranchStock::query()->where('branch_id', $bdg->id)->where('material_id', $flexiMaterial->id)->sole();
        $expectedCost = WeightedAverageCost::blend(1200.0, 6500.0, 224.0, 7280.0);
        $expectedCost = WeightedAverageCost::blend(1424.0, (float) $expectedCost, 100.0, 6500.0);
        $this->assertSame(Decimal::money($expectedCost), Decimal::money($flexiStock->cost));

        $this->assertLedgerChains();

        // Transfers: received / in_transit / cancelled with reversal ledger.
        $this->assertSame(3, StockTransfer::query()->count());
        $this->assertSame(['cancelled', 'in_transit', 'received'], StockTransfer::query()->pluck('status')->unique()->sort()->values()->all());
        $cancelledTransfer = StockTransfer::query()->where('transfer_number', 'QA-TRF-0003')->sole();
        $this->assertSame('cancelled', $cancelledTransfer->status);
        $this->assertTrue(StockLedger::query()->where('type', 'transfer_reversal')->where('reference_id', $cancelledTransfer->id)->exists());
        $inTransit = StockTransfer::query()->where('transfer_number', 'QA-TRF-0002')->sole();
        $this->assertSame('BDG', $inTransit->sourceBranch->code);
        $this->assertSame('JKT', $inTransit->destinationBranch->code);

        // Opnames BDG: finalized with variance, draft, cancelled (no ledger).
        $this->assertSame(3, StockOpname::query()->where('branch_id', $bdg->id)->count());
        $finalized = StockOpname::query()->where('opname_number', 'QA-OPN-BDG-0001')->sole();
        $this->assertSame('finalized', $finalized->status);
        $this->assertNotSame('0.00', Decimal::money($finalized->total_variance_value));
        $this->assertTrue(StockLedger::query()->where('type', 'opname')->where('reference_id', $finalized->id)->exists());
        foreach (['QA-OPN-BDG-0002' => 'draft', 'QA-OPN-BDG-0003' => 'cancelled'] as $number => $status) {
            $opname = StockOpname::query()->where('opname_number', $number)->sole();
            $this->assertSame($status, $opname->status);
            $this->assertSame(0, StockLedger::query()->where('reference_type', 'stock_opname')->where('reference_id', $opname->id)->count());
        }

        // Waste: failed-order waste + soft-deleted legacy material waste.
        $this->assertGreaterThanOrEqual(2, WastedMaterial::query()->count());
        $this->assertTrue(WastedMaterial::query()->whereHas('material', fn ($q) => $q->whereNotNull('materials.deleted_at'))->exists());
        $legacy = Material::withTrashed()->where('name', 'Flexi Frontlite 240g (Diskontinu)')->sole();
        $this->assertTrue($legacy->trashed());

        // Simulation targets: BDG Concorde below min in both branches,
        // deactivated attribute never selected, BDG soft-deleted product
        // never ordered but still active in JKT.
        $this->assertSame(2, MaterialBranchStock::query()
            ->whereHas('material', fn ($q) => $q->where('name', 'Kertas Concorde 220g A3'))
            ->whereColumn('current_stock', '<', 'min_stock')->count());

        $deactivated = Attribute::query()->where('branch_id', $bdg->id)->where('is_active', false)->sole();
        $this->assertSame('Laminasi Doff', $deactivated->name);
        $this->assertTrue(Attribute::query()->where('branch_id', $jkt->id)->where('name', 'Laminasi Doff')->where('is_active', true)->exists());
        foreach (Order::query()->whereHas('invoice', fn ($q) => $q->where('branch_id', $bdg->id))->get() as $bdgOrder) {
            $this->assertNotContains($deactivated->id, array_map('strval', (array) $bdgOrder->selected_attributes));
        }

        $softBdg = Product::withTrashed()->where('branch_id', $bdg->id)->where('name', 'Spanduk Flexi Korea 440g')->sole();
        $this->assertTrue($softBdg->trashed());
        $this->assertSame(0, Order::query()->where('product_id', $softBdg->id)->count());
        $this->assertTrue(Product::query()->where('branch_id', $jkt->id)->where('name', 'Spanduk Flexi Korea 440g')->exists());

        // Expenses: >=6 BDG categories across Cash/Transfer/QRIS + 1 voided.
        $bdgExpenses = Expense::query()->where('branch_id', $bdg->id)->whereNull('voided_at')->get();
        $this->assertGreaterThanOrEqual(6, $bdgExpenses->pluck('category')->unique()->count());
        $methods = $bdgExpenses->pluck('payment_method')->unique()->all();
        foreach (['Cash', 'Transfer', 'QRIS'] as $method) {
            $this->assertContains($method, $methods);
        }
        $this->assertSame(1, Expense::query()->whereNotNull('voided_at')->count());
        $yesterdayExpense = $bdgExpenses->first(
            static fn (Expense $expense): bool => Carbon::parse((string) $expense->incurred_at)->toDateString() === $yesterday->toDateString()
        );
        $this->assertNotNull($yesterdayExpense);
        $this->assertSame($yesterday->toDateString(), Carbon::parse($yesterdayExpense->created_at)->toDateString());

        // Shifts: closed yesterday reconciles, open today in BDG + JKT.
        $closed = CashierShift::query()->where('branch_id', $bdg->id)->where('status', 'closed')->sole();
        $this->assertSame($yesterday->toDateString().' 08:00:00', Carbon::parse($closed->opened_at)->format('Y-m-d H:i:s'));
        $this->assertSame('-5000.00', Decimal::money($closed->variance));
        $this->assertSame('Selisih kas Rp5.000 ditemukan saat tutup shift', $closed->notes);
        $this->assertGreaterThan(0.0, (float) $closed->cash_refunds_total);
        $totals = (new CashierShiftSummary)->summarize(
            $bdg->id,
            Carbon::parse($closed->opened_at)->format('Y-m-d H:i:s'),
            Carbon::parse($closed->closed_at),
            (string) $closed->opening_cash
        );
        foreach (['cash_payments_total', 'transfer_payments_total', 'qris_payments_total', 'cash_expenses_total', 'cash_refunds_total', 'expected_cash'] as $field) {
            $this->assertSame(Decimal::money($totals[$field]), Decimal::money($closed->{$field}), $field);
        }
        $this->assertSame(
            Decimal::money((float) $closed->expected_cash + (float) $closed->variance),
            Decimal::money($closed->counted_cash)
        );

        $openBdg = CashierShift::query()->where('branch_id', $bdg->id)->where('status', 'open')->sole();
        $this->assertSame($anchor->toDateString().' 08:00:00', Carbon::parse($openBdg->opened_at)->format('Y-m-d H:i:s'));
        $this->assertSame('500000.00', Decimal::money($openBdg->opening_cash));
        $openJkt = CashierShift::query()->where('branch_id', $jkt->id)->where('status', 'open')->sole();
        $this->assertSame($anchor->toDateString().' 08:00:00', Carbon::parse($openJkt->opened_at)->format('Y-m-d H:i:s'));

        // Backups: singleton plus three metadata rows, no local paths.
        $this->assertSame(1, BackupSetting::query()->count());
        $this->assertSame(3, Backup::query()->count());
        $this->assertSame(0, Backup::query()->whereNotNull('local_path')->count());

        // Key-action audits exist.
        foreach (['CREATE', 'PAYMENT', 'ORDER_START', 'ORDER_FAIL', 'ORDER_OUTSOURCE', 'CANCEL_INVOICE', 'MANUAL_PRICE', 'PURCHASE_PAYMENT', 'PURCHASE_RETURN', 'STOCK_TRANSFER_RECEIVE', 'STOCK_TRANSFER_CANCEL', 'STOCK_OPNAME_FINALIZE', 'CASHIER_SHIFT_CLOSE', 'CASHIER_SHIFT_OPEN'] as $action) {
            $this->assertTrue(ActivityLog::query()->where('action', $action)->exists(), $action);
        }

        $this->assertSame(0, DB::table('attribute_product')
            ->join('products', 'products.id', '=', 'attribute_product.product_id')
            ->join('attributes', 'attributes.id', '=', 'attribute_product.attribute_id')
            ->whereColumn('products.branch_id', '!=', 'attributes.branch_id')->count());
    }

    public function test_qa_seeder_report_totals_and_exclusions(): void
    {
        (new QaScenarioSeeder)->run();
        $anchor = now('Asia/Jakarta');
        $branch = Branch::query()->where('code', 'BDG')->sole();
        $start = $anchor->copy()->subDays(70)->toDateString();
        $end = $anchor->toDateString();
        $report = (new NetProfitQuery)->get($branch->id, $start, $end);

        $this->assertGreaterThan(0.0, $report['revenue']);
        $this->assertGreaterThan(0.0, $report['cash_collected']);
        $this->assertGreaterThan(0.0, $report['total_hpp']);
        $this->assertGreaterThan(0.0, $report['net_profit']);

        $cancelledIds = Invoice::query()->where('status', 3)->pluck('id')->all();
        $this->assertNotEmpty($cancelledIds);
        foreach ($cancelledIds as $cancelledId) {
            $this->assertFalse($report['invoices']->pluck('id')->contains($cancelledId));
        }
        $voidedExpense = Expense::query()->whereNotNull('voided_at')->sole();
        $this->assertFalse($report['expenses']->pluck('id')->contains($voidedExpense->id));

        $cashflow = (new CashflowQuery)->get($branch->id, $start, $end);
        $this->assertGreaterThan(0.0, $cashflow['payments_total']);
        $this->assertGreaterThan(0.0, $cashflow['refunds_total']);
        $this->assertGreaterThan(0.0, $cashflow['expenses_total']);
        $this->assertGreaterThan(0.0, $cashflow['direct_purchases_total']);
        $this->assertGreaterThan(0.0, $cashflow['supplier_payments_total']);

        // Direct purchases never create PurchasePayment rows (no double count);
        // the single supplier payment belongs to the Tempo partial purchase.
        $directPurchaseIds = Purchase::query()->whereIn('payment_method', ['Cash', 'Transfer', 'QRIS'])->pluck('id')->all();
        $this->assertSame(0, PurchasePayment::query()->whereIn('purchase_id', $directPurchaseIds)->count());
        $voidedPurchaseIds = Purchase::query()->whereNotNull('voided_at')->pluck('id')->all();
        $this->assertSame(0, PurchasePayment::query()->whereIn('purchase_id', $voidedPurchaseIds)->count());
    }

    public function test_qa_seeder_login_table_username_first_column(): void
    {
        (new QaScenarioSeeder)->run();

        $command = new class extends Command
        {
            /** @var list<string> */
            public array $headers = [];

            /** @var list<array<int, string>> */
            public array $rows = [];

            public function table($headers, $rows, $tableStyle = 'default', array $columnStyles = []): void
            {
                $this->headers = $headers;
                $this->rows = $rows;
            }
        };

        $seeder = new QaScenarioSeeder;
        $seeder->setCommand($command);
        $seeder->run();

        $this->assertSame(['Username', 'Email', 'Role', 'Branch', 'Password'], $command->headers);
        $this->assertCount(11, $command->rows);
        $usernames = array_map(static fn (array $row): string => $row[0], $command->rows);
        $sorted = $usernames;
        sort($sorted);
        $this->assertSame($sorted, $usernames);
        foreach ($command->rows as $row) {
            $this->assertStringNotContainsString('@', $row[0]);
            $this->assertStringContainsString('@alja.test', $row[1]);
            $this->assertSame('password', $row[4]);
        }
        $this->assertContains('qa.owner', $usernames);
        $this->assertContains('qa.inactive.sub', $usernames);
    }

    public function test_database_seeder_honours_seed_mode_qa(): void
    {
        $this->withSeedMode('qa', function (): void {
            $this->app->make(DatabaseSeeder::class)->run();
        });

        $this->assertTrue(User::query()->where('email', 'cashier.jkt@alja.test')->exists());
        $this->assertTrue(Invoice::query()->where('invoice_number', 'QA-BDG-0007')->exists());
        $this->assertSame(11, User::query()->count());
        $this->assertSame(18, Invoice::query()->count());
    }

    public function test_huge_seeded_orders_and_payments_populate_design_and_cash_fields(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $designServiceOrders = 0;
        foreach (Order::query()->get() as $order) {
            $this->assertSame($order->requires_design ? 'design_service' : 'file_ready', $order->design_mode);
            if ($order->design_mode === 'design_service') {
                $designServiceOrders++;
                $this->assertGreaterThan(0.0, (float) $order->design_fee, $order->id);
            } else {
                $this->assertSame('0.00', Decimal::money($order->design_fee), $order->id);
            }
        }
        $this->assertGreaterThan(0, $designServiceOrders);
        $this->assertGreaterThan(0, Payment::query()->where('payment_method', 'Cash')->whereNotNull('cash_received')->count());
        foreach (Payment::query()->get() as $payment) {
            if ($payment->payment_method === 'Cash') {
                $this->assertSame(Decimal::money($payment->amount), Decimal::money($payment->cash_received));
            } else {
                $this->assertNull($payment->cash_received);
            }
        }
    }

    public function test_qa_seeded_orders_match_quote_parity_and_invoice_reconciliation(): void
    {
        (new QaScenarioSeeder)->run();

        $this->assertSeededQuoteParityAndReconciliation('qa');
    }

    public function test_huge_seeded_orders_match_quote_parity_and_invoice_reconciliation(): void
    {
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();

        $this->assertSeededQuoteParityAndReconciliation('huge');
    }

    public function test_seeded_ledger_chains_reconcile_in_qa_and_huge(): void
    {
        $legacy = static fn (): Material => Material::withTrashed()
            ->where('name', 'Flexi Frontlite 240g (Diskontinu)')
            ->sole();

        (new QaScenarioSeeder)->run();
        $this->assertLedgerChains();
        $this->assertTrue($legacy()->trashed());
        foreach (['BDG', 'JKT'] as $code) {
            $branchId = Branch::query()->where('code', $code)->sole()->id;
            $this->assertTrue(
                StockLedger::query()->where('branch_id', $branchId)->where('material_id', $legacy()->id)->exists(),
                "qa legacy history {$code}",
            );
        }

        $this->clearSeededTables();
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $this->assertLedgerChains();
        $this->assertTrue($legacy()->trashed());
        foreach (['BDG', 'JKT', 'SUB'] as $code) {
            $branchId = Branch::query()->where('code', $code)->sole()->id;
            $this->assertTrue(
                StockLedger::query()->where('branch_id', $branchId)->where('material_id', $legacy()->id)->exists(),
                "huge legacy history {$code}",
            );
        }
    }

    public function test_seeded_closed_shifts_recompute_and_cashflow_buckets_are_double_count_free(): void
    {
        (new QaScenarioSeeder)->run();
        $this->assertAllClosedShiftsRecompute('qa');
        $qaAnchor = now('Asia/Jakarta');
        $this->assertSeededCashflowBuckets(
            (string) Branch::query()->where('code', 'BDG')->sole()->id,
            $qaAnchor->copy()->subDays(70)->toDateString(),
            $qaAnchor->toDateString(),
            'qa',
        );

        $this->clearSeededTables();
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $this->assertAllClosedShiftsRecompute('huge');
        $this->assertSeededCashflowBuckets(
            (string) Branch::query()->where('code', 'BDG')->sole()->id,
            Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE)->subDays(70)->toDateString(),
            HugeDatasetSeeder::ANCHOR_DATE,
            'huge',
        );
    }

    public function test_seeded_report_queries_return_non_zero_data_in_qa_and_huge(): void
    {
        (new QaScenarioSeeder)->run();
        $qaAnchor = now('Asia/Jakarta');
        $this->assertSeededReportsNonZero(
            (string) Branch::query()->where('code', 'BDG')->sole()->id,
            $qaAnchor->copy()->subDays(70)->toDateString(),
            $qaAnchor->toDateString(),
            'qa',
            null,
        );

        $this->clearSeededTables();
        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: HugeDatasetSeeder::DEFAULT_SEED))->run();
        $hugeAnchor = Carbon::parse(HugeDatasetSeeder::ANCHOR_DATE);
        $this->travelTo($hugeAnchor->copy()->setTime(12, 0));
        try {
            $this->assertSeededReportsNonZero(
                (string) Branch::query()->where('code', 'BDG')->sole()->id,
                $hugeAnchor->copy()->subDays(70)->toDateString(),
                HugeDatasetSeeder::ANCHOR_DATE,
                'huge',
                $hugeAnchor,
            );
        } finally {
            $this->travelBack();
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ledgerRecorderChainCase(): array
    {
        return ['LedgerRecorder chains three movements and updates stock' => ['LDB']];
    }

    #[DataProvider('ledgerRecorderChainCase')]
    public function test_ledger_recorder_chains_three_movements_and_updates_stock(string $branchCode): void
    {
        [$branch, $material] = $this->ledgerRecorderFixture($branchCode);
        $recorder = new LedgerRecorder;

        $first = $recorder->record($branch->id, $material->id, 'purchase', 'restock', 'purchase', Uuid::uuid4()->toString(), '2026-01-01', 100.0, 0.0, 0.0);
        $second = $recorder->record($branch->id, $material->id, 'usage', 'production', 'order', Uuid::uuid4()->toString(), Carbon::parse('2026-01-02'), 0.0, 30.0, 0.0);
        $third = $recorder->record($branch->id, $material->id, 'waste', 'cetakan_gagal', 'waste', Uuid::uuid4()->toString(), '2026-01-03', 0.0, 0.0, 10.0);

        $this->assertSame('0.00', Decimal::money($first->initial_stock));
        $this->assertSame('100.00', Decimal::money($first->added_stock));
        $this->assertSame('100.00', Decimal::money($first->remaining_stock));
        $this->assertSame('2026-01-01', Carbon::parse($first->logged_at)->toDateString());
        $this->assertSame('100.00', Decimal::money($second->initial_stock));
        $this->assertSame('30.00', Decimal::money($second->used_stock));
        $this->assertSame('70.00', Decimal::money($second->remaining_stock));
        $this->assertSame('70.00', Decimal::money($third->initial_stock));
        $this->assertSame('10.00', Decimal::money($third->wasted_stock));
        $this->assertSame('60.00', Decimal::money($third->remaining_stock));

        $stock = MaterialBranchStock::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $material->id)
            ->sole();
        $this->assertSame('60.00', Decimal::money($stock->current_stock));
        $this->assertSame(3, StockLedger::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ledgerRecorderInitialCase(): array
    {
        return ['LedgerRecorder recordInitial creates opening row and chains' => ['LDI']];
    }

    #[DataProvider('ledgerRecorderInitialCase')]
    public function test_ledger_recorder_record_initial_creates_opening_row_and_chains(string $branchCode): void
    {
        [$branch, $material] = $this->ledgerRecorderFixture($branchCode);
        $recorder = new LedgerRecorder;

        $initial = $recorder->recordInitial($branch->id, $material->id, 100.0, '2026-01-01');
        $usage = $recorder->record($branch->id, $material->id, 'usage', 'production', 'order', Uuid::uuid4()->toString(), '2026-01-02', 0.0, 25.0, 0.0);

        $this->assertSame('initial', $initial->type);
        $this->assertSame('initial_stock', $initial->reason);
        $this->assertSame('0.00', Decimal::money($initial->initial_stock));
        $this->assertSame('100.00', Decimal::money($initial->remaining_stock));
        $this->assertSame('100.00', Decimal::money($usage->initial_stock));
        $this->assertSame('75.00', Decimal::money($usage->remaining_stock));

        $repeated = (new LedgerRecorder)->recordInitial($branch->id, $material->id, 100.0, '2026-01-01');

        $this->assertTrue($repeated->is($initial));
        $this->assertSame(2, StockLedger::query()->count());
        $stock = MaterialBranchStock::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $material->id)
            ->sole();
        $this->assertSame('75.00', Decimal::money($stock->current_stock));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ledgerRecorderIdenticalCase(): array
    {
        return ['LedgerRecorder identical record is a no-op' => ['LDN']];
    }

    #[DataProvider('ledgerRecorderIdenticalCase')]
    public function test_ledger_recorder_identical_record_is_no_op(string $branchCode): void
    {
        [$branch, $material] = $this->ledgerRecorderFixture($branchCode);
        $recorder = new LedgerRecorder;
        $purchaseReference = Uuid::uuid4()->toString();
        $usageReference = Uuid::uuid4()->toString();

        $recorder->record($branch->id, $material->id, 'purchase', 'restock', 'purchase', $purchaseReference, '2026-01-01', 50.0, 0.0, 0.0);
        $usage = $recorder->record($branch->id, $material->id, 'usage', 'production', 'order', $usageReference, '2026-01-02', 0.0, 50.0, 0.0);

        // Repeating the usage that drained the balance to zero must be a
        // no-op, not a negative-balance failure or a second stock decrement.
        $repeated = $recorder->record($branch->id, $material->id, 'usage', 'production', 'order', $usageReference, '2026-01-02', 0.0, 50.0, 0.0);
        $freshRepeated = (new LedgerRecorder)->record($branch->id, $material->id, 'purchase', 'restock', 'purchase', $purchaseReference, '2026-01-01', 50.0, 0.0, 0.0);

        $this->assertTrue($repeated->is($usage));
        $this->assertSame(2, StockLedger::query()->count());
        $stock = MaterialBranchStock::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $material->id)
            ->sole();
        $this->assertSame('0.00', Decimal::money($stock->current_stock));
        $this->assertNotNull($freshRepeated);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ledgerRecorderExceedingCase(): array
    {
        return ['LedgerRecorder usage exceeding balance throws and writes nothing' => ['LDX', 'LDY']];
    }

    #[DataProvider('ledgerRecorderExceedingCase')]
    public function test_ledger_recorder_usage_exceeding_balance_throws_and_writes_nothing(string $branchCode, string $freshBranchCode): void
    {
        [$branch, $material] = $this->ledgerRecorderFixture($branchCode);
        $recorder = new LedgerRecorder;
        $recorder->record($branch->id, $material->id, 'purchase', 'restock', 'purchase', Uuid::uuid4()->toString(), '2026-01-01', 20.0, 0.0, 0.0);

        try {
            $recorder->record($branch->id, $material->id, 'usage', 'production', 'order', Uuid::uuid4()->toString(), '2026-01-02', 0.0, 25.0, 0.0);
            $this->fail('Expected RuntimeException for usage exceeding the running balance.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($branch->id, $exception->getMessage());
            $this->assertStringContainsString($material->id, $exception->getMessage());
        }

        $this->assertSame(1, StockLedger::query()->count());
        $stock = MaterialBranchStock::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $material->id)
            ->sole();
        $this->assertSame('20.00', Decimal::money($stock->current_stock));

        // A failed first movement for a fresh pair must not create the
        // stock row either.
        [, $freshMaterial] = $this->ledgerRecorderFixture($freshBranchCode);
        try {
            $recorder->record($branch->id, $freshMaterial->id, 'usage', 'production', 'order', Uuid::uuid4()->toString(), '2026-01-02', 0.0, 1.0, 0.0);
            $this->fail('Expected RuntimeException for usage from a zero balance.');
        } catch (RuntimeException) {
            $this->assertSame(0, MaterialBranchStock::query()->where('material_id', $freshMaterial->id)->count());
            $this->assertSame(0, StockLedger::query()->where('material_id', $freshMaterial->id)->count());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function auditRecorderRecordIfMissingCase(): array
    {
        return ['AuditRecorder recordIfMissing creates one backdated append-only row' => ['ADB']];
    }

    #[DataProvider('auditRecorderRecordIfMissingCase')]
    public function test_audit_recorder_record_if_missing_creates_one_backdated_append_only_row(string $branchCode): void
    {
        [$branch, $material] = $this->ledgerRecorderFixture($branchCode);
        $actor = User::factory()->create(['role' => 'manager', 'branch_id' => $branch->id]);
        $timestamp = Carbon::parse('2026-01-05 09:30:00');
        $recorder = new AuditRecorder;
        $audit = app(AuditLogger::class);

        $recorder->recordIfMissing($audit, $actor, AuditLogger::STOCK_USAGE, 'Bahan terpakai: pesanan QA', $material, $timestamp, $branch->id);
        $recorder->recordIfMissing($audit, $actor, AuditLogger::STOCK_USAGE, 'Bahan terpakai: pesanan QA', $material, $timestamp, $branch->id);

        $logs = ActivityLog::query()->where('description', 'Bahan terpakai: pesanan QA')->get();
        $this->assertCount(1, $logs);
        $log = $logs->sole();
        $this->assertSame(AuditLogger::STOCK_USAGE, $log->action);
        $this->assertSame(Material::class, $log->model_type);
        $this->assertSame($material->id, $log->model_id);
        $this->assertSame($branch->id, $log->branch_id);
        $this->assertSame($timestamp->toDateTimeString(), Carbon::parse($log->created_at)->toDateTimeString());
        $this->assertSame($timestamp->toDateTimeString(), Carbon::parse($log->updated_at)->toDateTimeString());

        try {
            $log->update(['description' => 'diubah']);
            $this->fail('Expected append-only guard to reject ActivityLog update.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }
    }

    public function test_catalog_builder_seeds_full_branch_catalog_idempotently(): void
    {
        $initialStockAt = Carbon::parse('2026-01-01 08:00:00');
        $builder = new CatalogBuilder(new AuditRecorder, app(AuditLogger::class));
        $catalogBranches = PrintShopCatalog::branches();
        $catalogProducts = PrintShopCatalog::products();
        $catalogMaterials = [...PrintShopCatalog::materials(), PrintShopCatalog::softDeletedMaterial()];

        $branches = $builder->seedBranches(['BDG', 'JKT']);
        $this->assertSame(['BDG', 'JKT'], array_keys($branches));

        $result = $builder->seedCatalog(['BDG', 'JKT'], $initialStockAt, new LedgerRecorder);

        foreach (['BDG', 'JKT'] as $code) {
            $branch = $result['branches'][$code];
            $expectedBranch = $catalogBranches[$code];
            $this->assertSame($expectedBranch['name'], $branch->name);
            $this->assertSame($expectedBranch['reseller_discount_percent'], Decimal::money($branch->reseller_discount_percent));
            $this->assertSame($expectedBranch['min_dp_percent'], Decimal::money($branch->min_dp_percent));
            $this->assertSame($expectedBranch['priority_high_fee_type'], $branch->priority_high_fee_type);
            $this->assertSame($expectedBranch['priority_high_fee_value'], Decimal::money($branch->priority_high_fee_value));
            $this->assertSame($expectedBranch['priority_urgent_fee_type'], $branch->priority_urgent_fee_type);
            $this->assertSame($expectedBranch['priority_urgent_fee_value'], Decimal::money($branch->priority_urgent_fee_value));
            $settings = $branch->settings;
            $this->assertIsArray($settings);
            $this->assertSame($expectedBranch['receipt_paper_width'], $settings['receipt_paper_width'] ?? null);
            $this->assertSame($expectedBranch['receipt_header_note'], $settings['receipt_header_note'] ?? null);
            $this->assertSame($expectedBranch['receipt_payment_info'], $settings['receipt_payment_info'] ?? null);
            $this->assertSame([$expectedBranch['receipt_terms']], $settings['receipt_terms'] ?? null);
            $this->assertSame($expectedBranch['receipt_footer'], $settings['receipt_footer'] ?? null);
            $this->assertStringNotContainsString('QA', (string) ($settings['receipt_payment_info'] ?? ''));

            $this->assertCount(count($catalogProducts), $result['products'][$code]);
            $this->assertSame(count($catalogProducts), Product::query()->where('branch_id', $branch->id)->count());
            $expectedSkus = array_map(
                static fn (array $product): string => $code.'-'.$product['sku_code'],
                $catalogProducts
            );
            $this->assertEqualsCanonicalizing(
                $expectedSkus,
                Product::query()->where('branch_id', $branch->id)->pluck('sku')->all()
            );

            $this->assertCount(count(PrintShopCatalog::attributes()), $result['attributes'][$code]);
            $this->assertSame(
                count(PrintShopCatalog::attributes()),
                Attribute::query()->where('branch_id', $branch->id)->count()
            );

            foreach ($catalogMaterials as $materialDefinition) {
                $material = $result['materials'][$materialDefinition['name']];
                $stock = MaterialBranchStock::query()
                    ->where('branch_id', $branch->id)
                    ->where('material_id', $material->id)
                    ->sole();
                $this->assertNull($stock->cost);
                $this->assertNull($stock->price);
                $this->assertSame(Decimal::money($materialDefinition['min_stock']), Decimal::money($stock->min_stock));
                $this->assertTrue(
                    StockLedger::query()
                        ->where('branch_id', $branch->id)
                        ->where('material_id', $material->id)
                        ->where('type', 'initial')
                        ->exists()
                );
                if ($materialDefinition['name'] === 'Kertas Concorde 220g A3') {
                    $this->assertLessThan((float) $materialDefinition['min_stock'], (float) $stock->current_stock);
                } else {
                    $this->assertSame(
                        Decimal::money($materialDefinition['current_stock']),
                        Decimal::money($stock->current_stock)
                    );
                }
            }

            $expectedTierCount = 0;
            foreach ($catalogProducts as $productDefinition) {
                $product = $result['products'][$code][$productDefinition['name']];
                $expectedTierCount += count($productDefinition['tiers']);
                $tiers = $product->quantityDiscounts()->get()->keyBy('min_qty');
                $this->assertCount(count($productDefinition['tiers']), $tiers);
                foreach ($productDefinition['tiers'] as $tierDefinition) {
                    $tier = $tiers->get($tierDefinition['min_qty']);
                    $this->assertNotNull($tier);
                    if ($tierDefinition['pricing_mode'] === 'fixed_unit_price') {
                        $this->assertSame('0.00', Decimal::money($tier->discount_percent));
                        $this->assertSame($tierDefinition['unit_price'], Decimal::money($tier->unit_price));
                    } else {
                        $this->assertNull($tier->unit_price);
                        $this->assertSame($tierDefinition['discount_percent'], Decimal::money($tier->discount_percent));
                    }
                }
            }
            $this->assertSame(
                $expectedTierCount,
                ProductQuantityDiscount::query()
                    ->whereHas('product', static fn (Builder $query): Builder => $query->where('branch_id', $branch->id))
                    ->count()
            );

            $kaos = $result['products'][$code]['Kaos Custom Sablon DTF'];
            $this->assertFalse($kaos->requires_material);
            $kaosBomMaterials = $kaos->bomItems()->with('material')->get()
                ->map(static fn ($item): string => (string) $item->material->name)->all();
            $this->assertEqualsCanonicalizing(['DTF PET Film 60cm', 'Tinta DTF CMYK+White'], $kaosBomMaterials);
            foreach ($kaos->variants()->with('material')->get() as $variant) {
                $this->assertSame('Kaos Polos Cotton Combed 30s', $variant->material?->name);
            }
            $this->assertCount(3, $kaos->variants()->get());

            $mug = $result['products'][$code]['Mug Keramik Custom Press'];
            $this->assertFalse($mug->requires_material);
            $mugBom = $mug->bomItems()->with('material')->get();
            $this->assertCount(1, $mugBom);
            $this->assertSame('Mug Keramik Coating Polos', $mugBom->sole()->material->name);
            $this->assertTrue($mugBom->sole()->include_price);

            foreach (['X-Banner Standar + Cetak', 'Roll Up Banner Aluminium + Cetak'] as $displayName) {
                $displayProduct = $result['products'][$code][$displayName];
                $displayType = $displayProduct->attributeTypes()->where('slug', 'display')->first();
                $this->assertNotNull($displayType);
                $this->assertTrue((bool) $displayType->pivot->getAttribute('is_required'));
            }

            $brosur = $result['products'][$code]['Cetak Brosur A5 Art Paper 150g'];
            $yield = DB::table('material_product')
                ->where('product_id', $brosur->id)
                ->where('material_id', $result['materials']['Art Paper 150g A3+']->id)
                ->value('yield_quantity');
            $this->assertSame(4.0, (float) $yield);
        }

        $expectedVariantCount = 0;
        $expectedBomCount = 0;
        foreach ($catalogProducts as $productDefinition) {
            $expectedVariantCount += count($productDefinition['variants']);
            $expectedBomCount += count($productDefinition['bom']);
        }
        $this->assertSame($expectedVariantCount * 2, DB::table('product_variants')->count());
        $this->assertSame($expectedBomCount * 2, DB::table('product_bom_items')->count());

        $firstAttribute = $result['attributes']['BDG']['Mata Ayam'];
        $secondAttribute = $result['attributes']['JKT']['Mata Ayam'];
        $this->assertNotSame($firstAttribute->id, $secondAttribute->id);
        $this->assertSame($firstAttribute->branch_id, $result['branches']['BDG']->id);
        $this->assertSame($secondAttribute->branch_id, $result['branches']['JKT']->id);

        $this->assertSame(10, ProductCategory::query()->count());
        $this->assertEqualsCanonicalizing(
            array_column(PrintShopCatalog::attributeTypes(), 'slug'),
            AttributeType::query()->pluck('slug')->all()
        );
        $this->assertSame(22, Material::query()->count());
        $this->assertSame(23, Material::withTrashed()->count());
        $this->assertTrue(
            Material::withTrashed()->where('name', PrintShopCatalog::softDeletedMaterial()['name'])->sole()->trashed()
        );

        $this->assertSame(8, Supplier::query()->count());
        $this->assertCount(8, $result['suppliers']);
        $this->assertFalse($result['suppliers']['CV Kertas Lama Sejahtera']->is_active);

        $this->assertSame(30, Customer::query()->count());
        $this->assertSame(31, Customer::withTrashed()->count());
        $this->assertCount(30, $result['customers']);
        $this->assertTrue(
            Customer::withTrashed()
                ->where('phone', PrintShopCatalog::softDeletedCustomer()['phone'])
                ->sole()
                ->trashed()
        );

        $snapshot = static fn (): array => [
            'branches' => Branch::withTrashed()->count(),
            'categories' => ProductCategory::query()->count(),
            'attribute_types' => AttributeType::query()->count(),
            'materials' => Material::withTrashed()->count(),
            'products' => Product::withTrashed()->count(),
            'attributes' => Attribute::withTrashed()->count(),
            'stocks' => MaterialBranchStock::query()->count(),
            'ledgers' => StockLedger::query()->count(),
            'variants' => DB::table('product_variants')->count(),
            'bom' => DB::table('product_bom_items')->count(),
            'tiers' => ProductQuantityDiscount::query()->count(),
            'suppliers' => Supplier::withTrashed()->count(),
            'customers' => Customer::withTrashed()->count(),
            'audits' => ActivityLog::query()->count(),
        ];

        $before = $snapshot();
        $secondResult = $builder->seedCatalog(['BDG', 'JKT'], $initialStockAt, new LedgerRecorder);
        $this->assertSame($before, $snapshot());
        foreach (['BDG', 'JKT'] as $code) {
            foreach ($catalogProducts as $productDefinition) {
                $this->assertSame(
                    $result['products'][$code][$productDefinition['name']]->id,
                    $secondResult['products'][$code][$productDefinition['name']]->id
                );
            }
        }

        $simulation = new SeedSimulation(30, '2026-01-01', 20260101);
        $simResult = $builder->seedCatalog(
            ['BDG', 'JKT', 'SUB'],
            $initialStockAt,
            new LedgerRecorder,
            $simulation
        );

        $deactivated = $simResult['attributes'][$simulation->deactivatedAttributeCode][$simulation->deactivatedAttributeName];
        $this->assertFalse($deactivated->is_active);
        $this->assertSame(
            1,
            ActivityLog::query()
                ->where('description', 'Atribut dinonaktifkan: '.$simulation->deactivatedAttributeName)
                ->where('model_id', $deactivated->id)
                ->count()
        );

        $softProduct = $simResult['products'][$simulation->softDeletedProductBranchCode][$simulation->softDeletedProduct];
        $this->assertTrue($softProduct->trashed());
        $this->assertSame(
            1,
            ActivityLog::query()
                ->where('action', AuditLogger::DELETE)
                ->where('description', 'Produk dihapus: '.$simulation->softDeletedProduct)
                ->where('model_id', $softProduct->id)
                ->count()
        );
        foreach (['BDG', 'JKT', 'SUB'] as $code) {
            if ($code === $simulation->softDeletedProductBranchCode) {
                continue;
            }
            $this->assertTrue(
                Product::query()
                    ->where('branch_id', $simResult['branches'][$code]->id)
                    ->where('name', $simulation->softDeletedProduct)
                    ->exists()
            );
        }

        $afterSimulation = $snapshot();
        $builder->seedCatalog(['BDG', 'JKT', 'SUB'], $initialStockAt, new LedgerRecorder, $simulation);
        $this->assertSame($afterSimulation, $snapshot());
        $this->assertFalse(
            Attribute::query()
                ->where('branch_id', $simResult['branches'][$simulation->deactivatedAttributeCode]->id)
                ->where('name', $simulation->deactivatedAttributeName)
                ->sole()
                ->is_active
        );
        $this->assertTrue(
            Product::withTrashed()
                ->where('branch_id', $simResult['branches'][$simulation->softDeletedProductBranchCode]->id)
                ->where('name', $simulation->softDeletedProduct)
                ->sole()
                ->trashed()
        );
    }

    public function test_inventory_ops_builder_direct_cash_roll_purchase_converts_blends_and_counts_once_in_cashflow(): void
    {
        [$ops, $catalog, $actors] = $this->inventoryOpsFixture(['BDG']);
        $branch = $catalog['branches']['BDG'];
        $actor = $actors['BDG'];
        $material = $catalog['materials']['Flexi China 280g'];
        $supplier = $catalog['suppliers']['PT Graha Flexi Indonesia'];

        $spec = [
            'branch' => $branch,
            'actor' => $actor,
            'supplier' => $supplier,
            'purchased_at' => Carbon::parse('2026-01-02 09:00:00'),
            'payment_method' => 'Cash',
            'idempotency_key' => 'KB-ROLL-1',
            'items' => [
                ['material' => $material, 'purchase_quantity' => 1, 'unit_cost_per_purchase_unit' => '1600000.00'],
            ],
        ];

        $purchase = $ops->seedPurchase($spec);

        $this->assertSame('paid', $purchase->payment_status);
        $this->assertSame('1600000.00', Decimal::money($purchase->paid_amount));
        $this->assertSame('1600000.00', Decimal::money($purchase->total_amount));
        $this->assertSame('0.00', Decimal::money($purchase->returned_amount));
        $this->assertSame($supplier->id, $purchase->supplier_id);
        $this->assertSame($supplier->name, $purchase->supplier);
        $this->assertSame(0, PurchasePayment::query()->where('purchase_id', $purchase->id)->count());

        $item = $purchase->items->sole();
        $this->assertSame('224.00', Decimal::money($item->quantity));
        $this->assertSame('7142.86', Decimal::money($item->unit_cost));
        $this->assertSame('1600000.00', Decimal::money($item->subtotal));
        $this->assertSame('roll', $item->purchase_unit);
        $this->assertSame('1.00', Decimal::money($item->purchase_quantity));
        $this->assertSame('1600000.00', Decimal::money($item->purchase_unit_cost));
        $this->assertSame('224.0000', number_format((float) $item->conversion_factor, 4, '.', ''));
        $this->assertSame('0.00', Decimal::money($item->returned_quantity));

        $stock = $this->inventoryOpsStock($branch->id, $material->id);
        $this->assertSame('1424.00', Decimal::money($stock->current_stock));
        $this->assertSame(
            WeightedAverageCost::blend(1200.0, 6500.0, 224.0, 7142.86),
            Decimal::money($stock->cost)
        );
        $this->assertSame('6500.00', Decimal::money($material->fresh()->cost));

        $ledger = StockLedger::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $material->id)
            ->where('type', 'purchase')
            ->sole();
        $this->assertSame('', (string) $ledger->reason);
        $this->assertSame('purchase', $ledger->reference_type);
        $this->assertSame($purchase->id, $ledger->reference_id);
        $this->assertSame('1200.00', Decimal::money($ledger->initial_stock));
        $this->assertSame('224.00', Decimal::money($ledger->added_stock));
        $this->assertSame('1424.00', Decimal::money($ledger->remaining_stock));

        $cashflow = (new CashflowQuery)->get($branch->id, '2026-01-02', '2026-01-02');
        $this->assertSame(1600000.0, $cashflow['direct_purchases_total']);
        $this->assertSame(0.0, $cashflow['supplier_payments_total']);
        $this->assertSame(1600000.0, $cashflow['total_out']);
        $this->assertCount(1, $cashflow['entries']);
        $this->assertSame('purchase', $cashflow['entries'][0]['category']);

        $audit = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('description', 'Mencatat pembelian bahan')
            ->where('model_type', Purchase::class)
            ->where('model_id', $purchase->id)
            ->sole();
        $this->assertSame('2026-01-02', Carbon::parse($audit->created_at)->toDateString());

        $ledgerCount = StockLedger::query()->where('material_id', $material->id)->count();
        $byCodeSpec = $spec;
        $byCodeSpec['branch'] = 'BDG';
        $this->assertTrue($ops->seedPurchase($byCodeSpec)->is($purchase));

        $replayed = $ops->seedPurchase($spec);

        $this->assertTrue($replayed->is($purchase));
        $this->assertSame(1, Purchase::query()->where('idempotency_key', 'KB-ROLL-1')->count());
        $this->assertSame($ledgerCount, StockLedger::query()->where('material_id', $material->id)->count());
        $this->assertSame('1424.00', Decimal::money($this->inventoryOpsStock($branch->id, $material->id)->current_stock));
        $this->assertSame(1, ActivityLog::query()->where('model_id', $purchase->id)->where('action', 'CREATE')->count());
    }

    public function test_inventory_ops_builder_tempo_partial_uses_rim_conversion_and_single_payment(): void
    {
        [$ops, $catalog, $actors] = $this->inventoryOpsFixture(['BDG']);
        $branch = $catalog['branches']['BDG'];
        $actor = $actors['BDG'];
        $material = $catalog['materials']['HVS 80g A4'];
        $supplier = $catalog['suppliers']['PT Kertas Nusantara Abadi'];

        $partial = $ops->seedPurchase([
            'branch' => $branch,
            'actor' => $actor,
            'supplier' => $supplier,
            'purchased_at' => Carbon::parse('2026-01-02 09:00:00'),
            'payment_method' => 'Tempo',
            'due_date' => '2026-02-01',
            'paid_amount' => '50000.00',
            'payment_at' => Carbon::parse('2026-01-10 11:00:00'),
            'payment_method_for_payment' => 'Transfer',
            'idempotency_key' => 'KB-TEMPO-PARTIAL',
            'items' => [
                ['material' => $material, 'purchase_quantity' => 2, 'unit_cost_per_purchase_unit' => '60000.00'],
            ],
        ]);

        $item = $partial->items->sole();
        $this->assertSame('1000.00', Decimal::money($item->quantity));
        $this->assertSame('120.00', Decimal::money($item->unit_cost));
        $this->assertSame('120000.00', Decimal::money($partial->total_amount));
        $this->assertSame('partial', $partial->payment_status);
        $this->assertSame('50000.00', Decimal::money($partial->paid_amount));
        $this->assertSame('2026-02-01', Carbon::parse($partial->due_date)->toDateString());

        $payment = PurchasePayment::query()->where('purchase_id', $partial->id)->sole();
        $this->assertSame('50000.00', Decimal::money($payment->amount));
        $this->assertSame('Transfer', $payment->payment_method);
        $this->assertSame('2026-01-10', Carbon::parse($payment->paid_at)->toDateString());
        $this->assertSame($branch->id, $payment->branch_id);
        $this->assertSame($actor->id, $payment->user_id);

        $paymentAudit = ActivityLog::query()
            ->where('action', 'PURCHASE_PAYMENT')
            ->where('description', 'Mencatat pembayaran pembelian')
            ->where('model_type', PurchasePayment::class)
            ->where('model_id', $payment->id)
            ->sole();
        $this->assertSame('2026-01-10', Carbon::parse($paymentAudit->created_at)->toDateString());

        $unpaid = $ops->seedPurchase([
            'branch' => $branch,
            'actor' => $actor,
            'supplier' => $supplier,
            'purchased_at' => Carbon::parse('2026-01-11 09:00:00'),
            'payment_method' => 'Tempo',
            'idempotency_key' => 'KB-TEMPO-UNPAID',
            'items' => [
                ['material' => $material, 'purchase_quantity' => 1, 'unit_cost_per_purchase_unit' => '60000.00'],
            ],
        ]);

        $this->assertSame('unpaid', $unpaid->payment_status);
        $this->assertSame('0.00', Decimal::money($unpaid->paid_amount));
        $this->assertSame('2026-02-10', Carbon::parse($unpaid->due_date)->toDateString());
        $this->assertSame(0, PurchasePayment::query()->where('purchase_id', $unpaid->id)->count());

        $paid = $ops->seedPurchase([
            'branch' => $branch,
            'actor' => $actor,
            'supplier' => $supplier,
            'purchased_at' => Carbon::parse('2026-01-12 09:00:00'),
            'payment_method' => 'Tempo',
            'paid_amount' => '60000.00',
            'payment_at' => Carbon::parse('2026-01-12 15:00:00'),
            'payment_method_for_payment' => 'Cash',
            'idempotency_key' => 'KB-TEMPO-PAID',
            'items' => [
                ['material' => $material, 'purchase_quantity' => 1, 'unit_cost_per_purchase_unit' => '60000.00'],
            ],
        ]);

        $this->assertSame('paid', $paid->payment_status);
        $this->assertSame('60000.00', Decimal::money($paid->paid_amount));
        $this->assertSame(1, PurchasePayment::query()->where('purchase_id', $paid->id)->count());
        $this->assertSame('62000.00', Decimal::money($this->inventoryOpsStock($branch->id, $material->id)->current_stock));

        $cashflow = (new CashflowQuery)->get($branch->id, '2026-01-02', '2026-01-12');
        $this->assertSame(0.0, $cashflow['direct_purchases_total']);
        $this->assertSame(110000.0, $cashflow['supplier_payments_total']);
    }

    public function test_inventory_ops_builder_purchase_return_and_voided_purchase_reverse_stock(): void
    {
        [$ops, $catalog, $actors] = $this->inventoryOpsFixture(['BDG']);
        $branch = $catalog['branches']['BDG'];
        $actor = $actors['BDG'];
        $material = $catalog['materials']['Art Paper 150g A3+'];
        $supplier = $catalog['suppliers']['PT Kertas Nusantara Abadi'];

        $purchase = $ops->seedPurchase([
            'branch' => $branch,
            'actor' => $actor,
            'supplier' => $supplier,
            'purchased_at' => Carbon::parse('2026-01-02 09:00:00'),
            'payment_method' => 'Cash',
            'idempotency_key' => 'KB-RETURN-BUY',
            'items' => [
                ['material' => $material, 'purchase_quantity' => 2, 'unit_cost_per_purchase_unit' => '700000.00'],
            ],
        ]);
        $this->assertSame('15500.00', Decimal::money($this->inventoryOpsStock($branch->id, $material->id)->current_stock));

        $returnItems = [['material' => $material, 'quantity' => 100]];
        $returnAt = Carbon::parse('2026-01-03 10:00:00');
        $return = $ops->seedPurchaseReturn($purchase, $returnItems, $actor, $returnAt, 'Bahan rusak', 'Retur parsial');

        $this->assertSame($purchase->id, $return->purchase_id);
        $this->assertSame('280000.00', Decimal::money($return->total_amount));
        $this->assertSame('Bahan rusak', $return->reason);
        $this->assertSame('2026-01-03', Carbon::parse($return->returned_at)->toDateString());
        $returnItem = $return->items->sole();
        $this->assertSame('100.00', Decimal::money($returnItem->quantity));
        $this->assertSame('2800.00', Decimal::money($returnItem->unit_cost));
        $this->assertSame('280000.00', Decimal::money($returnItem->subtotal));
        $this->assertSame('100.00', Decimal::money($purchase->fresh()->items->sole()->returned_quantity));
        $this->assertSame('280000.00', Decimal::money($purchase->fresh()->returned_amount));
        $this->assertSame('15400.00', Decimal::money($this->inventoryOpsStock($branch->id, $material->id)->current_stock));

        $returnLedger = StockLedger::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $material->id)
            ->where('type', 'purchase_return')
            ->sole();
        $this->assertSame('Bahan rusak', $returnLedger->reason);
        $this->assertSame('purchase', $returnLedger->reference_type);
        $this->assertSame($purchase->id, $returnLedger->reference_id);
        $this->assertSame('100.00', Decimal::money($returnLedger->used_stock));

        $returnAudit = ActivityLog::query()
            ->where('action', 'PURCHASE_RETURN')
            ->where('model_type', PurchaseReturn::class)
            ->where('model_id', $return->id)
            ->sole();
        $this->assertSame('Mencatat retur pembelian bahan', $returnAudit->description);

        $replayedReturn = $ops->seedPurchaseReturn($purchase, $returnItems, $actor, $returnAt, 'Bahan rusak', 'Retur parsial');
        $this->assertTrue($replayedReturn->is($return));
        $this->assertSame(1, PurchaseReturn::query()->where('purchase_id', $purchase->id)->count());
        $this->assertSame(1, StockLedger::query()->where('material_id', $material->id)->where('type', 'purchase_return')->count());
        $this->assertSame('15400.00', Decimal::money($this->inventoryOpsStock($branch->id, $material->id)->current_stock));

        $voidSpec = [
            'branch' => $branch,
            'actor' => $actor,
            'supplier' => $supplier,
            'purchased_at' => Carbon::parse('2026-01-04 09:00:00'),
            'payment_method' => 'Transfer',
            'idempotency_key' => 'KB-VOID-BUY',
            'items' => [
                ['material' => $material, 'purchase_quantity' => 1, 'unit_cost_per_purchase_unit' => '700000.00'],
            ],
            'void' => [
                'reason' => 'Salah input supplier',
                'voided_at' => Carbon::parse('2026-01-05 09:00:00'),
                'voided_by' => $actor,
            ],
        ];
        $voided = $ops->seedPurchase($voidSpec);

        $this->assertSame('2026-01-05', Carbon::parse($voided->voided_at)->toDateString());
        $this->assertSame($actor->id, $voided->voided_by);
        $this->assertSame('Salah input supplier', $voided->void_reason);
        $this->assertSame('15400.00', Decimal::money($this->inventoryOpsStock($branch->id, $material->id)->current_stock));

        $voidLedger = StockLedger::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $material->id)
            ->where('type', 'purchase_void')
            ->sole();
        $this->assertSame('Salah input supplier', $voidLedger->reason);
        $this->assertSame('purchase', $voidLedger->reference_type);
        $this->assertSame($voided->id, $voidLedger->reference_id);
        $this->assertSame('250.00', Decimal::money($voidLedger->used_stock));

        $voidAudit = ActivityLog::query()
            ->where('action', 'VOID_PURCHASE')
            ->where('model_type', Purchase::class)
            ->where('model_id', $voided->id)
            ->sole();
        $this->assertSame('Membatalkan pembelian bahan', $voidAudit->description);
        $this->assertSame('2026-01-05', Carbon::parse($voidAudit->created_at)->toDateString());

        $ops->seedPurchase($voidSpec);
        $this->assertSame(1, StockLedger::query()->where('material_id', $material->id)->where('type', 'purchase_void')->count());
        $this->assertSame('15400.00', Decimal::money($this->inventoryOpsStock($branch->id, $material->id)->current_stock));
    }

    public function test_inventory_ops_builder_received_transfer_blends_destination_and_cancelled_transfer_reverses_source(): void
    {
        [$ops, $catalog, $actors] = $this->inventoryOpsFixture(['BDG', 'JKT']);
        $bdg = $catalog['branches']['BDG'];
        $jkt = $catalog['branches']['JKT'];
        $material = $catalog['materials']['Flexi Korea 440g'];
        $supplier = $catalog['suppliers']['PT Graha Flexi Indonesia'];

        $ops->seedPurchase([
            'branch' => $bdg,
            'actor' => $actors['BDG'],
            'supplier' => $supplier,
            'purchased_at' => Carbon::parse('2026-01-02 09:00:00'),
            'payment_method' => 'Cash',
            'idempotency_key' => 'KB-TRF-COST',
            'items' => [
                ['material' => $material, 'purchase_quantity' => 1, 'unit_cost_per_purchase_unit' => '2720000.00'],
            ],
        ]);
        $bdgStock = $this->inventoryOpsStock($bdg->id, $material->id);
        $this->assertSame('960.00', Decimal::money($bdgStock->current_stock));
        $this->assertSame('15333.33', Decimal::money($bdgStock->cost));

        $receivedSpec = [
            'source_branch' => $bdg,
            'destination_branch' => $jkt,
            'actor' => $actors['BDG'],
            'sent_at' => Carbon::parse('2026-01-03 09:00:00'),
            'received_at' => Carbon::parse('2026-01-04 09:00:00'),
            'status' => 'received',
            'transfer_number' => 'TRF-20260103-9001',
            'items' => [['material' => $material, 'quantity' => 160]],
        ];
        $received = $ops->seedStockTransfer($receivedSpec);

        $this->assertSame('received', $received->status);
        $this->assertSame('2026-01-03', Carbon::parse($received->created_at)->toDateString());
        $this->assertSame('TRF-20260103-9001', $received->transfer_number);
        $this->assertSame($actors['BDG']->id, $received->received_by);
        $this->assertSame('15333.33', Decimal::money($received->items->sole()->unit_cost));
        $this->assertSame('800.00', Decimal::money($this->inventoryOpsStock($bdg->id, $material->id)->current_stock));

        $jktStock = $this->inventoryOpsStock($jkt->id, $material->id);
        $this->assertSame('960.00', Decimal::money($jktStock->current_stock));
        $this->assertSame(
            WeightedAverageCost::blend(800.0, 15000.0, 160.0, 15333.33),
            Decimal::money($jktStock->cost)
        );

        $outLedger = StockLedger::query()
            ->where('branch_id', $bdg->id)
            ->where('material_id', $material->id)
            ->where('type', 'transfer_out')
            ->where('reference_id', $received->id)
            ->sole();
        $this->assertSame('stock_transfer', $outLedger->reference_type);
        $this->assertSame('160.00', Decimal::money($outLedger->used_stock));

        $inLedger = StockLedger::query()
            ->where('branch_id', $jkt->id)
            ->where('material_id', $material->id)
            ->where('type', 'transfer_in')
            ->where('reference_id', $received->id)
            ->sole();
        $this->assertSame('160.00', Decimal::money($inLedger->added_stock));

        $this->assertSame(1, ActivityLog::query()->where('action', 'STOCK_TRANSFER_CREATE')->where('model_id', $received->id)->count());
        $receiveAudit = ActivityLog::query()
            ->where('action', 'STOCK_TRANSFER_RECEIVE')
            ->where('model_type', StockTransfer::class)
            ->where('model_id', $received->id)
            ->sole();
        $this->assertSame("Menerima mutasi stok: {$received->transfer_number}", $receiveAudit->description);
        $this->assertSame('2026-01-04', Carbon::parse($receiveAudit->created_at)->toDateString());

        $cancelled = $ops->seedStockTransfer([
            'source_branch' => $jkt,
            'destination_branch' => $bdg,
            'actor' => $actors['JKT'],
            'sent_at' => Carbon::parse('2026-01-05 09:00:00'),
            'cancelled_at' => Carbon::parse('2026-01-06 09:00:00'),
            'status' => 'cancelled',
            'transfer_number' => 'TRF-20260105-9002',
            'cancel_reason' => 'Batal kirim',
            'items' => [['material' => $material, 'quantity' => 80]],
        ]);

        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame('Batal kirim', $cancelled->cancel_reason);
        $this->assertSame($actors['JKT']->id, $cancelled->cancelled_by);
        $this->assertSame('960.00', Decimal::money($this->inventoryOpsStock($jkt->id, $material->id)->current_stock));
        $this->assertSame('800.00', Decimal::money($this->inventoryOpsStock($bdg->id, $material->id)->current_stock));

        $reversal = StockLedger::query()
            ->where('branch_id', $jkt->id)
            ->where('material_id', $material->id)
            ->where('type', 'transfer_reversal')
            ->where('reference_id', $cancelled->id)
            ->sole();
        $this->assertSame('Batal kirim', $reversal->reason);
        $this->assertSame('stock_transfer', $reversal->reference_type);
        $this->assertSame('80.00', Decimal::money($reversal->added_stock));
        $this->assertSame(1, ActivityLog::query()->where('action', 'STOCK_TRANSFER_CANCEL')->where('model_id', $cancelled->id)->count());

        $inTransit = $ops->seedStockTransfer([
            'source_branch' => $bdg,
            'destination_branch' => $jkt,
            'actor' => $actors['BDG'],
            'sent_at' => Carbon::parse('2026-01-07 09:00:00'),
            'status' => 'in_transit',
            'transfer_number' => 'TRF-20260107-9003',
            'items' => [['material' => $material, 'quantity' => 10]],
        ]);

        $this->assertSame('in_transit', $inTransit->status);
        $this->assertNull($inTransit->received_at);
        $this->assertSame(0, StockLedger::query()->where('reference_id', $inTransit->id)->where('type', 'transfer_in')->count());
        $this->assertSame('790.00', Decimal::money($this->inventoryOpsStock($bdg->id, $material->id)->current_stock));
        $this->assertSame('960.00', Decimal::money($this->inventoryOpsStock($jkt->id, $material->id)->current_stock));

        $replayed = $ops->seedStockTransfer($receivedSpec);
        $this->assertTrue($replayed->is($received));
        $this->assertSame(3, StockTransfer::query()->count());
        $this->assertSame(1, StockLedger::query()->where('reference_id', $received->id)->where('type', 'transfer_in')->count());
        $this->assertSame('790.00', Decimal::money($this->inventoryOpsStock($bdg->id, $material->id)->current_stock));
    }

    public function test_inventory_ops_builder_opnames_and_waste_write_variance_ledgers_and_replay_as_no_ops(): void
    {
        [$ops, $catalog, $actors, $ledger] = $this->inventoryOpsFixture(['BDG']);
        $branch = $catalog['branches']['BDG'];
        $actor = $actors['BDG'];
        $hvs = $catalog['materials']['HVS 80g A4'];
        $artPaper = $catalog['materials']['Art Paper 150g A3+'];

        $wasteSpec = [
            'branch' => $branch,
            'material' => $hvs,
            'quantity' => 25,
            'logged_at' => Carbon::parse('2026-01-02 15:00:00'),
            'actor' => $actor,
            'operator' => $actor,
            'designer' => $actor,
            'dimensions' => $hvs->dimensions,
            'notes' => 'Cetakan gagal, warna tidak presisi',
        ];
        $waste = $ops->recordWaste($wasteSpec);

        $this->assertSame('120.00', Decimal::money($waste->unit_cost));
        $this->assertSame('25.00', Decimal::money($waste->quantity));
        $this->assertSame('59975.00', Decimal::money($this->inventoryOpsStock($branch->id, $hvs->id)->current_stock));

        $wasteLedger = StockLedger::query()
            ->where('branch_id', $branch->id)
            ->where('material_id', $hvs->id)
            ->where('type', 'waste')
            ->sole();
        $this->assertSame('waste', $wasteLedger->reference_type);
        $this->assertSame($waste->id, $wasteLedger->reference_id);
        $this->assertSame('25.00', Decimal::money($wasteLedger->wasted_stock));
        $this->assertSame(1, ActivityLog::query()->where('action', AuditLogger::STOCK_USAGE)->where('model_id', $hvs->id)->count());

        $replayedWaste = $ops->recordWaste($wasteSpec);
        $this->assertTrue($replayedWaste->is($waste));
        $this->assertSame(1, WastedMaterial::query()->where('material_id', $hvs->id)->count());
        $this->assertSame('59975.00', Decimal::money($this->inventoryOpsStock($branch->id, $hvs->id)->current_stock));

        $legacy = $catalog['materials']['Flexi Frontlite 240g (Diskontinu)'];
        $this->assertTrue($legacy->trashed());
        $ledger->recordInitial($branch->id, $legacy->id, 25.0, '2026-01-01');
        $legacyWaste = $ops->recordWaste([
            'branch' => $branch,
            'material' => $legacy,
            'quantity' => 5,
            'logged_at' => Carbon::parse('2026-01-02 16:00:00'),
            'actor' => $actor,
            'operator' => $actor,
            'notes' => 'Sisa roll lama terbuang',
        ]);
        $this->assertSame('9000.00', Decimal::money($legacyWaste->unit_cost));
        $this->assertSame('20.00', Decimal::money($this->inventoryOpsStock($branch->id, $legacy->id)->current_stock));

        $finalizedSpec = [
            'branch' => $branch,
            'actor' => $actor,
            'status' => 'finalized',
            'created_at' => Carbon::parse('2026-01-03 08:00:00'),
            'finalized_at' => Carbon::parse('2026-01-03 11:00:00'),
            'opname_number' => 'OPN-20260103-9001',
            'items' => [
                ['material' => $hvs, 'physical_quantity' => 59875],
                ['material' => $artPaper, 'physical_quantity' => 15100],
            ],
        ];
        $opname = $ops->seedStockOpname($finalizedSpec);

        $this->assertSame('finalized', $opname->status);
        $this->assertSame('2026-01-03', Carbon::parse($opname->created_at)->toDateString());
        $this->assertSame($actor->id, $opname->finalized_by);
        $this->assertSame('2026-01-03', Carbon::parse($opname->finalized_at)->toDateString());
        $this->assertSame('268000.00', Decimal::money($opname->total_variance_value));
        $this->assertSame('59875.00', Decimal::money($this->inventoryOpsStock($branch->id, $hvs->id)->current_stock));
        $this->assertSame('15100.00', Decimal::money($this->inventoryOpsStock($branch->id, $artPaper->id)->current_stock));

        $hvsItem = $opname->items->firstWhere('material_id', $hvs->id);
        $artItem = $opname->items->firstWhere('material_id', $artPaper->id);
        $this->assertNotNull($hvsItem);
        $this->assertNotNull($artItem);
        $this->assertSame('59975.00', Decimal::money($hvsItem->system_quantity));
        $this->assertSame('-100.00', Decimal::money($hvsItem->variance_quantity));
        $this->assertSame('-12000.00', Decimal::money($hvsItem->variance_value));
        $this->assertSame('15000.00', Decimal::money($artItem->system_quantity));
        $this->assertSame('100.00', Decimal::money($artItem->variance_quantity));
        $this->assertSame('280000.00', Decimal::money($artItem->variance_value));

        $hvsLedger = StockLedger::query()
            ->where('material_id', $hvs->id)
            ->where('type', 'opname')
            ->where('reference_id', $opname->id)
            ->sole();
        $this->assertSame("Stok Opname {$opname->opname_number}", $hvsLedger->reason);
        $this->assertSame('stock_opname', $hvsLedger->reference_type);
        $this->assertSame('100.00', Decimal::money($hvsLedger->used_stock));
        $artLedger = StockLedger::query()
            ->where('material_id', $artPaper->id)
            ->where('type', 'opname')
            ->where('reference_id', $opname->id)
            ->sole();
        $this->assertSame('100.00', Decimal::money($artLedger->added_stock));
        $this->assertSame(1, ActivityLog::query()->where('action', 'STOCK_OPNAME_FINALIZE')->where('model_id', $opname->id)->count());

        $draft = $ops->seedStockOpname([
            'branch' => $branch,
            'actor' => $actor,
            'status' => 'draft',
            'created_at' => Carbon::parse('2026-01-04 08:00:00'),
            'opname_number' => 'OPN-20260104-9001',
            'items' => [['material' => $hvs, 'physical_quantity' => 59000]],
        ]);
        $this->assertSame('draft', $draft->status);
        $this->assertSame(0, StockLedger::query()->where('reference_id', $draft->id)->count());
        $this->assertSame('59875.00', Decimal::money($this->inventoryOpsStock($branch->id, $hvs->id)->current_stock));
        $this->assertSame(1, ActivityLog::query()->where('action', 'STOCK_OPNAME_CREATE')->where('model_id', $draft->id)->count());

        $cancelled = $ops->seedStockOpname([
            'branch' => $branch,
            'actor' => $actor,
            'status' => 'cancelled',
            'created_at' => Carbon::parse('2026-01-05 08:00:00'),
            'cancelled_at' => Carbon::parse('2026-01-05 12:00:00'),
            'opname_number' => 'OPN-20260105-9001',
            'items' => [['material' => $hvs, 'physical_quantity' => 1]],
        ]);
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertSame(0, StockLedger::query()->where('reference_id', $cancelled->id)->count());
        $this->assertSame('59875.00', Decimal::money($this->inventoryOpsStock($branch->id, $hvs->id)->current_stock));
        $this->assertSame(1, ActivityLog::query()->where('action', 'STOCK_OPNAME_CANCEL')->where('model_id', $cancelled->id)->count());

        $unnumberedSpec = $finalizedSpec;
        unset($unnumberedSpec['opname_number']);
        $this->assertTrue($ops->seedStockOpname($unnumberedSpec)->is($opname));

        $replayedOpname = $ops->seedStockOpname($finalizedSpec);
        $this->assertTrue($replayedOpname->is($opname));
        $this->assertSame(3, StockOpname::query()->count());
        $this->assertSame(2, StockLedger::query()->where('type', 'opname')->count());
        $this->assertSame('59875.00', Decimal::money($this->inventoryOpsStock($branch->id, $hvs->id)->current_stock));
        $this->assertSame('15100.00', Decimal::money($this->inventoryOpsStock($branch->id, $artPaper->id)->current_stock));
    }

    public function test_sales_invoice_builder_unpaid_design_service_pending_matches_quote_parity(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $product = $catalog['products']['BDG']['Spanduk Flexi China 280g'];
        $material = $catalog['materials']['Flexi China 280g'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');
        $createdAt = Carbon::parse('2026-01-10 09:00:00');

        $invoice = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0001',
            'customer' => $customer,
            'created_at' => $createdAt,
            'status' => 0,
            'lines' => [[
                'product' => $product,
                'material' => $material,
                'quantity' => 2,
                'width' => 3,
                'length' => 1,
                'design_mode' => 'design_service',
                'design_fee' => '35000.00',
                'design_status' => 0,
                'file_name' => 'spanduk_ppdb.cdr',
            ]],
        ]));

        $order = $invoice->orders->sole();
        $this->assertSame(0, (int) $invoice->status);
        $this->assertSame($branch->id, $invoice->branch_id);
        $this->assertSame($customer->id, $invoice->customer_id);
        $this->assertSame('2026-01-10', $invoice->created_date);
        $this->assertSame('2026-01-10', Carbon::parse($invoice->created_at)->toDateString());
        $this->assertSame('0.00', Decimal::money($invoice->dp_amount));
        $this->assertSame(Decimal::money($invoice->grand_total), Decimal::money($invoice->accounts_receivable));
        $this->assertSame('0.00', Decimal::money($invoice->priority_fee));
        $this->assertSame(Decimal::money($order->subtotal), Decimal::money($invoice->grand_total));
        $this->assertSame(Decimal::money($order->cost), Decimal::money($invoice->total_cost));
        $this->assertSame(
            Decimal::money((float) $invoice->grand_total - (float) $invoice->total_cost),
            Decimal::money($invoice->total_profit)
        );
        $this->assertSame(0, Payment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(0, StockLedger::query()->where('reference_id', $order->id)->count());
        $this->assertSame('1200.00', Decimal::money($this->inventoryOpsStock($branch->id, $material->id)->current_stock));

        $this->assertSame('design_service', $order->design_mode);
        $this->assertSame('35000.00', Decimal::money($order->design_fee));
        $this->assertSame(0, (int) $order->design_status);
        $this->assertNull($order->designer_id);
        $this->assertSame(0, (int) $order->status);
        $this->salesAssertQuoteParity($order, $branch, $customer, [
            'product_id' => $product->id,
            'material_id' => $material->id,
            'quantity' => 2,
            'width' => 3,
            'length' => 1,
        ], '35000.00');

        $log = $order->statusLogs->sole();
        $this->assertSame(0, (int) $log->status);
        $this->assertSame('Order created', $log->notes);
        $this->assertSame($users['designer']->id, $log->user_id);
        $this->assertSame('2026-01-10', Carbon::parse($log->created_at)->toDateString());

        $invoiceAudit = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoice->id)
            ->sole();
        $this->assertSame('Membuat invoice TEST-SALES-0001', $invoiceAudit->description);
        $this->assertSame('2026-01-10', Carbon::parse($invoiceAudit->created_at)->toDateString());
        $orderAudit = ActivityLog::query()
            ->where('action', 'CREATE')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->sole();
        $this->assertSame('Membuat pesanan spanduk_ppdb.cdr', $orderAudit->description);

        $thrown = false;
        try {
            $builder->createInvoice($this->salesSpec($catalog, $users, [
                'invoice_number' => 'TEST-SALES-0099',
                'customer' => $customer,
                'created_at' => $createdAt,
                'status' => 0,
                'lines' => [[
                    'product' => $product,
                    'quantity' => 1,
                    'width' => 1,
                    'length' => 1,
                    'design_mode' => 'file_ready',
                    'file_name' => 'spanduk_tanpa_bahan.pdf',
                ]],
            ]));
        } catch (ValidationException) {
            $thrown = true;
        }
        $this->assertTrue($thrown);
        $this->assertSame(0, Invoice::query()->where('invoice_number', 'TEST-SALES-0099')->count());
    }

    public function test_sales_invoice_builder_dp_override_zero_unpaid_is_cleared_for_production(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $product = $catalog['products']['BDG']['Kartu Nama 9x5.5cm (Box Isi 100)'];
        $material = $catalog['materials']['Art Carton 260g A3+'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');

        $invoice = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0002',
            'customer' => $customer,
            'min_dp_override_percent' => '0.00',
            'min_dp_override_reason' => 'PO perusahaan tetap',
            'min_dp_override_by' => $users['manager'],
            'status' => 0,
            'lines' => [[
                'product' => $product,
                'material' => $material,
                'quantity' => 10,
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 1,
                'file_name' => 'kartu_nama_kantor.pdf',
            ]],
        ]));

        $invoice->load('branch');
        $this->assertSame(0, (int) $invoice->status);
        $this->assertSame('0.00', Decimal::money($invoice->min_dp_override_percent));
        $this->assertSame('PO perusahaan tetap', $invoice->min_dp_override_reason);
        $this->assertSame($users['manager']->id, $invoice->min_dp_override_by);
        $this->assertTrue($invoice->isPaymentClearedForProduction());
        $this->assertSame(0, Payment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(Decimal::money($invoice->grand_total), Decimal::money($invoice->accounts_receivable));

        $order = $invoice->orders->sole();
        $this->assertSame(1, (int) $order->design_status);
        $this->assertSame($users['designer']->id, $order->designer_id);
        $this->assertSame($branch->id, $invoice->branch_id);
        $this->salesAssertQuoteParity($order, $branch, $customer, [
            'product_id' => $product->id,
            'material_id' => $material->id,
            'quantity' => 10,
        ], '25000.00');

        $overrideAudit = ActivityLog::query()
            ->where('action', 'DP_OVERRIDE')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoice->id)
            ->sole();
        $this->assertSame($users['manager']->id, $overrideAudit->user_id);
        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'DESIGN_CLAIM')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->count());
    }

    public function test_sales_invoice_builder_dp_pending_and_processing_deducts_stock_only_when_processing(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');
        $createdAt = Carbon::parse('2026-01-11 09:00:00');

        $brosur = $catalog['products']['BDG']['Cetak Brosur A5 Art Paper 150g'];
        $artPaper = $catalog['materials']['Art Paper 150g A3+'];
        $pending = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0003',
            'customer' => $customer,
            'created_at' => $createdAt,
            'status' => 1,
            'lines' => [[
                'product' => $brosur,
                'material' => $artPaper,
                'quantity' => 100,
                'design_mode' => 'file_ready',
                'design_fee' => '0.00',
                'design_status' => 2,
                'file_name' => 'brosur_ppdb.pdf',
                'order_status' => 0,
            ]],
        ]));

        $pendingOrder = $pending->orders->sole();
        $expectedDp = Decimal::money((float) $pending->grand_total * 50 / 100);
        $this->assertSame(1, (int) $pending->status);
        $this->assertSame($expectedDp, Decimal::money($pending->dp_amount));
        $this->assertSame(
            Decimal::money((float) $pending->grand_total - (float) $pending->dp_amount),
            Decimal::money($pending->accounts_receivable)
        );
        $this->assertSame('2026-01-11', $pending->dp_date);
        $payment = $pending->payments->sole();
        $this->assertSame('down_payment', $payment->type);
        $this->assertSame($expectedDp, Decimal::money($payment->amount));
        $this->assertSame($expectedDp, Decimal::money($payment->cash_received));
        $this->assertSame('Cash', $payment->payment_method);
        $this->assertSame($users['cashier']->id, $payment->user_id);
        $this->assertSame($users['cashier']->name, $payment->cashier_name);
        $this->assertSame('2026-01-11', Carbon::parse($payment->created_at)->toDateString());
        $this->assertSame(0, StockLedger::query()->where('reference_id', $pendingOrder->id)->count());
        $this->salesAssertQuoteParity($pendingOrder, $branch, $customer, [
            'product_id' => $brosur->id,
            'material_id' => $artPaper->id,
            'quantity' => 100,
        ]);
        $paymentAudit = ActivityLog::query()
            ->where('action', 'PAYMENT')
            ->where('model_type', Payment::class)
            ->where('model_id', $payment->id)
            ->sole();
        $this->assertSame('Menerima down payment invoice TEST-SALES-0003', $paymentAudit->description);

        $stiker = $catalog['products']['BDG']['Stiker Vinyl Ritrama Meter Lari (1.27m)'];
        $vinyl = $catalog['materials']['Stiker Vinyl Ritrama Glossy'];
        $stockBefore = (float) $this->inventoryOpsStock($branch->id, $vinyl->id)->current_stock;
        $processing = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0004',
            'customer' => $customer,
            'created_at' => $createdAt->copy()->addDay(),
            'status' => 1,
            'lines' => [[
                'product' => $stiker,
                'material' => $vinyl,
                'quantity' => 2,
                'length' => 3,
                'design_mode' => 'file_ready',
                'design_status' => 2,
                'file_name' => 'stiker_kopi.pdf',
                'order_status' => 1,
            ]],
        ]));

        $processingOrder = $processing->orders->sole();
        $this->assertSame(1, (int) $processingOrder->status);
        $this->assertSame($users['operator']->id, $processingOrder->operator_id);
        $usage = StockLedger::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $processingOrder->id)
            ->where('type', 'usage')
            ->where('material_id', $vinyl->id)
            ->sole();
        $this->assertSame('7.62', Decimal::money($usage->used_stock));
        $this->assertSame('250.00', Decimal::money($usage->initial_stock));
        $this->assertSame('242.38', Decimal::money($usage->remaining_stock));
        $this->assertSame(
            Decimal::money($stockBefore - 7.62),
            Decimal::money($this->inventoryOpsStock($branch->id, $vinyl->id)->current_stock)
        );
        $this->assertSame([0, 1], $processingOrder->statusLogs->pluck('status')->map(static fn ($status): int => (int) $status)->all());
        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'ORDER_START')
            ->where('model_type', Order::class)
            ->where('model_id', $processingOrder->id)
            ->count());
        $this->salesAssertQuoteParity($processingOrder, $branch, $customer, [
            'product_id' => $stiker->id,
            'material_id' => $vinyl->id,
            'quantity' => 2,
            'length' => 3,
        ]);
    }

    public function test_sales_invoice_builder_failed_order_reverses_usage_and_records_waste_as_only_net_stock_effect(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');
        $product = $catalog['products']['BDG']['Cetak DTF Meter Lari 60cm'];
        $film = $catalog['materials']['DTF PET Film 60cm'];
        $tinta = $catalog['materials']['Tinta DTF CMYK+White'];
        $filmBefore = (float) $this->inventoryOpsStock($branch->id, $film->id)->current_stock;
        $tintaBefore = (float) $this->inventoryOpsStock($branch->id, $tinta->id)->current_stock;

        $invoice = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0005',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-12 09:00:00'),
            'status' => 1,
            'lines' => [[
                'product' => $product,
                'material' => $film,
                'quantity' => 1,
                'length' => 2,
                'design_mode' => 'file_ready',
                'design_status' => 2,
                'file_name' => 'dtf_kaos.pdf',
                'order_status' => 3,
                'waste_on_fail' => 0.5,
                'fail_note' => 'Cetakan gagal, warna tidak presisi',
            ]],
        ]));

        $order = $invoice->orders->sole();
        $this->assertSame(3, (int) $order->status);
        $this->salesAssertQuoteParity($order, $branch, $customer, [
            'product_id' => $product->id,
            'material_id' => $film->id,
            'quantity' => 1,
            'length' => 2,
        ]);

        $usages = StockLedger::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->where('type', 'usage')
            ->orderBy('material_id')
            ->get()
            ->keyBy('material_id');
        $this->assertCount(2, $usages);
        $this->assertSame('1.20', Decimal::money($usages[$film->id]->used_stock));
        $this->assertSame('0.03', Decimal::money($usages[$tinta->id]->used_stock));

        $reversals = StockLedger::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->where('type', 'usage_reversal')
            ->orderBy('material_id')
            ->get()
            ->keyBy('material_id');
        $this->assertCount(2, $reversals);
        $this->assertSame(Decimal::money($usages[$film->id]->used_stock), Decimal::money($reversals[$film->id]->added_stock));
        $this->assertSame(Decimal::money($usages[$tinta->id]->used_stock), Decimal::money($reversals[$tinta->id]->added_stock));

        $waste = WastedMaterial::query()->where('order_id', $order->id)->sole();
        $this->assertSame($film->id, $waste->material_id);
        $this->assertSame('0.50', Decimal::money($waste->quantity));
        $this->assertSame(
            Decimal::money(MaterialPricing::effective($film->id, $branch->id, true)['cost']),
            Decimal::money($waste->unit_cost)
        );
        $this->assertSame('Cetakan gagal, warna tidak presisi', $waste->notes);
        $wasteLedger = StockLedger::query()
            ->where('type', 'waste')
            ->where('reference_type', 'waste')
            ->where('reference_id', $waste->id)
            ->sole();
        $this->assertSame('0.50', Decimal::money($wasteLedger->wasted_stock));

        $this->assertSame(Decimal::money($filmBefore - 0.5), Decimal::money($this->inventoryOpsStock($branch->id, $film->id)->current_stock));
        $this->assertSame(Decimal::money($tintaBefore), Decimal::money($this->inventoryOpsStock($branch->id, $tinta->id)->current_stock));
        $this->assertSame([0, 1, 3], $order->statusLogs->pluck('status')->map(static fn ($status): int => (int) $status)->all());
        $this->assertSame('Cetakan gagal, warna tidak presisi', $order->statusLogs->last()->notes);
        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'ORDER_FAIL')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->count());
    }

    public function test_sales_invoice_builder_outsource_at_vendor_and_received_overwrite_cost_with_quote_original(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');

        $brosur = $catalog['products']['BDG']['Cetak Brosur A5 Art Paper 150g'];
        $artPaper = $catalog['materials']['Art Paper 150g A3+'];
        $atVendor = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0006',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-13 09:00:00'),
            'status' => 1,
            'lines' => [[
                'product' => $brosur,
                'material' => $artPaper,
                'quantity' => 100,
                'design_mode' => 'file_ready',
                'design_status' => 2,
                'file_name' => 'brosur_makloon.pdf',
                'order_status' => 1,
                'outsource' => [
                    'status' => 'at_vendor',
                    'supplier' => $catalog['suppliers']['Percetakan Offset Mitra Grafika'],
                    'cost' => '200000.00',
                    'sent_at' => Carbon::parse('2026-01-13 13:00:00'),
                    'notes' => 'Kirim ke makloon offset',
                ],
            ]],
        ]));

        $vendorOrder = $atVendor->orders->sole();
        $quote = $this->salesQuote($branch, $customer, [
            'product_id' => $brosur->id,
            'material_id' => $artPaper->id,
            'quantity' => 100,
        ]);
        $this->assertTrue((bool) $vendorOrder->is_outsourced);
        $this->assertSame('at_vendor', $vendorOrder->outsource_status);
        $this->assertSame(1, (int) $vendorOrder->status);
        $this->assertSame($catalog['suppliers']['Percetakan Offset Mitra Grafika']->id, $vendorOrder->outsource_supplier_id);
        $this->assertSame('Percetakan Offset Mitra Grafika', $vendorOrder->outsource_vendor_name);
        $this->assertSame(Decimal::money($quote['cost']), Decimal::money($vendorOrder->outsource_original_cost));
        $this->assertSame('200000.00', Decimal::money($vendorOrder->outsource_cost));
        $this->assertSame('200000.00', Decimal::money($vendorOrder->cost));
        $this->assertSame(
            Decimal::money((float) $vendorOrder->subtotal - 200000),
            Decimal::money($vendorOrder->profit)
        );
        $this->assertSame('200000.00', Decimal::money($atVendor->total_cost));
        $this->assertSame(
            Decimal::money((float) $atVendor->grand_total - 200000),
            Decimal::money($atVendor->total_profit)
        );
        $this->assertSame(0, StockLedger::query()->where('reference_id', $vendorOrder->id)->count());
        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'ORDER_OUTSOURCE')
            ->where('model_id', $vendorOrder->id)
            ->count());
        $this->salesAssertQuoteParity($vendorOrder, $branch, $customer, [
            'product_id' => $brosur->id,
            'material_id' => $artPaper->id,
            'quantity' => 100,
        ], '0.00', true);

        $map = $catalog['products']['BDG']['Map Folder Perusahaan A4 (Ivory 310g)'];
        $ivory = $catalog['materials']['Ivory 310g A3+'];
        $received = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0007',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-14 09:00:00'),
            'status' => 2,
            'payment_method' => 'Transfer',
            'lines' => [[
                'product' => $map,
                'material' => $ivory,
                'quantity' => 20,
                'design_mode' => 'file_ready',
                'design_status' => 2,
                'file_name' => 'map_folder.pdf',
                'order_status' => 2,
                'outsource' => [
                    'status' => 'received',
                    'supplier' => $catalog['suppliers']['Percetakan Offset Mitra Grafika'],
                    'cost' => '250000.00',
                    'actual_cost' => '260000.00',
                    'sent_at' => Carbon::parse('2026-01-14 10:00:00'),
                    'received_at' => Carbon::parse('2026-01-15 10:00:00'),
                ],
            ]],
        ]));

        $receivedOrder = $received->orders->sole();
        $receivedQuote = $this->salesQuote($branch, $customer, [
            'product_id' => $map->id,
            'material_id' => $ivory->id,
            'quantity' => 20,
        ]);
        $this->assertSame('received', $receivedOrder->outsource_status);
        $this->assertSame(2, (int) $receivedOrder->status);
        $this->assertSame(Decimal::money($receivedQuote['cost']), Decimal::money($receivedOrder->outsource_original_cost));
        $this->assertSame('260000.00', Decimal::money($receivedOrder->outsource_cost));
        $this->assertSame('260000.00', Decimal::money($receivedOrder->cost));
        $this->assertSame(
            Decimal::money((float) $receivedOrder->subtotal - 260000),
            Decimal::money($receivedOrder->profit)
        );
        $this->assertSame('260000.00', Decimal::money($received->total_cost));
        $this->assertSame(0, StockLedger::query()->where('reference_id', $receivedOrder->id)->count());
        $settlement = $received->payments->sole();
        $this->assertSame('settlement', $settlement->type);
        $this->assertSame(Decimal::money($received->grand_total), Decimal::money($settlement->amount));
        $this->assertNull($settlement->cash_received);
        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'ORDER_OUTSOURCE_RECEIVE')
            ->where('model_id', $receivedOrder->id)
            ->count());
        $this->salesAssertQuoteParity($receivedOrder, $branch, $customer, [
            'product_id' => $map->id,
            'material_id' => $ivory->id,
            'quantity' => 20,
        ], '0.00', true);
    }

    public function test_sales_invoice_builder_paid_pickup_with_delivery_discount_priority_and_explicit_dp_settlement(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');
        $kartu = $catalog['products']['BDG']['Kartu Nama 9x5.5cm (Box Isi 100)'];
        $artCarton = $catalog['materials']['Art Carton 260g A3+'];
        $stempel = $catalog['products']['BDG']['Stempel Flash Otomatis'];
        $variant = $stempel->variants()->where('name', 'Sedang')->sole();

        $kartuQuote = $this->salesQuote($branch, $customer, [
            'product_id' => $kartu->id,
            'material_id' => $artCarton->id,
            'quantity' => 10,
        ]);
        $stempelQuote = $this->salesQuote($branch, $customer, [
            'product_id' => $stempel->id,
            'material_id' => null,
            'quantity' => 2,
            'variant_id' => $variant->id,
        ]);
        $itemsSubtotal = (float) $kartuQuote['subtotal'] + (float) $stempelQuote['subtotal'];
        $grandTotal = round($itemsSubtotal + 50000 + 25000 - 10000, 2);
        $dpAmount = Decimal::money($grandTotal * 60 / 100);
        $settlementAmount = Decimal::money($grandTotal - (float) $dpAmount);

        $invoice = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0008',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-16 09:00:00'),
            'deadline' => '2026-01-20',
            'priority' => 3,
            'discount' => '10000.00',
            'delivery' => [
                'method' => 'delivery',
                'fee' => '25000.00',
                'courier' => 'GoSend Instant',
                'tracking_number' => 'GS-TEST-0008',
                'address' => 'Jl. Asia Afrika No. 91, Bandung',
            ],
            'status' => 2,
            'pickup_status' => 1,
            'pickup_date' => Carbon::parse('2026-01-18 15:00:00'),
            'payments' => [
                [
                    'type' => 'down_payment',
                    'amount' => $dpAmount,
                    'payment_method' => 'Cash',
                    'created_at' => Carbon::parse('2026-01-16 10:00:00'),
                ],
                [
                    'type' => 'settlement',
                    'amount' => $settlementAmount,
                    'payment_method' => 'Transfer',
                    'created_at' => Carbon::parse('2026-01-18 11:00:00'),
                ],
            ],
            'lines' => [
                [
                    'product' => $kartu,
                    'material' => $artCarton,
                    'quantity' => 10,
                    'design_mode' => 'file_ready',
                    'design_status' => 2,
                    'file_name' => 'kartu_nama.pdf',
                    'order_status' => 2,
                ],
                [
                    'product' => $stempel,
                    'variant' => $variant,
                    'quantity' => 2,
                    'design_mode' => 'file_ready',
                    'design_status' => 2,
                    'file_name' => 'stempel.pdf',
                    'order_status' => 2,
                ],
            ],
        ]));

        $this->assertSame(Decimal::money($itemsSubtotal), Decimal::money(array_sum($invoice->orders->pluck('subtotal')->all()) ?: $itemsSubtotal));
        $this->assertSame('flat', $invoice->priority_fee_type);
        $this->assertSame('50000.00', Decimal::money($invoice->priority_fee_value));
        $this->assertSame('50000.00', Decimal::money($invoice->priority_fee));
        $this->assertSame('delivery', $invoice->delivery_method);
        $this->assertSame('25000.00', Decimal::money($invoice->delivery_fee));
        $this->assertSame('GoSend Instant', $invoice->delivery_courier);
        $this->assertSame('GS-TEST-0008', $invoice->delivery_tracking_number);
        $this->assertSame('10000.00', Decimal::money($invoice->discount));
        $this->assertSame(Decimal::money($grandTotal), Decimal::money($invoice->grand_total));
        $this->assertSame(
            Decimal::money((float) $invoice->orders->sum('cost')),
            Decimal::money($invoice->total_cost)
        );
        $this->assertSame($dpAmount, Decimal::money($invoice->dp_amount));
        $this->assertSame('0.00', Decimal::money($invoice->accounts_receivable));
        $this->assertSame(2, (int) $invoice->status);
        $this->assertSame('2026-01-16', $invoice->dp_date);
        $this->assertSame('2026-01-18', $invoice->payment_date);
        $this->assertSame(1, (int) $invoice->pickup_status);
        $this->assertSame('2026-01-18', Carbon::parse($invoice->pickup_date)->toDateString());

        $payments = $invoice->payments->sortBy('created_at')->values();
        $this->assertCount(2, $payments);
        $this->assertSame('down_payment', $payments[0]->type);
        $this->assertSame($dpAmount, Decimal::money($payments[0]->amount));
        $this->assertSame($dpAmount, Decimal::money($payments[0]->cash_received));
        $this->assertSame('2026-01-16', Carbon::parse($payments[0]->created_at)->toDateString());
        $this->assertSame('settlement', $payments[1]->type);
        $this->assertSame($settlementAmount, Decimal::money($payments[1]->amount));
        $this->assertNull($payments[1]->cash_received);
        $this->assertSame('2026-01-18', Carbon::parse($payments[1]->created_at)->toDateString());

        foreach ($invoice->orders as $order) {
            $this->assertSame(2, (int) $order->status);
            $this->assertSame(1, (int) $order->pickup_status);
            $this->assertSame('2026-01-18', Carbon::parse($order->pickup_date)->toDateString());
        }
        $this->salesAssertQuoteParity($invoice->orders[0], $branch, $customer, [
            'product_id' => $kartu->id,
            'material_id' => $artCarton->id,
            'quantity' => 10,
        ]);
        $this->salesAssertQuoteParity($invoice->orders[1], $branch, $customer, [
            'product_id' => $stempel->id,
            'material_id' => null,
            'quantity' => 2,
            'variant_id' => $variant->id,
        ]);
        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'PICKUP')
            ->where('model_type', Invoice::class)
            ->where('model_id', $invoice->id)
            ->count());
        $this->assertSame(2, ActivityLog::query()
            ->where('action', 'PAYMENT')
            ->where('model_id', $invoice->id)
            ->orWhereIn('model_id', $payments->pluck('id')->all())
            ->count());
    }

    public function test_sales_invoice_builder_manual_price_line_writes_manual_price_audit(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');
        $mug = $catalog['products']['BDG']['Mug Keramik Custom Press'];
        $variant = $mug->variants()->where('name', 'Mug Putih Polos + Dus')->sole();

        $invoice = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0009',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-19 09:00:00'),
            'status' => 0,
            'lines' => [[
                'product' => $mug,
                'variant' => $variant,
                'quantity' => 4,
                'design_mode' => 'file_ready',
                'design_status' => 2,
                'file_name' => 'mug_custom.pdf',
                'order_status' => 0,
                'is_manual_price' => true,
                'manual_unit_price' => '40000.00',
                'manual_cost' => '15000.00',
            ]],
        ]));

        $order = $invoice->orders->sole();
        $this->assertTrue((bool) $order->is_manual_price);
        $this->assertSame('40000.00', Decimal::money($order->unit_price));
        $this->assertSame('160000.00', Decimal::money($order->subtotal));
        $this->assertSame('60000.00', Decimal::money($order->cost));
        $this->assertSame('100000.00', Decimal::money($order->profit));
        $this->assertSame('0.00', Decimal::money($order->discount_amount));
        $this->assertSame('0.00', Decimal::money($order->reseller_discount_percent));
        $this->assertSame('0.00', Decimal::money($order->quantity_discount_percent));
        $this->assertSame('160000.00', Decimal::money($invoice->grand_total));
        $this->assertSame('60000.00', Decimal::money($invoice->total_cost));
        $this->assertSame($branch->id, $invoice->branch_id);

        $audit = ActivityLog::query()
            ->where('action', 'MANUAL_PRICE')
            ->where('model_type', Order::class)
            ->where('model_id', $order->id)
            ->sole();
        $this->assertSame('Harga manual diterapkan pada mug_custom.pdf', $audit->description);
        $this->assertSame('2026-01-19', Carbon::parse($audit->created_at)->toDateString());
    }

    public function test_sales_invoice_builder_cancellations_cover_unpaid_customer_fault_and_shop_fault(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');
        $brosur = $catalog['products']['BDG']['Cetak Brosur A5 Art Paper 150g'];
        $artPaper = $catalog['materials']['Art Paper 150g A3+'];
        $line = [
            'product' => $brosur,
            'material' => $artPaper,
            'quantity' => 100,
            'design_mode' => 'file_ready',
            'design_status' => 2,
            'file_name' => 'brosur_batal.pdf',
            'order_status' => 0,
        ];

        $unpaid = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0010',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-20 09:00:00'),
            'status' => 3,
            'cancel' => [
                'fault' => null,
                'reason' => 'Pelanggan membatalkan pesanan',
                'cancelled_at' => Carbon::parse('2026-01-20 16:00:00'),
                'by' => $users['manager'],
            ],
            'lines' => [$line],
        ]));
        $this->assertSame(3, (int) $unpaid->status);
        $this->assertSame(4, (int) $unpaid->orders->sole()->status);
        $this->assertNull($unpaid->cancel_fault);
        $this->assertSame('0.00', Decimal::money($unpaid->forfeited_amount));
        $this->assertSame('0.00', Decimal::money($unpaid->refunded_amount));
        $this->assertSame('0.00', Decimal::money($unpaid->accounts_receivable));
        $this->assertSame(0, Payment::query()->where('invoice_id', $unpaid->id)->count());
        $this->assertSame(0, InvoiceRefund::query()->where('invoice_id', $unpaid->id)->count());
        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'CANCEL_INVOICE')
            ->where('model_id', $unpaid->id)
            ->count());

        $customerFault = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0011',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-21 09:00:00'),
            'status' => 1,
            'cancel' => [
                'fault' => 'customer_fault',
                'reason' => 'Pelanggan membatalkan sepihak',
                'cancelled_at' => Carbon::parse('2026-01-21 16:00:00'),
                'by' => $users['manager'],
            ],
            'lines' => [$line],
        ]));
        $customerDp = Decimal::money($customerFault->dp_amount);
        $this->assertGreaterThan(0.0, (float) $customerDp);
        $this->assertSame(3, (int) $customerFault->status);
        $this->assertSame('customer_fault', $customerFault->cancel_fault);
        $this->assertSame($customerDp, Decimal::money($customerFault->forfeited_amount));
        $this->assertSame('0.00', Decimal::money($customerFault->refunded_amount));
        $this->assertSame('0.00', Decimal::money($customerFault->accounts_receivable));
        $this->assertSame(1, Payment::query()->where('invoice_id', $customerFault->id)->count());
        $this->assertSame(0, InvoiceRefund::query()->where('invoice_id', $customerFault->id)->count());

        $shopFault = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0012',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-22 09:00:00'),
            'status' => 1,
            'cancel' => [
                'fault' => 'shop_fault',
                'reason' => 'Kesalahan percetakan',
                'refund_method' => 'Transfer',
                'refund_amount' => '50000.00',
                'cancelled_at' => Carbon::parse('2026-01-22 16:00:00'),
                'by' => $users['manager'],
            ],
            'lines' => [$line],
        ]));
        $shopDp = (float) $shopFault->dp_amount;
        $this->assertSame('shop_fault', $shopFault->cancel_fault);
        $this->assertSame('50000.00', Decimal::money($shopFault->refunded_amount));
        $this->assertSame(Decimal::money($shopDp - 50000), Decimal::money($shopFault->forfeited_amount));
        $refund = InvoiceRefund::query()->where('invoice_id', $shopFault->id)->sole();
        $this->assertSame('50000.00', Decimal::money($refund->amount));
        $this->assertSame('Transfer', $refund->refund_method);
        $this->assertSame('2026-01-22', Carbon::parse($refund->refunded_at)->toDateString());
        $this->assertSame($users['manager']->id, $refund->user_id);
    }

    public function test_sales_invoice_builder_cancelled_outsource_only_when_payment_cleared_before_cancellation(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');
        $brosur = $catalog['products']['BDG']['Cetak Brosur A5 Art Paper 150g'];
        $artPaper = $catalog['materials']['Art Paper 150g A3+'];
        $cancelledLine = [
            'product' => $brosur,
            'material' => $artPaper,
            'quantity' => 100,
            'design_mode' => 'file_ready',
            'design_status' => 2,
            'file_name' => 'brosur_makloon_batal.pdf',
            'order_status' => 1,
            'outsource' => [
                'status' => 'cancelled',
                'supplier' => $catalog['suppliers']['Percetakan Offset Mitra Grafika'],
                'cost' => '180000.00',
            ],
        ];

        $cleared = $builder->createInvoice($this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0013',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-23 09:00:00'),
            'status' => 0,
            'min_dp_override_percent' => '0.00',
            'min_dp_override_reason' => 'PO perusahaan tetap',
            'min_dp_override_by' => $users['manager'],
            'cancel' => [
                'fault' => null,
                'reason' => 'Pesanan makloon dibatalkan',
                'cancelled_at' => Carbon::parse('2026-01-23 17:00:00'),
                'by' => $users['manager'],
            ],
            'lines' => [$cancelledLine],
        ]));
        $clearedOrder = $cleared->orders->sole();
        $quote = $this->salesQuote($branch, $customer, [
            'product_id' => $brosur->id,
            'material_id' => $artPaper->id,
            'quantity' => 100,
        ]);
        $this->assertSame(3, (int) $cleared->status);
        $this->assertSame(4, (int) $clearedOrder->status);
        $this->assertTrue((bool) $clearedOrder->is_outsourced);
        $this->assertSame('cancelled', $clearedOrder->outsource_status);
        $this->assertSame(Decimal::money($quote['cost']), Decimal::money($clearedOrder->outsource_original_cost));
        $this->assertSame('180000.00', Decimal::money($clearedOrder->cost));
        $this->assertSame(1, ActivityLog::query()
            ->where('action', 'ORDER_OUTSOURCE')
            ->where('model_id', $clearedOrder->id)
            ->count());
        $this->assertSame(0, ActivityLog::query()
            ->where('action', 'ORDER_OUTSOURCE_CANCEL')
            ->where('model_id', $clearedOrder->id)
            ->count());

        $thrown = false;
        try {
            $builder->createInvoice($this->salesSpec($catalog, $users, [
                'invoice_number' => 'TEST-SALES-0014',
                'customer' => $customer,
                'created_at' => Carbon::parse('2026-01-24 09:00:00'),
                'status' => 0,
                'cancel' => [
                    'fault' => null,
                    'reason' => 'Pesanan makloon dibatalkan',
                    'cancelled_at' => Carbon::parse('2026-01-24 17:00:00'),
                    'by' => $users['manager'],
                ],
                'lines' => [$cancelledLine],
            ]));
        } catch (ValidationException) {
            $thrown = true;
        }
        $this->assertTrue($thrown);
        $this->assertSame(0, Invoice::query()->where('invoice_number', 'TEST-SALES-0014')->count());

        $thrown = false;
        try {
            $builder->createInvoice($this->salesSpec($catalog, $users, [
                'invoice_number' => 'TEST-SALES-0015',
                'customer' => $customer,
                'created_at' => Carbon::parse('2026-01-25 09:00:00'),
                'status' => 1,
                'payments' => [[
                    'type' => 'down_payment',
                    'amount' => '1.00',
                    'payment_method' => 'Cash',
                    'created_at' => Carbon::parse('2026-01-25 10:00:00'),
                ]],
                'lines' => [[
                    'product' => $brosur,
                    'material' => $artPaper,
                    'quantity' => 100,
                    'design_mode' => 'file_ready',
                    'design_status' => 2,
                    'file_name' => 'brosur_dp_kurang.pdf',
                    'order_status' => 0,
                ]],
            ]));
        } catch (ValidationException) {
            $thrown = true;
        }
        $this->assertTrue($thrown);
        $this->assertSame(0, Invoice::query()->where('invoice_number', 'TEST-SALES-0015')->count());
    }

    public function test_sales_invoice_builder_idempotent_replay_with_explicit_partial_follow_up_payment(): void
    {
        [$builder, $catalog, $users] = $this->salesInvoiceFixture();
        $branch = $catalog['branches']['BDG'];
        $customer = $this->salesCustomer($catalog, 'Sekolah Cendekia');
        $brosur = $catalog['products']['BDG']['Cetak Brosur A5 Art Paper 150g'];
        $artPaper = $catalog['materials']['Art Paper 150g A3+'];
        $quote = $this->salesQuote($branch, $customer, [
            'product_id' => $brosur->id,
            'material_id' => $artPaper->id,
            'quantity' => 100,
        ]);
        $grandTotal = (float) $quote['subtotal'];
        $dpAmount = Decimal::money($grandTotal * 60 / 100);
        $partialAmount = Decimal::money($grandTotal * 10 / 100);

        $spec = $this->salesSpec($catalog, $users, [
            'invoice_number' => 'TEST-SALES-0016',
            'customer' => $customer,
            'created_at' => Carbon::parse('2026-01-26 09:00:00'),
            'status' => 1,
            'payments' => [
                [
                    'type' => 'down_payment',
                    'amount' => $dpAmount,
                    'payment_method' => 'Cash',
                    'created_at' => Carbon::parse('2026-01-26 10:00:00'),
                ],
                [
                    'type' => 'partial',
                    'amount' => $partialAmount,
                    'payment_method' => 'QRIS',
                    'created_at' => Carbon::parse('2026-01-27 10:00:00'),
                ],
            ],
            'lines' => [[
                'product' => $brosur,
                'material' => $artPaper,
                'quantity' => 100,
                'design_mode' => 'file_ready',
                'design_status' => 2,
                'file_name' => 'brosur_cicilan.pdf',
                'order_status' => 1,
            ]],
        ]);

        $invoice = $builder->createInvoice($spec);
        $order = $invoice->orders->sole();
        $this->assertSame($dpAmount, Decimal::money($invoice->dp_amount));
        $this->assertSame(
            Decimal::money($grandTotal - (float) $dpAmount - (float) $partialAmount),
            Decimal::money($invoice->accounts_receivable)
        );
        $this->assertSame(1, (int) $invoice->status);
        $payments = $invoice->payments->sortBy('created_at')->values();
        $this->assertSame('down_payment', $payments[0]->type);
        $this->assertSame($dpAmount, Decimal::money($payments[0]->cash_received));
        $this->assertSame('partial', $payments[1]->type);
        $this->assertNull($payments[1]->cash_received);

        $ledgerCount = StockLedger::query()->where('reference_id', $order->id)->count();
        $logCount = $order->statusLogs()->count();
        $auditCount = ActivityLog::query()->where('model_id', $order->id)->count();
        $stockAfter = Decimal::money($this->inventoryOpsStock($branch->id, $artPaper->id)->current_stock);

        $replayed = $builder->createInvoice($spec);

        $this->assertTrue($replayed->is($invoice));
        $this->assertSame(1, Invoice::query()->where('invoice_number', 'TEST-SALES-0016')->count());
        $this->assertSame(1, Order::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame(2, Payment::query()->where('invoice_id', $invoice->id)->count());
        $this->assertSame($ledgerCount, StockLedger::query()->where('reference_id', $order->id)->count());
        $this->assertSame($logCount, $order->fresh()->statusLogs()->count());
        $this->assertSame($auditCount, ActivityLog::query()->where('model_id', $order->id)->count());
        $this->assertSame($stockAfter, Decimal::money($this->inventoryOpsStock($branch->id, $artPaper->id)->current_stock));
        $this->salesAssertQuoteParity($order, $branch, $customer, [
            'product_id' => $brosur->id,
            'material_id' => $artPaper->id,
            'quantity' => 100,
        ]);
    }

    public function test_cashier_shift_builder_closed_shift_reconciles_summary_with_cash_refund_expense_and_variance(): void
    {
        [$builder, $branch, $cashier, $closer] = $this->cashierShiftBuilderFixture();
        $customer = Customer::create(['name' => 'Toko Berkah', 'type' => 'retail', 'institution' => 'Masyarakat/Retail']);
        $designer = User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]);
        $invoice = Invoice::create([
            'invoice_number' => 'TEST-SHIFT-0001',
            'branch_id' => $branch->id,
            'created_date' => '2026-01-02',
            'customer_id' => $customer->id,
            'designer_id' => $designer->id,
            'status' => 2,
            'discount' => 0,
            'dp_amount' => 0,
            'accounts_receivable' => 0,
            'grand_total' => 225000,
            'total_cost' => 60000,
            'total_profit' => 165000,
            'deadline' => '2026-01-05',
            'pickup_status' => 0,
            'source' => 0,
        ]);

        $this->cashierShiftBuilderPayment($invoice, $cashier, '150000.00', 'Cash', '2026-01-02 10:00:00');
        $this->cashierShiftBuilderPayment($invoice, $cashier, '50000.00', 'Transfer', '2026-01-02 11:00:00');
        $this->cashierShiftBuilderPayment($invoice, $cashier, '25000.00', 'QRIS', '2026-01-02 12:00:00');

        $cashExpense = $builder->seedExpense([
            'branch' => $branch,
            'incurred_at' => '2026-01-02',
            'created_at_time' => '13:00:00',
            'category' => ExpenseCategory::VALUES[1],
            'description' => 'Beli tinta dan kertas cadangan',
            'amount' => '30000.00',
            'payment_method' => 'Cash',
            'cashier_name' => $cashier->name,
        ]);
        $builder->seedExpense([
            'branch' => $branch,
            'incurred_at' => '2026-01-02',
            'created_at_time' => '13:30:00',
            'category' => ExpenseCategory::VALUES[6],
            'description' => 'Kirim berkas ke cabang',
            'amount' => '99999.00',
            'payment_method' => 'Transfer',
            'cashier_name' => $cashier->name,
        ]);
        $voidedExpense = $builder->seedExpense([
            'branch' => $branch,
            'incurred_at' => '2026-01-02',
            'created_at_time' => '14:00:00',
            'category' => ExpenseCategory::VALUES[1],
            'description' => 'Beli tinta dibatalkan',
            'amount' => '20000.00',
            'payment_method' => 'Cash',
            'cashier_name' => $cashier->name,
            'voided_at' => Carbon::parse('2026-01-02 16:00:00'),
            'voided_by' => $closer,
            'void_reason' => 'Salah catat',
        ]);

        InvoiceRefund::create([
            'invoice_id' => $invoice->id,
            'branch_id' => $branch->id,
            'user_id' => $cashier->id,
            'amount' => '10000.00',
            'refund_method' => 'Cash',
            'refunded_at' => Carbon::parse('2026-01-02 15:00:00'),
            'reason' => 'Batalkan sebagian pekerjaan',
        ]);

        $this->assertSame('2026-01-02', Carbon::parse($cashExpense->created_at)->toDateString());
        $this->assertSame('2026-01-02', Carbon::parse($cashExpense->incurred_at)->toDateString());
        $this->assertNotNull($voidedExpense->voided_at);

        $builder->seedClosedShifts($branch, $cashier, $closer, [Carbon::parse('2026-01-02')], '100000.00', [
            '2026-01-02' => '-5000.00',
        ]);

        $shift = CashierShift::query()->where('branch_id', $branch->id)->where('status', 'closed')->sole();
        $summary = (new CashierShiftSummary)->summarize(
            $branch->id,
            '2026-01-02 08:00:00',
            Carbon::parse('2026-01-02 21:00:00'),
            '100000.00',
        );

        $this->assertSame($summary['cash_payments_total'], Decimal::money($shift->cash_payments_total));
        $this->assertSame($summary['transfer_payments_total'], Decimal::money($shift->transfer_payments_total));
        $this->assertSame($summary['qris_payments_total'], Decimal::money($shift->qris_payments_total));
        $this->assertSame($summary['cash_expenses_total'], Decimal::money($shift->cash_expenses_total));
        $this->assertSame($summary['cash_refunds_total'], Decimal::money($shift->cash_refunds_total));
        $this->assertSame($summary['expected_cash'], Decimal::money($shift->expected_cash));
        $this->assertSame('150000.00', $summary['cash_payments_total']);
        $this->assertSame('30000.00', $summary['cash_expenses_total']);
        $this->assertSame('10000.00', $summary['cash_refunds_total']);
        $this->assertGreaterThan(0.0, (float) $summary['cash_refunds_total']);
        $this->assertSame('210000.00', $summary['expected_cash']);
        $this->assertSame('-5000.00', Decimal::money($shift->variance));
        $this->assertSame(
            Decimal::subtract(Decimal::money($shift->counted_cash), Decimal::money($shift->expected_cash)),
            Decimal::money($shift->variance),
        );
        $this->assertSame('205000.00', Decimal::money($shift->counted_cash));
        $this->assertSame($closer->id, $shift->closed_by);
        $this->assertSame('2026-01-02 08:00:00', Carbon::parse($shift->opened_at)->toDateTimeString());
        $this->assertSame('2026-01-02 21:00:00', Carbon::parse($shift->closed_at)->toDateTimeString());
        $this->assertSame('2026-01-02', Carbon::parse($shift->created_at)->toDateString());

        $builder->seedClosedShifts($branch, $cashier, $closer, [Carbon::parse('2026-01-02')], '100000.00', [
            '2026-01-02' => '-5000.00',
        ]);

        $this->assertSame(1, CashierShift::query()->where('branch_id', $branch->id)->where('status', 'closed')->count());
    }

    public function test_cashier_shift_builder_open_shift_on_anchor_is_idempotent_with_zero_totals(): void
    {
        [$builder, $branch, $cashier] = $this->cashierShiftBuilderFixture();

        $shift = $builder->seedOpenShift($branch, $cashier, Carbon::parse('2026-01-03 08:00:00'), '500000.00');

        $this->assertSame('open', $shift->status);
        $this->assertSame($cashier->id, $shift->cashier_id);
        $this->assertSame('500000.00', Decimal::money($shift->opening_cash));
        $this->assertSame('0.00', Decimal::money($shift->cash_payments_total));
        $this->assertSame('0.00', Decimal::money($shift->transfer_payments_total));
        $this->assertSame('0.00', Decimal::money($shift->qris_payments_total));
        $this->assertSame('0.00', Decimal::money($shift->cash_expenses_total));
        $this->assertSame('0.00', Decimal::money($shift->cash_refunds_total));
        $this->assertSame('0.00', Decimal::money($shift->expected_cash));
        $this->assertNull($shift->counted_cash);
        $this->assertNull($shift->variance);
        $this->assertNull($shift->closed_at);
        $this->assertNull($shift->closed_by);
        $this->assertSame('2026-01-03 08:00:00', Carbon::parse($shift->opened_at)->toDateTimeString());
        $this->assertSame('2026-01-03', Carbon::parse($shift->created_at)->toDateString());

        $replayed = $builder->seedOpenShift($branch, $cashier, Carbon::parse('2026-01-03 08:00:00'), '500000.00');

        $this->assertTrue($replayed->is($shift));
        $this->assertSame(1, CashierShift::query()->where('branch_id', $branch->id)->where('status', 'open')->count());
    }

    public function test_backup_history_builder_seeds_singleton_and_three_metadata_rows_idempotently(): void
    {
        $actor = User::factory()->create(['role' => 'owner']);
        $builder = new BackupHistoryBuilder;

        $builder->seed($actor, Carbon::parse('2026-01-10 08:00:00'));

        $this->assertTrue(BackupSetting::query()->whereKey(BackupSetting::SINGLETON_ID)->exists());
        $this->assertSame(1, BackupSetting::query()->count());
        $this->assertSame(3, Backup::query()->count());

        $backups = Backup::query()->orderBy('started_at')->get();
        $this->assertSame(['success', 'success', 'failed'], $backups->pluck('status')->all());
        $this->assertSame(['manual', 'scheduled', 'scheduled'], $backups->pluck('trigger')->all());
        foreach ($backups as $backup) {
            $this->assertSame('local', $backup->destination);
            $this->assertNotEmpty($backup->filename);
            $this->assertNull($backup->local_path);
            $this->assertNull($backup->remote_path);
            $this->assertNotNull($backup->started_at);
            $this->assertNotNull($backup->finished_at);
            $this->assertTrue(Carbon::parse($backup->finished_at)->gte(Carbon::parse($backup->started_at)));
            $this->assertTrue(Carbon::parse($backup->started_at)->lt(Carbon::parse('2026-01-10 08:00:00')));
        }
        $this->assertNull($backups[0]->error);
        $this->assertSame($actor->id, $backups[0]->user_id);
        $this->assertNotNull($backups[2]->error);

        $builder->seed($actor, Carbon::parse('2026-01-10 08:00:00'));

        $this->assertSame(1, BackupSetting::query()->count());
        $this->assertSame(3, Backup::query()->count());
    }

    /**
     * @return array{CashierShiftBuilder, Branch, User, User}
     */
    private function cashierShiftBuilderFixture(): array
    {
        $branch = Branch::create(['name' => 'Branch TEST', 'code' => 'TEST']);
        $cashier = User::factory()->create(['role' => 'cashier', 'branch_id' => $branch->id]);
        $closer = User::factory()->create(['role' => 'manager', 'branch_id' => $branch->id]);
        $builder = new CashierShiftBuilder(new AuditRecorder, app(AuditLogger::class));

        return [$builder, $branch, $cashier, $closer];
    }

    private function cashierShiftBuilderPayment(Invoice $invoice, User $cashier, string $amount, string $method, string $createdAt): Payment
    {
        $payment = Payment::create([
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'user_id' => $cashier->id,
            'amount' => $amount,
            'cash_received' => $method === 'Cash' ? $amount : null,
            'payment_method' => $method,
            'type' => 'settlement',
            'cashier_name' => $cashier->name,
        ]);

        DB::table('payments')->where('id', $payment->id)->update([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return $payment->refresh();
    }

    /**
     * @param  list<string>  $branchCodes
     * @return array{InventoryOpsBuilder, array{branches: array<string, Branch>, materials: array<string, Material>, suppliers: array<string, Supplier>}, array<string, User>, LedgerRecorder}
     */
    private function inventoryOpsFixture(array $branchCodes): array
    {
        $ledger = new LedgerRecorder;
        $catalog = (new CatalogBuilder(new AuditRecorder, app(AuditLogger::class)))->seedCatalog(
            $branchCodes,
            Carbon::parse('2026-01-01 08:00:00'),
            $ledger,
        );

        $actors = [];
        foreach ($catalog['branches'] as $code => $branch) {
            $actors[$code] = User::factory()->create(['role' => 'manager', 'branch_id' => $branch->id]);
        }

        return [new InventoryOpsBuilder($ledger, new AuditRecorder, app(AuditLogger::class)), $catalog, $actors, $ledger];
    }

    private function inventoryOpsStock(string $branchId, string $materialId): MaterialBranchStock
    {
        return MaterialBranchStock::query()
            ->where('branch_id', $branchId)
            ->where('material_id', $materialId)
            ->sole();
    }

    /**
     * @return array{SalesInvoiceBuilder, array{branches: array<string, Branch>, categories: array<string, ProductCategory>, materials: array<string, Material>, products: array<string, array<string, Product>>, attributes: array<string, array<string, Attribute>>, suppliers: array<string, Supplier>, customers: list<Customer>}, array<string, User>, LedgerRecorder}
     */
    private function salesInvoiceFixture(): array
    {
        $ledger = new LedgerRecorder;
        $catalog = (new CatalogBuilder(new AuditRecorder, app(AuditLogger::class)))->seedCatalog(
            ['BDG'],
            Carbon::parse('2026-01-01 08:00:00'),
            $ledger,
        );
        $branch = $catalog['branches']['BDG'];
        $users = [
            'manager' => User::factory()->create(['role' => 'manager', 'branch_id' => $branch->id]),
            'designer' => User::factory()->create(['role' => 'designer', 'branch_id' => $branch->id]),
            'cashier' => User::factory()->create(['role' => 'cashier', 'branch_id' => $branch->id]),
            'operator' => User::factory()->create(['role' => 'production', 'branch_id' => $branch->id]),
        ];
        $builder = new SalesInvoiceBuilder($ledger, new InventoryOpsBuilder($ledger, new AuditRecorder, app(AuditLogger::class)));

        return [$builder, $catalog, $users, $ledger];
    }

    /**
     * @param  array{branches: array<string, Branch>, customers: list<Customer>}  $catalog
     */
    private function salesCustomer(array $catalog, string $name): Customer
    {
        foreach ($catalog['customers'] as $customer) {
            if ($customer->name === $name) {
                return $customer;
            }
        }

        throw new RuntimeException("Customer {$name} not found.");
    }

    /**
     * @param  array{branches: array<string, Branch>}  $catalog
     * @param  array<string, User>  $users
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function salesSpec(array $catalog, array $users, array $overrides): array
    {
        return array_merge([
            'branch' => $catalog['branches']['BDG'],
            'customer' => $catalog['customers'][0],
            'designer' => $users['designer'],
            'cashier' => $users['cashier'],
            'operator' => $users['operator'],
            'created_at' => Carbon::parse('2026-01-10 09:00:00'),
            'deadline' => '2026-01-14',
            'priority' => 1,
            'discount' => '0.00',
            'delivery' => ['method' => 'pickup'],
            'status' => 0,
            'pickup_status' => 0,
            'lines' => [],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function salesQuote(Branch $branch, Customer $customer, array $params): array
    {
        return app(QuotePricingService::class)->calculate(array_merge([
            'branch_id' => $branch->id,
            'customer_type' => $customer->type,
            'width' => 0,
            'length' => 0,
            'selected_attributes' => [],
            'attribute_quantities' => [],
            'variant_id' => null,
            'sides' => null,
            'page_count' => null,
        ], $params));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function salesAssertQuoteParity(Order $order, Branch $branch, Customer $customer, array $params, string $designFee = '0.00', bool $outsourced = false): void
    {
        $quote = $this->salesQuote($branch, $customer, $params);
        $this->assertSame(Decimal::money($quote['unit_price']), Decimal::money($order->unit_price));
        $this->assertSame(
            Decimal::money((float) $quote['subtotal']),
            Decimal::money((float) $order->subtotal - (float) $designFee)
        );
        $this->assertSame(
            Decimal::money($quote['cost']),
            Decimal::money($outsourced ? $order->outsource_original_cost : $order->cost)
        );
        $this->assertSame(
            Decimal::money((float) $order->subtotal - (float) $order->cost),
            Decimal::money($order->profit)
        );
        $this->assertSame(Decimal::money($quote['discount_amount']), Decimal::money($order->discount_amount));
        $this->assertSame(Decimal::money($quote['reseller_discount_percent']), Decimal::money($order->reseller_discount_percent));
        $this->assertSame(Decimal::money($quote['quantity_discount_percent']), Decimal::money($order->quantity_discount_percent));
    }

    /**
     * @return array{Branch, Material}
     */
    private function ledgerRecorderFixture(string $branchCode): array
    {
        $branch = Branch::create(['name' => 'Branch '.$branchCode, 'code' => $branchCode]);
        $category = ProductCategory::create([
            'name' => 'Kategori '.$branchCode,
            'calculation_archetype' => 'surface_area',
            'allowed_attribute_types' => ['finishing'],
        ]);
        $material = Material::create([
            'name' => 'Material '.$branchCode,
            'product_category_id' => $category->id,
            'type' => 'roll',
            'cost' => 1000,
            'price' => 2000,
        ]);

        return [$branch, $material];
    }

    private function hugeDpSettlementInvoice(): Invoice
    {
        // Daily follow-up settlement invoices only exist when the seeded
        // follow-up index falls inside a day's invoice count (weekday
        // counts are >= 10), so scan cheap simulation seeds for one.
        $seed = null;
        foreach ([HugeDatasetSeeder::DEFAULT_SEED, ...range(1, 60)] as $candidate) {
            $simulation = new SeedSimulation(2, HugeDatasetSeeder::ANCHOR_DATE, (int) $candidate);
            foreach (array_keys(PrintShopCatalog::branches()) as $code) {
                for ($inv = 1; $inv <= 10; $inv++) {
                    if ($simulation->hasFollowUpSettlement((string) $code, $inv)) {
                        $seed = (int) $candidate;
                        break 3;
                    }
                }
            }
        }
        $this->assertNotNull($seed, 'No follow-up settlement seed found');

        (new HugeDatasetSeeder(days: 2, anchorDate: HugeDatasetSeeder::ANCHOR_DATE, seed: $seed))->run();

        return Invoice::query()
            ->where('status', 2)
            ->whereHas('payments', static fn (Builder $query): Builder => $query->where('type', 'down_payment'))
            ->whereHas('payments', static fn (Builder $query): Builder => $query->where('type', 'settlement'))
            ->firstOrFail();
    }

    private function assertSeededQuoteParityAndReconciliation(string $context): void
    {
        $quoteService = new QuotePricingService;
        $orders = Order::query()->with(['invoice', 'product'])->get();
        $this->assertNotEmpty($orders, $context);

        $checked = 0;
        foreach ($orders as $order) {
            $invoice = $order->invoice;
            $product = $order->product;
            $label = "{$context} {$invoice->invoice_number} order {$order->id}";

            $this->assertNotNull($product, "{$label}: product must not be trashed");
            $this->assertSame($invoice->branch_id, $product->branch_id, $label);
            $this->assertSame(
                Decimal::money((float) $order->subtotal - (float) $order->cost),
                Decimal::money($order->profit),
                $label,
            );

            if ((bool) $order->is_outsourced && (int) $invoice->status === 3) {
                $this->assertSame('cancelled', $order->outsource_status, "{$label}: outsourced order on cancelled invoice must be cancelled-outsource");
            }

            if ($order->outsource_status === 'cancelled') {
                $this->assertSame(3, (int) $invoice->status, $label);
                $this->assertSame(4, (int) $order->status, $label);
                $override = $invoice->min_dp_override_percent;
                $cleared = ($override !== null && Decimal::money($override) === '0.00')
                    || (float) $invoice->dp_amount > 0.0
                    || (float) $invoice->payments()->sum('amount') > 0.0;
                $this->assertTrue($cleared, "{$label}: cancelled outsource requires payment cleared for production before cancellation");
            }

            if ((bool) $order->is_manual_price) {
                continue;
            }
            $checked++;

            $quote = $quoteService->calculate([
                'product_id' => $order->product_id,
                'material_id' => $order->material_id,
                'branch_id' => $invoice->branch_id,
                'customer_type' => $order->customer_type,
                'quantity' => (float) $order->quantity,
                'width' => (float) ($order->width ?? 0),
                'length' => (float) ($order->length ?? 0),
                'selected_attributes' => (array) ($order->selected_attributes ?? []),
                'attribute_quantities' => (array) ($order->attribute_quantities ?? []),
                'variant_id' => $order->variant_id,
                'sides' => $order->sides,
                'page_count' => $order->page_count,
            ]);

            $this->assertSame(Decimal::money($quote['unit_price']), Decimal::money($order->unit_price), $label);
            $this->assertSame(
                Decimal::money($quote['subtotal']),
                Decimal::money((float) $order->subtotal - (float) $order->design_fee),
                $label,
            );
            if ((bool) $order->is_outsourced) {
                $this->assertSame(Decimal::money($quote['cost']), Decimal::money($order->outsource_original_cost), $label);
                $this->assertSame(Decimal::money($order->outsource_cost), Decimal::money($order->cost), $label);
            } else {
                $this->assertSame(Decimal::money($quote['cost']), Decimal::money($order->cost), $label);
            }
        }
        $this->assertGreaterThan(0, $checked, $context);

        foreach (Invoice::query()->with('orders')->get() as $invoice) {
            $label = "{$context} {$invoice->invoice_number}";
            $expectedGrand = (float) $invoice->orders->sum('subtotal')
                + (float) $invoice->priority_fee + (float) $invoice->delivery_fee - (float) $invoice->discount;
            $this->assertEqualsWithDelta($expectedGrand, (float) $invoice->grand_total, 0.01, $label);
            $this->assertEqualsWithDelta((float) $invoice->orders->sum('cost'), (float) $invoice->total_cost, 0.01, $label);
            $this->assertEqualsWithDelta(
                (float) $invoice->grand_total - (float) $invoice->total_cost,
                (float) $invoice->total_profit,
                0.01,
                $label,
            );

            $payments = $invoice->payments()->get();
            $this->assertEqualsWithDelta(
                (float) $payments->where('type', 'down_payment')->sum('amount'),
                (float) $invoice->dp_amount,
                0.01,
                $label,
            );
            if ((int) $invoice->status === 3) {
                $this->assertSame('0.00', Decimal::money($invoice->accounts_receivable), $label);
            } else {
                $this->assertEqualsWithDelta(
                    (float) $invoice->grand_total - (float) $payments->sum('amount'),
                    (float) $invoice->accounts_receivable,
                    0.01,
                    $label,
                );
            }
        }

        foreach (Payment::query()->get() as $payment) {
            if ($payment->payment_method === 'Cash') {
                $this->assertSame(Decimal::money($payment->amount), Decimal::money($payment->cash_received), $context);
            } else {
                $this->assertNull($payment->cash_received, $context);
            }
        }
    }

    private function assertAllClosedShiftsRecompute(string $context): void
    {
        $closedShifts = CashierShift::query()->where('status', 'closed')->get();
        $this->assertNotEmpty($closedShifts, $context);

        $withCashRefund = 0;
        foreach ($closedShifts as $shift) {
            $this->assertNotNull($shift->closed_at, $context);
            $totals = (new CashierShiftSummary)->summarize(
                (string) $shift->branch_id,
                Carbon::parse($shift->opened_at)->format('Y-m-d H:i:s'),
                Carbon::parse($shift->closed_at),
                (string) $shift->opening_cash,
            );
            foreach (['cash_payments_total', 'transfer_payments_total', 'qris_payments_total', 'cash_expenses_total', 'cash_refunds_total', 'expected_cash'] as $field) {
                $this->assertSame(Decimal::money($totals[$field]), Decimal::money($shift->{$field}), "{$context} {$field}");
            }
            if ((float) $shift->cash_refunds_total > 0.0) {
                $withCashRefund++;
            }
        }
        $this->assertGreaterThanOrEqual(1, $withCashRefund, "{$context}: at least one closed shift must exercise a Cash refund");
    }

    private function assertSeededCashflowBuckets(string $branchId, string $start, string $end, string $context): void
    {
        $cashflow = (new CashflowQuery)->get($branchId, $start, $end);
        $this->assertGreaterThan(0.0, $cashflow['payments_total'], $context);
        $this->assertGreaterThan(0.0, $cashflow['refunds_total'], $context);
        $this->assertGreaterThan(0.0, $cashflow['expenses_total'], $context);
        $this->assertGreaterThan(0.0, $cashflow['direct_purchases_total'], $context);
        $this->assertGreaterThan(0.0, $cashflow['supplier_payments_total'], $context);

        // Double-count-free: direct purchases never carry PurchasePayment
        // rows, and the supplier bucket is exactly the Tempo payments.
        $directIds = Purchase::query()->whereIn('payment_method', ['Cash', 'Transfer', 'QRIS'])->pluck('id')->all();
        $this->assertSame(0, PurchasePayment::query()->whereIn('purchase_id', $directIds)->count(), $context);

        $supplierTotal = (float) PurchasePayment::query()
            ->where('branch_id', $branchId)
            ->whereDate('paid_at', '>=', $start)
            ->whereDate('paid_at', '<=', $end)
            ->whereHas('purchase', static fn (Builder $query): Builder => $query->whereNull('voided_at'))
            ->sum('amount');
        $this->assertEqualsWithDelta($supplierTotal, $cashflow['supplier_payments_total'], 0.01, $context);
    }

    private function assertSeededReportsNonZero(string $branchId, string $start, string $end, string $context, ?Carbon $agingAsOf): void
    {
        $netProfit = (new NetProfitQuery)->get($branchId, $start, $end);
        $this->assertGreaterThan(0.0, $netProfit['revenue'], $context);
        $this->assertGreaterThan(0.0, $netProfit['total_hpp'], $context);
        $this->assertGreaterThan(0.0, $netProfit['expenses_total'], $context);
        $this->assertNotSame(0.0, $netProfit['net_profit'], $context);
        $this->assertGreaterThan(0.0, $netProfit['outsource_cost_total'], $context);
        $this->assertGreaterThan(0.0, $netProfit['inhouse_cost_total'], $context);
        $this->assertGreaterThan(0.0, $netProfit['wasted_cost_total'], $context);

        $grossRevenue = (new GrossRevenueQuery)->get($branchId, $start, $end);
        $this->assertGreaterThan(0.0, $grossRevenue['grand_total'], $context);
        $this->assertNotEmpty($grossRevenue['payments'], $context);
        $this->assertNotEmpty($grossRevenue['refunds'], $context);

        $baseCost = (new BaseCostQuery)->get($branchId, $start, $end);
        $this->assertGreaterThan(0.0, $baseCost['total_hpp'], $context);
        $this->assertGreaterThan(0.0, $baseCost['invoice_cost_total'], $context);
        $this->assertGreaterThan(0.0, $baseCost['outsource_cost_total'], $context);
        $this->assertGreaterThan(0.0, $baseCost['wasted_cost_total'], $context);

        $this->assertSeededCashflowBuckets($branchId, $start, $end, $context);

        $aging = (new ReceivablesAgingQuery)->get($branchId);
        $this->assertSame(['0_7', '8_30', '31_60', 'over_60'], array_keys($aging['summary']['buckets']), $context);
        foreach (['0_7', '8_30', '31_60', 'over_60'] as $bucket) {
            $this->assertGreaterThanOrEqual(1, $aging['summary']['buckets'][$bucket]['count'], "{$context} {$bucket}");
            $this->assertGreaterThan(0.0, $aging['summary']['buckets'][$bucket]['total'], "{$context} {$bucket}");
        }
        $this->assertGreaterThan(0.0, $aging['summary']['total_receivable'], $context);
        if ($agingAsOf !== null) {
            $this->assertSame($agingAsOf->toDateString(), $aging['as_of'], $context);
        }

        $owner = User::query()->where('role', 'owner')->firstOrFail();
        $valuation = (new InventoryValuationQuery)->get($owner, ['branch_id' => $branchId]);
        $this->assertGreaterThan(0, $valuation['summary']['total_stock_rows'], $context);
        $this->assertNotSame('0.00', $valuation['summary']['total_value'], $context);
        $this->assertSame(0, $valuation['summary']['negative_stock_count'], $context);

        $waste = (new WasteReportQuery)->get($branchId, $start, $end);
        $this->assertGreaterThan(0, $waste['summary']['total_records'], $context);
        $this->assertGreaterThan(0.0, $waste['summary']['total_waste_cost'], $context);
        $this->assertNotEmpty($waste['by_material'], $context);

        $leaders = (new LeaderboardQuery)->forScope($branchId, $start, $end)['leaders'];
        $this->assertNotEmpty($leaders, $context);
        $maxRevenue = max(array_map(static fn (array $leader): float => (float) $leader['revenue'], $leaders));
        $this->assertGreaterThan(0.0, $maxRevenue, $context);
    }

    private function assertLedgerChains(): void
    {
        $groups = StockLedger::query()->orderBy('logged_at')->get()
            ->groupBy(static fn (StockLedger $row): string => $row->branch_id.'|'.$row->material_id);

        foreach ($groups as $key => $rows) {
            $list = $rows->values()->all();

            foreach ($list as $row) {
                $expected = Decimal::money((float) $row->initial_stock + (float) $row->added_stock - (float) $row->used_stock - (float) $row->wasted_stock);
                $this->assertSame($expected, Decimal::money($row->remaining_stock), $key);
                $this->assertGreaterThanOrEqual(0.0, (float) $row->remaining_stock);
            }

            $chain = $this->ledgerChainSearch($list, [], '0.00', null);
            $this->assertNotNull($chain, "Ledger chain broken for {$key}");

            $dates = array_map(static fn (StockLedger $row): string => Carbon::parse($row->logged_at)->toDateString(), $chain);
            $sortedDates = $dates;
            sort($sortedDates);
            $this->assertSame($sortedDates, $dates, "logged_at not non-decreasing for {$key}");

            $stock = MaterialBranchStock::query()
                ->where('branch_id', $list[0]->branch_id)
                ->where('material_id', $list[0]->material_id)
                ->sole();
            $last = $chain[array_key_last($chain)];
            $this->assertSame(Decimal::money($last->remaining_stock), Decimal::money($stock->current_stock), $key);
        }

        foreach (MaterialBranchStock::query()->get() as $stock) {
            $this->assertGreaterThanOrEqual(0.0, (float) $stock->current_stock, $stock->branch_id.'|'.$stock->material_id);
            $this->assertArrayHasKey($stock->branch_id.'|'.$stock->material_id, $groups->all(), 'stock pair without ledger history');
        }
    }

    /**
     * @param  list<StockLedger>  $rows
     * @param  list<int>  $used
     * @return list<StockLedger>|null
     */
    private function ledgerChainSearch(array $rows, array $used, string $current, ?string $lastDate): ?array
    {
        if (count($used) === count($rows)) {
            return [];
        }

        $candidates = [];
        foreach ($rows as $index => $row) {
            if (in_array($index, $used, true)) {
                continue;
            }
            if (Decimal::money($row->initial_stock) !== $current) {
                continue;
            }
            $date = Carbon::parse($row->logged_at)->toDateString();
            if ($lastDate !== null && $date < $lastDate) {
                continue;
            }
            $candidates[] = [$index, $row, $date];
        }

        usort($candidates, static fn (array $a, array $b): int => [$a[2], $a[1]->created_at, $a[1]->id] <=> [$b[2], $b[1]->created_at, $b[1]->id]);

        foreach ($candidates as [$index, $row, $date]) {
            $rest = $this->ledgerChainSearch($rows, [...$used, $index], Decimal::money($row->remaining_stock), $date);
            if ($rest !== null) {
                return [$row, ...$rest];
            }
        }

        return null;
    }

    private function qaSnapshot(): array
    {
        $rows = static fn (iterable $rows): array => array_map(
            static fn (object $row): array => (array) $row,
            is_array($rows) ? $rows : $rows->all()
        );

        return [
            'branches' => $rows(DB::table('branches')->orderBy('id')->get(['code', 'name', 'is_active', 'reseller_discount_percent', 'min_dp_percent'])),
            'users' => $rows(DB::table('users')->orderBy('id')->get(['username', 'email', 'role', 'branch_id', 'is_active', 'must_change_password'])),
            'products' => $rows(DB::table('products')->orderBy('id')->get(['branch_id', 'name', 'sku', 'price', 'cost', 'requires_design', 'is_active', 'deleted_at'])),
            'materials' => $rows(DB::table('materials')->orderBy('id')->get(['name', 'unit', 'price', 'cost', 'is_active', 'deleted_at'])),
            'invoices' => $rows(DB::table('invoices')->orderBy('id')->get(['invoice_number', 'status', 'discount', 'grand_total', 'pickup_status', 'cancelled_at', 'follow_up', 'follow_up_note', 'min_dp_override_percent', 'cancel_fault', 'forfeited_amount', 'refunded_amount', 'delivery_method', 'delivery_fee', 'delivery_tracking_number', 'priority', 'priority_fee'])),
            'orders' => $rows(DB::table('orders')
                ->join('invoices', 'invoices.id', '=', 'orders.invoice_id')
                ->orderBy('orders.id')
                ->get(['invoices.invoice_number', 'orders.file_name', 'orders.status', 'orders.design_mode', 'orders.design_fee', 'orders.design_status', 'orders.is_manual_price', 'orders.is_outsourced', 'orders.outsource_status', 'orders.subtotal', 'orders.cost'])),
            'payments' => $rows(DB::table('payments')->orderBy('id')->get(['type', 'amount', 'payment_method', 'cash_received', 'created_at'])),
            'invoice_refunds' => $rows(DB::table('invoice_refunds')->orderBy('id')->get(['amount', 'refund_method', 'refunded_at'])),
            'material_branch_stock' => $rows(DB::table('material_branch_stock')->orderBy('id')->get(['material_id', 'branch_id', 'current_stock', 'min_stock', 'cost', 'price'])),
            'stock_ledgers' => $rows(DB::table('stock_ledgers')->orderBy('id')->get(['branch_id', 'material_id', 'type', 'reason', 'reference_type', 'reference_id', 'logged_at', 'used_stock', 'added_stock', 'wasted_stock', 'initial_stock', 'remaining_stock'])),
            'expenses' => $rows(DB::table('expenses')->orderBy('id')->get(['branch_id', 'description', 'category', 'payment_method', 'amount', 'incurred_at', 'created_at', 'voided_at'])),
            'wastes' => $rows(DB::table('wasted_materials')->orderBy('id')->get(['branch_id', 'material_id', 'order_id', 'quantity', 'unit_cost', 'logged_at'])),
            'purchases' => $rows(DB::table('purchases')->orderBy('id')->get(['branch_id', 'idempotency_key', 'payment_method', 'payment_status', 'paid_amount', 'total_amount', 'due_date', 'voided_at'])),
            'purchase_payments' => $rows(DB::table('purchase_payments')->orderBy('id')->get(['purchase_id', 'amount', 'payment_method', 'paid_at'])),
            'purchase_returns' => $rows(DB::table('purchase_returns')->orderBy('id')->get(['purchase_id', 'returned_at', 'total_amount', 'reason'])),
            'stock_transfers' => $rows(DB::table('stock_transfers')->orderBy('id')->get(['transfer_number', 'status', 'sent_at', 'received_at', 'cancelled_at'])),
            'stock_opnames' => $rows(DB::table('stock_opnames')->orderBy('id')->get(['opname_number', 'status', 'total_variance_value'])),
            'cashier_shifts' => $rows(DB::table('cashier_shifts')->orderBy('id')->get(['branch_id', 'status', 'opened_at', 'closed_at', 'opening_cash', 'variance', 'notes', 'cash_refunds_total', 'expected_cash', 'counted_cash'])),
            'backups' => $rows(DB::table('backups')->orderBy('id')->get(['filename', 'status', 'local_path', 'started_at'])),
            'order_status_logs' => $rows(DB::table('order_status_logs')->orderBy('id')->get(['order_id', 'status', 'user_id', 'created_at'])),
            'activity_logs' => $rows(DB::table('activity_logs')->orderBy('id')->get(['action', 'description', 'model_type', 'model_id', 'branch_id', 'created_at'])),
        ];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function withEnvValues(array $values, callable $callback): void
    {
        $originals = [];

        foreach ($values as $key => $value) {
            $originals[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }

        try {
            $callback();
        } finally {
            foreach ($originals as $key => [$server, $env, $process]) {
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
            }
        }
    }

    private function inProduction(callable $callback): void
    {
        $previous = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $callback();
        } finally {
            $this->app['env'] = $previous;
        }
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
