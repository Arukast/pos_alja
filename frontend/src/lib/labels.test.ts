import { describe, expect, it } from 'vitest';

import {
    attributeTypeLabel,
    expenseCategoryLabel,
    modelTypeLabel,
    paymentMethodLabel,
    paymentTypeLabel,
    ledgerTypeLabel,
    listCardTitle,
    priorityLabel,
    priorityTone,
    roleLabel,
    roleTone,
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
        expect(roleTone('designer')).toBe('violet');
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
    it('labels each of the five exact priority levels', () => {
        expect(priorityLabel(1)).toBe('Sangat Rendah');
        expect(priorityLabel(2)).toBe('Rendah');
        expect(priorityLabel(3)).toBe('Sedang');
        expect(priorityLabel(4)).toBe('Tinggi');
        expect(priorityLabel(5)).toBe('Sangat Tinggi');
    });

    it('never renders a valid level for an unknown priority', () => {
        const labels = ['Sangat Rendah', 'Rendah', 'Sedang', 'Tinggi', 'Sangat Tinggi'];

        expect(labels).not.toContain(priorityLabel(0));
        expect(labels).not.toContain(priorityLabel(6));
    });
});

describe('priorityTone', () => {
    it('maps each priority level to a distinct badge tone', () => {
        const tones = [1, 2, 3, 4, 5].map((priority) => priorityTone(priority));

        expect(tones).toEqual(['neutral', 'info', 'warning', 'violet', 'danger']);
        expect(new Set(tones).size).toBe(5);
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

    it('falls back to the input for an unknown type', () => {
        expect(ledgerTypeLabel('transfer')).toBe('transfer');
    });

    it('renders a dash for a missing type', () => {
        expect(ledgerTypeLabel(null)).toBe('-');
        expect(ledgerTypeLabel(undefined)).toBe('-');
        expect(ledgerTypeLabel('')).toBe('-');
    });
});
