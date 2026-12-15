import type { ReactElement, ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Purchase, PurchaseItem } from '../../api/types';
import { ApiError } from '../../lib/errors';
import { purchaseRemainingAmount } from '../../lib/purchase';

type MutationConfig = {
    mutationFn: (payload: unknown) => Promise<unknown>;
    onSuccess: () => void;
    onError: (error: unknown) => void;
};

type CapturedButton = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
};

const state = vi.hoisted(() => ({
    mutations: [] as MutationConfig[],
    mutateCalls: [] as unknown[],
    invalidateQueries: vi.fn(),
    buttons: [] as CapturedButton[],
    writes: [] as Array<[number, unknown]>,
    capture: false,
    call: 0,
    overrides: {} as Record<number, unknown>,
    api: {
        payPurchase: vi.fn(),
        returnPurchase: vi.fn(),
        voidPurchase: vi.fn(),
    },
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.call++;
            const resolved =
                typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.overrides ? state.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    if (state.capture) {
                        state.writes.push([index, updated]);
                    }
                },
            ];
        },
    };
});

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
        useMutation: (config: MutationConfig) => {
            state.mutations.push(config);

            return {
                mutate: (payload: unknown) => {
                    state.mutateCalls.push(payload);
                    void config.mutationFn(payload);
                },
                isPending: false,
                isError: false,
                error: null,
                variables: undefined,
            };
        },
    };
});

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: CapturedButton) => {
            state.buttons.push(props);

            return (
                <button
                    type="button"
                    disabled={Boolean(props.disabled || props.loading)}
                    onClick={props.onClick}
                >
                    {props.children}
                </button>
            );
        },
    };
});

import { PurchasePaymentModal, validatePurchasePaymentAmount } from './PurchasePaymentModal';
import { PurchaseReturnModal } from './PurchaseReturnModal';
import { VoidPurchaseDialog, validateVoidPurchaseReason } from './VoidPurchaseDialog';

const purchaseItem = (overrides: Partial<PurchaseItem> = {}): PurchaseItem => ({
    id: 'pi1',
    material: { id: 'm1', name: 'Kain', unit: 'm2' },
    quantity: '2.00',
    unit_cost: '5000.00',
    subtotal: '10000.00',
    purchase_unit: null,
    purchase_quantity: null,
    purchase_unit_cost: null,
    conversion_factor: '1.0000',
    returned_quantity: '0.50',
    ...overrides,
});

const purchase = (overrides: Partial<Purchase> = {}): Purchase => ({
    id: 'p1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    user: { id: 'u1', name: 'Kasir' },
    purchased_at: '2026-12-01',
    supplier_id: 's1',
    supplier: 'CV Sinar Abadi',
    invoice_number: 'INV-1',
    payment_method: 'Tempo',
    payment_status: 'partial',
    paid_amount: '30000.00',
    returned_amount: '10000.00',
    due_date: '2026-12-10',
    voided_at: null,
    voided_by: null,
    void_reason: null,
    total_amount: '100000.00',
    notes: null,
    items: [purchaseItem()],
    created_at: '2026-12-01T00:00:00Z',
    ...overrides,
});

function renderElement(element: ReactElement, overrides: Record<number, unknown> = {}): string {
    state.overrides = overrides;
    state.call = 0;
    state.mutations = [];
    state.mutateCalls = [];
    state.buttons = [];

    return renderToStaticMarkup(element);
}

function overridesFromWrites(
    base: Record<number, unknown>,
    writes: Array<[number, unknown]>
): Record<number, unknown> {
    const next = { ...base };

    for (const [index, value] of writes) {
        next[index] = value;
    }

    return next;
}

function clickButton(label: string): void {
    const button = state.buttons.find((item) => item.children === label);

    expect(button).toBeDefined();
    button!.onClick?.();
}

beforeEach(() => {
    state.invalidateQueries.mockClear();
    state.mutations = [];
    state.mutateCalls = [];
    state.buttons = [];
    state.writes = [];
    state.capture = false;
    state.api.payPurchase.mockReset();
    state.api.payPurchase.mockResolvedValue({ payment: {}, purchase: {} });
    state.api.returnPurchase.mockReset();
    state.api.returnPurchase.mockResolvedValue({ purchase: {}, purchase_return: {} });
    state.api.voidPurchase.mockReset();
    state.api.voidPurchase.mockResolvedValue({ purchase: {} });
});

