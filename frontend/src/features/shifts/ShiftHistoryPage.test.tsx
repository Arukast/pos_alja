import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Branch, CashierShift, Paginated } from '../../api/types';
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
    buildShiftHistoryParams,
    ShiftHistoryPage,
} from './ShiftHistoryPage';

const pageLinks = { first: null, last: null, prev: null, next: null };
const pageMeta = { current_page: 1, last_page: 1, per_page: 20, total: 0 };

function page<T>(data: T[]): Paginated<T> {
    return {
        data,
        links: pageLinks,
        meta: { ...pageMeta, total: data.length },
    };
}

const branch = (overrides: Partial<Branch> = {}): Branch => ({
    id: 'branch-1',
    name: 'Cabang Alja',
    code: 'ALJA',
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '0.00',
    min_dp_percent: '0.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    ...overrides,
});

const ownerUser: AuthUser = {
    id: 'u-owner',
    name: 'Owner',
    username: 'owner',
    email: null,
    role: 'owner',
    phone: null,
    address: null,
    branch: null,
    must_change_password: false,
    last_login_at: null,
};

const managerUser: AuthUser = {
    id: 'u-manager',
    name: 'Manager',
    username: 'manager',
    email: null,
    role: 'manager',
    phone: null,
    address: null,
    branch: { id: 'branch-1', name: 'Cabang Alja', code: 'ALJA' },
    must_change_password: false,
    last_login_at: null,
};

function authValue(user: AuthUser) {
    return {
        user,
        loading: false,
        login: async () => user,
        logout: async () => undefined,
        refresh: async () => undefined,
    };
}

const shift = (overrides: Partial<CashierShift> = {}): CashierShift => ({
    id: 'shift-open-1',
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

const closedShift = shift({
    id: 'shift-closed-2',
    status: 'closed',
    opened_at: '2026-12-14T08:00:00+07:00',
    closed_at: '2026-12-14T17:00:00+07:00',
    opening_cash: '100000.00',
    expected_cash: '250000.00',
    counted_cash: '255000.00',
    variance: '5000.00',
});

function elementsOf(root: MiniElement): MiniElement[] {
    return [
        root,
        ...root.childNodes
            .filter((child): child is MiniElement => child instanceof MiniElement)
            .flatMap(elementsOf),
    ];
}

function findButton(
    root: MiniElement,
    label: string,
    pick: 'first' | 'last' = 'first'
): MiniElement {
    const matches = elementsOf(root).filter(
        (element) => element.localName === 'button' && element.textContent.trim() === label
    );
    const button = pick === 'last' ? matches.at(-1) : matches[0];

    expect(button, `button ${label}`).toBeDefined();

    return button!;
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
    vi.spyOn(api, 'branches').mockResolvedValue(page([branch()]));
    vi.spyOn(api, 'cashierShifts').mockResolvedValue(page<CashierShift>([]));
    vi.spyOn(api, 'closeCashierShift').mockResolvedValue({
        shift: shift({
            status: 'closed',
            closed_at: '2026-12-15T17:00:00+07:00',
            counted_cash: '480000.00',
            variance: '-20000.00',
        }),
    });
});

afterEach(() => {
    vi.restoreAllMocks();
});

function renderStatic(
    user: AuthUser,
    shifts: CashierShift[],
    branches: Branch[] = [branch()]
): string {
    const queryClient = new QueryClient({
        defaultOptions: { queries: { retry: false, staleTime: Infinity } },
    });
    const isOwner = user.role === 'owner';
    const branchId = isOwner ? 'all' : '';
    const effectiveStatus = isOwner ? 'open' : '';
    const historyKey = [
        'cashier-shifts',
        'history',
        isOwner ? 'owner' : 'manager',
        branchId,
        effectiveStatus,
        '',
        '',
        1,
    ];

    queryClient.setQueryData(historyKey, page(shifts));
    queryClient.setQueryData(['branches', 'selector'], page(branches));

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthContext.Provider value={authValue(user)}>
                <ShiftHistoryPage />
            </AuthContext.Provider>
        </QueryClientProvider>
    );
}

