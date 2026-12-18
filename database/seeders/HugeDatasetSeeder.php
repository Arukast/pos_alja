<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Material;
use App\Models\MaterialBranchStock;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\QuotePricingService;
use App\Support\Decimal;
use App\Support\MaterialPricing;
use App\Support\PriorityPricing;
use Database\Seeders\Builders\AuditRecorder;
use Database\Seeders\Builders\BackupHistoryBuilder;
use Database\Seeders\Builders\CashierShiftBuilder;
use Database\Seeders\Builders\CatalogBuilder;
use Database\Seeders\Builders\InventoryOpsBuilder;
use Database\Seeders\Builders\LedgerRecorder;
use Database\Seeders\Builders\SalesInvoiceBuilder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

/**
 * 30-day realistic percetakan demo dataset (design §5.5) built on the shared
 * builders over one LedgerRecorder per run.
 *
 * Ledger chronology is insertion-ordered by construction: initial stock,
 * then the day-0 WAC purchase + received transfer, then per-day/branch
 * batches (purchases -> expenses -> invoices -> finalized opname) in
 * calendar order, then anchor-day showcases dated on the anchor day.
 * Aged receivables are priced after WAC setup and write zero ledger rows
 * (order_status 0). Routine purchases use the branch's current effective
 * cost so branch WAC stays steady and quote parity holds post-seed.
 */
class HugeDatasetSeeder extends Seeder
{
    public const ANCHOR_DATE = '2026-01-01';

    public const DEFAULT_SEED = 20260101;

    private const BRANCH_CODES = ['JKT', 'BDG', 'SUB'];

    private const LOW_STOCK_MATERIAL = 'Kertas Concorde 220g A3';

    private const CLOSED_SHIFT_VARIANCE_NOTE = 'Selisih kas Rp5.000 ditemukan saat tutup shift';

    private const CLOSED_SHIFT_OVERAGE_NOTE = 'Kelebihan kas Rp5.000 ditemukan saat tutup shift';

    /** @var list<string> */
    private const FILE_NAMES = [
        'spanduk_grand_opening_toko.cdr',
        'brosur_ppdb_sman12_final.pdf',
        'stiker_kemasan_kopi_v2.ai',
        'katalog_produk_2026_cmyk.pdf',
        'banner_promo_ultah_toko.pdf',
        'poster_event_kampus_a3.pdf',
        'kartu_nama_firma_hukum.cdr',
        'nota_ncr_2ply_toko.pdf',
        'company_profile_perusahaan.pdf',
        'buku_modul_pelatihan.pdf',
        'kalender_meja_2026.pdf',
        'xbanner_promo_produk.pdf',
        'rollup_pameran_umkm.pdf',
        'kaos_gathering_komunitas.pdf',
        'stempel_flash_perusahaan.pdf',
        'mug_souvenir_pernikahan.pdf',
        'idcard_seminar_nasional.pdf',
        'map_folder_kantor_camat.pdf',
        'dtf_kaos_event_olahraga.pdf',
        'stiker_vinyl_motor_kotak.pdf',
        'backdrop_acara_kelurahan.pdf',
        'dokumen_laporan_tahunan.pdf',
        'flyer_diskon_akhir_tahun.pdf',
        'neonbox_toko_kelontong.pdf',
        'desain_logo_kopi_senja.ai',
        'baliho_perumahan_grand_promo.pdf',
        'undangan_nikah_hardcover.pdf',
        'label_kemasan_sambal_botol.pdf',
    ];

    private SeedSimulation $simulation;

    private InventoryOpsBuilder $inventory;

    private SalesInvoiceBuilder $sales;

    private CashierShiftBuilder $shifts;

    private Carbon $anchor;

    private Carbon $startDate;

    /** @var array<string, Branch> */
    private array $branches = [];

    /** @var array<string, User> keyed by username */
    private array $users = [];

    /** @var array<string, array<string, list<User>>> branch code -> role -> users */
    private array $staff = [];

    /** @var array<string, Material> */
    private array $materials = [];

    /** @var array<string, array<string, Product>> branch code -> product name -> product */
    private array $products = [];

    /** @var array<string, array<string, Attribute>> branch code -> attribute name -> attribute */
    private array $attributes = [];

    /** @var array<string, Supplier> */
    private array $suppliers = [];

    /** @var list<Customer> */
    private array $customers = [];

    /** @var array<string, array<string, mixed>> product definitions by name */
    private array $productDefinitions = [];

    /** @var array<string, array<string, mixed>> material definitions by name */
    private array $materialDefinitions = [];

    /** @var array<string, int> */
    private array $sequenceByCode = [];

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
        if (app()->environment('production')) {
            if (isset($this->command)) {
                $this->command->warn('Seeding is disabled in production.');
            }

            return;
        }

        // Prevent event dispatching during massive seed for performance.
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();

