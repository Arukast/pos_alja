import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import type { Invoice } from '../../api/types';
import { CheckoutDialog } from './CheckoutDialog';

const invoice = (overrides: Partial<Invoice>): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-30',
    deadline: null,
    status: 0,
    pickup_status: 0,
    pickup_date: null,
    follow_up: false,
    follow_up_note: null,
    cancelled_at: null,
    cancel_reason: null,
    source: 0,
    discount: '0.00',
    dp_amount: '0.00',
    accounts_receivable: '100000.00',
    grand_total: '100000.00',
    ...overrides,
});

function renderDialog(value: Invoice): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <CheckoutDialog invoice={value} onClose={() => undefined} />
        </QueryClientProvider>
    );
}

describe('CheckoutDialog payment guards', () => {
    it('shows the first-DP minimum hint on an unpaid invoice', () => {
        const html = renderDialog(
            invoice({
                status: 0,
                dp_amount: '0.00',
                grand_total: '100000.00',
                accounts_receivable: '100000.00',
            })
        );

        expect(html).toContain('Minimal Rp 70.000 (70% dari total pesanan).');
        expect(html).toContain('aria-required="true"');
    });

    it('shows the settlement minimum hint on a DP invoice', () => {
        const html = renderDialog(invoice({ status: 1, dp_amount: '70000.00' }));

        expect(html).toContain('Uang diterima');
        expect(html).toContain('Minimal Rp 100.000 (jumlah pelunasan).');
        expect(html).toContain('aria-required="true"');
        expect(html).not.toContain('Opsional.');
        expect(html).not.toContain('Wajib diisi.');
    });
});
