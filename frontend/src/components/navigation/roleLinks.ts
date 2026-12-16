import {
    ArrowLeftRight,
    Box,
    Building2,
    Calculator,
    Clock,
    ClipboardCheck,
    ClipboardList,
    CreditCard,
    DatabaseBackup,
    LayoutDashboard,
    ListOrdered,
    Package,
    Palette,
    PiggyBank,
    Printer,
    Receipt,
    Recycle,
    ShoppingCart,
    Tags,
    TrendingUp,
    Truck,
    Users,
    Wallet,
    type LucideIcon,
} from 'lucide-react';

export interface NavLinkItem {
    to: string;
    label: string;
    icon: LucideIcon;
    end?: boolean;
}

export interface NavGroup {
    label: string;
    links: NavLinkItem[];
}

export const roleLinks: Record<string, NavGroup[]> = {
    owner: [
        {
            label: 'Ringkasan',
            links: [{ to: '/owner', label: 'Dasbor', icon: LayoutDashboard, end: true }],
        },
        {
            label: 'Analitik',
            links: [
                { to: '/owner/revenue', label: 'Rincian Kas Diterima', icon: TrendingUp },
                { to: '/owner/base-cost', label: 'Rincian Biaya Dasar', icon: Wallet },
                { to: '/owner/net-profit', label: 'Rincian Laba Bersih', icon: PiggyBank },
                { to: '/owner/expenses', label: 'Rincian Pengeluaran', icon: Receipt },
                { to: '/owner/cashflow', label: 'Laporan Arus Kas', icon: ArrowLeftRight },
                { to: '/owner/receivables', label: 'Aging Piutang', icon: Clock },
                { to: '/owner/waste', label: 'Riwayat Bahan Terbuang', icon: Recycle },
                { to: '/owner/leaderboard', label: 'Papan Peringkat Desainer', icon: TrendingUp },
                { to: '/owner/audit', label: 'Jejak Audit', icon: ClipboardList },
            ],
        },
        {
            label: 'Inventaris',
            links: [
                { to: '/owner/materials', label: 'Bahan & Stok', icon: Package },
                { to: '/owner/purchases', label: 'Pembelian', icon: ShoppingCart },
                { to: '/owner/suppliers', label: 'Pemasok', icon: Truck },
                { to: '/owner/ledgers', label: 'Buku Stok', icon: ListOrdered },
                { to: '/owner/stock-transfers', label: 'Mutasi Stok', icon: ArrowLeftRight },
                { to: '/owner/stock-opnames', label: 'Stok Opname', icon: ClipboardCheck },
                { to: '/owner/inventory-valuation', label: 'Valuasi Stok', icon: Calculator },
            ],
        },
        {
            label: 'Administrasi',
            links: [
                { to: '/owner/orders', label: 'Pesanan', icon: ClipboardList },
                { to: '/owner/outsource', label: 'Makloon / Vendor Luar', icon: Truck },
                { to: '/owner/shifts', label: 'Rekap Shift Kasir', icon: Clock },
                { to: '/designer/designs', label: 'Antrean Desain', icon: Palette },
                { to: '/owner/users', label: 'Manajemen Pengguna', icon: Users },
                { to: '/customers', label: 'Pelanggan', icon: Users },
                { to: '/owner/branches', label: 'Manajemen Cabang', icon: Building2 },
                { to: '/owner/categories', label: 'Kategori Produk', icon: Tags },
                { to: '/owner/products', label: 'Produk', icon: Box },
                { to: '/owner/attributes', label: 'Atribut', icon: Tags },
                { to: '/owner/backups', label: 'Backup Data', icon: DatabaseBackup },
            ],
        },
    ],
    manager: [
        {
            label: 'Ringkasan',
            links: [
                { to: '/manager', label: 'Dasbor', icon: LayoutDashboard, end: true },
                { to: '/manager/leaderboard', label: 'Papan Peringkat Desainer', icon: TrendingUp },
            ],
        },
        {
            label: 'Analitik',
            links: [
                { to: '/manager/revenue', label: 'Rincian Kas Diterima', icon: TrendingUp },
                { to: '/manager/base-cost', label: 'Rincian Biaya Dasar', icon: Wallet },
                { to: '/manager/net-profit', label: 'Rincian Laba Bersih', icon: PiggyBank },
                { to: '/manager/expenses', label: 'Rincian Pengeluaran', icon: Receipt },
                { to: '/manager/cashflow', label: 'Laporan Arus Kas', icon: ArrowLeftRight },
                { to: '/manager/receivables', label: 'Aging Piutang', icon: Clock },
                { to: '/manager/waste', label: 'Riwayat Bahan Terbuang', icon: Recycle },
                { to: '/manager/audit', label: 'Jejak Audit', icon: ClipboardList },
            ],
        },
        {
            label: 'Inventaris',
            links: [
                { to: '/manager/materials', label: 'Bahan & Stok', icon: Package },
                { to: '/manager/purchases', label: 'Pembelian', icon: ShoppingCart },
                { to: '/manager/suppliers', label: 'Pemasok', icon: Truck },
                { to: '/manager/ledgers', label: 'Buku Stok', icon: ListOrdered },
                { to: '/manager/stock-transfers', label: 'Mutasi Stok', icon: ArrowLeftRight },
                { to: '/manager/stock-opnames', label: 'Stok Opname', icon: ClipboardCheck },
                { to: '/manager/inventory-valuation', label: 'Valuasi Stok', icon: Calculator },
            ],
        },
        {
            label: 'Konfigurasi',
            links: [
                { to: '/manager/finishing', label: 'Atribut', icon: Tags },
                { to: '/manager/categories', label: 'Kategori Produk', icon: Tags },
                { to: '/manager/products', label: 'Produk', icon: Box },
                { to: '/manager/branch-settings', label: 'Pengaturan Cabang', icon: Building2 },
            ],
        },
        {
            label: 'Administrasi',
            links: [
                { to: '/manager/users', label: 'Manajemen Pengguna', icon: Users },
                { to: '/manager/orders', label: 'Pesanan', icon: ClipboardList },
                { to: '/manager/outsource', label: 'Makloon / Vendor Luar', icon: Truck },
                { to: '/manager/shifts', label: 'Rekap Shift Kasir', icon: Clock },
                { to: '/designer/designs', label: 'Antrean Desain', icon: Palette },
                { to: '/customers', label: 'Pelanggan', icon: Users },
            ],
        },
    ],
    cashier: [
        {
            label: 'Ringkasan',
            links: [{ to: '/cashier', label: 'Dasbor', icon: LayoutDashboard, end: true }],
        },
        {
            label: 'Operasional',
            links: [
                { to: '/cashier/payments', label: 'Antrean Pembayaran', icon: CreditCard },
                { to: '/cashier/pickup', label: 'Antrean Pengambilan', icon: Truck },
                { to: '/cashier/expenses', label: 'Pengeluaran', icon: Receipt },
                { to: '/cashier/shift', label: 'Shift Kasir', icon: Clock },
                { to: '/customers', label: 'Pelanggan', icon: Users },
            ],
        },
    ],
    designer: [
        {
            label: 'Ringkasan',
            links: [{ to: '/designer', label: 'Dasbor', icon: LayoutDashboard, end: true }],
        },
        {
            label: 'Pesanan',
            links: [
                { to: '/designer/new-order', label: 'Pesanan Baru', icon: ShoppingCart },
                { to: '/designer/orders', label: 'Daftar Pesanan', icon: ClipboardList },
                { to: '/designer/designs', label: 'Antrean Desain', icon: Palette },
                { to: '/customers', label: 'Pelanggan', icon: Users },
            ],
        },
    ],
    production: [
        {
            label: 'Ringkasan',
            links: [{ to: '/production', label: 'Dasbor', icon: LayoutDashboard, end: true }],
        },
        {
            label: 'Operasional',
            links: [
                { to: '/production/materials', label: 'Bahan & Stok', icon: Package },
                { to: '/production/queue', label: 'Antrean Cetak', icon: Printer },
                { to: '/production/waste', label: 'Riwayat Bahan Terbuang', icon: Recycle },
            ],
        },
    ],
};