        try {
            $this->simulation = new SeedSimulation($this->days, $this->anchorDate, $this->seed);
            $this->anchor = Carbon::parse($this->anchorDate)->startOfDay();
            $this->startDate = $this->simulation->startDate()->startOfDay();
            $earliest = $this->anchor->copy()->subDays(70);
            $initialStockAt = ($this->startDate->lessThan($earliest) ? $this->startDate->copy() : $earliest)->subDay();

            $ledger = new LedgerRecorder;
            $auditRecorder = new AuditRecorder;
            $auditLogger = new AuditLogger;
            $password = Hash::make('password');

            $catalogBuilder = new CatalogBuilder($auditRecorder, $auditLogger);
            $this->branches = $catalogBuilder->seedBranches(self::BRANCH_CODES);
            $this->users = $this->seedUsers($password);
            $this->staff = $this->staffByBranchCode();

            $catalog = $catalogBuilder->seedCatalog(self::BRANCH_CODES, $initialStockAt, $ledger, $this->simulation);
            $this->branches = $catalog['branches'];
            $this->materials = $catalog['materials'];
            $this->products = $catalog['products'];
            $this->attributes = $catalog['attributes'];
            $this->suppliers = $catalog['suppliers'];
            $this->customers = $catalog['customers'];
            $this->productDefinitions = [];
            foreach (PrintShopCatalog::products() as $definition) {
                $this->productDefinitions[(string) $definition['name']] = $definition;
            }
            $this->materialDefinitions = [];
            foreach (PrintShopCatalog::materials() as $definition) {
                $this->materialDefinitions[(string) $definition['name']] = $definition;
            }

            $this->inventory = new InventoryOpsBuilder($ledger, $auditRecorder, $auditLogger);
            $this->sales = new SalesInvoiceBuilder($ledger, $this->inventory, $auditRecorder, $auditLogger);
            $this->shifts = new CashierShiftBuilder($auditRecorder, $auditLogger);
            $this->sequenceByCode = array_fill_keys(self::BRANCH_CODES, 0);

            $this->seedWacSetup();
            $this->seedAgedReceivables();

            for ($day = 0; $day < $this->days; $day++) {
                foreach (self::BRANCH_CODES as $branchIndex => $code) {
                    DB::transaction(function () use ($day, $code, $branchIndex): void {
                        $this->seedBranchDay($day, $code, $branchIndex);
                    });
                }
            }

            foreach (self::BRANCH_CODES as $branchIndex => $code) {
                DB::transaction(function () use ($code, $branchIndex): void {
                    $this->seedAnchorShowcases($code, $branchIndex);
                });
            }

            $this->seedShifts();

            // Outside any transaction: BackupSetting::current() inside
            // BackupHistoryBuilder is not PostgreSQL-safe under an open
            // transaction (its unique-violation catch would abort it).
            (new BackupHistoryBuilder)->seed($this->users['owner'] ?? null, $this->anchor->copy());

            $this->printLoginSummary();
        } finally {
            if ($dispatcher !== null) {
                $connection->setEventDispatcher($dispatcher);
            }
        }
    }

    private function printLoginSummary(): void
    {
        if (! isset($this->command)) {
            return;
        }

        $branchCodes = Branch::query()->pluck('code', 'id')->all();
        $rows = User::query()->orderBy('username')->get()->map(
            static fn (User $user): array => [
                $user->username,
                $user->email,
                $user->role,
                $user->branch_id !== null ? ($branchCodes[(string) $user->branch_id] ?? '-') : '-',
                'password',
            ]
        )->all();

        $this->command->table(['Username', 'Email', 'Role', 'Branch', 'Password'], $rows);
    }

    /**
     * @return array<string, User> keyed by username
     */
    private function seedUsers(string $password): array
    {
        $users = [];

        foreach (PrintShopCatalog::hugeUsers() as $index => $definition) {
            $isActive = (bool) $definition['is_active'];
            $users[(string) $definition['username']] = User::firstOrCreate(
                ['username' => $definition['username']],
                [
                    'name' => $definition['name'],
                    'email' => $definition['email'],
                    'role' => $definition['role'],
                    'branch_id' => $definition['branch_code'] === null
                        ? null
                        : $this->branches[(string) $definition['branch_code']]->id,
                    'phone' => $definition['phone'],
                    'is_active' => $isActive,
                    'must_change_password' => (bool) $definition['must_change_password'],
                    'password' => $password,
                    'last_login_at' => $isActive
                        ? $this->anchor->copy()->subDay()->setTime(9, 0)->addMinutes($index % 50)->toDateTimeString()
                        : null,
                ]
            );
        }

        return $users;
    }

    /**
     * @return array<string, array<string, list<User>>>
     */
    private function staffByBranchCode(): array
    {
        $staff = [];
        foreach (self::BRANCH_CODES as $code) {
            $staff[$code] = ['manager' => [], 'cashier' => [], 'designer' => [], 'production' => []];
        }

        $codeByBranchId = [];
        foreach ($this->branches as $code => $branch) {
            $codeByBranchId[(string) $branch->id] = $code;
        }

        foreach ($this->users as $user) {
            if ($user->branch_id === null || ! (bool) $user->is_active) {
                continue;
            }

            $code = $codeByBranchId[(string) $user->branch_id] ?? null;
            if ($code !== null && isset($staff[$code][$user->role])) {
                $staff[$code][$user->role][] = $user;
            }
        }

        foreach ($staff as $code => $roles) {
            foreach ($roles as $role => $list) {
                usort($list, static fn (User $a, User $b): int => strcmp((string) $a->username, (string) $b->username));
                $staff[$code][$role] = $list;
            }
        }

        return $staff;
    }

    private function staffPick(string $code, string $role, int $offset): User
    {
        $list = $this->staff[$code][$role];

        return $list[$offset % count($list)];
    }

    private function seedWacSetup(): void
    {
        $code = $this->simulation->costOverrideCode;
        $material = $this->materials[$this->simulation->costOverrideMaterial];
        $globalCost = (float) $material->cost;
        $unitCost = $this->simulation->purchaseUnitCost($code, $material->name, $globalCost);

        $stockQuantity = (float) (MaterialBranchStock::query()
            ->where('branch_id', $this->branches[$code]->id)
            ->where('material_id', $material->id)
            ->value('current_stock') ?? 0.0);
        $quantity = max(1.0, round($stockQuantity * 0.10, 2));

        $codes = self::BRANCH_CODES;
        $index = (int) array_search($code, $codes, true);
        $destinationCode = $codes[($index + 1) % count($codes)];

        DB::transaction(function () use ($code, $destinationCode, $material, $unitCost, $quantity): void {
            $this->inventory->seedPurchase([
                'branch' => $this->branches[$code],
                'actor' => $this->staffPick($code, 'manager', 0),
                'supplier' => $this->suppliers['PT Kertas Nusantara Abadi'],
                'purchased_at' => $this->startDate->copy()->setTime(8, 30),
                'payment_method' => 'Transfer',
                'idempotency_key' => 'HUGE-WAC-PUR-'.$code,
                'notes' => 'Pembelian bahan dengan harga khusus cabang',
                'items' => [[
                    'material' => $material,
                    'quantity' => Decimal::money($quantity),
                    'unit_cost' => Decimal::money($unitCost),
                ]],
            ]);

            $this->inventory->seedStockTransfer([
                'source_branch' => $this->branches[$code],
                'destination_branch' => $this->branches[$destinationCode],
                'actor' => $this->staffPick($code, 'manager', 0),
                'sent_at' => $this->startDate->copy()->setTime(9, 0),
                'received_at' => $this->startDate->copy()->setTime(10, 0),
                'received_by' => $this->staffPick($destinationCode, 'manager', 0),
                'status' => 'received',
                'transfer_number' => 'HUGE-WAC-TRF-01',
                'notes' => 'Mutasi bahan harga khusus antar cabang',
                'items' => [[
                    'material' => $material,
                    'quantity' => Decimal::money(max(1.0, round($quantity * 0.5, 2))),
                ]],
            ]);
        });
    }

    private function seedAgedReceivables(): void
    {
        foreach (self::BRANCH_CODES as $branchIndex => $code) {
            $branch = $this->branches[$code];

            $nota = $this->firstAvailableProduct($code, [
                'Nota NCR 2 Ply (Buku Isi 50 Set)',
                'Nota NCR 3 Ply (Buku Isi 50 Set)',
                'Print Dokumen HVS A4 Full Colour',
            ]);
            $notaAttributes = $this->safeAttributes($code, $nota->name, ['Perforasi & Numerator', 'Potong Jadi / Sisir'], 30);
            $this->sales->createInvoice([
                'branch' => $branch,
                'invoice_number' => "HUGE-{$code}-AGED-15",
                'customer' => $this->customerByName('Sekolah Cendekia', $branchIndex),
                'designer' => $this->staffPick($code, 'designer', $branchIndex),
                'cashier' => $this->staffPick($code, 'cashier', $branchIndex),
                'operator' => $this->staffPick($code, 'production', $branchIndex),
                'created_at' => $this->anchor->copy()->subDays(15)->setTime(9, 0),
                'deadline' => $this->anchor->copy()->subDays(13)->toDateString(),
                'priority' => 1,
                'discount' => '0.00',
                'status' => 0,
                'follow_up' => true,
                'follow_up_note' => 'Tagihan sekolah sudah dikirim ke bendahara, menunggu pencairan dana BOS',
                'lines' => [[
                    'product' => $nota,
                    'material' => $this->primaryMaterial($nota),
                    'quantity' => 30,
                    'selected_attributes' => $notaAttributes['selected'],
                    'attribute_quantities' => $notaAttributes['quantities'],
                    'design_mode' => 'file_ready',
                    'design_fee' => '0.00',
                    'design_status' => 2,
                    'file_name' => 'nota_ncr_sekolah.pdf',
                    'order_status' => 0,
                ]],
            ]);

            $bukuAttributes = $this->safeAttributes($code, 'Buku Modul / Laporan A5', ['Jilid Spiral Kawat'], 20);
            $this->sales->createInvoice([
                'branch' => $branch,
                'invoice_number' => "HUGE-{$code}-AGED-42",
                'customer' => $this->customerByName('Universitas Bangsa', $branchIndex + 1),
                'designer' => $this->staffPick($code, 'designer', $branchIndex + 1),
                'cashier' => $this->staffPick($code, 'cashier', $branchIndex + 1),
                'operator' => $this->staffPick($code, 'production', $branchIndex + 1),
                'created_at' => $this->anchor->copy()->subDays(42)->setTime(9, 0),
                'deadline' => $this->anchor->copy()->subDays(35)->toDateString(),
                'priority' => 1,
                'discount' => '0.00',
                'status' => 0,
                'follow_up' => true,
                'follow_up_note' => 'Sudah ditagih ke bagian keuangan kampus, dijanjikan pembayaran bulan depan',
                'lines' => [[
                    'product' => $this->products[$code]['Buku Modul / Laporan A5'],
                    'material' => $this->materials['HVS 80g A4'],
                    'quantity' => 20,
                    'sides' => 2,
                    'page_count' => 40,
                    'selected_attributes' => $bukuAttributes['selected'],
                    'attribute_quantities' => $bukuAttributes['quantities'],
                    'design_mode' => 'design_service',
                    'design_fee' => '50000.00',
                    'design_status' => 1,
                    'file_name' => 'buku_modul_siswa.pdf',
                    'order_status' => 0,
                ]],
            ]);

            $idCardAttributes = $this->safeAttributes($code, 'ID Card PVC + Tali Lanyard Printing', ['Laminasi Glossy'], 50);
            $this->sales->createInvoice([
                'branch' => $branch,
                'invoice_number' => "HUGE-{$code}-AGED-68",
                'customer' => $this->customerByName('Kantor Kelurahan Cibadak', $branchIndex + 2),
                'designer' => $this->staffPick($code, 'designer', $branchIndex + 2),
                'cashier' => $this->staffPick($code, 'cashier', $branchIndex + 2),
                'operator' => $this->staffPick($code, 'production', $branchIndex + 2),
                'created_at' => $this->anchor->copy()->subDays(68)->setTime(9, 0),
                'deadline' => $this->anchor->copy()->subDays(65)->toDateString(),
                'priority' => 1,
                'discount' => '0.00',
                'status' => 0,
                'follow_up' => true,
                'follow_up_note' => 'Tagihan lama pemerintah, surat tagihan kedua sudah dikirim via pos',
                'lines' => [[
                    'product' => $this->products[$code]['ID Card PVC + Tali Lanyard Printing'],
                    'material' => $this->materials['PVC ID Card Sheet 0.76mm'],
                    'quantity' => 50,
                    'variant' => 'Lanyard 2 Sisi + Stopper',
                    'selected_attributes' => $idCardAttributes['selected'],
                    'attribute_quantities' => $idCardAttributes['quantities'],
                    'design_mode' => 'design_service',
                    'design_fee' => '25000.00',
                    'design_status' => 2,
                    'file_name' => 'kartu_peserta_seminar.pdf',
                    'order_status' => 0,
                ]],
            ]);
        }
    }

    private function seedBranchDay(int $day, string $code, int $branchIndex): void
    {
        $branch = $this->branches[$code];
        $date = $this->startDate->copy()->addDays($day);

        $this->seedRoutinePurchases($day, $code, $branchIndex, $date);
        $this->seedShowcasePurchases($day, $code, $branchIndex, $date);
        $this->seedDailyExpenses($day, $code, $branchIndex, $date);

        $invoiceCount = $date->isWeekend()
            ? 4 + $this->simulation->pickIndex(4)
            : 10 + $this->simulation->pickIndex(3);

        for ($inv = 1; $inv <= $invoiceCount; $inv++) {
            $this->seedDailyInvoice($day, $inv, $code, $branchIndex, $date);
        }

        if ($day === max(0, $this->days - 4)) {
            $this->seedFinalizedOpname($code, $date);
        }
    }

    private function seedRoutinePurchases(int $day, string $code, int $branchIndex, Carbon $date): void
    {
        $branch = $this->branches[$code];
        $names = [];
        foreach (array_keys($this->materialDefinitions) as $name) {
            if ($name !== self::LOW_STOCK_MATERIAL) {
                $names[] = $name;
            }
        }

        $suppliers = $this->activeMaterialSuppliers();

        for ($i = 0; $i < 2; $i++) {
            $name = $names[($day * 2 + $i + $branchIndex * 3) % count($names)];
            $material = $this->materials[$name];
            $catalogStock = (float) ($this->materialDefinitions[$name]['current_stock'] ?? 100);
            $unitCost = MaterialPricing::effective((string) $material->id, (string) $branch->id)['cost'];
            // Top up to 1.5x the catalog level instead of always adding half
            // of it: high-usage materials (e.g. Kain Satin for Backdrop
            // lines) can consume more than the fixed half-level replenishment
            // between rotation cycles, which drove the ledger balance
            // negative for some anchor dates.
            $currentStock = (float) (MaterialBranchStock::query()
                ->where('branch_id', $branch->id)
                ->where('material_id', $material->id)
                ->value('current_stock') ?? $catalogStock);
            $quantity = max(1.0, round(max($catalogStock * 0.5, $catalogStock * 1.5 - $currentStock), 2));

            $this->inventory->seedPurchase([
                'branch' => $branch,
                'actor' => $this->staffPick($code, 'manager', 0),
                'supplier' => $suppliers[($day + $i) % count($suppliers)],
                'purchased_at' => $date->copy()->setTime(8, 0 + $i * 5),
                'payment_method' => $this->simulation->pickPaymentMethod(),
                'idempotency_key' => "HUGE-PUR-{$code}-D{$day}-R{$i}",
                'notes' => 'Pembelian bahan cetak berkala',
                'items' => [[
                    'material' => $material,
                    'quantity' => Decimal::money($quantity),
                    'unit_cost' => Decimal::money($unitCost),
                ]],
            ]);
        }

        $laminasi = $this->materials['Plastik Laminasi Roll Glossy/Doff'];
        $this->inventory->seedPurchase([
            'branch' => $branch,
            'actor' => $this->staffPick($code, 'manager', 0),
            'supplier' => $this->suppliers['PT Graha Flexi Indonesia'],
            'purchased_at' => $date->copy()->setTime(8, 10),
            'payment_method' => $this->simulation->pickPaymentMethod(),
            'idempotency_key' => "HUGE-PUR-{$code}-D{$day}-LAM",
            'notes' => 'Pembelian plastik laminasi berkala',
            'items' => [[
                'material' => $laminasi,
                'quantity' => '100.00',
                'unit_cost' => Decimal::money(MaterialPricing::effective((string) $laminasi->id, (string) $branch->id)['cost']),
            ]],
        ]);
    }

    private function seedShowcasePurchases(int $day, string $code, int $branchIndex, Carbon $date): void
    {
        $branch = $this->branches[$code];
        $manager = $this->staffPick($code, 'manager', 0);

        if ($day === max(0, $this->days - 21)) {
            $flexiKorea = $this->materials['Flexi Korea 440g'];
            $due = $date->copy()->addDays(14);
            if (! $due->lessThan($this->anchor)) {
                $due = $this->anchor->copy()->subDay();
            }
            $this->inventory->seedPurchase([
                'branch' => $branch,
                'actor' => $manager,
                'supplier' => $this->suppliers['PT Graha Flexi Indonesia'],
                'purchased_at' => $date->copy()->setTime(8, 20),
                'payment_method' => 'Tempo',
                'idempotency_key' => "HUGE-PUR-{$code}-TEMPO-OVERDUE",
                'due_date' => $due->toDateString(),
                'notes' => 'Pembelian flexi korea tempo yang sudah jatuh tempo',
                'items' => [$this->conversionItem(
                    $flexiKorea,
                    '1',
                    $this->conversionUnitCost($flexiKorea, (string) $branch->id),
                )],
            ]);
        }

        if ($day !== 0) {
            return;
        }

        $roll = $this->conversionItem(
            $this->materials['Flexi China 280g'],
            '1',
            $this->conversionUnitCost($this->materials['Flexi China 280g'], (string) $branch->id),
        );
        $this->inventory->seedPurchase([
            'branch' => $branch,
            'actor' => $manager,
            'supplier' => $this->suppliers['PT Graha Flexi Indonesia'],
            'purchased_at' => $date->copy()->setTime(8, 40),
            'payment_method' => 'Cash',
            'idempotency_key' => "HUGE-PUR-{$code}-ROLL-CASH",
            'notes' => 'Pembelian flexi china per roll tunai',
            'items' => [$roll],
        ]);

        $rim = $this->conversionItem(
            $this->materials['HVS 80g A4'],
            '2',
            $this->conversionUnitCost($this->materials['HVS 80g A4'], (string) $branch->id),
        );
        $this->inventory->seedPurchase([
            'branch' => $branch,
            'actor' => $manager,
            'supplier' => $this->suppliers['PT Kertas Nusantara Abadi'],
            'purchased_at' => $date->copy()->setTime(8, 45),
            'payment_method' => 'Transfer',
            'idempotency_key' => "HUGE-PUR-{$code}-RIM-TRANSFER",
            'notes' => 'Pembelian HVS per rim transfer',
            'items' => [$rim],
        ]);

        $artPaperPack = $this->conversionItem(
            $this->materials['Art Paper 150g A3+'],
            '4',
            $this->conversionUnitCost($this->materials['Art Paper 150g A3+'], (string) $branch->id),
        );
        $this->inventory->seedPurchase([
            'branch' => $branch,
            'actor' => $manager,
            'supplier' => $this->suppliers['PT Kertas Nusantara Abadi'],
            'purchased_at' => $date->copy()->setTime(8, 50),
            'payment_method' => 'QRIS',
            'idempotency_key' => "HUGE-PUR-{$code}-PACK-QRIS",
            'notes' => 'Pembelian art paper per pack QRIS',
            'items' => [$artPaperPack],
        ]);

        $mugBox = $this->conversionItem(
            $this->materials['Mug Keramik Coating Polos'],
            '2',
            $this->conversionUnitCost($this->materials['Mug Keramik Coating Polos'], (string) $branch->id),
        );
        $this->inventory->seedPurchase([
            'branch' => $branch,
            'actor' => $manager,
            'supplier' => $this->suppliers['PT Blanko Merchandise Nusantara'],
            'purchased_at' => $date->copy()->setTime(8, 55),
            'payment_method' => 'Transfer',
            'idempotency_key' => "HUGE-PUR-{$code}-BOX-TRANSFER",
            'notes' => 'Pembelian mug polos per box transfer',
            'items' => [$mugBox],
        ]);

        $tempoPartial = $this->inventory->seedPurchase([
            'branch' => $branch,
            'actor' => $manager,
            'supplier' => $this->suppliers['PT Kertas Nusantara Abadi'],
            'purchased_at' => $date->copy()->setTime(9, 0),
            'payment_method' => 'Tempo',
            'idempotency_key' => "HUGE-PUR-{$code}-TEMPO-PARTIAL",
            'paid_amount' => '1400000.00',
            'payment_at' => $date->copy()->setTime(9, 5),
            'payment_method_for_payment' => 'Transfer',
            'notes' => 'Pembelian art paper tempo sebagian dibayar',
            'items' => [$this->conversionItem(
                $this->materials['Art Paper 150g A3+'],
                '4',
                $this->conversionUnitCost($this->materials['Art Paper 150g A3+'], (string) $branch->id),
            )],
        ]);
        $this->inventory->seedPurchaseReturn(
            $tempoPartial,
            [['material' => $this->materials['Art Paper 150g A3+'], 'quantity' => 100]],
            $manager,
            $date->copy()->setTime(9, 30),
            'Material cacat dari pemasok',
            'Retur 100 lembar Art Paper cacat tepi',
        );

        $ncrRimCost = $this->conversionUnitCost($this->materials['Kertas NCR 55g Folio'], (string) $branch->id);
        $this->inventory->seedPurchase([
            'branch' => $branch,
            'actor' => $manager,
            'supplier' => $this->suppliers['PT Kertas Nusantara Abadi'],
            'purchased_at' => $date->copy()->setTime(9, 10),
            'payment_method' => 'Tempo',
            'idempotency_key' => "HUGE-PUR-{$code}-TEMPO-PAID",
            'paid_amount' => Decimal::multiply('4', $ncrRimCost),
            'payment_at' => $date->copy()->setTime(9, 15),
            'payment_method_for_payment' => 'Transfer',
            'notes' => 'Pembelian kertas NCR tempo lunas',
            'items' => [$this->conversionItem($this->materials['Kertas NCR 55g Folio'], '4', $ncrRimCost)],
        ]);

        $this->inventory->seedPurchase([
            'branch' => $branch,
            'actor' => $manager,
            'supplier' => $this->suppliers['PT Tinta Warna Digital'],
            'purchased_at' => $date->copy()->setTime(9, 40),
            'payment_method' => 'Transfer',
            'idempotency_key' => "HUGE-PUR-{$code}-VOIDED",
            'notes' => 'Pembelian stiker vinil yang kemudian dibatalkan',
            'items' => [$this->conversionItem(
                $this->materials['Stiker Vinyl Ritrama Glossy'],
                '1',
                $this->conversionUnitCost($this->materials['Stiker Vinyl Ritrama Glossy'], (string) $branch->id),
            )],
            'void' => [
                'reason' => 'Salah input jumlah roll',
                'voided_at' => $date->copy()->setTime(10, 0),
                'voided_by' => $manager,
            ],
        ]);
    }

    private function conversionUnitCost(Material $material, string $branchId): string
    {
        $effective = MaterialPricing::effective((string) $material->id, $branchId)['cost'];
        $factor = (float) ($material->conversion_factor ?? 1.0);

        return Decimal::money(round($effective * $factor, 2));
    }

    /**
     * @return array<string, mixed>
     */
    private function conversionItem(Material $material, string $purchaseQuantity, string $unitCostPerPurchaseUnit): array
    {
        return [
            'material' => $material,
            'purchase_quantity' => $purchaseQuantity,
            'unit_cost_per_purchase_unit' => $unitCostPerPurchaseUnit,
        ];
    }

    /**
     * @return list<Supplier>
     */
    private function activeMaterialSuppliers(): array
    {
        $suppliers = [];
        foreach ($this->suppliers as $supplier) {
            $code = (string) ($supplier->code ?? '');
            if ((bool) $supplier->is_active && str_starts_with($code, 'SUP-') && ! str_starts_with($code, 'SUP-MAKLON')) {
                $suppliers[] = $supplier;
            }
        }

        return $suppliers === [] ? array_values($this->suppliers) : $suppliers;
    }

    private function seedDailyExpenses(int $day, string $code, int $branchIndex, Carbon $date): void
    {
        $branch = $this->branches[$code];
        $manager = $this->staffPick($code, 'manager', 0);

        $templates = PrintShopCatalog::expenseTemplates();
        $byCategory = [];
        foreach ($templates as $template) {
            $byCategory[(string) $template['category']] = $template;
        }

        if ($day === 0) {
            foreach (['Rent' => '10:00', 'Salary' => '10:10'] as $category => $time) {
                $template = $byCategory[$category];
                $this->shifts->seedExpense([
                    'branch' => $branch,
                    'incurred_at' => $date,
                    'created_at_time' => $time,
                    'category' => (string) $template['category'],
                    'description' => (string) $template['description'],
                    'amount' => (string) $template['amount'],
                    'payment_method' => (string) $template['payment_method'],
                    'cashier' => $this->staffPick($code, 'cashier', $branchIndex),
                ]);
            }

            $this->shifts->seedExpense([
                'branch' => $branch,
                'incurred_at' => $date,
                'created_at_time' => '15:00',
                'category' => 'Marketing',
                'description' => 'Iklan media sosial salah input cabang',
                'amount' => '75000.00',
                'payment_method' => 'Cash',
                'cashier' => $this->staffPick($code, 'cashier', $branchIndex),
                'voided_at' => $date->copy()->setTime(16, 0),
                'voided_by' => $manager,
                'void_reason' => 'Salah input nominal iklan',
            ]);
        }

        if ($day === $this->days - 1) {
            $this->shifts->seedExpense([
                'branch' => $branch,
                'incurred_at' => $date,
                'created_at_time' => '15:00',
                'category' => 'Utilities',
                'description' => 'Listrik dan air studio percetakan salah input',
                'amount' => '125000.00',
                'payment_method' => 'Cash',
                'cashier' => $this->staffPick($code, 'cashier', $branchIndex),
                'voided_at' => $date->copy()->setTime(16, 0),
                'voided_by' => $manager,
                'void_reason' => 'Salah input nominal tagihan',
            ]);
        }

        $dailyPool = array_values(array_filter(
            $templates,
            static fn (array $template): bool => ! in_array((string) $template['category'], ['Rent', 'Salary'], true),
        ));

        for ($i = 0; $i < 2; $i++) {
            $template = $dailyPool[($day * 2 + $i + $branchIndex) % count($dailyPool)];
            $amount = $this->simulation->pick([50000, 75000, 100000, 150000, 200000, 300000]);

            $this->shifts->seedExpense([
                'branch' => $branch,
                'incurred_at' => $date,
                'created_at_time' => $i === 0 ? '12:00' : '13:00',
                'category' => (string) $template['category'],
                'description' => (string) $template['description'],
                'amount' => Decimal::money((float) $amount),
                'payment_method' => (string) $template['payment_method'],
                'cashier' => $this->staffPick($code, 'cashier', $this->simulation->pickIndex(count($this->staff[$code]['cashier']))),
            ]);
        }
    }

    private function seedDailyInvoice(int $day, int $inv, string $code, int $branchIndex, Carbon $date): void
    {
        $branch = $this->branches[$code];
        $sequence = ++$this->sequenceByCode[$code];

        $createdAt = $date->copy()
            ->setTime(8 + $this->simulation->pickIndex(12), $this->simulation->pickIndex(60));
        $customer = $this->customers[$this->simulation->pickIndex(count($this->customers))];
        $designer = $this->staffPick($code, 'designer', $this->simulation->pickIndex(count($this->staff[$code]['designer'])));
        $cashier = $this->staffPick($code, 'cashier', $this->simulation->pickIndex(count($this->staff[$code]['cashier'])));
        $operator = $this->staffPick($code, 'production', $this->simulation->pickIndex(count($this->staff[$code]['production'])));

        $priorityRoll = $this->simulation->pickIndex(100);
        $priority = $priorityRoll < 75 ? 1 : ($priorityRoll < 93 ? 2 : 3);

        $hasDiscount = $this->simulation->invoiceDiscount($code, $inv);
        $hasFollowUp = $this->simulation->hasFollowUpSettlement($code, $inv);
        $recent = $day >= $this->days - 3;

        if ($hasFollowUp) {
            $invoiceStatus = 2;
        } elseif ($recent) {
            $roll = $this->simulation->pickIndex(100);
            $invoiceStatus = $roll < 25 ? 0 : ($roll < 60 ? 1 : 2);
        } else {
            $roll = $this->simulation->pickIndex(100);
            $invoiceStatus = $roll < 70 ? 2 : ($roll < 90 ? 1 : 0);
        }

        $lineCount = 1 + $this->simulation->pickIndex(3);
        $lines = [];
        for ($lineIndex = 0; $lineIndex < $lineCount; $lineIndex++) {
            $lines[] = $this->buildDailyLine($code, $customer, $operator, $createdAt, $invoiceStatus, $recent);
        }

        $allCompleted = true;
        foreach ($lines as $line) {
            if ((int) ($line['order_status'] ?? 0) !== 2) {
                $allCompleted = false;
            }
        }
        $pickupStatus = $invoiceStatus === 2 && $allCompleted && $this->simulation->pickIndex(100) < 70 ? 1 : 0;

        $itemsSubtotal = '0.00';
        foreach ($lines as $line) {
            $itemsSubtotal = Decimal::add($itemsSubtotal, $this->quotedLineSubtotal($branch, $customer, $line));
        }

        $hasDelivery = $this->simulation->pickIndex(100) < 20;
        $delivery = ['method' => 'pickup'];
        $deliveryFee = '0.00';
        if ($hasDelivery) {
            $courier = (string) $this->simulation->pick(['GoSend', 'Lalamove', 'JNE Cargo', 'Kurir Toko']);
            $deliveryFee = Decimal::money((float) $this->simulation->pick([15000, 20000, 25000, 30000]));
            $delivery = [
                'method' => 'delivery',
                'fee' => $deliveryFee,
                'courier' => $courier,
                'tracking_number' => 'RESI-'.$code.'-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT),
                'address' => (string) $customer->address,
            ];
        }

        $priorityFee = Decimal::money(PriorityPricing::forInvoice($branch, $priority, (float) $itemsSubtotal)['priority_fee']);
        $discount = $hasDiscount ? Decimal::money(round((float) $itemsSubtotal * 0.10, 2)) : '0.00';
        $grandTotal = Decimal::subtract(Decimal::add(Decimal::add($itemsSubtotal, $priorityFee), $deliveryFee), $discount);

        $spec = [
            'branch' => $branch,
            'invoice_number' => $this->simulation->invoiceNumber($code, $sequence, $createdAt->format('Ymd')),
            'customer' => $customer,
            'designer' => $designer,
            'cashier' => $cashier,
            'operator' => $operator,
            'created_at' => $createdAt,
            'deadline' => $createdAt->copy()->addDays($recent ? 2 : 1)->toDateString(),
            'priority' => $priority,
            'discount' => $discount,
            'delivery' => $delivery,
            'payment_method' => $this->simulation->pickPaymentMethod(),
            'status' => $invoiceStatus,
            'pickup_status' => $pickupStatus,
            'lines' => $lines,
        ];

        if ($pickupStatus === 1) {
            $spec['pickup_date'] = $createdAt->copy()->addHours(3);
        }

        if ($hasFollowUp) {
            $dpAmount = Decimal::money(round((float) $grandTotal * 0.65, 2));
            $spec['payments'] = [
                [
                    'type' => 'down_payment',
                    'amount' => $dpAmount,
                    'payment_method' => $this->simulation->pickPaymentMethod(),
                    'created_at' => $createdAt,
                    'cashier' => $cashier,
                ],
                [
                    'type' => 'settlement',
                    'amount' => Decimal::subtract($grandTotal, $dpAmount),
                    'payment_method' => $this->simulation->pickPaymentMethod(),
                    'created_at' => $createdAt->copy()->addHours(3),
                    'cashier' => $cashier,
                ],
            ];
        }

        $this->sales->createInvoice($spec);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDailyLine(
        string $code,
        Customer $customer,
        User $operator,
        Carbon $createdAt,
        int $invoiceStatus,
        bool $recent,
    ): array {
        $pool = [];
        foreach ($this->products[$code] as $product) {
            if (! $product->trashed()) {
                $pool[] = $product;
            }
        }

        $weights = [];
        $totalWeight = 0;
        foreach (array_keys($pool) as $index) {
            $weight = $index < 5 ? 3 : 1;
            $weights[$index] = $weight;
            $totalWeight += $weight;
        }
        $roll = $this->simulation->pickIndex($totalWeight);
        $cumulative = 0;
        $product = $pool[array_key_last($pool)];
        foreach ($weights as $index => $weight) {
            $cumulative += $weight;
            if ($roll < $cumulative) {
                $product = $pool[$index];
                break;
            }
        }

        $definition = $this->productDefinitions[$product->name];
        $sellingUnit = (string) $product->selling_unit;

        [$quantity, $width, $length] = $this->dailyQuantity($product, $definition);

        $material = null;
        $materialNames = is_array($definition['materials'] ?? null) ? $definition['materials'] : [];
        if ((bool) $product->requires_material && $materialNames !== []) {
            $materialName = count($materialNames) === 1
                ? (string) $materialNames[0]
                : (string) $this->simulation->pick($materialNames);
            $material = $this->materials[$materialName];
        }

        $variantName = null;
        $variants = is_array($definition['variants'] ?? null) ? $definition['variants'] : [];
        if ($variants !== []) {
            $variant = $this->simulation->pick($variants);
            $variantName = is_array($variant) ? (string) ($variant['name'] ?? '') : null;
            if ($variantName === '') {
                $variantName = null;
            }
        }

        $sides = null;
        if ((bool) ($definition['supports_double_sided'] ?? false) && $this->simulation->pickIndex(100) < 40) {
            $sides = 2;
        }

        $pageCount = null;
        if ((bool) ($definition['supports_pages'] ?? false)) {
            $defaultPages = (int) ($definition['default_pages'] ?? 1);
            $perSheet = (int) ($definition['pages_per_sheet'] ?? 1);
            $pageCount = $this->simulation->pickIndex(100) < 30
                ? $defaultPages + $perSheet * 4
                : $defaultPages;
        }

        if ($invoiceStatus === 0) {
            $orderStatus = 0;
        } elseif ($invoiceStatus === 1) {
            $orderStatus = $this->simulation->pickIndex(100) < 60 ? 0 : 1;
        } else {
            $orderStatus = $this->simulation->pickIndex(100) < 85 ? 2 : 1;
        }

        $designMode = 'file_ready';
        $designFee = '0.00';
        $designStatus = 2;
        if ((bool) $product->requires_design) {
            if ($this->simulation->pickIndex(100) < 60) {
                $designMode = 'design_service';
                $designFee = Decimal::money((float) $this->simulation->pick([25000, 35000, 50000, 75000]));
                $designStatus = $orderStatus === 0 && $recent
                    ? ($this->simulation->pickIndex(100) < 50 ? 0 : 1)
                    : 2;
            }
        }

        $attributeSelection = $this->dailyAttributes($code, $product, $definition, $quantity, $width, $length);

        $line = [
            'product' => $product,
            'material' => $material,
            'variant' => $variantName,
            'quantity' => $quantity,
            'width' => $width,
            'length' => $length,
            'sides' => $sides,
            'page_count' => $pageCount,
            'selected_attributes' => $attributeSelection['selected'],
            'attribute_quantities' => $attributeSelection['quantities'],
            'design_mode' => $designMode,
            'design_fee' => $designFee,
            'design_status' => $designStatus,
            'file_name' => (string) $this->simulation->pick(self::FILE_NAMES),
            'order_status' => $orderStatus,
        ];

        if ($orderStatus > 0) {
            $line['operator'] = $operator;
        }

        return $line;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array{0: int, 1: ?float, 2: ?float}
     */
    private function dailyQuantity(Product $product, array $definition): array
    {
        $name = (string) $product->name;
        $unit = (string) $product->selling_unit;

        if ($unit === 'm2') {
            return [
                1 + $this->simulation->pickIndex(3),
                (float) $this->simulation->pick([1, 2, 3]),
                (float) $this->simulation->pick([1, 2, 3, 4]),
            ];
        }

        if ($unit === 'meter_lari') {
            return [1 + $this->simulation->pickIndex(3), null, (float) (1 + $this->simulation->pickIndex(4))];
        }

        if (str_contains($name, 'Dokumen')) {
            return [(int) $this->simulation->pick([50, 100, 200, 500]), null, null];
        }

        if (str_contains($name, 'Brosur')) {
            return [(int) $this->simulation->pick([100, 250, 500, 1000]), null, null];
        }

        if (str_contains($name, 'Kartu Nama')) {
            return [2 + $this->simulation->pickIndex(9), null, null];
        }

        if (str_contains($name, 'Nota NCR')) {
            return [10 + $this->simulation->pickIndex(11), null, null];
        }

        if (str_contains($name, 'Company Profile')) {
            return [5 + $this->simulation->pickIndex(16), null, null];
        }

        if (str_contains($name, 'Buku Modul')) {
            return [10 + $this->simulation->pickIndex(21), null, null];
        }

        if (str_contains($name, 'Kalender')) {
            return [10 + $this->simulation->pickIndex(16), null, null];
        }

        if (str_contains($name, 'Map Folder')) {
            return [(int) $this->simulation->pick([50, 100, 150]), null, null];
        }

        if (str_contains($name, 'ID Card')) {
            return [10 + $this->simulation->pickIndex(41), null, null];
        }

        if (str_contains($name, 'Kaos') || str_contains($name, 'Mug')) {
            return [(int) $this->simulation->pick([12, 24, 36]), null, null];
        }

        if ($unit === 'lembar') {
            return [(int) $this->simulation->pick([10, 25, 50, 100]), null, null];
        }

        if (str_contains($name, 'X-Banner')) {
            return [1 + $this->simulation->pickIndex(5), null, null];
        }

        if (str_contains($name, 'Roll Up')) {
            return [1 + $this->simulation->pickIndex(3), null, null];
        }

        if (str_contains($name, 'Stempel')) {
            return [(int) $this->simulation->pick([1, 2, 5, 10]), null, null];
        }

        if (str_contains($name, 'Neon Box') || str_contains($name, 'Logo')) {
            return [1, null, null];
        }

        return [1 + $this->simulation->pickIndex(3), null, null];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array{selected: list<Attribute>, quantities: array<string, int>}
     */
    private function dailyAttributes(
        string $code,
        Product $product,
        array $definition,
        int $quantity,
        ?float $width,
        ?float $length,
    ): array {
        $empty = ['selected' => [], 'quantities' => []];

        if (! (bool) $product->uses_attributes) {
            return $empty;
        }

        $mapping = PrintShopCatalog::productAttributes()[$product->name] ?? [];
        if ($mapping === []) {
            return $empty;
        }

        $requiredTypes = is_array($definition['required_attribute_types'] ?? null)
            ? $definition['required_attribute_types']
            : [];

        $candidates = [];
        foreach (array_keys($mapping) as $attributeName) {
            if ($this->simulation->isDeactivatedAttribute($code, (string) $attributeName)) {
                continue;
            }
            $attribute = $this->attributes[$code][(string) $attributeName] ?? null;
            if ($attribute === null || ! (bool) $attribute->is_active) {
                continue;
            }
            // Laminasi film is consumed per sheet/area on every attributed
            // line; keep it uncommon so film stock stays reconciled without
            // implausible replenishment volumes.
            if ($attribute->type === 'laminating' && $this->simulation->pickIndex(100) >= 10) {
                continue;
            }
            if ($requiredTypes !== [] && ! in_array($attribute->type, $requiredTypes, true)) {
                continue;
            }
            $candidates[] = $attribute;
        }

        if ($candidates === []) {
            return $empty;
        }

        $wanted = $requiredTypes !== [] ? 1 : ($this->simulation->pickIndex(100) < 20 ? 2 : 1);
        $wanted = min($wanted, count($candidates));

        $selected = [];
        $quantities = [];
        $attempts = 0;
        while (count($selected) < $wanted && $attempts < 20) {
            $attempts++;
            $attribute = $candidates[$this->simulation->pickIndex(count($candidates))];
            if (in_array($attribute, $selected, true)) {
                continue;
            }
            $selected[] = $attribute;
            $quantities[(string) $attribute->id] = $this->attributeCount(
                $attribute,
                $mapping[$attribute->name] ?? [],
                $product,
                $quantity,
                $width,
                $length,
            );
        }

        return ['selected' => $selected, 'quantities' => $quantities];
    }

    /**
     * Counts stay at 1 for scaled attributes: the quote/stock multipliers
     * already scale by quantity or area, so a per-piece count equal to the
     * order quantity would square the charge and the material usage
     * (e.g. laminasi film). Eyelets are the discrete exception.
     *
     * @param  array<string, mixed>  $override
     */
    private function attributeCount(
        Attribute $attribute,
        array $override,
        Product $product,
        int $quantity,
        ?float $width,
        ?float $length,
    ): int {
        if ($attribute->name === 'Mata Ayam') {
            return min(40, max(4, $quantity * 4));
        }

        return 1;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function quotedLineSubtotal(Branch $branch, Customer $customer, array $line): string
    {
        /** @var Product $product */
        $product = $line['product'];
        $material = $line['material'] ?? null;
        $variantName = $line['variant'] ?? null;
        $variantId = null;
        if (is_string($variantName) && $variantName !== '') {
            $variantId = ProductVariant::query()
                ->where('product_id', $product->id)
                ->where('name', $variantName)
                ->value('id');
        }

        $selectedIds = [];
        foreach ((array) ($line['selected_attributes'] ?? []) as $attribute) {
            if ($attribute instanceof Attribute) {
                $selectedIds[] = (string) $attribute->id;
            }
        }

        $quote = (new QuotePricingService)->calculate([
            'product_id' => $product->id,
            'material_id' => $material instanceof Material ? $material->id : null,
            'branch_id' => $branch->id,
            'customer_type' => $customer->type ?: 'Reguler',
            'quantity' => (float) ($line['quantity'] ?? 1),
            'width' => (float) ($line['width'] ?? 0),
            'length' => (float) ($line['length'] ?? 0),
            'selected_attributes' => $selectedIds,
            'attribute_quantities' => (array) ($line['attribute_quantities'] ?? []),
            'variant_id' => $variantId,
            'sides' => $line['sides'] ?? null,
            'page_count' => $line['page_count'] ?? null,
        ]);

        $subtotal = Decimal::money($quote['subtotal'] ?? '0.00');
        if (($line['design_mode'] ?? null) === 'design_service') {
            $subtotal = Decimal::add($subtotal, Decimal::money($line['design_fee'] ?? '0.00'));
        }

        return $subtotal;
    }

    private function seedFinalizedOpname(string $code, Carbon $date): void
    {
        $branch = $this->branches[$code];
        $items = [];

        foreach ([
            ['Art Paper 150g A3+', 'minus'],
            ['HVS 80g A4', 'plus'],
        ] as [$materialName, $direction]) {
            $material = $this->materials[$materialName];
            $stock = (float) (MaterialBranchStock::query()
                ->where('branch_id', $branch->id)
                ->where('material_id', $material->id)
                ->value('current_stock') ?? 0.0);
            $physical = $direction === 'minus'
                ? max(0.0, $stock - min(25.0, max(1.0, floor($stock * 0.1))))
                : $stock + 100.0;
            $items[] = [
                'material' => $material,
                'physical_quantity' => Decimal::money($physical),
                'notes' => $direction === 'minus' ? 'Selisih kurang fisik gudang' : 'Selisih lebih ditemukan di rak kertas',
            ];
        }

        $manager = $this->staffPick($code, 'manager', 0);
        $this->inventory->seedStockOpname([
            'branch' => $branch,
            'actor' => $manager,
            'status' => 'finalized',
            'opname_number' => "HUGE-OPN-{$code}-FIN",
            'created_at' => $date->copy()->setTime(13, 0),
            'finalized_at' => $date->copy()->setTime(16, 0),
            'finalized_by' => $manager,
            'notes' => 'Opname mingguan gudang cabang',
            'items' => $items,
        ]);
    }

    private function seedAnchorShowcases(string $code, int $branchIndex): void
    {
        $branch = $this->branches[$code];
        $manager = $this->staffPick($code, 'manager', 0);
        $anchorAt = fn (int $hour, int $minute = 0): Carbon => $this->anchor->copy()->setTime($hour, $minute);

        $base = [
            'branch' => $branch,
            'designer' => $this->staffPick($code, 'designer', $branchIndex),
            'cashier' => $this->staffPick($code, 'cashier', $branchIndex),
            'operator' => $this->staffPick($code, 'production', $branchIndex),
            'priority' => 1,
            'discount' => '0.00',
        ];

        // DP overrides on unpaid corporate PO invoices.
        $profileAttributes = $this->safeAttributes($code, 'Company Profile / Katalog A4', ['Jilid Lem Panas'], 10);
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-DP-OVERRIDE-0",
            'customer' => $this->customerByName('PT Nusantara Jaya', $branchIndex),
            'created_at' => $anchorAt(9, 10),
            'deadline' => $this->anchor->copy()->addDays(7)->toDateString(),
            'status' => 0,
            'min_dp_override_percent' => '0.00',
            'min_dp_override_reason' => 'PO korporat, pembayaran menyusul setelah invoice terbit',
            'min_dp_override_by' => $manager,
            'lines' => [[
                'product' => $this->products[$code]['Company Profile / Katalog A4'],
                'material' => $this->materials['Art Paper 150g A3+'],
                'quantity' => 10,
                'sides' => 2,
                'page_count' => 16,
                'selected_attributes' => $profileAttributes['selected'],
                'attribute_quantities' => $profileAttributes['quantities'],
                'design_mode' => 'design_service',
                'design_fee' => '75000.00',
                'design_status' => 1,
                'file_name' => 'company_profile_katalog.pdf',
                'order_status' => 0,
            ]],
        ]));

        $brosur = $this->firstAvailableProduct($code, [
            'Cetak Brosur A5 Art Paper 150g',
            'Cetak Brosur A4 Art Paper 150g',
        ]);
        $brosurAttributes = $this->safeAttributes($code, $brosur->name, ['Lipat 2/3'], 500);
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-DP-OVERRIDE-30",
            'customer' => $this->customerByName('PT Grafika Media Abadi', $branchIndex + 1),
            'created_at' => $anchorAt(9, 20),
            'deadline' => $this->anchor->copy()->addDays(3)->toDateString(),
            'status' => 0,
            'min_dp_override_percent' => '30.00',
            'min_dp_override_reason' => 'DP ringan untuk pelanggan korporat lama',
            'min_dp_override_by' => $manager,
            'lines' => [[
                'product' => $brosur,
                'material' => $this->primaryMaterial($brosur),
                'quantity' => 500,
                'sides' => 2,
                'selected_attributes' => $brosurAttributes['selected'],
                'attribute_quantities' => $brosurAttributes['quantities'],
                'design_mode' => 'file_ready',
                'design_fee' => '0.00',
                'design_status' => 2,
                'file_name' => 'brosur_korporat.pdf',
                'order_status' => 0,
            ]],
        ]));

        // Outsource at_vendor (Neon Box to the acrylic workshop).
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-OUT-ATV",
            'customer' => $this->customerByName('PT Sinar Kemasan Indonesia', $branchIndex),
            'created_at' => $anchorAt(10, 0),
            'deadline' => $this->anchor->copy()->addDays(3)->toDateString(),
            'status' => 1,
            'payment_method' => 'Transfer',
            'lines' => [[
                'product' => $this->products[$code]['Neon Box Akrilik Custom'],
                'quantity' => 1,
                'design_mode' => 'design_service',
                'design_fee' => '50000.00',
                'design_status' => 2,
                'file_name' => 'neon_box_toko.pdf',
                'outsource' => [
                    'status' => 'at_vendor',
                    'supplier' => $this->suppliers['Bengkel Reklame & Akrilik Jaya'],
                    'cost' => '380000.00',
                    'sent_at' => $anchorAt(11, 0),
                    'notes' => 'Pembuatan rangka akrilik dan lampu neon di bengkel vendor',
                ],
            ]],
        ]));

        // Outsource received with actual-cost adjustment.
        $receivedProduct = $this->firstAvailableProduct($code, [
            'Map Folder Perusahaan A4 (Ivory 310g)',
            'Neon Box Akrilik Custom',
        ]);
        $isMap = $receivedProduct->name === 'Map Folder Perusahaan A4 (Ivory 310g)';
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-OUT-RECV",
            'customer' => $this->customerByName('Kantor Kelurahan Cibadak', $branchIndex + 1),
            'created_at' => $anchorAt(10, 10),
            'deadline' => $this->anchor->copy()->addDays(2)->toDateString(),
            'status' => 2,
            'payment_method' => 'Transfer',
            'lines' => [[
                'product' => $receivedProduct,
                'material' => $isMap ? $this->materials['Ivory 310g A3+'] : null,
                'quantity' => $isMap ? 100 : 1,
                'design_mode' => $isMap ? 'file_ready' : 'design_service',
                'design_fee' => $isMap ? '0.00' : '50000.00',
                'design_status' => 2,
                'file_name' => 'map_folder_kelurahan.pdf',
                'outsource' => [
                    'status' => 'received',
                    'supplier' => $this->suppliers['Percetakan Offset Mitra Grafika'],
                    'cost' => '950000.00',
                    'actual_cost' => '900000.00',
                    'sent_at' => $anchorAt(10, 30),
                    'received_at' => $anchorAt(15, 0),
                    'notes' => 'Cetak offset dan finishing di vendor maklon',
                ],
            ]],
        ]));

        // Cancelled outsource on a cancelled invoice cleared by a 0.00% DP
        // override (legal per isPaymentClearedForProduction).
        $backdrop = $this->firstAvailableProduct($code, [
            'Backdrop Kain Satin / Spandex',
            'Poster & Banner Albatros Indoor',
            'Spanduk Flexi Korea 440g',
        ]);
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-OUT-CANCEL",
            'customer' => $this->customerByName('Dinas Komunikasi dan Informatika', $branchIndex),
            'created_at' => $anchorAt(10, 20),
            'deadline' => $this->anchor->copy()->addDays(3)->toDateString(),
            'status' => 3,
            'min_dp_override_percent' => '0.00',
            'min_dp_override_reason' => 'PO dinas dibatalkan sebelum pembayaran dilakukan',
            'min_dp_override_by' => $manager,
            'cancel' => [
                'fault' => null,
                'cancelled_at' => $anchorAt(16, 0),
                'by' => $manager,
                'reason' => 'Pesanan maklon dibatalkan pelanggan sebelum pembayaran',
            ],
            'lines' => [[
                'product' => $backdrop,
                'material' => $this->primaryMaterial($backdrop),
                'quantity' => 1,
                'width' => 3,
                'length' => 2.5,
                'design_mode' => 'design_service',
                'design_fee' => '50000.00',
                'design_status' => 2,
                'file_name' => 'backdrop_acara_dinas.pdf',
                'outsource' => [
                    'status' => 'cancelled',
                    'supplier' => $this->suppliers['Bengkel Reklame & Akrilik Jaya'],
                    'cost' => '1500000.00',
                    'sent_at' => $anchorAt(11, 0),
                    'notes' => 'PO backdrop dibatalkan sebelum produksi di vendor',
                ],
            ]],
        ]));

        // Unpaid cancellation.
        $stiker = $this->firstAvailableProduct($code, [
            'Stiker Chromo A3+ Print & Cut',
            'Stiker Vinyl A3+ Anti Air',
        ]);
        $stikerAttributes = $this->safeAttributes($code, $stiker->name, ['Kiss Cut (Half Cut Stiker)'], 100);
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-CAN-UNPAID",
            'customer' => $this->customerByName('Rizky Pratama', $branchIndex),
            'created_at' => $anchorAt(10, 30),
            'deadline' => $this->anchor->copy()->addDay()->toDateString(),
            'status' => 3,
            'cancel' => [
                'fault' => null,
                'cancelled_at' => $anchorAt(15, 0),
                'by' => $manager,
                'reason' => 'Pelanggan membatalkan pesanan sebelum membayar',
            ],
            'lines' => [[
                'product' => $stiker,
                'material' => $this->primaryMaterial($stiker),
                'quantity' => 100,
                'selected_attributes' => $stikerAttributes['selected'],
                'attribute_quantities' => $stikerAttributes['quantities'],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'stiker_label_produk.pdf',
                'order_status' => 0,
            ]],
        ]));

        // Customer-fault cancellation: DP forfeited, no refund row.
        $faultDate = $this->days >= 2 ? $this->anchor->copy()->subDay() : $this->anchor->copy();
        $poster = $this->firstAvailableProduct($code, [
            'Cetak Poster A3+ Art Carton 260g',
            'Cetak Brosur A4 Art Paper 150g',
        ]);
        $posterAttributes = $this->safeAttributes($code, $poster->name, ['Laminasi Glossy'], 25);
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-CAN-CUSTOMER",
            'customer' => $this->customerByName('Bambang Susilo', $branchIndex),
            'created_at' => $faultDate->copy()->setTime(9, 30),
            'deadline' => $faultDate->copy()->addDays(2)->toDateString(),
            'status' => 3,
            'payment_method' => 'Cash',
            'cancel' => [
                'fault' => 'customer_fault',
                'cancelled_at' => $faultDate->copy()->setTime(15, 0),
                'by' => $manager,
                'reason' => 'Pelanggan membatalkan pesanan tanpa kabar setelah DP masuk',
            ],
            'lines' => [[
                'product' => $poster,
                'material' => $this->primaryMaterial($poster),
                'quantity' => 25,
                'selected_attributes' => $posterAttributes['selected'],
                'attribute_quantities' => $posterAttributes['quantities'],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'poster_pentas_seni.pdf',
                'order_status' => 0,
            ]],
        ]));

        // Shop-fault cancellation with a Cash refund inside the closed-shift
        // window (anchor-1 when a closed shift exists, else the anchor day).
        $brosurA4 = $this->firstAvailableProduct($code, [
            'Cetak Brosur A4 Art Paper 150g',
            'Cetak Brosur A5 Art Paper 150g',
        ]);
        $brosurA4Attributes = $this->safeAttributes($code, $brosurA4->name, ['Lipat 2/3'], 250);
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-CAN-SHOP-CASH",
            'customer' => $this->customerByName('Putri Maharani', $branchIndex),
            'created_at' => $faultDate->copy()->setTime(10, 0),
            'deadline' => $faultDate->copy()->addDays(2)->toDateString(),
            'status' => 3,
            'payment_method' => 'Cash',
            'cancel' => [
                'fault' => 'shop_fault',
                'refund_method' => 'Cash',
                'cancelled_at' => $faultDate->copy()->setTime(16, 0),
                'by' => $manager,
                'reason' => 'Kesalahan warna cetak dari percetakan, dana pelanggan dikembalikan penuh',
            ],
            'lines' => [[
                'product' => $brosurA4,
                'material' => $this->primaryMaterial($brosurA4),
                'quantity' => 250,
                'sides' => 2,
                'selected_attributes' => $brosurA4Attributes['selected'],
                'attribute_quantities' => $brosurA4Attributes['quantities'],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'poster_pentas_seni.pdf',
                'order_status' => 0,
            ]],
        ]));

        // Shop-fault cancellation refunded by Transfer on the anchor day.
        // Kartu Nama may be the seeded soft-deleted product in this branch,
        // so resolve an active showcase product (never the trashed one).
        $kartu = $this->firstAvailableProduct($code, [
            'Kartu Nama 9x5.5cm (Box Isi 100)',
            'Cetak Brosur A5 Art Paper 150g',
            'Cetak Poster A3+ Art Carton 260g',
        ]);
        $kartuAttributes = $this->safeAttributes($code, $kartu->name, ['Laminasi Glossy'], 10);
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-CAN-SHOP-TRANSFER",
            'customer' => $this->customerByName('Dewi Anggraini', $branchIndex),
            'created_at' => $anchorAt(10, 40),
            'deadline' => $this->anchor->copy()->addDays(2)->toDateString(),
            'status' => 3,
            'payment_method' => 'Transfer',
            'cancel' => [
                'fault' => 'shop_fault',
                'refund_method' => 'Transfer',
                'cancelled_at' => $anchorAt(16, 30),
                'by' => $manager,
                'reason' => 'Hasil cetak buram dari percetakan, dana dikembalikan via transfer',
            ],
            'lines' => [[
                'product' => $kartu,
                'material' => $this->primaryMaterial($kartu),
                'quantity' => 10,
                'sides' => 2,
                'selected_attributes' => $kartuAttributes['selected'],
                'attribute_quantities' => $kartuAttributes['quantities'],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'kartu_nama_firma.pdf',
                'order_status' => 0,
            ]],
        ]));

        // Failed print order: usage + reversal + waste via the builder.
        $dtfAttributes = $this->safeAttributes($code, 'Cetak DTF Meter Lari 60cm', ['Potong Jadi / Sisir'], 2);
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-FAIL-ORDER",
            'customer' => $this->customerByName('Andi Wijaya', $branchIndex),
            'created_at' => $anchorAt(11, 0),
            'deadline' => $this->anchor->copy()->addDay()->toDateString(),
            'status' => 1,
            'payment_method' => 'Transfer',
            'lines' => [[
                'product' => $this->products[$code]['Cetak DTF Meter Lari 60cm'],
                'material' => $this->materials['DTF PET Film 60cm'],
                'quantity' => 2,
                'length' => 2,
                'selected_attributes' => $dtfAttributes['selected'],
                'attribute_quantities' => $dtfAttributes['quantities'],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'dtf_kaos_event.pdf',
                'order_status' => 3,
                'waste_on_fail' => 0.5,
                'fail_note' => 'Hasil cetak DTF buram dan retak, film terbuang',
            ]],
        ]));

        // Manual-price order with MANUAL_PRICE audit.
        $this->sales->createInvoice(array_merge($base, [
            'invoice_number' => "HUGE-{$code}-MANUAL-PRICE",
            'customer' => $this->customerByName('Siti Nurhaliza', $branchIndex),
            'created_at' => $anchorAt(12, 0),
            'deadline' => $this->anchor->copy()->addDays(2)->toDateString(),
            'status' => 2,
            'payment_method' => 'QRIS',
            'pickup_status' => 1,
            'pickup_date' => $anchorAt(17, 0),
            'lines' => [[
                'product' => $this->products[$code]['Mug Keramik Custom Press'],
                'variant' => 'Mug Putih Polos + Dus',
                'quantity' => 36,
                'is_manual_price' => true,
                'manual_unit_price' => '45000.00',
                'manual_cost' => '18000.00',
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'mug_souvenir_pernikahan.pdf',
                'order_status' => 2,
            ]],
        ]));

        // Standalone waste + legacy soft-deleted material waste.
        $this->inventory->recordWaste([
            'branch' => $branch,
            'material' => $this->materials['Flexi China 280g'],
            'quantity' => 2,
            'logged_at' => $anchorAt(15, 0),
            'operator' => $this->staffPick($code, 'production', $branchIndex),
            'designer' => $this->staffPick($code, 'designer', $branchIndex),
            'notes' => 'Sisa flexi china terbuang saat pergantian roll',
        ]);
        $this->inventory->recordWaste([
            'branch' => $branch,
            'material' => $this->materials['Flexi Frontlite 240g (Diskontinu)'],
            'quantity' => 2,
            'logged_at' => $anchorAt(15, 30),
            'operator' => $this->staffPick($code, 'production', $branchIndex),
            'designer' => $this->staffPick($code, 'designer', $branchIndex),
            'notes' => 'Sisa flexi era lama terbuang saat cleanup gudang',
        ]);

        $this->seedShowcaseTransfer($code, $branchIndex);
        $this->seedAnchorOpnames($code, $manager, $anchorAt);
    }

    private function seedShowcaseTransfer(string $code, int $branchIndex): void
    {
        $codes = self::BRANCH_CODES;
        $destinationCode = $codes[($branchIndex + 1) % count($codes)];
        $source = $this->branches[$code];
        $destination = $this->branches[$destinationCode];
        $material = $this->pickTransferMaterial($source, $destination);
        $manager = $this->staffPick($code, 'manager', 0);
        $status = ['received', 'in_transit', 'cancelled'][$branchIndex % 3];

        $spec = [
            'source_branch' => $source,
            'destination_branch' => $destination,
            'actor' => $manager,
            'sent_at' => $this->anchor->copy()->setTime(17, 0),
            'status' => $status,
            'transfer_number' => "HUGE-TRF-{$code}-SHOW",
            'notes' => 'Mutasi bahan antar cabang showcase',
            'items' => [['material' => $material, 'quantity' => 10]],
        ];

        if ($status === 'received') {
            $spec['received_at'] = $this->anchor->copy()->setTime(18, 0);
            $spec['received_by'] = $this->staffPick($destinationCode, 'manager', 0);
        } elseif ($status === 'cancelled') {
            $spec['cancelled_at'] = $this->anchor->copy()->setTime(18, 0);
            $spec['cancelled_by'] = $manager;
            $spec['cancel_reason'] = 'Kendaraan pengiriman tidak tersedia';
        }

        $this->inventory->seedStockTransfer($spec);
    }

    private function pickTransferMaterial(Branch $source, Branch $destination): Material
    {
        $preferred = [
            'HVS 80g A4',
            'Art Paper 150g A3+',
            'Flexi China 280g',
            'Kertas NCR 55g Folio',
            'Art Carton 260g A3+',
        ];
        $candidates = [...$preferred, ...array_keys($this->materialDefinitions)];

        foreach (array_unique($candidates) as $name) {
            if ($name === self::LOW_STOCK_MATERIAL || $name === 'Flexi Frontlite 240g (Diskontinu)') {
                continue;
            }
            $material = $this->materials[$name] ?? null;
            if ($material === null || $material->trashed()) {
                continue;
            }
            $sourceCost = Decimal::money(MaterialPricing::effective((string) $material->id, (string) $source->id)['cost']);
            $destinationCost = Decimal::money(MaterialPricing::effective((string) $material->id, (string) $destination->id)['cost']);
            if ($sourceCost !== $destinationCost) {
                continue;
            }
            $stock = (float) (MaterialBranchStock::query()
                ->where('branch_id', $source->id)
                ->where('material_id', $material->id)
                ->value('current_stock') ?? 0.0);
            if ($stock >= 20.0) {
                return $material;
            }
        }

        throw new InvalidArgumentException('No equal-cost transfer material available for '.$source->code);
    }

    private function seedAnchorOpnames(string $code, User $manager, \Closure $anchorAt): void
    {
        $branch = $this->branches[$code];

        $this->inventory->seedStockOpname([
            'branch' => $branch,
            'actor' => $manager,
            'status' => 'draft',
            'opname_number' => "HUGE-OPN-{$code}-DRAFT",
            'created_at' => $anchorAt(9, 0),
            'notes' => 'Opname hari ini belum selesai dihitung',
            'items' => [
                ['material' => $this->materials['Stiker Vinyl Ritrama Glossy'], 'physical_quantity' => '100.00', 'notes' => 'Sudah dihitung'],
                ['material' => $this->materials['Flexi Korea 440g'], 'notes' => 'Belum dihitung'],
            ],
        ]);

        $this->inventory->seedStockOpname([
            'branch' => $branch,
            'actor' => $manager,
            'status' => 'cancelled',
            'opname_number' => "HUGE-OPN-{$code}-CANCEL",
            'created_at' => $this->anchor->copy()->subDay()->setTime(10, 0),
            'cancelled_at' => $this->anchor->copy()->subDay()->setTime(11, 0),
            'notes' => 'Sesi opname dibatalkan karena jadwal padat',
            'items' => [
                ['material' => $this->materials['Art Carton 260g A3+'], 'physical_quantity' => '500.00'],
            ],
        ]);
    }

    private function seedShifts(): void
    {
        $closedCount = min(14, max(0, $this->days - 1));
        $closedDays = [];
        for ($offset = $closedCount; $offset >= 1; $offset--) {
            $closedDays[] = $this->anchor->copy()->subDays($offset);
        }

        $variances = [];
        if ($closedCount >= 1) {
            $variances[$this->anchor->copy()->subDay()->toDateString()] = [
                'amount' => '-5000.00',
                'note' => self::CLOSED_SHIFT_VARIANCE_NOTE,
            ];
        }
        if ($closedCount >= 5) {
            $variances[$this->anchor->copy()->subDays(5)->toDateString()] = [
                'amount' => '5000.00',
                'note' => self::CLOSED_SHIFT_OVERAGE_NOTE,
            ];
        }

        foreach (self::BRANCH_CODES as $code) {
            $branch = $this->branches[$code];
            $cashier = $this->staffPick($code, 'cashier', 0);
            $manager = $this->staffPick($code, 'manager', 0);

            if ($closedDays !== []) {
                $this->shifts->seedClosedShifts($branch, $cashier, $manager, $closedDays, '500000.00', $variances);
            }

            $this->shifts->seedOpenShift($branch, $cashier, $this->anchor->copy()->setTime(8, 0), '500000.00');
        }
    }

    /**
     * @param  list<string>  $names
     */
    private function firstAvailableProduct(string $code, array $names): Product
    {
        foreach ($names as $name) {
            $product = $this->products[$code][$name] ?? null;
            if ($product !== null && ! $product->trashed()) {
                return $product;
            }
        }

        throw new InvalidArgumentException("No available showcase product for branch {$code}.");
    }

    private function primaryMaterial(Product $product): ?Material
    {
        $definition = $this->productDefinitions[$product->name] ?? [];
        $materialNames = is_array($definition['materials'] ?? null) ? $definition['materials'] : [];
        if ($materialNames === []) {
            return null;
        }

        return $this->materials[(string) $materialNames[0]] ?? null;
    }

    private function customerByName(string $name, int $fallbackIndex): Customer
    {
        foreach ($this->customers as $customer) {
            if ($customer->name === $name) {
                return $customer;
            }
        }

        return $this->customers[$fallbackIndex % count($this->customers)];
    }

    /**
     * @param  list<string>  $requestedNames
     * @return array{selected: list<Attribute>, quantities: array<string, int>}
     */
    private function safeAttributes(string $code, string $productName, array $requestedNames, int $count): array
    {
        $selected = [];
        $quantities = [];

        foreach ($requestedNames as $name) {
            if ($this->simulation->isDeactivatedAttribute($code, $name)) {
                continue;
            }
            $attribute = $this->attributes[$code][$name] ?? null;
            if ($attribute === null || ! (bool) $attribute->is_active) {
                continue;
            }
            $selected[] = $attribute;
            $quantities[(string) $attribute->id] = $count;
        }

        return ['selected' => $selected, 'quantities' => $quantities];
    }
}
