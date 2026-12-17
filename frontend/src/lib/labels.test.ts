import { describe, expect, it } from 'vitest';

import {
    attributeTypeLabel,
    auditActionLabel,
    expenseCategoryLabel,
    modelTypeLabel,
    opnameStatusLabel,
    paymentMethodLabel,
    purchasePaymentStatusLabel,
    paymentTypeLabel,
    ledgerTypeLabel,
    listCardTitle,
    priorityLabel,
    priorityTone,
    roleLabel,
    roleTone,
    transferStatusLabel,
    usernameLabel,
} from './labels';

describe('roleLabel', () => {
    it('labels every stored role', () => {
        expect(roleLabel('owner')).toBe('Pemilik');
        expect(roleLabel('manager')).toBe('Manajer');
        expect(roleLabel('cashier')).toBe('Kasir');
        expect(roleLabel('designer')).toBe('Desainer');
        expect(roleLabel('production')).toBe('Produksi');
        expect(roleLabel('system')).toBe('Sistem');
    });

    it('falls back to the input for an unknown role', () => {
        expect(roleLabel('auditor')).toBe('auditor');
    });
});

describe('roleTone', () => {
    it('maps every stored role to a badge tone', () => {
        expect(roleTone('owner')).toBe('brand');
        expect(roleTone('manager')).toBe('info');
        expect(roleTone('cashier')).toBe('success');
        expect(roleTone('designer')).toBe('secondary');
        expect(roleTone('production')).toBe('warning');
        expect(roleTone('system')).toBe('neutral');
    });

    it('falls back to neutral for an unknown role', () => {
        expect(roleTone('auditor')).toBe('neutral');
    });
});

describe('listCardTitle', () => {
    it('prefixes a short list title', () => {
        expect(listCardTitle('Pembelian')).toBe('Daftar Pembelian');
        expect(listCardTitle('Bahan & Stok')).toBe('Daftar Bahan & Stok');
    });

    it('strips a leading Manajemen prefix', () => {
        expect(listCardTitle('Manajemen Pengguna')).toBe('Daftar Pengguna');
        expect(listCardTitle('Manajemen Produk')).toBe('Daftar Produk');
        expect(listCardTitle('Manajemen Cabang')).toBe('Daftar Cabang');
    });

    it('keeps an existing Daftar title unchanged', () => {
        expect(listCardTitle('Daftar Pesanan')).toBe('Daftar Pesanan');
    });

    it('only strips Manajemen at the start', () => {
        expect(listCardTitle('Bukan Manajemen Pengguna')).toBe(
            'Daftar Bukan Manajemen Pengguna'
        );
    });
});

describe('usernameLabel', () => {
    it('renders the system actor in Indonesian', () => {
        expect(usernameLabel('system')).toBe('Sistem');
    });

    it('keeps a human username', () => {
        expect(usernameLabel('owner-contoh')).toBe('owner-contoh');
    });
});

describe('modelTypeLabel', () => {
    it('maps known model classes to Indonesian nouns', () => {
        expect(modelTypeLabel('App\\Models\\BackupSetting')).toBe('Pengaturan Backup');
        expect(modelTypeLabel('App\\Models\\Order')).toBe('Pesanan');
        expect(modelTypeLabel('App\\Models\\Invoice')).toBe('Invoice');
        expect(modelTypeLabel('App\\Models\\Material')).toBe('Material');
    });

    it('maps batch 3 inventory model classes', () => {
        expect(modelTypeLabel('App\\Models\\Supplier')).toBe('Pemasok');
        expect(modelTypeLabel('App\\Models\\PurchasePayment')).toBe('Pembayaran Pembelian');
        expect(modelTypeLabel('App\\Models\\PurchaseReturn')).toBe('Retur Pembelian');
        expect(modelTypeLabel('App\\Models\\PurchaseReturnItem')).toBe('Item Retur Pembelian');
        expect(modelTypeLabel('App\\Models\\StockTransfer')).toBe('Mutasi Stok');
        expect(modelTypeLabel('App\\Models\\StockTransferItem')).toBe('Item Mutasi Stok');
        expect(modelTypeLabel('App\\Models\\StockOpname')).toBe('Stok Opname');
        expect(modelTypeLabel('App\\Models\\StockOpnameItem')).toBe('Item Stok Opname');
    });

    it('falls back to the class basename for an unknown model', () => {
        expect(modelTypeLabel('App\\Models\\UnknownThing')).toBe('UnknownThing');
    });

    it('renders a dash for a missing model type', () => {
        expect(modelTypeLabel(null)).toBe('-');
    });
});

