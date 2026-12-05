import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { Invoice } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { formatDateTime } from '../../lib/dates';
import {
    buildPickupPayload,
    CashierPickupPage,
    defaultPickupAt,
    isPickupInFuture,
} from './CashierPickupPage';

const invoice = (overrides: Partial<Invoice>): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: { id: 'cust-1', name: 'Toko Sinar', phone: null },
    designer: null,
    created_date: '2026-11-30',
    deadline: null,
    status: 2,
    pickup_status: 1,
    pickup_date: '2026-11-30 14:30:00',
    follow_up: false,
    follow_up_note: null,
    cancelled_at: null,
    cancel_reason: null,
    source: 0,
    discount: '0.00',
    dp_amount: '0.00',
    accounts_receivable: '0.00',
    grand_total: '100000.00',
    ...overrides,
});

function renderPickedUp(picked: Invoice): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['cashier', 'pickup', 1, '', '', '', 1], {
        data: [picked],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter>
                    <CashierPickupPage initialPickupStatus={1} />
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

describe('CashierPickupPage pickup datetime', () => {
    it('defaults the confirmation input to the current local datetime', () => {
        expect(defaultPickupAt()).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/);
    });

    it('sends a custom local datetime as a wall-clock pickup_date and omits an empty value', () => {
        const payload = buildPickupPayload('2026-11-30T14:30');

        expect(payload).toEqual({ pickup_date: '2026-11-30 14:30:00' });
        expect(payload?.pickup_date.endsWith('Z')).toBe(false);
        expect(buildPickupPayload('')).toBeUndefined();
    });

    it('flags future datetimes and accepts past or present ones', () => {
        expect(isPickupInFuture('2999-01-01T00:00')).toBe(true);
        expect(isPickupInFuture('2026-11-30T14:30')).toBe(false);
        expect(isPickupInFuture('')).toBe(false);
    });

    it('renders the stored pickup timestamp with formatDateTime', () => {
        const picked = invoice({});
        const html = renderPickedUp(picked);

        expect(html).toContain(formatDateTime(picked.pickup_date ?? ''));
        expect(html).toContain('INV-001');
    });
});
