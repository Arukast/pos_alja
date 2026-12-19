<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\MaterialBranchStock;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\QuotePricingService;
use App\Support\Decimal;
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

/**
 * Deterministic QA scenario (design §5.4): 11 users, the full realistic
 * catalog in BDG+JKT (SUB inactive branch row only), 18 invoices covering
 * every order/payment/outsource/cancellation/aging state, plus purchases,
 * transfers, opnames, waste, expenses, cashier shifts, and backup history.
 *
 * All writes delegate to the shared builders over one LedgerRecorder per
 * run (R5). Every purchase/return/void and stock transfer — including the
 * received JKT→BDG transfer that blends destination WAC — runs before any
 * invoice is priced, so seeded quote parity holds at the final branch
 * costs; ledger dates stay non-decreasing per (branch, material) because
 * invocation order follows the timeline dates.
 */
final class QaScenarioSeeder extends Seeder
{
    private const SIMULATION_SEED = 17;

    private const CLOSED_SHIFT_NOTE = 'Selisih kas Rp5.000 ditemukan saat tutup shift';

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
        $owner = null;

        DB::transaction(function () use ($anchor, &$owner): void {
            $ledger = new LedgerRecorder;
            $auditRecorder = new AuditRecorder;
            $auditLogger = new AuditLogger;

            $catalogBuilder = new CatalogBuilder($auditRecorder, $auditLogger);
            $branches = $catalogBuilder->seedBranches(['BDG', 'JKT', 'SUB']);
            $branches['SUB']->update(['is_active' => false]);

            $users = $this->seedUsers($branches);
            $owner = $users['qa.owner'];

            $simulation = new SeedSimulation(75, $anchor->toDateString(), self::SIMULATION_SEED);
            $catalog = $catalogBuilder->seedCatalog(
                ['BDG', 'JKT'],
                $anchor->copy()->subDays(75),
                $ledger,
                $simulation
            );
            $branches = $catalog['branches'];

            $inventory = new InventoryOpsBuilder($ledger, $auditRecorder, $auditLogger);
            $sales = new SalesInvoiceBuilder($ledger, $inventory, $auditRecorder, $auditLogger);
            $shifts = new CashierShiftBuilder($auditRecorder, $auditLogger);

            $this->seedInventoryOps($inventory, $branches, $users, $catalog, $anchor);
            $this->seedInvoices($sales, $branches, $users, $catalog, $anchor);
            $this->seedExpenses($shifts, $branches, $users, $anchor);
            $this->seedWasteAndOpnames($inventory, $branches, $users, $catalog, $anchor);
            $this->seedOrderStatusLogs($sales, $branches, $users);
            $this->seedShifts($shifts, $branches, $users, $anchor);
        });

        // Outside the transaction: BackupSetting::current() inside
        // BackupHistoryBuilder is not PostgreSQL-safe under an open
        // transaction (its unique-violation catch would abort it).
        (new BackupHistoryBuilder)->seed($owner, $anchor);

