import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import type { Expense } from '../../api/types';
import { formatMoney } from '../../lib/money';
import { validateVoidReason, VoidExpenseDialog } from './VoidExpenseDialog';

const expense: Expense = {
    id: 'exp-1',
    branch_id: 'br-1',
    branch: { id: 'br-1', name: 'Cabang Utama' },
    incurred_at: '2026-12-01',
    amount: '25000.00',
    description: 'Sewa toko',
    cashier_name: 'Kasir Cabang',
    category: 'Rent',
    payment_method: 'Transfer',
    voided_at: null,
    voided_by: null,
    void_reason: null,
};

function renderDialog(element: ReactElement): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>{element}</QueryClientProvider>
    );
}

describe('VoidExpenseDialog', () => {
    it('shows the reason field and the amount being voided', () => {
        const html = renderDialog(<VoidExpenseDialog expense={expense} onClose={() => {}} />);

        expect(html).toContain('Batalkan Pengeluaran');
        expect(html).toContain('Alasan pembatalan');
        expect(html).toContain('3-255');
        expect(html).toContain(formatMoney(expense.amount));
    });

    it('rejects a two-character reason before submitting', () => {
        expect(validateVoidReason('ab')).toBe('Alasan wajib 3-255 karakter.');
        expect(validateVoidReason('   ')).toBe('Alasan wajib 3-255 karakter.');
        expect(validateVoidReason('a'.repeat(256))).toBe('Alasan wajib 3-255 karakter.');
        expect(validateVoidReason('  Salah input  ')).toBeNull();
    });
});