describe('PurchasePaymentModal', () => {
    it('shows the remaining payable and payment fields', () => {
        expect(purchaseRemainingAmount(purchase())).toBe('60000.00');
        expect(purchaseRemainingAmount(purchase({ paid_amount: '120000.00' }))).toBe('0.00');

        const html = renderElement(
            <PurchasePaymentModal purchase={purchase()} onClose={() => {}} />
        );

        expect(html).toContain('Bayar Hutang Pembelian');
        expect(html).toContain('Rp 60.000');
        expect(html).toContain('Jumlah Pembayaran');
        expect(html).toContain('Metode Pembayaran');
        expect(html).toContain('Tanggal Bayar');
        expect(html).toContain('Nomor Referensi');
        expect(html).toContain('Catatan');
        expect(html).toContain('value="Cash"');
        expect(html).toContain('value="Transfer"');
        expect(html).toContain('value="QRIS"');
    });

    it('validates the amount before submitting', () => {
        expect(validatePurchasePaymentAmount('', '60000.00')).toBe(
            'Jumlah pembayaran wajib lebih dari 0.'
        );
        expect(validatePurchasePaymentAmount('70000', '60000.00')).toBe(
            'Jumlah pembayaran melebihi sisa hutang pembelian.'
        );
        expect(validatePurchasePaymentAmount('60000', '60000.00')).toBeNull();

        const onClose = vi.fn();
        const element = <PurchasePaymentModal purchase={purchase()} onClose={onClose} />;
        renderElement(element, {
            0: {
                amount: '0',
                payment_method: 'Cash',
                paid_at: '2026-12-01',
                reference_number: '',
                notes: '',
            },
        });

        state.writes = [];
        state.capture = true;
        clickButton('Simpan Pembayaran');
        state.capture = false;

        expect(state.api.payPurchase).not.toHaveBeenCalled();

        const html = renderElement(element, overridesFromWrites({}, state.writes));
        expect(html).toContain('Jumlah pembayaran wajib lebih dari 0.');
    });

    it('submits the payment payload and invalidates affected queries', () => {
        const onClose = vi.fn();
        const form = {
            amount: '60000',
            payment_method: 'Transfer',
            paid_at: '2026-12-01',
            reference_number: 'TRX-1',
            notes: 'Lunas',
        };
        renderElement(
            <PurchasePaymentModal purchase={purchase()} onClose={onClose} />,
            { 0: form }
        );

        clickButton('Simpan Pembayaran');

        expect(state.api.payPurchase).toHaveBeenCalledWith('p1', {
            amount: '60000',
            payment_method: 'Transfer',
            paid_at: '2026-12-01',
            reference_number: 'TRX-1',
            notes: 'Lunas',
        });

        const mutation = state.mutations[0];
        mutation.onSuccess();

        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['purchases'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['suppliers'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });
        expect(onClose).toHaveBeenCalled();
    });

    it('maps and displays 422 payment errors', () => {
        const element = <PurchasePaymentModal purchase={purchase()} onClose={() => {}} />;
        renderElement(element);

        state.writes = [];
        state.capture = true;
        state.mutations[0].onError(
            new ApiError(422, {
                errors: { amount: ['Jumlah pembayaran melebihi sisa hutang pembelian.'] },
            })
        );
        state.capture = false;

        const html = renderElement(element, overridesFromWrites({}, state.writes));
        expect(html).toContain('Jumlah pembayaran melebihi sisa hutang pembelian.');
    });
});

