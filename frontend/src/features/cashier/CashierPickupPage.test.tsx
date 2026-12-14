import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { describe, expect, it, vi } from 'vitest';

import type { Invoice, Order } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { formatDateTime } from '../../lib/dates';
import {
    buildPickupPayload,
    CashierPickupPage,
    defaultPickupAt,
    isPickupInFuture,
    pickupEligibility,
} from './CashierPickupPage';

// AuthProvider owns the first two useState calls; then search, pickupStatus, confirmTarget, pickupAt, notice.
const CONFIRM_TARGET = 4;

let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;

            return [index in stateOverrides ? stateOverrides[index] : resolved, vi.fn()];
        },
    };
});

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
    priority: 1,
    priority_fee_type: null,
    priority_fee_value: '0.00',
    priority_fee: '0.00',
    discount: '0.00',
    dp_amount: '0.00',
    accounts_receivable: '0.00',
    grand_total: '100000.00',
    ...overrides,
});

function renderPickedUp(picked: Invoice): string {
    stateOverrides = {};
    stateCall = 0;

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

const order = (overrides: Partial<Order>): Order => ({
    id: 'ord-1',
    product_id: null,
    material_id: null,
    material: null,
    customer_type: 'Reguler',
    file_name: 'job-a.pdf',
    notes: null,
    area: '0',
    width: null,
    length: null,
    quantity: '1',
    selected_attributes: [],
    ordered_at: '2026-11-30',
    designer_id: null,
    status: 2,
    pickup_status: 0,
    requires_design: false,
    design_mode: 'file_ready',
    design_status: 0,
    design_approved_at: null,
    priority: 0,
    is_manual_price: false,
    ...overrides,
});

function renderPending(pending: Invoice, overrides: Record<number, unknown> = {}): string {
    stateOverrides = overrides;
    stateCall = 0;

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['cashier', 'pickup', 0, '', '', '', 1], {
        data: [pending],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter>
                    <CashierPickupPage initialPickupStatus={0} />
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

describe('CashierPickupPage pickup eligibility', () => {
    it('allows pickup only when the invoice has completed orders', () => {
        expect(pickupEligibility(invoice({ pickup_status: 0, orders: [] }))).toEqual({
            allowed: false,
            hint: 'Menunggu produksi selesai',
        });

        expect(
            pickupEligibility(
                invoice({ pickup_status: 0, orders: [order({ id: 'a', status: 2 }), order({ id: 'b', status: 1 })] })
            )
        ).toEqual({ allowed: false, hint: 'Menunggu produksi selesai' });

        expect(
            pickupEligibility(
                invoice({ pickup_status: 0, orders: [order({ id: 'a', status: 2 }), order({ id: 'b', status: 2 })] })
            )
        ).toEqual({ allowed: true, hint: null });
    });

    it('never allows pickup for an already picked up invoice', () => {
        expect(pickupEligibility(invoice({ pickup_status: 1, orders: [order({ status: 2 })] }))).toEqual({
            allowed: false,
            hint: null,
        });
    });

    it('renders a disabled pickup button next to the waiting badge while production is incomplete', () => {
        const html = renderPending(invoice({ pickup_status: 0, orders: [order({ status: 1 })] }));

        expect(html).toContain('Menunggu produksi selesai');
        expect(html).toMatch(/<button[^>]*disabled=""[^>]*>Tandai diambil<\/button>/);
    });

    it('renders the pickup button once every order is completed', () => {
        const html = renderPending(invoice({ pickup_status: 0, orders: [order({ status: 2 })] }));

        expect(html).toContain('Tandai diambil');
        expect(html).not.toContain('Menunggu produksi selesai');
        expect(html).not.toMatch(/<button[^>]*disabled=""[^>]*>Tandai diambil<\/button>/);
    });

    it('shows the priority fee row above Total Lunas when the fee is positive', () => {
        const ready = invoice({
            pickup_status: 0,
            orders: [order({ status: 2 })],
            priority: 2,
            priority_fee: '10000.00',
            grand_total: '110000.00',
        });
        const html = renderPending(ready, { [CONFIRM_TARGET]: ready });

        expect(html).toMatch(/<dt[^>]*>Biaya prioritas<\/dt>/);
        expect(html).toContain('Rp 10.000');
        expect(html.indexOf('Biaya prioritas')).toBeLessThan(html.indexOf('Total Lunas'));
    });

    it('omits the priority fee row when the fee is zero', () => {
        const ready = invoice({ pickup_status: 0, orders: [order({ status: 2 })] });
        const html = renderPending(ready, { [CONFIRM_TARGET]: ready });

        expect(html).not.toContain('Biaya prioritas');
    });

    it('guards the confirmation modal until the invoice is pickup-ready', () => {
        const waiting = invoice({ pickup_status: 0, orders: [order({ status: 1 })] });
        const blocked = renderPending(waiting, { [CONFIRM_TARGET]: waiting });

        expect(blocked).toContain('Menunggu produksi selesai');
        expect(blocked).toMatch(/<button[^>]*disabled=""[^>]*>Konfirmasi Diambil<\/button>/);

        const ready = invoice({ pickup_status: 0, orders: [order({ status: 2 })] });
        const allowed = renderPending(ready, { [CONFIRM_TARGET]: ready });

        expect(allowed).not.toMatch(/<button[^>]*disabled=""[^>]*>Konfirmasi Diambil<\/button>/);
    });
});
