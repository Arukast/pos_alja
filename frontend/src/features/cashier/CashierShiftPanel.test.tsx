import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { CashierShift } from '../../api/types';
import {
    clickElement,
    fireEvent,
    installMiniDom,
    MiniElement,
    type MiniDom,
} from '../../test/miniDom';
import {
    CashierShiftPanel,
    formatSignedMoney,
    variancePreview,
} from './CashierShiftPanel';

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

function renderStatic(current: CashierShift | null): string {
    const queryClient = new QueryClient({
        defaultOptions: { queries: { retry: false, staleTime: Infinity } },
    });

    queryClient.setQueryData(['cashier-shifts', 'current'], { shift: current });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <MemoryRouter>
                <CashierShiftPanel />
            </MemoryRouter>
        </QueryClientProvider>
    );
}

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
    vi.spyOn(api, 'currentCashierShift').mockResolvedValue({ shift: null });
    vi.spyOn(api, 'openCashierShift').mockResolvedValue({ shift: shift() });
    vi.spyOn(api, 'closeCashierShift').mockResolvedValue({
        shift: shift({
            status: 'closed',
            closed_at: '2026-12-15T17:00:00+07:00',
            counted_cash: '500000.00',
            variance: '0.00',
        }),
    });
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('CashierShiftPanel states', () => {
    it('shows Shift Belum Dibuka and Buka Kasir when there is no active shift', () => {
        const html = renderStatic(null);

        expect(html).toContain('Shift Belum Dibuka');
        expect(html).toContain('Buka Kasir');
        expect(html).not.toContain('Lihat / Tutup Kasir');
    });

    it('shows the active shift totals and Lihat / Tutup Kasir action', () => {
        const html = renderStatic(shift());

        expect(html).toContain('Shift Aktif');
        expect(html).toContain('Saldo Awal');
        expect(html).toContain('Kas Masuk Tunai');
        expect(html).toContain('Pengeluaran Tunai');
        expect(html).toContain('Refund Tunai');
        expect(html).toContain('Kas Diharapkan');
        expect(html).toContain('Rp 200.000');
        expect(html).toContain('Rp 350.000');
        expect(html).toContain('Rp 50.000');
        expect(html).toContain('Rp 500.000');
        expect(html).toContain('Lihat / Tutup Kasir');
        expect(html).not.toContain('Shift Belum Dibuka');
    });
});

describe('CashierShiftPanel variance preview', () => {
    it('formats negative, zero, and positive variances with label and color', () => {
        const kurang = variancePreview('450000', '500000.00');
        const pas = variancePreview('500000', '500000.00');
        const lebih = variancePreview('550000', '500000.00');

        expect(kurang).not.toBeNull();
        expect(kurang!.label).toBe('Kurang');
        expect(kurang!.amount).toBe('-Rp 50.000');
        expect(kurang!.className).toContain('text-error');

        expect(pas).not.toBeNull();
        expect(pas!.label).toBe('Pas');
        expect(pas!.amount).toBe('Rp 0');
        expect(pas!.className).toContain('text-on-surface');

        expect(lebih).not.toBeNull();
        expect(lebih!.label).toBe('Lebih');
        expect(lebih!.amount).toBe('+Rp 50.000');
        expect(lebih!.className).toContain('text-warning');
    });

    it('formats signed money values for previews and tables', () => {
        expect(formatSignedMoney('-50000.00')).toBe('-Rp 50.000');
        expect(formatSignedMoney('50000.00')).toBe('+Rp 50.000');
        expect(formatSignedMoney('0.00')).toBe('Rp 0');
    });

    it('returns null when the counted cash input is blank or invalid', () => {
        expect(variancePreview('', '500000.00')).toBeNull();
        expect(variancePreview('-1', '500000.00')).toBeNull();
        expect(variancePreview('abc', '500000.00')).toBeNull();
    });
});