describe('ShiftHistoryPage rendering', () => {
    it('renders the Rekap Shift Kasir title, owner filters, columns, rows, and Tutup Paksa action', () => {
        const open = shift();
        const html = renderStatic(ownerUser, [open, closedShift]);

        expect(html).toContain('Rekap Shift Kasir');
        expect(html).toContain('Semua Cabang');
        expect(html).toContain('Cabang Alja');
        expect(html).toContain('Tanggal mulai');
        expect(html).toContain('Tanggal akhir');
        expect(html).toContain('shift aktif');
        expect(html).toMatch(/<th[^>]*>Cabang<\/th>/);

        for (const header of [
            'Buka',
            'Tutup',
            'Kasir',
            'Saldo Awal',
            'Kas Diharapkan',
            'Kas Fisik',
            'Selisih',
            'Status',
        ]) {
            expect(html).toContain(header);
        }

        expect(html).toContain(formatDateTime(open.opened_at));
        expect(html).toContain(formatDateTime(closedShift.closed_at ?? ''));
        expect(html).toContain('Sari');
        expect(html).toContain('Rp 200.000');
        expect(html).toContain('Rp 500.000');
        expect(html).toContain('Rp 255.000');
        expect(html).toContain('+Rp 5.000');
        expect(html).toContain('>Buka</span>');
        expect(html).toContain('>Ditutup</span>');
        // Tutup Paksa is destructive: overflow-only behind the trigger.
        expect(html).not.toContain('>Tutup Paksa</button>');
        expect(html).toContain('aria-haspopup="menu"');
        expect(html).toMatch(/<th[^>]*class="(?=[^"]*hidden lg:table-cell)(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>Aksi<\/th>/);
        expect(html).toMatch(/<td[^>]*class="(?=[^"]*hidden lg:table-cell)(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>\s*<div class="flex flex-nowrap/);
    });

    it('hides the Cabang column and branch filter for managers', () => {
        const html = renderStatic(managerUser, [closedShift]);

        expect(html).toContain('Rekap Shift Kasir');
        expect(html).not.toMatch(/<th[^>]*>Cabang<\/th>/);
        expect(html).not.toContain('Semua Cabang');
        expect(html).toContain('>Ditutup</span>');
        expect(html).not.toContain('Tutup Paksa');
    });

    it('builds owner all-branch queries with status=open and specific branches with branch_id', () => {
        expect(
            buildShiftHistoryParams(
                { branchId: 'all', status: 'closed', from: '', to: '' },
                1,
                true
            )
        ).toEqual({ page: 1, status: 'open' });

        expect(
            buildShiftHistoryParams(
                { branchId: 'branch-1', status: 'closed', from: '2026-12-01', to: '2026-12-15' },
                2,
                true
            )
        ).toEqual({
            page: 2,
            branch_id: 'branch-1',
            status: 'closed',
            from: '2026-12-01',
            to: '2026-12-15',
        });

        expect(
            buildShiftHistoryParams(
                { branchId: '', status: 'closed', from: '', to: '' },
                1,
                false
            )
        ).toEqual({ page: 1, status: 'closed' });
    });
});