describe('PurchaseReturnModal', () => {
    it('shows each item remaining quantity and unit', () => {
        const items = [
            purchaseItem(),
            purchaseItem({
                id: 'pi2',
                material: { id: 'm2', name: 'Kertas', unit: 'lembar' },
                quantity: '1.00',
                returned_quantity: '1.00',
            }),
        ];
        const html = renderElement(
            <PurchaseReturnModal purchase={purchase({ items })} onClose={() => {}} />
        );

        expect(html).toContain('Retur Pembelian');
        expect(html).toContain('Kain');
        expect(html).toContain('Kertas');
        expect(html).toContain('Sisa');
        expect(html).toContain('1,5 m²');
        expect(html).toContain('0 lembar');
    });

    it('sends only filled items and invalidates stock-related queries', () => {
        const onClose = vi.fn();
        const items = [
            purchaseItem({ id: 'pi1' }),
            purchaseItem({ id: 'pi2', material: { id: 'm2', name: 'Kertas', unit: 'lembar' } }),
            purchaseItem({ id: 'pi3', material: { id: 'm3', name: 'Tinta', unit: 'liter' } }),
        ];
        const form = {
            returned_at: '2026-12-01',
            reason: 'Bahan rusak',
            notes: '',
            quantities: { pi1: '1', pi2: '', pi3: '   ' },
        };
        renderElement(
            <PurchaseReturnModal purchase={purchase({ items })} onClose={onClose} />,
            { 0: form }
        );

        clickButton('Simpan Retur');

        expect(state.api.returnPurchase).toHaveBeenCalledWith('p1', {
            returned_at: '2026-12-01',
            reason: 'Bahan rusak',
            notes: null,
            items: [{ purchase_item_id: 'pi1', quantity: '1' }],
        });

        state.mutations[0].onSuccess();

        for (const key of [
            ['purchases'],
            ['materials'],
            ['owner', 'materials'],
            ['manager', 'materials'],
            ['owner', 'ledgers'],
            ['manager', 'ledgers'],
            ['dashboard'],
            ['suppliers'],
            ['inventory-valuation'],
        ]) {
            expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: key });
        }

        expect(onClose).toHaveBeenCalled();
    });

    it('maps and displays insufficient stock errors', () => {
        const element = (
            <PurchaseReturnModal purchase={purchase()} onClose={() => {}} />
        );
        renderElement(element);

        state.writes = [];
        state.capture = true;
        state.mutations[0].onError(
            new ApiError(422, {
                message: 'Stok cabang tidak mencukupi untuk retur bahan ini.',
            })
        );
        state.capture = false;

        const html = renderElement(element, overridesFromWrites({}, state.writes));
        expect(html).toContain('Stok cabang tidak mencukupi untuk retur bahan ini.');
    });
});

describe('VoidPurchaseDialog', () => {
    it('explains stock reversal and validates the reason', () => {
        expect(validateVoidPurchaseReason('ab')).toBe('Alasan wajib 3-255 karakter.');
        expect(validateVoidPurchaseReason('   ')).toBe('Alasan wajib 3-255 karakter.');
        expect(validateVoidPurchaseReason('  Salah input  ')).toBeNull();

        const html = renderElement(
            <VoidPurchaseDialog purchase={purchase()} onClose={() => {}} />
        );

        expect(html).toContain('Batalkan Pembelian');
        expect(html).toContain('mengembalikan stok');
        expect(html).toContain('Alasan pembatalan');
        expect(html).toContain('3-255');
    });

    it('validates before calling the API and calls void with a trimmed reason', () => {
        const onClose = vi.fn();
        const element = <VoidPurchaseDialog purchase={purchase()} onClose={onClose} />;

        renderElement(element, { 0: 'ab' });
        state.writes = [];
        state.capture = true;
        clickButton('Batalkan Pembelian');
        state.capture = false;

        expect(state.api.voidPurchase).not.toHaveBeenCalled();

        const invalidHtml = renderElement(element, overridesFromWrites({ 0: 'ab' }, state.writes));
        expect(invalidHtml).toContain('Alasan wajib 3-255 karakter.');

        renderElement(element, { 0: '  Salah input  ' });
        clickButton('Batalkan Pembelian');

        expect(state.api.voidPurchase).toHaveBeenCalledWith('p1', {
            reason: 'Salah input',
        });

        state.mutations[0].onSuccess();

        for (const key of [
            ['purchases'],
            ['materials'],
            ['owner', 'materials'],
            ['manager', 'materials'],
            ['owner', 'ledgers'],
            ['manager', 'ledgers'],
            ['dashboard'],
            ['suppliers'],
            ['inventory-valuation'],
        ]) {
            expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: key });
        }

        expect(onClose).toHaveBeenCalled();
    });

    it('maps and displays void 422 errors', () => {
        const element = <VoidPurchaseDialog purchase={purchase()} onClose={() => {}} />;
        renderElement(element);

        state.writes = [];
        state.capture = true;
        state.mutations[0].onError(
            new ApiError(422, {
                message: 'Pembelian yang sudah memiliki retur tidak dapat dibatalkan.',
            })
        );
        state.capture = false;

        const html = renderElement(element, overridesFromWrites({}, state.writes));
        expect(html).toContain('Pembelian yang sudah memiliki retur tidak dapat dibatalkan.');
    });
});
