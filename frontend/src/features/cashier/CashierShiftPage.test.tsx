import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { CashierShift, Paginated } from '../../api/types';
import { AuthContext } from '../../auth/context';
import type { AuthUser } from '../../auth/types';
import { formatDateTime } from '../../lib/dates';
import {
    clickElement,
    fireEvent,
    installMiniDom,
    MiniElement,
    type MiniDom,
} from '../../test/miniDom';
import {
    buildCashierShiftListParams,
    CashierShiftPage,
} from './CashierShiftPage';

const pageLinks = { first: null, last: null, prev: null, next: null };
const pageMeta = { current_page: 1, last_page: 1, per_page: 20, total: 0 };

function page<T>(data: T[]): Paginated<T> {
    return {
        data,
        links: pageLinks,
        meta: { ...pageMeta, total: data.length },
    };
}

const cashierUser: AuthUser = {
    id: 'u-1',
    name: 'Sari',
    username: 'sari',
    email: null,
    role: 'cashier',
    phone: null,
    address: null,
    branch: { id: 'branch-1', name: 'Cabang Alja', code: 'ALJA' },
    must_change_password: false,
    last_login_at: null,
};

const authValue = {
    user: cashierUser,
    loading: false,
    login: async () => cashierUser,
    logout: async () => undefined,
    refresh: async () => undefined,
};

const shift = (overrides: Partial<CashierShift> = {}): CashierShift => ({
    id: 'shift-1',
    branch: { id: 'branch-1', name: 'Cabang Alja' },
    cashier: { id: 'user-1', name: 'Sari' },
    closed_by: null,
    status: 'open',
    opened_at: '2026-12-15T08:00:00+07:00',
    closed_at: null,
    opening_cash: '200000.00',
    cash_payments_total: '350000.00',
    transfer_payments_total: '0.00',
    qris_payments_total: '0.00',
    cash_expenses_total: '50000.00',
    cash_refunds_total: '0.00',
    expected_cash: '500000.00',
    counted_cash: null,
    variance: null,
    notes: null,
    ...overrides,
});

function elementsOf(root: MiniElement): MiniElement[] {
    return [
        root,
        ...root.childNodes
            .filter((child): child is MiniElement => child instanceof MiniElement)
            .flatMap(elementsOf),
    ];
}

function findField(root: MiniElement, labelText: string): MiniElement {
    const label = elementsOf(root).find(
        (element) =>
            element.localName === 'label' && element.textContent.trim().startsWith(labelText)
    );
    const id = label?.getAttribute('for');
    const field = id
        ? elementsOf(root).find(
              (element) =>
                  ['input', 'textarea', 'select'].includes(element.localName)
                  && element.getAttribute('id') === id
          )
        : undefined;

    expect(field, `field ${labelText}`).toBeDefined();

    return field!;
}

function setFieldValue(root: MiniElement, labelText: string, value: string): void {
    const field = findField(root, labelText);

    field.value = value;
    fireEvent(field, 'input', { data: value });
    fireEvent(field, 'change', { data: value });
}

beforeEach(() => {
    vi.spyOn(api, 'currentCashierShift').mockResolvedValue({ shift: null });
    vi.spyOn(api, 'cashierShifts').mockResolvedValue(page<CashierShift>([]));
});

afterEach(() => {
    vi.restoreAllMocks();
});

function renderStatic(current: CashierShift | null, shifts: CashierShift[]): string {
    const queryClient = new QueryClient({
        defaultOptions: { queries: { retry: false, staleTime: Infinity } },
    });

    queryClient.setQueryData(['cashier-shifts', 'current'], { shift: current });
    queryClient.setQueryData(['cashier-shifts', 'list', '', '', '', 1], page(shifts));

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthContext.Provider value={authValue}>
                <CashierShiftPage />
            </AuthContext.Provider>
        </QueryClientProvider>
    );
}