describe('paymentMethodLabel', () => {
    it('labels every stored payment method', () => {
        expect(paymentMethodLabel('Cash')).toBe('Tunai');
        expect(paymentMethodLabel('Transfer')).toBe('Transfer');
        expect(paymentMethodLabel('QRIS')).toBe('QRIS');
        expect(paymentMethodLabel('Tempo')).toBe('Tempo');
    });

    it('falls back to the input for an unknown method', () => {
        expect(paymentMethodLabel('Cheque')).toBe('Cheque');
    });
});

describe('paymentTypeLabel', () => {
    it('labels a down payment as DP and anything else as Pelunasan', () => {
        expect(paymentTypeLabel('down_payment')).toBe('DP');
        expect(paymentTypeLabel('settlement')).toBe('Pelunasan');
        expect(paymentTypeLabel('')).toBe('Pelunasan');
    });
});

describe('expenseCategoryLabel', () => {
    it('labels every canonical category in Indonesian', () => {
        expect(expenseCategoryLabel('Salary')).toBe('Gaji');
        expect(expenseCategoryLabel('Supplies')).toBe('Perlengkapan');
        expect(expenseCategoryLabel('Maintenance')).toBe('Perawatan');
        expect(expenseCategoryLabel('Utilities')).toBe('Listrik & Air');
        expect(expenseCategoryLabel('Office')).toBe('Operasional Kantor');
        expect(expenseCategoryLabel('Rent')).toBe('Sewa');
        expect(expenseCategoryLabel('Transport')).toBe('Transport');
        expect(expenseCategoryLabel('Marketing')).toBe('Pemasaran');
        expect(expenseCategoryLabel('Other')).toBe('Lainnya');
    });

    it('falls back to the input for a legacy or unknown category', () => {
        expect(expenseCategoryLabel('Lain-lain')).toBe('Lain-lain');
        expect(expenseCategoryLabel('Biaya tak dikenal')).toBe('Biaya tak dikenal');
    });

    it('renders a dash for a missing category', () => {
        expect(expenseCategoryLabel(null)).toBe('-');
        expect(expenseCategoryLabel(undefined)).toBe('-');
    });
});

describe('priorityLabel', () => {
    it('labels each of the three exact priority levels', () => {
        expect(priorityLabel(1)).toBe('Normal');
        expect(priorityLabel(2)).toBe('Tinggi');
        expect(priorityLabel(3)).toBe('Urgent');
    });

    it('never renders a valid level for an unknown priority', () => {
        const labels = ['Normal', 'Tinggi', 'Urgent'];

        expect(labels).not.toContain(priorityLabel(0));
        expect(labels).not.toContain(priorityLabel(4));
        expect(labels).not.toContain(priorityLabel(6));
    });
});

describe('priorityTone', () => {
    it('maps each priority level to a distinct badge tone', () => {
        const tones = [1, 2, 3].map((priority) => priorityTone(priority));

        expect(tones).toEqual(['neutral', 'warning', 'danger']);
        expect(new Set(tones).size).toBe(3);
    });
});

describe('attributeTypeLabel', () => {
    it('labels every stored attribute type', () => {
        expect(attributeTypeLabel('finishing')).toBe('Finishing');
        expect(attributeTypeLabel('cut')).toBe('Potong');
        expect(attributeTypeLabel('display')).toBe('Display');
    });

    it('falls back to the input for an unknown type', () => {
        expect(attributeTypeLabel('packaging')).toBe('packaging');
    });
});