        $this->printLoginSummary();
    }

    private function printLoginSummary(): void
    {
        if (! isset($this->command)) {
            return;
        }

        $rows = User::query()->with('branch')->orderBy('username')->get()->map(
            static fn (User $user): array => [
                $user->username,
                $user->email,
                $user->role,
                $user->branch?->code ?? '-',
                'password',
            ]
        )->all();

        $this->command->table(['Username', 'Email', 'Role', 'Branch', 'Password'], $rows);
    }

    /**
     * @param  array<string, Branch>  $branches
     * @return array<string, User>
     */
    private function seedUsers(array $branches): array
    {
        $password = Hash::make('password');
        $users = [];

        foreach (PrintShopCatalog::qaUsers() as $definition) {
            $users[$definition['username']] = User::firstOrCreate(
                ['username' => $definition['username']],
                [
                    'name' => $definition['name'],
                    'email' => $definition['email'],
                    'role' => $definition['role'],
                    'branch_id' => $definition['branch_code'] === null ? null : $branches[$definition['branch_code']]->id,
                    'phone' => $definition['phone'],
                    'is_active' => $definition['is_active'],
                    'must_change_password' => $definition['must_change_password'],
                    'password' => $password,
                ]
            );
        }

        return $users;
    }

    /**
     * @param  array<string, mixed>  $catalog
     */
    private function customer(array $catalog, string $name): Customer
    {
        foreach ($catalog['customers'] as $customer) {
            if ($customer->name === $name) {
                return $customer;
            }
        }

        throw new \InvalidArgumentException("Unknown QA customer: {$name}");
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, User>  $users
     * @param  array<string, mixed>  $catalog
     */
    private function seedInventoryOps(InventoryOpsBuilder $inventory, array $branches, array $users, array $catalog, Carbon $anchor): void
    {
        $yesterday = $anchor->copy()->subDay();
        $bdg = $branches['BDG'];
        $jkt = $branches['JKT'];
        $materials = $catalog['materials'];
        $suppliers = $catalog['suppliers'];

        // BDG-0001: direct Cash, roll→m2 and rim→lembar conversions. Flexi
        // China is bought at 7280.00/m2 (global 6500.00 × 1.12 per m2 over
        // 224 m2/roll) so BDG WAC visibly blends before any invoice pricing.
        $inventory->seedPurchase([
            'branch' => $bdg,
            'actor' => $users['qa.manager.bdg'],
            'supplier' => $suppliers['PT Graha Flexi Indonesia'],
            'purchased_at' => $yesterday->copy()->setTime(8, 30),
            'payment_method' => 'Cash',
            'idempotency_key' => 'QA-PUR-BDG-0001',
            'notes' => 'Pembelian flexi dan HVS untuk stok cabang',
            'items' => [
                ['material' => $materials['Flexi China 280g'], 'purchase_quantity' => 1, 'unit_cost_per_purchase_unit' => '1630720.00'],
                ['material' => $materials['HVS 80g A4'], 'purchase_quantity' => 2, 'unit_cost_per_purchase_unit' => '60000.00'],
            ],
        ]);

        // BDG-0002: Tempo unpaid, 14-day supplier term, due in the future.
        $inventory->seedPurchase([
            'branch' => $bdg,
            'actor' => $users['qa.manager.bdg'],
            'supplier' => $suppliers['PT Graha Flexi Indonesia'],
            'purchased_at' => $yesterday->copy()->setTime(8, 40),
            'payment_method' => 'Tempo',
            'idempotency_key' => 'QA-PUR-BDG-0002',
            'notes' => 'Pembelian flexi korea tempo 14 hari',
            'items' => [
                ['material' => $materials['Flexi Korea 440g'], 'purchase_quantity' => 1, 'unit_cost_per_purchase_unit' => '2400000.00'],
            ],
        ]);

        // BDG-0003: Tempo partial with one supplier payment, then a return.
        $tempoPartial = $inventory->seedPurchase([
            'branch' => $bdg,
            'actor' => $users['qa.manager.bdg'],
            'supplier' => $suppliers['PT Kertas Nusantara Abadi'],
            'purchased_at' => $yesterday->copy()->setTime(8, 50),
            'payment_method' => 'Tempo',
            'idempotency_key' => 'QA-PUR-BDG-0003',
            'paid_amount' => '1400000.00',
            'payment_at' => $yesterday->copy()->setTime(9, 5),
            'payment_method_for_payment' => 'Transfer',
            'notes' => 'Pembelian art paper tempo sebagian dibayar',
            'items' => [
                ['material' => $materials['Art Paper 150g A3+'], 'purchase_quantity' => 4, 'unit_cost_per_purchase_unit' => '700000.00'],
            ],
        ]);

        $inventory->seedPurchaseReturn(
            $tempoPartial,
            [['material' => $materials['Art Paper 150g A3+'], 'quantity' => 100]],
            $users['qa.manager.bdg'],
            $yesterday->copy()->setTime(9, 30),
            'Material cacat dari pemasok',
            'Retur 100 lembar Art Paper cacat tepi'
        );

        // BDG-0004: direct Transfer purchase voided the same morning.
        $inventory->seedPurchase([
            'branch' => $bdg,
            'actor' => $users['qa.manager.bdg'],
            'supplier' => $suppliers['PT Tinta Warna Digital'],
            'purchased_at' => $yesterday->copy()->setTime(9, 40),
            'payment_method' => 'Transfer',
            'idempotency_key' => 'QA-PUR-BDG-0004',
            'notes' => 'Pembelian stiker vinil yang kemudian dibatalkan',
            'items' => [
                ['material' => $materials['Stiker Vinyl Ritrama Glossy'], 'purchase_quantity' => 1, 'unit_cost_per_purchase_unit' => '889000.00'],
            ],
            'void' => [
                'reason' => 'Salah input jumlah roll',
                'voided_at' => $yesterday->copy()->setTime(10, 0),
                'voided_by' => $users['qa.manager.bdg'],
            ],
        ]);

        // JKT-0001: direct QRIS rim conversion.
        $inventory->seedPurchase([
            'branch' => $jkt,
            'actor' => $users['qa.manager.jkt'],
            'supplier' => $suppliers['PT Kertas Nusantara Abadi'],
            'purchased_at' => $yesterday->copy()->setTime(8, 35),
            'payment_method' => 'QRIS',
            'idempotency_key' => 'QA-PUR-JKT-0001',
            'notes' => 'Pembelian kertas NCR untuk stok cabang Jakarta',
            'items' => [
                ['material' => $materials['Kertas NCR 55g Folio'], 'purchase_quantity' => 4, 'unit_cost_per_purchase_unit' => '125000.00'],
            ],
        ]);

        // QA-TRF-0001: received JKT→BDG; blends BDG Flexi China WAC after
        // the BDG purchase above and before QA-BDG-0001 is priced.
        $inventory->seedStockTransfer([
            'source_branch' => $jkt,
            'destination_branch' => $bdg,
            'actor' => $users['qa.manager.jkt'],
            'sent_at' => $yesterday->copy()->setTime(9, 10),
            'received_at' => $yesterday->copy()->setTime(11, 0),
            'received_by' => $users['qa.manager.bdg'],
            'status' => 'received',
            'transfer_number' => 'QA-TRF-0001',
            'notes' => 'Mutasi flexi china dari Jakarta ke Bandung',
            'items' => [
                ['material' => $materials['Flexi China 280g'], 'quantity' => 100],
            ],
        ]);

        // QA-TRF-0002: in transit BDG→JKT.
        $inventory->seedStockTransfer([
            'source_branch' => $bdg,
            'destination_branch' => $jkt,
            'actor' => $users['qa.manager.bdg'],
            'sent_at' => $yesterday->copy()->setTime(9, 20),
            'status' => 'in_transit',
            'transfer_number' => 'QA-TRF-0002',
            'notes' => 'Mutasi art paper dari Bandung ke Jakarta',
            'items' => [
                ['material' => $materials['Art Paper 150g A3+'], 'quantity' => 250],
            ],
        ]);

        // QA-TRF-0003: cancelled JKT→BDG with reversal back to Jakarta.
        $inventory->seedStockTransfer([
            'source_branch' => $jkt,
            'destination_branch' => $bdg,
            'actor' => $users['qa.manager.jkt'],
            'sent_at' => $yesterday->copy()->setTime(9, 15),
            'cancelled_at' => $anchor->copy()->setTime(8, 30),
            'cancelled_by' => $users['qa.manager.jkt'],
            'cancel_reason' => 'Kendaraan pengiriman tidak tersedia',
            'status' => 'cancelled',
            'transfer_number' => 'QA-TRF-0003',
            'notes' => 'Mutasi HVS yang dibatalkan',
            'items' => [
                ['material' => $materials['HVS 80g A4'], 'quantity' => 500],
            ],
        ]);
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, User>  $users
     * @param  array<string, mixed>  $catalog
     */
    private function seedInvoices(SalesInvoiceBuilder $sales, array $branches, array $users, array $catalog, Carbon $anchor): void
    {
        $bdg = $branches['BDG'];
        $jkt = $branches['JKT'];
        $productsBdg = $catalog['products']['BDG'];
        $productsJkt = $catalog['products']['JKT'];
        $materials = $catalog['materials'];
        $designerBdg = $users['qa.designer1.bdg'];
        $cashierBdg = $users['qa.cashier.bdg'];
        $operatorBdg = $users['qa.production.bdg'];
        $managerBdg = $users['qa.manager.bdg'];

        $base = [
            'branch' => $bdg,
            'designer' => $designerBdg,
            'cashier' => $cashierBdg,
            'operator' => $operatorBdg,
            'priority' => 1,
            'discount' => '0.00',
            'status' => 0,
        ];

        // Aged receivables first (order_status 0 writes zero ledger rows;
        // all WAC purchases/transfers above already ran).
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0017',
            'customer' => $this->customer($catalog, 'Yayasan Rahmat Ilmu'),
            'created_at' => $anchor->copy()->subDays(70)->setTime(9, 0),
            'deadline' => $anchor->copy()->subDays(67)->toDateString(),
            'lines' => [[
                'product' => $productsBdg['ID Card PVC + Tali Lanyard Printing'],
                'material' => $materials['PVC ID Card Sheet 0.76mm'],
                'variant' => 'Lanyard 2 Sisi + Stopper',
                'quantity' => 50,
                'selected_attributes' => ['Laminasi Glossy'],
                'attribute_quantities' => ['Laminasi Glossy' => 50],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'kartu_peserta_seminar.pdf',
                'order_status' => 0,
            ]],
        ]));

        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0016',
            'customer' => $this->customer($catalog, 'Universitas Bangsa'),
            'created_at' => $anchor->copy()->subDays(42)->setTime(9, 0),
            'deadline' => $anchor->copy()->subDays(35)->toDateString(),
            'follow_up' => true,
            'follow_up_note' => 'Sudah ditagih ke bagian keuangan sekolah, menunggu pencairan dana BOS',
            'lines' => [[
                'product' => $productsBdg['Buku Modul / Laporan A5'],
                'material' => $materials['HVS 80g A4'],
                'quantity' => 20,
                'sides' => 2,
                'page_count' => 40,
                'selected_attributes' => ['Jilid Spiral Kawat'],
                'attribute_quantities' => ['Jilid Spiral Kawat' => 20],
                'design_mode' => 'design_service',
                'design_fee' => '50000.00',
                'design_status' => 1,
                'file_name' => 'buku_modul_siswa.pdf',
                'order_status' => 0,
            ]],
        ]));

        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0015',
            'customer' => $this->customer($catalog, 'Sekolah Pelita Bangsa'),
            'created_at' => $anchor->copy()->subDays(15)->setTime(9, 0),
            'deadline' => $anchor->copy()->subDays(13)->toDateString(),
            'follow_up' => true,
            'follow_up_note' => 'Sudah diingatkan via WhatsApp, pelanggan meminta nota diterbitkan terlebih dahulu',
            'lines' => [[
                'product' => $productsBdg['Nota NCR 2 Ply (Buku Isi 50 Set)'],
                'material' => $materials['Kertas NCR 55g Folio'],
                'quantity' => 30,
                'selected_attributes' => ['Perforasi & Numerator'],
                'attribute_quantities' => ['Perforasi & Numerator' => 30],
                'design_mode' => 'file_ready',
                'design_fee' => '0.00',
                'design_status' => 2,
                'file_name' => 'nota_ncr_2ply.pdf',
                'order_status' => 0,
            ]],
        ]));

        $yesterday = $anchor->copy()->subDay();

        // QA-BDG-0009: paid direct settlement, Express, variant kaos.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0009',
            'customer' => $this->customer($catalog, 'Dewi Anggraini'),
            'created_at' => $yesterday->copy()->setTime(9, 0),
            'deadline' => $anchor->toDateString(),
            'priority' => 3,
            'status' => 2,
            'payment_method' => 'Cash',
            'lines' => [[
                'product' => $productsBdg['Kaos Custom Sablon DTF'],
                'variant' => 'Ukuran L / XL',
                'quantity' => 24,
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'kaos_gathering_komunitas.pdf',
                'order_status' => 2,
            ]],
        ]));

        // QA-BDG-0014: shop_fault cancel, Cash DP refunded yesterday inside
        // the closed-shift window.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0014',
            'customer' => $this->customer($catalog, 'Putri Maharani'),
            'created_at' => $yesterday->copy()->setTime(9, 30),
            'deadline' => $anchor->toDateString(),
            'status' => 3,
            'payment_method' => 'Cash',
            'cancel' => [
                'fault' => 'shop_fault',
                'refund_method' => 'Cash',
                'cancelled_at' => $yesterday->copy()->setTime(16, 0),
                'by' => $managerBdg,
                'reason' => 'Kesalahan warna cetak dari percetakan, dana pelanggan dikembalikan penuh',
            ],
            'lines' => [[
                'product' => $productsBdg['Cetak Poster A3+ Art Carton 260g'],
                'material' => $materials['Art Carton 260g A3+'],
                'quantity' => 25,
                'selected_attributes' => ['Laminasi Glossy'],
                'attribute_quantities' => ['Laminasi Glossy' => 25],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'poster_pentas_seni.pdf',
                'order_status' => 0,
            ]],
        ]));

        // QA-BDG-0010: paid DP (Cash) + settlement (Transfer), picked up,
        // GoSend delivery with discount. The explicit plan amounts are
        // derived from the same quote/priority math the builder applies,
        // at final (post-WAC) branch costs.
        $grandTotal = $this->qa0010GrandTotal($bdg, $catalog);
        $dpAmount = Decimal::money(round((float) $grandTotal * 0.6, 2));
        $settlementAmount = Decimal::subtract($grandTotal, $dpAmount);

        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0010',
            'customer' => $this->customer($catalog, 'PT Grafika Media Abadi'),
            'created_at' => $yesterday->copy()->setTime(10, 0),
            'deadline' => $anchor->toDateString(),
            'status' => 2,
            'discount' => '20000.00',
            'pickup_status' => 1,
            'pickup_date' => $yesterday->copy()->setTime(16, 0),
            'delivery' => [
                'method' => 'delivery',
                'fee' => '25000.00',
                'courier' => 'GoSend Instant',
                'tracking_number' => 'GS-QA-BDG-0010',
                'address' => 'Jl. Asia Afrika No. 8, Bandung',
            ],
            'payments' => [
                ['type' => 'down_payment', 'amount' => $dpAmount, 'payment_method' => 'Cash', 'created_at' => $yesterday->copy()->setTime(10, 5), 'cashier' => $cashierBdg],
                ['type' => 'settlement', 'amount' => $settlementAmount, 'payment_method' => 'Transfer', 'created_at' => $yesterday->copy()->setTime(15, 0), 'cashier' => $cashierBdg],
            ],
            'lines' => [[
                'product' => $productsBdg['Kartu Nama 9x5.5cm (Box Isi 100)'],
                'material' => $materials['Art Carton 260g A3+'],
                'quantity' => 10,
                'sides' => 2,
                'selected_attributes' => ['Laminasi Glossy'],
                'attribute_quantities' => ['Laminasi Glossy' => 10],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'kartu_nama_firma.pdf',
                'order_status' => 2,
            ], [
                'product' => $productsBdg['Stempel Flash Otomatis'],
                'variant' => 'Sedang',
                'quantity' => 2,
                'design_mode' => 'file_ready',
                'design_fee' => '0.00',
                'design_status' => 2,
                'file_name' => 'stempel_firma.pdf',
                'order_status' => 2,
            ]],
        ]));

        // QA-BDG-0011: paid picked-up manual-price Mug line.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0011',
            'customer' => $this->customer($catalog, 'Siti Nurhaliza'),
            'created_at' => $yesterday->copy()->setTime(11, 0),
            'deadline' => $anchor->toDateString(),
            'status' => 2,
            'payment_method' => 'QRIS',
            'pickup_status' => 1,
            'pickup_date' => $yesterday->copy()->setTime(17, 0),
            'lines' => [[
                'product' => $productsBdg['Mug Keramik Custom Press'],
                'variant' => 'Mug Putih Polos + Dus',
                'quantity' => 36,
                'is_manual_price' => true,
                'manual_unit_price' => '45000.00',
                'manual_cost' => '18000.00',
                'design_mode' => 'design_service',
                'design_fee' => '15000.00',
                'design_status' => 2,
                'file_name' => 'mug_souvenir_pernikahan.pdf',
                'order_status' => 2,
            ]],
        ]));

        $todayAt = static fn (int $minutes): Carbon => $anchor->copy()->setTime(9, 0)->addMinutes($minutes);

        // QA-BDG-0001: unpaid, design pending, Spanduk Flexi China.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0001',
            'customer' => $this->customer($catalog, 'PT Nusantara Jaya'),
            'created_at' => $todayAt(0),
            'deadline' => $anchor->copy()->addDays(2)->toDateString(),
            'lines' => [[
                'product' => $productsBdg['Spanduk Flexi China 280g'],
                'material' => $materials['Flexi China 280g'],
                'quantity' => 2,
                'width' => 3,
                'length' => 1,
                'selected_attributes' => ['Mata Ayam', 'Laminasi Glossy'],
                'attribute_quantities' => ['Mata Ayam' => 8, 'Laminasi Glossy' => 6],
                'design_mode' => 'design_service',
                'design_fee' => '35000.00',
                'design_status' => 0,
                'file_name' => 'spanduk_grand_opening_toko.cdr',
                'order_status' => 0,
            ]],
        ]));

        // QA-BDG-0002: unpaid with 0.00% DP override, in design (designer1).
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0002',
            'customer' => $this->customer($catalog, 'Sekolah Cendekia'),
            'created_at' => $todayAt(10),
            'deadline' => $anchor->copy()->addDays(7)->toDateString(),
            'min_dp_override_percent' => '0.00',
            'min_dp_override_reason' => 'PO korporat dari sekolah, pembayaran menyusul setelah invoice terbit',
            'min_dp_override_by' => $managerBdg,
            'lines' => [[
                'product' => $productsBdg['Company Profile / Katalog A4'],
                'material' => $materials['Art Paper 150g A3+'],
                'quantity' => 10,
                'sides' => 2,
                'page_count' => 24,
                'selected_attributes' => ['Jilid Lem Panas'],
                'attribute_quantities' => ['Jilid Lem Panas' => 10],
                'design_mode' => 'design_service',
                'design_fee' => '75000.00',
                'design_status' => 1,
                'file_name' => 'company_profile_katalog.pdf',
                'order_status' => 0,
            ]],
        ]));

        // QA-BDG-0003: DP pending, X-Banner frame, Kilat flat (BDG).
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0003',
            'customer' => $this->customer($catalog, 'CV Mandiri Sejahtera'),
            'created_at' => $todayAt(20),
            'deadline' => $anchor->copy()->addDay()->toDateString(),
            'status' => 1,
            'priority' => 2,
            'payment_method' => 'Cash',
            'lines' => [[
                'product' => $productsBdg['X-Banner Standar + Cetak'],
                'material' => $materials['Flexi China 280g'],
                'quantity' => 5,
                'selected_attributes' => ['Rangka X-Banner Fiber 60x160'],
                'attribute_quantities' => ['Rangka X-Banner Fiber 60x160' => 5],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'xbanner_promo_toko.pdf',
                'order_status' => 0,
            ]],
        ]));

        // QA-BDG-0004: DP pending file_ready, Brosur A5 fixed tier double-sided.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0004',
            'customer' => $this->customer($catalog, 'Rizky Pratama'),
            'designer' => $users['qa.designer2.bdg'],
            'created_at' => $todayAt(30),
            'deadline' => $anchor->copy()->addDay()->toDateString(),
            'status' => 1,
            'payment_method' => 'Transfer',
            'lines' => [[
                'product' => $productsBdg['Cetak Brosur A5 Art Paper 150g'],
                'material' => $materials['Art Paper 150g A3+'],
                'quantity' => 500,
                'sides' => 2,
                'selected_attributes' => ['Lipat 2/3'],
                'attribute_quantities' => ['Lipat 2/3' => 500],
                'design_mode' => 'file_ready',
                'design_fee' => '0.00',
                'design_status' => 2,
                'file_name' => 'brosur_ppdb_sekolah.pdf',
                'order_status' => 0,
            ]],
        ]));

        // QA-BDG-0005: DP processing, sticker meter lari kiss-cut + laminasi.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0005',
            'customer' => $this->customer($catalog, 'PT Batik Arum Nusantara'),
            'created_at' => $todayAt(40),
            'deadline' => $anchor->copy()->addDay()->toDateString(),
            'status' => 1,
            'payment_method' => 'Cash',
            'lines' => [[
                'product' => $productsBdg['Stiker Vinyl Ritrama Meter Lari (1.27m)'],
                'material' => $materials['Stiker Vinyl Ritrama Glossy'],
                'quantity' => 2,
                'length' => 3,
                'selected_attributes' => ['Kiss Cut (Half Cut Stiker)', 'Laminasi Glossy'],
                'attribute_quantities' => ['Kiss Cut (Half Cut Stiker)' => 2, 'Laminasi Glossy' => 6],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'stiker_vinyl_kemasan_kopi.pdf',
                'order_status' => 1,
            ]],
        ]));

        // QA-BDG-0006: DP failed DTF meter lari, reversal + waste.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0006',
            'customer' => $this->customer($catalog, 'Andi Wijaya'),
            'created_at' => $todayAt(50),
            'deadline' => $anchor->copy()->addDay()->toDateString(),
            'status' => 1,
            'payment_method' => 'QRIS',
            'lines' => [[
                'product' => $productsBdg['Cetak DTF Meter Lari 60cm'],
                'material' => $materials['DTF PET Film 60cm'],
                'quantity' => 2,
                'length' => 2,
                'selected_attributes' => ['Potong Jadi / Sisir'],
                'attribute_quantities' => ['Potong Jadi / Sisir' => 2],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'dtf_kaos_event.pdf',
                'order_status' => 3,
                'waste_on_fail' => 0.5,
                'fail_note' => 'Hasil cetak DTF buram dan retak, film terbuang',
            ]],
        ]));

        // QA-BDG-0007: DP outsource at_vendor (Neon Box to Bengkel Reklame).
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0007',
            'customer' => $this->customer($catalog, 'PT Sinar Kemasan Indonesia'),
            'created_at' => $todayAt(60),
            'deadline' => $anchor->copy()->addDays(3)->toDateString(),
            'status' => 1,
            'payment_method' => 'Transfer',
            'lines' => [[
                'product' => $productsBdg['Neon Box Akrilik Custom'],
                'quantity' => 1,
                'design_mode' => 'design_service',
                'design_fee' => '100000.00',
                'design_status' => 2,
                'file_name' => 'neon_box_toko.pdf',
                'outsource' => [
                    'status' => 'at_vendor',
                    'supplier' => $catalog['suppliers']['Bengkel Reklame & Akrilik Jaya'],
                    'cost' => '380000.00',
                    'sent_at' => $todayAt(90),
                    'notes' => 'Pembuatan rangka akrilik dan lampu neon di bengkel Gresik',
                ],
            ]],
        ]));

        // QA-BDG-0008: paid outsource received (Map Folder to Mitra Grafika).
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0008',
            'customer' => $this->customer($catalog, 'Kantor Kelurahan Cibadak'),
            'created_at' => $todayAt(70),
            'deadline' => $anchor->copy()->addDays(2)->toDateString(),
            'status' => 2,
            'payment_method' => 'Transfer',
            'lines' => [[
                'product' => $productsBdg['Map Folder Perusahaan A4 (Ivory 310g)'],
                'material' => $materials['Ivory 310g A3+'],
                'quantity' => 100,
                'design_mode' => 'file_ready',
                'design_fee' => '0.00',
                'design_status' => 2,
                'file_name' => 'map_folder_kelurahan.pdf',
                'outsource' => [
                    'status' => 'received',
                    'supplier' => $catalog['suppliers']['Percetakan Offset Mitra Grafika'],
                    'cost' => '950000.00',
                    'actual_cost' => '900000.00',
                    'sent_at' => $todayAt(80),
                    'received_at' => $todayAt(240),
                    'notes' => 'Cetak offset dan pond map folder di Yogyakarta',
                ],
            ]],
        ]));

        // QA-BDG-0012: cancelled unpaid outsourced line. The 0.00% DP
        // override makes payment-clearance legal without any payment.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0012',
            'customer' => $this->customer($catalog, 'Dinas Komunikasi dan Informatika'),
            'created_at' => $todayAt(80),
            'deadline' => $anchor->copy()->addDays(3)->toDateString(),
            'status' => 3,
            'min_dp_override_percent' => '0.00',
            'min_dp_override_reason' => 'PO dinas dibatalkan sebelum pembayaran dilakukan',
            'min_dp_override_by' => $managerBdg,
            'cancel' => [
                'fault' => null,
                'cancelled_at' => $todayAt(300),
                'by' => $managerBdg,
                'reason' => 'Pesanan maklon dibatalkan pelanggan sebelum pembayaran',
            ],
            'lines' => [[
                'product' => $productsBdg['Backdrop Kain Satin / Spandex'],
                'material' => $materials['Kain Satin / Spandex Backdrop'],
                'quantity' => 1,
                'width' => 3,
                'length' => 2.5,
                'design_mode' => 'design_service',
                'design_fee' => '50000.00',
                'design_status' => 2,
                'file_name' => 'backdrop_acara_dinas.pdf',
                'outsource' => [
                    'status' => 'cancelled',
                    'supplier' => $catalog['suppliers']['Bengkel Reklame & Akrilik Jaya'],
                    'cost' => '1500000.00',
                    'sent_at' => $todayAt(100),
                    'notes' => 'PO backdrop dibatalkan sebelum produksi di vendor',
                ],
            ]],
        ]));

        // QA-BDG-0013: cancelled customer_fault, DP forfeited, no refund.
        $sales->createInvoice(array_merge($base, [
            'invoice_number' => 'QA-BDG-0013',
            'customer' => $this->customer($catalog, 'Bambang Susilo'),
            'created_at' => $todayAt(90),
            'deadline' => $anchor->copy()->addDays(2)->toDateString(),
            'status' => 3,
            'payment_method' => 'Cash',
            'cancel' => [
                'fault' => 'customer_fault',
                'cancelled_at' => $todayAt(360),
                'by' => $managerBdg,
                'reason' => 'Pelanggan membatalkan pesanan tanpa kabar setelah DP masuk',
            ],
            'lines' => [[
                'product' => $productsBdg['Stiker Chromo A3+ Print & Cut'],
                'material' => $materials['Stiker Chromo Bontax A3+'],
                'quantity' => 100,
                'selected_attributes' => ['Kiss Cut (Half Cut Stiker)'],
                'attribute_quantities' => ['Kiss Cut (Half Cut Stiker)' => 100],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'stiker_chromo_label.pdf',
                'order_status' => 0,
            ]],
        ]));

        // QA-JKT-0001: paid Jakarta invoice, percent Kilat fee.
        $sales->createInvoice([
            'branch' => $jkt,
            'invoice_number' => 'QA-JKT-0001',
            'customer' => $this->customer($catalog, 'SMK Negeri 4 Jakarta'),
            'designer' => $users['qa.designer.jkt'],
            'cashier' => $users['qa.cashier.jkt'],
            'operator' => $users['qa.production.jkt'],
            'created_at' => $todayAt(100),
            'deadline' => $anchor->copy()->addDay()->toDateString(),
            'priority' => 2,
            'discount' => '0.00',
            'status' => 2,
            'payment_method' => 'Transfer',
            'lines' => [[
                'product' => $productsJkt['Cetak Brosur A4 Art Paper 150g'],
                'material' => $materials['Art Paper 150g A3+'],
                'quantity' => 250,
                'sides' => 2,
                'selected_attributes' => ['Potong Jadi / Sisir'],
                'attribute_quantities' => ['Potong Jadi / Sisir' => 250],
                'design_mode' => 'design_service',
                'design_fee' => '25000.00',
                'design_status' => 2,
                'file_name' => 'brosur_pendaftaran_siswa.pdf',
                'order_status' => 2,
            ]],
        ]);
    }

    /**
     * Grand total for QA-BDG-0010 computed with the exact quote parameters
     * SalesInvoiceBuilder will use (same branch costs: every purchase and
     * the received transfer already ran), so the explicit DP + settlement
     * plan sums to the builder's grand total.
     *
     * @param  array<string, mixed>  $catalog
     */
    private function qa0010GrandTotal(Branch $bdg, array $catalog): string
    {
        $customer = $this->customer($catalog, 'PT Grafika Media Abadi');
        $materials = $catalog['materials'];
        $products = $catalog['products']['BDG'];
        $laminasi = $catalog['attributes']['BDG']['Laminasi Glossy'];
        $stempelVariant = ProductVariant::query()
            ->where('product_id', $products['Stempel Flash Otomatis']->id)
            ->where('name', 'Sedang')
            ->sole();

        $pricing = new QuotePricingService;

        $kartu = $pricing->calculate([
            'product_id' => $products['Kartu Nama 9x5.5cm (Box Isi 100)']->id,
            'material_id' => $materials['Art Carton 260g A3+']->id,
            'branch_id' => $bdg->id,
            'customer_type' => $customer->type ?: 'Reguler',
            'quantity' => 10,
            'width' => 0.0,
            'length' => 0.0,
            'selected_attributes' => [$laminasi->id],
            'attribute_quantities' => [$laminasi->id => 10],
            'variant_id' => null,
            'sides' => 2,
            'page_count' => null,
        ]);

        $stempel = $pricing->calculate([
            'product_id' => $products['Stempel Flash Otomatis']->id,
            'material_id' => null,
            'branch_id' => $bdg->id,
            'customer_type' => $customer->type ?: 'Reguler',
            'quantity' => 2,
            'width' => 0.0,
            'length' => 0.0,
            'selected_attributes' => [],
            'attribute_quantities' => [],
            'variant_id' => $stempelVariant->id,
            'sides' => null,
            'page_count' => null,
        ]);

        $itemsSubtotal = Decimal::add(Decimal::money($kartu['subtotal']), '25000.00');
        $itemsSubtotal = Decimal::add($itemsSubtotal, Decimal::money($stempel['subtotal']));

        $priorityFee = Decimal::money(PriorityPricing::forInvoice($bdg, 1, (float) $itemsSubtotal)['priority_fee']);

        return Decimal::subtract(
            Decimal::add(Decimal::add($itemsSubtotal, $priorityFee), '25000.00'),
            '20000.00'
        );
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, User>  $users
     */
    private function seedExpenses(CashierShiftBuilder $shifts, array $branches, array $users, Carbon $anchor): void
    {
        $yesterday = $anchor->copy()->subDay();
        $bdg = $branches['BDG'];
        $jkt = $branches['JKT'];
        $cashierBdg = $users['qa.cashier.bdg'];
        $cashierJkt = $users['qa.cashier.jkt'];
        $managerBdg = $users['qa.manager.bdg'];

        $yesterdayExpenses = [
            ['category' => 'Utilities', 'description' => 'Listrik dan air studio percetakan', 'amount' => '150000.00', 'payment_method' => 'Cash', 'created_at_time' => '12:00'],
            ['category' => 'Supplies', 'description' => 'Pembelian tinta dan kertas operasional', 'amount' => '450000.00', 'payment_method' => 'Transfer', 'created_at_time' => '12:30'],
            ['category' => 'Transport', 'description' => 'Bensin dan tol kurir pengiriman', 'amount' => '75000.00', 'payment_method' => 'Cash', 'created_at_time' => '13:00'],
            ['category' => 'Office', 'description' => 'ATK dan perlengkapan kebersihan kantor', 'amount' => '125000.00', 'payment_method' => 'QRIS', 'created_at_time' => '13:30'],
            ['category' => 'Marketing', 'description' => 'Iklan media sosial dan promosi cabang', 'amount' => '300000.00', 'payment_method' => 'QRIS', 'created_at_time' => '14:00'],
            ['category' => 'Maintenance', 'description' => 'Servis rutin printer outdoor dan mesin potong', 'amount' => '200000.00', 'payment_method' => 'Cash', 'created_at_time' => '14:30'],
        ];

        foreach ($yesterdayExpenses as $expense) {
            $shifts->seedExpense([
                'branch' => $bdg,
                'incurred_at' => $yesterday,
                'created_at_time' => $expense['created_at_time'],
                'category' => $expense['category'],
                'description' => $expense['description'],
                'amount' => $expense['amount'],
                'payment_method' => $expense['payment_method'],
                'cashier' => $cashierBdg,
            ]);
        }

        // Monthly Salary/Rent backdated a month so the 15-day reporting
        // window stays focused on operational days; both fall inside the
        // 70-day report window used by the QA report test.
        $shifts->seedExpense([
            'branch' => $bdg,
            'incurred_at' => $anchor->copy()->subDays(30),
            'created_at_time' => '10:00',
            'category' => 'Salary',
            'description' => 'Gaji karyawan bulanan',
            'amount' => '8500000.00',
            'payment_method' => 'Transfer',
            'cashier' => $cashierBdg,
        ]);

        $shifts->seedExpense([
            'branch' => $bdg,
            'incurred_at' => $anchor->copy()->subDays(30),
            'created_at_time' => '10:30',
            'category' => 'Rent',
            'description' => 'Sewa tempat cabang bulanan',
            'amount' => '4500000.00',
            'payment_method' => 'Transfer',
            'cashier' => $cashierBdg,
        ]);

        $shifts->seedExpense([
            'branch' => $bdg,
            'incurred_at' => $anchor,
            'created_at_time' => '11:00',
            'category' => 'Other',
            'description' => 'Biaya operasional lainnya',
            'amount' => '150000.00',
            'payment_method' => 'Cash',
            'cashier' => $cashierBdg,
        ]);

        $shifts->seedExpense([
            'branch' => $bdg,
            'incurred_at' => $yesterday,
            'created_at_time' => '15:00',
            'category' => 'Marketing',
            'description' => 'Iklan media sosial salah input',
            'amount' => '75000.00',
            'payment_method' => 'Cash',
            'cashier' => $cashierBdg,
            'voided_at' => $yesterday->copy()->setTime(16, 0),
            'voided_by' => $managerBdg,
            'void_reason' => 'Salah input nominal iklan',
        ]);

        $shifts->seedExpense([
            'branch' => $jkt,
            'incurred_at' => $yesterday,
            'created_at_time' => '12:00',
            'category' => 'Utilities',
            'description' => 'Listrik dan air studio percetakan',
            'amount' => '175000.00',
            'payment_method' => 'Cash',
            'cashier' => $cashierJkt,
        ]);

        $shifts->seedExpense([
            'branch' => $jkt,
            'incurred_at' => $anchor,
            'created_at_time' => '11:30',
            'category' => 'Supplies',
            'description' => 'Pembelian tinta dan kertas operasional',
            'amount' => '300000.00',
            'payment_method' => 'Transfer',
            'cashier' => $cashierJkt,
        ]);
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, User>  $users
     * @param  array<string, mixed>  $catalog
     */
    private function seedWasteAndOpnames(InventoryOpsBuilder $inventory, array $branches, array $users, array $catalog, Carbon $anchor): void
    {
        $bdg = $branches['BDG'];
        $managerBdg = $users['qa.manager.bdg'];
        $materials = $catalog['materials'];

        $inventory->recordWaste([
            'branch' => $bdg,
            'material' => $materials['Flexi Frontlite 240g (Diskontinu)'],
            'quantity' => 2,
            'logged_at' => $anchor->copy()->setTime(15, 0),
            'operator' => $users['qa.production.bdg'],
            'designer' => $users['qa.designer1.bdg'],
            'notes' => 'Sisa flexi era lama terbuang saat cleanup gudang',
        ]);

        $artPaperStock = (float) MaterialBranchStock::query()
            ->where('branch_id', $bdg->id)
            ->where('material_id', $materials['Art Paper 150g A3+']->id)
            ->value('current_stock');
        $hvsStock = (float) MaterialBranchStock::query()
            ->where('branch_id', $bdg->id)
            ->where('material_id', $materials['HVS 80g A4']->id)
            ->value('current_stock');

        $inventory->seedStockOpname([
            'branch' => $bdg,
            'actor' => $managerBdg,
            'status' => 'finalized',
            'opname_number' => 'QA-OPN-BDG-0001',
            'created_at' => $anchor->copy()->subDay()->setTime(13, 0),
            'finalized_at' => $anchor->copy()->setTime(16, 0),
            'finalized_by' => $managerBdg,
            'notes' => 'Opname mingguan gudang Bandung',
            'items' => [
                ['material' => $materials['Art Paper 150g A3+'], 'physical_quantity' => Decimal::money($artPaperStock - 25), 'notes' => 'Selisih kurang fisik gudang'],
                ['material' => $materials['HVS 80g A4'], 'physical_quantity' => Decimal::money($hvsStock + 100), 'notes' => 'Selisih lebih ditemukan di rak kertas'],
            ],
        ]);

        $inventory->seedStockOpname([
            'branch' => $bdg,
            'actor' => $managerBdg,
            'status' => 'draft',
            'opname_number' => 'QA-OPN-BDG-0002',
            'created_at' => $anchor->copy()->setTime(9, 0),
            'notes' => 'Opname hari ini belum selesai dihitung',
            'items' => [
                ['material' => $materials['Stiker Vinyl Ritrama Glossy'], 'physical_quantity' => '100.00', 'notes' => 'Sudah dihitung'],
                ['material' => $materials['Flexi Korea 440g'], 'notes' => 'Belum dihitung'],
            ],
        ]);

        $inventory->seedStockOpname([
            'branch' => $bdg,
            'actor' => $managerBdg,
            'status' => 'cancelled',
            'opname_number' => 'QA-OPN-BDG-0003',
            'created_at' => $anchor->copy()->subDay()->setTime(10, 0),
            'cancelled_at' => $anchor->copy()->subDay()->setTime(11, 0),
            'notes' => 'Sesi opname dibatalkan karena jadwal padat',
            'items' => [
                ['material' => $materials['Art Carton 260g A3+'], 'physical_quantity' => '500.00'],
            ],
        ]);
    }

    /**
     * @param  array<string, Branch>  $branches
     * @param  array<string, User>  $users
     */
    private function seedOrderStatusLogs(SalesInvoiceBuilder $sales, array $branches, array $users): void
    {
        $jktId = $branches['JKT']->id;

        foreach (Order::query()->with('invoice')->get() as $order) {
            $actor = $order->invoice?->branch_id === $jktId ? $users['qa.cashier.jkt'] : $users['qa.cashier.bdg'];
            $at = Carbon::parse((string) ($order->invoice?->created_date ?? now()->toDateString()))->setTime(9, 0);
            $sales->seedOrderStatusLogs($order, $actor, $at);
        }
    }

    /**
     * Closed yesterday shift is computed last (after every payment,
     * expense, and refund exists); open shifts open today at 08:00.
     *
     * @param  array<string, Branch>  $branches
     * @param  array<string, User>  $users
     */
    private function seedShifts(CashierShiftBuilder $shifts, array $branches, array $users, Carbon $anchor): void
    {
        $yesterday = $anchor->copy()->subDay();

        $shifts->seedClosedShifts(
            $branches['BDG'],
            $users['qa.cashier.bdg'],
            $users['qa.manager.bdg'],
            [$yesterday],
            '500000.00',
            [$yesterday->toDateString() => ['amount' => '-5000.00', 'note' => self::CLOSED_SHIFT_NOTE]]
        );

        $shifts->seedOpenShift($branches['BDG'], $users['qa.cashier.bdg'], $anchor->copy()->setTime(8, 0), '500000.00');
        $shifts->seedOpenShift($branches['JKT'], $users['qa.cashier.jkt'], $anchor->copy()->setTime(8, 0), '500000.00');
    }
}