describe('CashierShiftPanel interactions', () => {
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

    async function mount(current: CashierShift | null): Promise<void> {
        queryClient.setQueryData(['cashier-shifts', 'current'], { shift: current });

        await act(async () => {
            root.render(
                <QueryClientProvider client={queryClient}>
                    <MemoryRouter>
                        <CashierShiftPanel />
                    </MemoryRouter>
                </QueryClientProvider>
            );
        });
    }

    async function flush(): Promise<void> {
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
    }

    it('validates Buka Kasir opening cash and sends the open payload', async () => {
        const invalidateSpy = vi.spyOn(queryClient, 'invalidateQueries');

        await mount(null);
        await act(async () => {
            clickElement(findButton(container, 'Buka Kasir'));
        });

        expect(findField(container, 'Saldo Awal')).toBeDefined();

        await act(async () => {
            clickElement(findButton(container, 'Buka Kasir', 'last'));
        });
        expect(api.openCashierShift).not.toHaveBeenCalled();
        expect(container.textContent).toContain('Saldo awal wajib berupa angka 0 atau lebih.');

        await act(async () => {
            setFieldValue(container, 'Saldo Awal', '-10');
        });
        await act(async () => {
            clickElement(findButton(container, 'Buka Kasir', 'last'));
        });
        expect(api.openCashierShift).not.toHaveBeenCalled();

        await act(async () => {
            setFieldValue(container, 'Saldo Awal', '150000');
        });
        await act(async () => {
            clickElement(findButton(container, 'Buka Kasir', 'last'));
        });
        await flush();

        expect(api.openCashierShift).toHaveBeenCalledWith({ opening_cash: 150000 });
        for (const key of [
            ['cashier-shifts'],
            ['dashboard'],
            ['cashier'],
            ['reports'],
        ]) {
            expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: key });
        }
    });

    it('shows a live Selisih Kas preview while typing the counted cash', async () => {
        await mount(shift());
        await act(async () => {
            clickElement(findButton(container, 'Lihat / Tutup Kasir'));
        });

        expect(container.textContent).toContain('Selisih Kas');

        await act(async () => {
            setFieldValue(container, 'Kas Fisik', '450000');
        });
        expect(container.textContent).toContain('Kurang');
        expect(container.textContent).toContain('-Rp 50.000');

        await act(async () => {
            setFieldValue(container, 'Kas Fisik', '500000');
        });
        expect(container.textContent).toContain('Pas');
        expect(container.textContent).toContain('Rp 0');

        await act(async () => {
            setFieldValue(container, 'Kas Fisik', '550000');
        });
        expect(container.textContent).toContain('Lebih');
        expect(container.textContent).toContain('+Rp 50.000');
    });

    it('validates close cash, sends trimmed notes, and invalidates shift queries', async () => {
        const invalidateSpy = vi.spyOn(queryClient, 'invalidateQueries');

        await mount(shift());
        await act(async () => {
            clickElement(findButton(container, 'Lihat / Tutup Kasir'));
        });

        await act(async () => {
            clickElement(findButton(container, 'Tutup Kasir'));
        });
        expect(api.closeCashierShift).not.toHaveBeenCalled();
        expect(container.textContent).toContain('Kas fisik wajib berupa angka 0 atau lebih.');

        await act(async () => {
            setFieldValue(container, 'Kas Fisik', '450000');
        });
        await act(async () => {
            setFieldValue(container, 'Catatan', '  kurang receh  ');
        });
        await act(async () => {
            clickElement(findButton(container, 'Tutup Kasir'));
        });
        await flush();

        expect(api.closeCashierShift).toHaveBeenCalledWith('shift-1', {
            counted_cash: 450000,
            notes: 'kurang receh',
        });
        for (const key of [
            ['cashier-shifts'],
            ['dashboard'],
            ['cashier'],
            ['reports'],
        ]) {
            expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: key });
        }
    });

    it('omits notes when the close notes field is blank', async () => {
        await mount(shift());
        await act(async () => {
            clickElement(findButton(container, 'Lihat / Tutup Kasir'));
        });
        await act(async () => {
            setFieldValue(container, 'Kas Fisik', '500000');
        });
        await act(async () => {
            clickElement(findButton(container, 'Tutup Kasir'));
        });
        await flush();

        expect(api.closeCashierShift).toHaveBeenCalledWith('shift-1', { counted_cash: 500000 });
    });

    it('shows the server error message from errorMessage when closing fails', async () => {
        vi.mocked(api.closeCashierShift).mockRejectedValueOnce(new Error('Gagal menutup shift.'));

        await mount(shift());
        await act(async () => {
            clickElement(findButton(container, 'Lihat / Tutup Kasir'));
        });
        await act(async () => {
            setFieldValue(container, 'Kas Fisik', '500000');
        });
        await act(async () => {
            clickElement(findButton(container, 'Tutup Kasir'));
        });
        await flush();

        expect(container.textContent).toContain('Gagal menutup shift.');
    });
});