describe('auditActionLabel', () => {
    it('labels every audit action in Indonesian', () => {
        const mappings: Array<[string, string]> = [
            ['CREATE', 'Buat'],
            ['UPDATE', 'Ubah'],
            ['DELETE', 'Hapus'],
            ['PAYMENT', 'Pembayaran'],
            ['STOCK_USAGE', 'Pemakaian Stok'],
            ['LOGIN', 'Masuk'],
            ['LOGIN_FAILED', 'Gagal Masuk'],
            ['LOGOUT', 'Keluar'],
            ['PASSWORD_CHANGE', 'Ubah Sandi'],
            ['PASSWORD_RESET', 'Reset Sandi'],
            ['SESSION_REVOKE', 'Keluar Paksa'],
            ['EXPORT', 'Ekspor'],
            ['PRUNE', 'Retensi'],
            ['BACKUP', 'Backup'],
            ['DOWNLOAD', 'Unduh'],
            ['PIN', 'Sematkan'],
            ['UNPIN', 'Lepas Sematan'],
            ['RESTORE', 'Pulihkan'],
        ];

        for (const [action, label] of mappings) {
            expect(auditActionLabel(action)).toBe(label);
        }
    });

    it('falls back to the raw action code for an unknown action', () => {
        expect(auditActionLabel('CUSTOM_ACTION')).toBe('CUSTOM_ACTION');
    });
});

describe('ledgerTypeLabel', () => {
    it('labels every stored ledger type', () => {
        expect(ledgerTypeLabel('initial')).toBe('Stok Awal');
        expect(ledgerTypeLabel('purchase')).toBe('Pembelian');
        expect(ledgerTypeLabel('usage')).toBe('Pemakaian');
        expect(ledgerTypeLabel('waste')).toBe('Bahan Terbuang');
        expect(ledgerTypeLabel('adjustment')).toBe('Koreksi');
        expect(ledgerTypeLabel('restock')).toBe('Tambah Stok');
        expect(ledgerTypeLabel('usage_reversal')).toBe('Pengembalian Pemakaian');
    });

    it('labels every batch 3 ledger movement type', () => {
        expect(ledgerTypeLabel('purchase_void')).toBe('Pembatalan Pembelian');
        expect(ledgerTypeLabel('purchase_return')).toBe('Retur Pembelian');
        expect(ledgerTypeLabel('transfer_out')).toBe('Mutasi Keluar');
        expect(ledgerTypeLabel('transfer_in')).toBe('Mutasi Masuk');
        expect(ledgerTypeLabel('transfer_reversal')).toBe('Batal Mutasi');
        expect(ledgerTypeLabel('opname')).toBe('Stok Opname');
    });

    it('falls back to the input for an unknown type', () => {
        expect(ledgerTypeLabel('transfer')).toBe('transfer');
    });

    it('renders a dash for a missing type', () => {
        expect(ledgerTypeLabel(null)).toBe('-');
        expect(ledgerTypeLabel(undefined)).toBe('-');
        expect(ledgerTypeLabel('')).toBe('-');
    });
});

describe('purchasePaymentStatusLabel', () => {
    it('labels every stored purchase payment status', () => {
        expect(purchasePaymentStatusLabel('paid')).toBe('Lunas');
        expect(purchasePaymentStatusLabel('partial')).toBe('Sebagian');
        expect(purchasePaymentStatusLabel('unpaid')).toBe('Belum Lunas');
    });

    it('falls back to the input for an unknown status', () => {
        expect(purchasePaymentStatusLabel('overdue')).toBe('overdue');
    });

    it('renders a dash for a missing status', () => {
        expect(purchasePaymentStatusLabel(null)).toBe('-');
        expect(purchasePaymentStatusLabel(undefined)).toBe('-');
    });
});

describe('transferStatusLabel', () => {
    it('labels every stored transfer status', () => {
        expect(transferStatusLabel('in_transit')).toBe('Dikirim');
        expect(transferStatusLabel('received')).toBe('Diterima');
        expect(transferStatusLabel('cancelled')).toBe('Dibatalkan');
    });

    it('falls back to the input for an unknown status', () => {
        expect(transferStatusLabel('draft')).toBe('draft');
    });

    it('renders a dash for a missing status', () => {
        expect(transferStatusLabel(null)).toBe('-');
    });
});

describe('opnameStatusLabel', () => {
    it('labels every stored opname status', () => {
        expect(opnameStatusLabel('draft')).toBe('Draf');
        expect(opnameStatusLabel('finalized')).toBe('Finalisasi');
        expect(opnameStatusLabel('cancelled')).toBe('Dibatalkan');
    });

    it('falls back to the input for an unknown status', () => {
        expect(opnameStatusLabel('archived')).toBe('archived');
    });

    it('renders a dash for a missing status', () => {
        expect(opnameStatusLabel(undefined)).toBe('-');
    });
});
