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
    designer: 'secondary',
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
    PurchasePayment: 'Pembayaran Pembelian',
    PurchaseReturn: 'Retur Pembelian',
    PurchaseReturnItem: 'Item Retur Pembelian',
    StockLedger: 'Buku Stok',
    StockOpname: 'Stok Opname',
    StockOpnameItem: 'Item Stok Opname',
    StockTransfer: 'Mutasi Stok',
    StockTransferItem: 'Item Mutasi Stok',
    Supplier: 'Pemasok',
    User: 'Pengguna',
    WastedMaterial: 'Bahan Terbuang',
};

const paymentMethods: Record<string, string> = {
    Cash: 'Tunai',
    Transfer: 'Transfer',
    QRIS: 'QRIS',
    Tempo: 'Tempo',
};

const attributeTypes: Record<string, string> = {
    finishing: 'Finishing',
    cut: 'Potong',
    display: 'Display',
};

// Canonical API values stay English (App\Support\ExpenseCategory); only the display label is Indonesian.
// Legacy imported rows keep free-text categories, so unknown values fall through unchanged.
const expenseCategories: Record<string, string> = {
    Salary: 'Gaji',
    Supplies: 'Perlengkapan',
    Maintenance: 'Perawatan',
    Utilities: 'Listrik & Air',
    Office: 'Operasional Kantor',
    Rent: 'Sewa',
    Transport: 'Transport',
    Marketing: 'Pemasaran',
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
    purchase_void: 'Pembatalan Pembelian',
    purchase_return: 'Retur Pembelian',
    transfer_out: 'Mutasi Keluar',
    transfer_in: 'Mutasi Masuk',
    transfer_reversal: 'Batal Mutasi',
    opname: 'Stok Opname',
};

const purchasePaymentStatuses: Record<string, string> = {
    paid: 'Lunas',
    partial: 'Sebagian',
    unpaid: 'Belum Lunas',
};

const transferStatuses: Record<string, string> = {
    in_transit: 'Dikirim',
    received: 'Diterima',
    cancelled: 'Dibatalkan',
};

const opnameStatuses: Record<string, string> = {
    draft: 'Draf',
    finalized: 'Finalisasi',
    cancelled: 'Dibatalkan',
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

export function expenseCategoryLabel(category: string | null | undefined): string {
    if (!category) {
        return '-';
    }

    return expenseCategories[category] ?? category;
}

const priorityLabels: Record<number, string> = {
    1: 'Normal',
    2: 'Tinggi',
    3: 'Urgent',
};

const priorityTones: Record<number, BadgeTone> = {
    1: 'neutral',
    2: 'warning',
    3: 'danger',
};

export function priorityLabel(priority: number): string {
    return priorityLabels[priority] ?? String(priority);
}

export function priorityTone(priority: number): BadgeTone {
    return priorityTones[priority] ?? 'neutral';
}

const auditActions: Record<string, string> = {
    CREATE: 'Buat',
    UPDATE: 'Ubah',
    DELETE: 'Hapus',
    PAYMENT: 'Pembayaran',
    STOCK_USAGE: 'Pemakaian Stok',
    LOGIN: 'Masuk',
    LOGIN_FAILED: 'Gagal Masuk',
    LOGOUT: 'Keluar',
    PASSWORD_CHANGE: 'Ubah Sandi',
    PASSWORD_RESET: 'Reset Sandi',
    SESSION_REVOKE: 'Keluar Paksa',
    EXPORT: 'Ekspor',
    PRUNE: 'Retensi',
    BACKUP: 'Backup',
    DOWNLOAD: 'Unduh',
    PIN: 'Sematkan',
    UNPIN: 'Lepas Sematan',
    RESTORE: 'Pulihkan',
};

export const auditActionCodes = Object.keys(auditActions);

export function auditActionLabel(action: string): string {
    return auditActions[action] ?? action;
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

export function purchasePaymentStatusLabel(status: string | null | undefined): string {
    if (!status) {
        return '-';
    }

    return purchasePaymentStatuses[status] ?? status;
}

export function transferStatusLabel(status: string | null | undefined): string {
    if (!status) {
        return '-';
    }

    return transferStatuses[status] ?? status;
}

export function opnameStatusLabel(status: string | null | undefined): string {
    if (!status) {
        return '-';
    }

    return opnameStatuses[status] ?? status;
}