describe('ShiftHistoryPage interactions', () => {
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

    async function flush(): Promise<void> {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }

    async function mount(options: {
        user: AuthUser;
        shifts?: CashierShift[];
        useCache?: boolean;
    }): Promise<void> {
        const { user, shifts = [], useCache = true } = options;
        const isOwner = user.role === 'owner';

        queryClient.setQueryData(['branches', 'selector'], page([branch()]));

        if (useCache) {
            const branchId = isOwner ? 'all' : '';
            const effectiveStatus = isOwner ? 'open' : '';
            queryClient.setQueryData(
                [
                    'cashier-shifts',
                    'history',
                    isOwner ? 'owner' : 'manager',
                    branchId,
                    effectiveStatus,
                    '',
                    '',
                    1,
                ],
                page(shifts)
            );
        }

        await act(async () => {
            root.render(
                <QueryClientProvider client={queryClient}>
                    <AuthContext.Provider value={authValue(user)}>
                        <ShiftHistoryPage />
                    </AuthContext.Provider>
                </QueryClientProvider>
            );
        });
    }

    it('queries owner all branches with status=open and specific branch with branch_id and filters', async () => {
        vi.mocked(api.cashierShifts).mockResolvedValue(page([shift()]));

        await mount({ user: ownerUser, useCache: false });
        await flush();

        expect(api.cashierShifts).toHaveBeenLastCalledWith({ page: 1, status: 'open' });

        await act(async () => {
            setFieldValue(container, 'Cabang', 'branch-1');
        });
        await flush();
        expect(api.cashierShifts).toHaveBeenLastCalledWith({
            page: 1,
            branch_id: 'branch-1',
        });

        await act(async () => {
            setFieldValue(container, 'Status', 'closed');
        });
        await flush();
        expect(api.cashierShifts).toHaveBeenLastCalledWith({
            page: 1,
            branch_id: 'branch-1',
            status: 'closed',
        });

        await act(async () => {
            setFieldValue(container, 'Tanggal mulai', '2026-12-01');
        });
        await flush();
        expect(api.cashierShifts).toHaveBeenLastCalledWith({
            page: 1,
            branch_id: 'branch-1',
            status: 'closed',
            from: '2026-12-01',
        });

        await act(async () => {
            setFieldValue(container, 'Tanggal akhir', '2026-12-15');
        });
        await flush();
        expect(api.cashierShifts).toHaveBeenLastCalledWith({
            page: 1,
            branch_id: 'branch-1',
            status: 'closed',
            from: '2026-12-01',
            to: '2026-12-15',
        });
    });

    async function openForceCloseMenu(): Promise<void> {
        const trigger = elementsOf(container).find(
            (element) => element.getAttribute('aria-haspopup') === 'menu'
        );
        expect(trigger, 'overflow trigger').toBeDefined();

        await act(async () => {
            clickElement(trigger!);
        });
        const item = elementsOf(dom.document.body as unknown as MiniElement).find(
            (element) =>
                element.getAttribute('role') === 'menuitem'
                && element.textContent.trim() === 'Tutup Paksa'
        );
        expect(item, 'menuitem Tutup Paksa').toBeDefined();
        expect(item!.className).toContain('text-error');

        await act(async () => {
            clickElement(item!);
        });
    }

    it('validates and submits Tutup Paksa with counted_cash and notes, then invalidates queries', async () => {
        const invalidateSpy = vi.spyOn(queryClient, 'invalidateQueries');

        await mount({ user: ownerUser, shifts: [shift()] });

        await openForceCloseMenu();

        expect(findField(container, 'Kas Fisik')).toBeDefined();
        expect(findField(container, 'Catatan')).toBeDefined();

        await act(async () => {
            clickElement(findButton(container, 'Tutup Paksa', 'last'));
        });
        expect(api.closeCashierShift).not.toHaveBeenCalled();
        expect(container.textContent).toContain('Kas fisik wajib berupa angka 0 atau lebih.');

        await act(async () => {
            setFieldValue(container, 'Kas Fisik', '480000');
        });
        await act(async () => {
            setFieldValue(container, 'Catatan', '  setor kurang  ');
        });
        await act(async () => {
            clickElement(findButton(container, 'Tutup Paksa', 'last'));
        });
        await flush();

        expect(api.closeCashierShift).toHaveBeenCalledWith('shift-open-1', {
            counted_cash: 480000,
            notes: 'setor kurang',
        });
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['cashier-shifts'] });
        expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['dashboard'] });
    });

    it('shows server errors from errorMessage when force-closing fails', async () => {
        vi.mocked(api.closeCashierShift).mockRejectedValueOnce(new Error('Gagal menutup paksa.'));

        await mount({ user: ownerUser, shifts: [shift()] });
        await openForceCloseMenu();
        await act(async () => {
            setFieldValue(container, 'Kas Fisik', '480000');
        });
        await act(async () => {
            clickElement(findButton(container, 'Tutup Paksa', 'last'));
        });
        await flush();

        expect(container.textContent).toContain('Gagal menutup paksa.');
    });
});