describe('CashierShiftPage', () => {
    it('renders the shift panel, filters, columns, rows, and status badges', () => {
        const open = shift();
        const closed = shift({
            id: 'shift-2',
            status: 'closed',
            opened_at: '2026-12-14T08:00:00+07:00',
            closed_at: '2026-12-14T17:00:00+07:00',
            opening_cash: '100000.00',
            expected_cash: '250000.00',
            counted_cash: '245000.00',
            variance: '-5000.00',
        });
        const html = renderStatic(null, [open, closed]);

        expect(html).toContain('Shift Kasir');
        expect(html).toContain('Shift Belum Dibuka');
        expect(html).toContain('Buka Kasir');
        expect(html).toContain('Status');
        expect(html).toContain('Tanggal mulai');
        expect(html).toContain('Tanggal akhir');

        for (const header of [
            'Buka',
            'Tutup',
            'Saldo Awal',
            'Kas Diharapkan',
            'Kas Fisik',
            'Selisih',
            'Status',
        ]) {
            expect(html).toContain(header);
        }

        expect(html).toContain(formatDateTime(open.opened_at));
        expect(html).toContain(formatDateTime(closed.closed_at ?? ''));
        expect(html).toContain('Rp 200.000');
        expect(html).toContain('Rp 500.000');
        expect(html).toContain('Rp 245.000');
        expect(html).toContain('-Rp 5.000');
        expect(html).toContain('>Buka</span>');
        expect(html).toContain('>Ditutup</span>');
    });

    it('renders the empty state when there are no shifts', () => {
        const html = renderStatic(null, []);

        expect(html).toContain('Belum ada riwayat shift kasir.');
    });

    it('builds list params with optional status, from, and to', () => {
        expect(buildCashierShiftListParams({ status: '', from: '', to: '' }, 1)).toEqual({
            page: 1,
        });
        expect(
            buildCashierShiftListParams(
                { status: 'closed', from: '2026-12-01', to: '2026-12-15' },
                2
            )
        ).toEqual({
            page: 2,
            status: 'closed',
            from: '2026-12-01',
            to: '2026-12-15',
        });
    });
});

describe('CashierShiftPage filters', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let queryClient: QueryClient;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        queryClient = new QueryClient({
            defaultOptions: { queries: { retry: false, staleTime: Infinity } },
        });
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
    });

    async function mount(): Promise<void> {
        queryClient.setQueryData(['cashier-shifts', 'current'], { shift: null });
        queryClient.setQueryData(['cashier-shifts', 'list', '', '', '', 1], page<CashierShift>([]));

        await act(async () => {
            root.render(
                <QueryClientProvider client={queryClient}>
                    <AuthContext.Provider value={authValue}>
                        <CashierShiftPage />
                    </AuthContext.Provider>
                </QueryClientProvider>
            );
        });
    }

    async function flush(): Promise<void> {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }

    it('passes status and date filters to api.cashierShifts', async () => {
        await mount();

        await act(async () => {
            setFieldValue(container, 'Status', 'closed');
        });
        await flush();
        expect(api.cashierShifts).toHaveBeenLastCalledWith({ page: 1, status: 'closed' });

        await act(async () => {
            setFieldValue(container, 'Tanggal mulai', '2026-12-01');
        });
        await flush();
        expect(api.cashierShifts).toHaveBeenLastCalledWith({
            page: 1,
            status: 'closed',
            from: '2026-12-01',
        });

        await act(async () => {
            setFieldValue(container, 'Tanggal akhir', '2026-12-15');
        });
        await flush();
        expect(api.cashierShifts).toHaveBeenLastCalledWith({
            page: 1,
            status: 'closed',
            from: '2026-12-01',
            to: '2026-12-15',
        });
    });

    it('opens the Buka Kasir modal from the page panel', async () => {
        await mount();

        const button = elementsOf(container).find(
            (element) =>
                element.localName === 'button' && element.textContent.trim() === 'Buka Kasir'
        );

        expect(button).toBeDefined();

        await act(async () => {
            clickElement(button!);
        });

        expect(container.textContent).toContain('Saldo Awal');
    });
});
