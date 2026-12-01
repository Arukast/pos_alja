import type { BadgeTone } from '../components/ui/Badge';

const roles: Record<string, string> = {
    owner: 'Pemilik',
    manager: 'Manajer',
    cashier: 'Kasir',
    designer: 'Desainer',
    production: 'Produksi',
    system: 'Sistem',
};

const roleTones: Record<string, BadgeTone> = {
    owner: 'brand',
    manager: 'info',
    cashier: 'success',
    designer: 'violet',
    production: 'warning',
    system: 'neutral',
};

const modelTypes: Record<string, string> = {
    ActivityLog: 'Jejak Audit',
    Attribute: 'Atribut',
    AttributeType: 'Jenis Atribut',
    Backup: 'Backup',
    BackupSetting: 'Pengaturan Backup',
    Branch: 'Cabang',
    Customer: 'Pelanggan',
    Expense: 'Pengeluaran',
    Invoice: 'Invoice',
    Material: 'Material',
    MaterialBranchStock: 'Stok Bahan',
    Order: 'Pesanan',
    OrderStatusLog: 'Riwayat Status Pesanan',
    Payment: 'Pembayaran',
    Product: 'Produk',
    ProductCategory: 'Kategori Produk',
    ProductCategoryDiscount: 'Diskon Kategori Produk',
    Purchase: 'Pembelian',
    PurchaseItem: 'Item Pembelian',
    StockLedger: 'Buku Stok',
    User: 'Pengguna',
    WastedMaterial: 'Bahan Terbuang',
};

const paymentMethods: Record<string, string> = {
    Cash: 'Tunai',
    Transfer: 'Transfer',
    QRIS: 'QRIS',
};

const attributeTypes: Record<string, string> = {
    finishing: 'Finishing',
    cut: 'Potong',
    display: 'Display',
};

// erd.md: `modal` is capital/drawer float, `laba` is the operating expense label.
const expenseTypes: Record<string, string> = {
    laba: 'Operasional',
    modal: 'Modal',
};

// Canonical API values stay English (App\Support\ExpenseCategory); only the display label is Indonesian.
// Legacy imported rows keep free-text categories, so unknown values fall through unchanged.
const expenseCategories: Record<string, string> = {
    'Petty Cash': 'Kas Kecil',
    Salary: 'Gaji',
    Supplies: 'Perlengkapan',
    Maintenance: 'Perawatan',
    Utilities: 'Listrik & Air',
    Office: 'Operasional Kantor',
    Other: 'Lainnya',
};

const ledgerTypes: Record<string, string> = {
    initial: 'Stok Awal',
    purchase: 'Pembelian',
    usage: 'Pemakaian',
    waste: 'Bahan Terbuang',
    adjustment: 'Koreksi',
    restock: 'Tambah Stok',
    usage_reversal: 'Pengembalian Pemakaian',
};

export function roleLabel(role: string): string {
    return roles[role] ?? role;
}

export function roleTone(role: string): BadgeTone {
    return roleTones[role] ?? 'neutral';
}

export function usernameLabel(username: string): string {
    return username === 'system' ? 'Sistem' : username;
}

export function modelTypeLabel(type: string | null): string {
    if (type === null) {
        return '-';
    }

    const basename = type.split('\\').pop() || type;

    return modelTypes[basename] ?? basename;
}

export function paymentMethodLabel(method: string): string {
    return paymentMethods[method] ?? method;
}

export function paymentTypeLabel(type: string): string {
    return type === 'down_payment' ? 'DP' : 'Pelunasan';
}

export function attributeTypeLabel(type: string): string {
    return attributeTypes[type] ?? type;
}

export function expenseTypeLabel(type: string): string {
    return expenseTypes[type] ?? type;
}

export function expenseCategoryLabel(category: string | null | undefined): string {
    if (!category) {
        return '-';
    }

    return expenseCategories[category] ?? category;
}

export function priorityLabel(priority: number): string {
    if (priority <= 0) {
        return 'Normal';
    }

    if (priority <= 2) {
        return 'Rendah';
    }

    return priority === 3 ? 'Sedang' : 'Tinggi';
}

export function priorityTone(priority: number): BadgeTone {
    if (priority <= 0) {
        return 'neutral';
    }

    if (priority <= 2) {
        return 'info';
    }

    return priority === 3 ? 'warning' : 'danger';
}

export function listCardTitle(title: string): string {
    if (title.startsWith('Daftar ')) {
        return title;
    }

    return `Daftar ${title.replace(/^Manajemen /, '')}`;
}
export function ledgerTypeLabel(type: string | null | undefined): string {
    if (!type) {
        return '-';
    }

    return ledgerTypes[type] ?? type;
}
