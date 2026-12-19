import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, type ReactNode } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Invoice } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { clickElement, fireEvent, installMiniDom, MiniElement, type MiniDom } from '../../test/miniDom';
import { CheckoutDialog } from './CheckoutDialog';

const navigateSpy = vi.hoisted(() => vi.fn());
const onCloseSpy = vi.hoisted(() => vi.fn());
const mutationPending = vi.hoisted(() => ({ value: false }));

vi.mock('react-router', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react-router')>();

    return {
        ...actual,
        useNavigate: () => navigateSpy,
    };
});

type MutationConfig = {
    mutationFn: () => Promise<unknown>;
    onSuccess?: (...args: unknown[]) => void;
    onError?: (...args: unknown[]) => void;
};
type ButtonProps = { children?: ReactNode; onClick?: () => void; [key: string]: unknown };
type SelectProps = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
    [key: string]: unknown;
};

const apiCalls: Array<{ method: 'downPayment' | 'settle'; data: Record<string, unknown> }> = [];

vi.mock('../../api/queries', () => ({
    api: {
        downPayment: (_id: string, data: Record<string, unknown>) => {
            apiCalls.push({ method: 'downPayment', data });
            return Promise.resolve({});
        },
        settle: (_id: string, data: Record<string, unknown>) => {
            apiCalls.push({ method: 'settle', data });
            return Promise.resolve({});
        },
    },
}));

const mutations: MutationConfig[] = [];

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useMutation: (config: MutationConfig) => {
            mutations.push(config);
            return { mutate: vi.fn(() => config.mutationFn()), isPending: mutationPending.value };
        },
    };
});

const buttonProps: ButtonProps[] = [];

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            buttonProps.push(props);
            return (actual.Button as unknown as (props: ButtonProps) => ReactNode)(props);
        },
    };
});

const selectProps: SelectProps[] = [];

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: SelectProps) => {
            selectProps.push(props);
            return (actual.Select as unknown as (props: SelectProps) => ReactNode)(props);
        },
    };
});

// AuthProvider owns the first two useState calls (user, loading); CheckoutDialog owns the next six.
const MODE = 2;
const AMOUNT = 3;
const CASH_RECEIVED = 4;
const METHOD = 5;

let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};
const stateWrites: Array<[number, unknown]> = [];
let captureStateWrites = false;
// Live miniDom renders delegate to the real useState (seeded from stateOverrides)
// so effects/listeners run; SSR renders keep the index-mock behaviour above.
let liveState = false;

// SSR cannot keep edited state between renders; capture setter writes and re-render with overrides.
vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in stateOverrides ? stateOverrides[index] : resolved;

            if (liveState) {
                return actual.useState(() => value);
            }

            return [
                value,
                (next: unknown) => {
                    const updated = typeof next === 'function'
                        ? (next as (current: unknown) => unknown)(value)
                        : next;

                    if (captureStateWrites) {
                        stateWrites.push([index, updated]);
                    }
                },
            ];
        },
    };
});

const invoice = (status: number): Invoice => ({
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-30',
    deadline: null,
    status,
    pickup_status: 0,
    pickup_date: null,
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
    accounts_receivable: '100000.00',
    grand_total: '100000.00',
});

function renderDialog(
    status: number,
    overrides: Record<number, unknown> = {},
    invoiceOverrides: Partial<Invoice> = {}
): string {
    stateOverrides = overrides;
    stateCall = 0;
    buttonProps.length = 0;
    selectProps.length = 0;
    mutations.length = 0;
    apiCalls.length = 0;
    navigateSpy.mockClear();
    onCloseSpy.mockClear();

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    const html = renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <CheckoutDialog
                    invoice={{ ...invoice(status), ...invoiceOverrides }}
                    onClose={onCloseSpy}
                />
            </AuthProvider>
        </QueryClientProvider>
    );

    // Reset after rendering so a test can set the flag before renderDialog
    // (the captured mutation objects keep the pending snapshot they rendered with).
    mutationPending.value = false;

    return html;
}

function clickConfirm(): void {
    const confirm = buttonProps.find((props) => props.children === 'Konfirmasi');

    expect(confirm).toBeDefined();
    (confirm?.onClick as () => void)?.();
}

function clickReceiptButton(): void {
    // Children is a ReactNode array ([string, Kbd]); the strict Konfirmasi finder cannot match it.
    const receipt = buttonProps.find(
        (props) =>
            Array.isArray(props.children) && String(props.children[0]).includes('Bayar & Cetak Nota')
    );

    expect(receipt, 'Bayar & Cetak Nota button').toBeDefined();
    (receipt?.onClick as () => void)?.();
}

function markedInputLabelText(html: string): { label: string; inputTag: string } {
    const inputTag = html.match(/<input[^>]*data-shortcut-payment="true"[^>]*>/)?.[0] ?? '';
    const id = inputTag.match(/\sid="([^"]+)"/)?.[1] ?? '';
    const labelHtml = id
        ? (html.match(new RegExp(`<label[^>]*for="${id}"[^>]*>([\\s\\S]*?)</label>`))?.[1] ?? '')
        : '';

    return { label: labelHtml.replace(/<[^>]+>/g, ' '), inputTag };
}

function countOccurrences(html: string, needle: string): number {
    return (html.match(new RegExp(needle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'g')) ?? []).length;
}

describe('CheckoutDialog payment guards', () => {
    it('shows the first-DP minimum hint on an unpaid invoice', () => {
        const html = renderDialog(0);

        expect(html).toContain('Minimal Rp 70.000 (70% dari total pesanan).');
        expect(html).toContain('aria-required="true"');
        expect(html).not.toContain('Diatur khusus');
    });

    it('uses the invoice effective minimum and flags an override', () => {
        const html = renderDialog(0, {}, {
            effective_min_dp_percent: '25.00',
            min_dp_override_percent: '25.00',
        });

        expect(html).toContain('Minimal Rp 25.000 (25% dari total pesanan).');
        expect(html).toContain('Diatur khusus');
    });

    it('shows the settlement minimum hint on a DP invoice', () => {
        const html = renderDialog(1);

        expect(html).toContain('Uang diterima');
        expect(html).toContain('Minimal Rp 100.000 (jumlah pelunasan).');
        expect(html).toContain('aria-required="true"');
        expect(html).not.toContain('Opsional.');
        expect(html).not.toContain('Wajib diisi.');
    });
});

describe('CheckoutDialog down payment cash input', () => {
    it('test_dp_mode_shows_cash_input_only_for_cash', () => {
        expect(renderDialog(1)).toContain('Uang diterima');

        expect(renderDialog(1, { [MODE]: 'down_payment' })).toContain('Uang diterima');

        stateWrites.length = 0;
        captureStateWrites = true;
        const onChange = selectProps.at(-1)?.onChange;
        expect(onChange).toBeTypeOf('function');
        (onChange as (event: { target: { value: string } }) => void)({
            target: { value: 'Transfer' },
        });
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([CASH_RECEIVED, '']);

        const overrides: Record<number, unknown> = { [MODE]: 'down_payment' };
        for (const [index, value] of stateWrites) {
            overrides[index] = value;
        }

        expect(renderDialog(1, overrides)).not.toContain('Uang diterima');
    });

    it('test_dp_mutation_body_carries_cash_received_for_cash', () => {
        renderDialog(0, {
            [MODE]: 'down_payment',
            [AMOUNT]: '70000',
            [CASH_RECEIVED]: '80000',
        });

        clickConfirm();

        expect(apiCalls.find((call) => call.method === 'downPayment')?.data).toMatchObject({
            amount: 70000,
            payment_method: 'Cash',
            cash_received: 80000,
        });
    });

    it('test_dp_mutation_body_sends_null_cash_received_for_non_cash', () => {
        renderDialog(0, {
            [MODE]: 'down_payment',
            [AMOUNT]: '70000',
            [CASH_RECEIVED]: '80000',
            [METHOD]: 'Transfer',
        });

        clickConfirm();

        expect(apiCalls.find((call) => call.method === 'downPayment')?.data).toMatchObject({
            amount: 70000,
            payment_method: 'Transfer',
            cash_received: null,
        });
    });
});

describe('CheckoutDialog settlement cash payload', () => {
    it('sends the nominal as cash_received for a non-cash settlement', () => {
        renderDialog(1, { [METHOD]: 'Transfer' });

        clickConfirm();

        expect(apiCalls.find((call) => call.method === 'settle')?.data).toMatchObject({
            payment_method: 'Transfer',
            cash_received: 100000,
        });
    });
});

describe('CheckoutDialog Bayar & Cetak Nota', () => {
    it('renders the secondary receipt button with the F9 shortcut', () => {
        const html = renderDialog(0);

        expect(html).toContain('Bayar &amp; Cetak Nota');
        expect(html).toContain('Pintasan F9');
        expect(html).toContain('aria-keyshortcuts="F9"');
        expect(html).toContain('>F9</span>');
    });

    it('pays and navigates to the receipt only after a successful receipt-intent submit', () => {
        const invalidateSpy = vi.spyOn(QueryClient.prototype, 'invalidateQueries');

        try {
            renderDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

            clickReceiptButton();

            expect(apiCalls.find((call) => call.method === 'downPayment')?.data).toMatchObject({
                amount: 70000,
            });
            expect(navigateSpy).not.toHaveBeenCalled();
            expect(onCloseSpy).not.toHaveBeenCalled();

            mutations[0]?.onSuccess?.();

            expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['invoice'] });
            expect(onCloseSpy).toHaveBeenCalledTimes(1);
            expect(navigateSpy).toHaveBeenCalledWith('/orders/inv-1/receipt');
        } finally {
            invalidateSpy.mockRestore();
        }
    });

    it('does not call the API or navigate when the amount is below the minimum', () => {
        renderDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '1000' });

        clickReceiptButton();

        expect(apiCalls).toHaveLength(0);
        expect(navigateSpy).not.toHaveBeenCalled();
        expect(onCloseSpy).not.toHaveBeenCalled();
    });

    it('keeps Konfirmasi closing without navigating to the receipt', () => {
        renderDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

        clickConfirm();
        expect(apiCalls.find((call) => call.method === 'downPayment')).toBeDefined();

        mutations[0]?.onSuccess?.();

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).not.toHaveBeenCalled();
    });

    it('settles and navigates to the receipt only after a successful receipt-intent submit', () => {
        const invalidateSpy = vi.spyOn(QueryClient.prototype, 'invalidateQueries');

        try {
            renderDialog(1, { [MODE]: 'settlement', [METHOD]: 'Transfer' });

            clickReceiptButton();

            expect(apiCalls.find((call) => call.method === 'settle')?.data).toMatchObject({
                payment_method: 'Transfer',
                cash_received: 100000,
            });
            expect(navigateSpy).not.toHaveBeenCalled();
            expect(onCloseSpy).not.toHaveBeenCalled();

            mutations[1]?.onSuccess?.();

            expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['invoices'] });
            expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ['invoice'] });
            expect(onCloseSpy).toHaveBeenCalledTimes(1);
            expect(navigateSpy).toHaveBeenCalledWith('/orders/inv-1/receipt');
        } finally {
            invalidateSpy.mockRestore();
        }
    });

    it('keeps settlement Konfirmasi closing without navigating to the receipt', () => {
        renderDialog(1, { [MODE]: 'settlement', [METHOD]: 'Transfer' });

        clickConfirm();
        expect(apiCalls.find((call) => call.method === 'settle')?.data).toMatchObject({
            payment_method: 'Transfer',
            cash_received: 100000,
        });

        mutations[1]?.onSuccess?.();

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).not.toHaveBeenCalled();
    });

    it('resets receipt intent after a failed down-payment submit so a later Konfirmasi does not navigate', () => {
        renderDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

        clickReceiptButton();

        expect(apiCalls).toHaveLength(1);
        expect(apiCalls[0]?.method).toBe('downPayment');
        expect(navigateSpy).not.toHaveBeenCalled();
        expect(onCloseSpy).not.toHaveBeenCalled();

        mutations[0]?.onError?.(new Error('Network Error'));

        expect(navigateSpy).not.toHaveBeenCalled();
        expect(onCloseSpy).not.toHaveBeenCalled();

        clickConfirm();

        expect(apiCalls).toHaveLength(2);

        mutations[0]?.onSuccess?.();

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).not.toHaveBeenCalled();
    });

    it('resets receipt intent after a failed settlement submit so a later Konfirmasi does not navigate', () => {
        renderDialog(1, { [MODE]: 'settlement', [METHOD]: 'Transfer' });

        clickReceiptButton();

        expect(apiCalls).toHaveLength(1);
        expect(apiCalls[0]?.method).toBe('settle');
        expect(navigateSpy).not.toHaveBeenCalled();
        expect(onCloseSpy).not.toHaveBeenCalled();

        mutations[1]?.onError?.(new Error('Network Error'));

        expect(navigateSpy).not.toHaveBeenCalled();
        expect(onCloseSpy).not.toHaveBeenCalled();

        clickConfirm();

        expect(apiCalls).toHaveLength(2);

        mutations[1]?.onSuccess?.();

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).not.toHaveBeenCalled();
    });

    it('clears receipt intent on API error so a later success callback does not navigate', () => {
        renderDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

        clickReceiptButton();
        expect(apiCalls).toHaveLength(1);

        mutations[0]?.onError?.(new Error('Network Error'));

        // The harness drives success manually; a stale receipt intent must not
        // turn a later success callback into a receipt navigation.
        mutations[0]?.onSuccess?.();

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).not.toHaveBeenCalled();
    });

    it('does not mutate while a payment is pending', () => {
        mutationPending.value = true;

        try {
            renderDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

            clickReceiptButton();
            clickConfirm();

            expect(apiCalls).toHaveLength(0);
            expect(navigateSpy).not.toHaveBeenCalled();
            expect(onCloseSpy).not.toHaveBeenCalled();
        } finally {
            mutationPending.value = false;
        }
    });
});

describe('CheckoutDialog priority fee', () => {
    it('shows the priority fee row in the breakdown when the fee is positive', () => {
        const html = renderDialog(1, {}, { priority: 2, priority_fee: '15000.00' });

        expect(html).toMatch(/<dt[^>]*>Biaya prioritas<\/dt>/);
        expect(html).toContain('Rp 15.000');
    });

    it('omits the priority fee row when the fee is zero', () => {
        expect(renderDialog(1)).not.toContain('Biaya prioritas');
    });
});

describe('CheckoutDialog manual discount removal', () => {
    it('has no discount input in settlement mode', () => {
        const html = renderDialog(1);

        expect(html).not.toMatch(/<label[^>]*>Diskon<\/label>/);
    });

    it('shows an existing invoice discount read-only', () => {
        const html = renderDialog(1, {}, { discount: '15000.00' });

        expect(html).toMatch(/<dt[^>]*>Diskon<\/dt>/);
        expect(html).toContain('Rp 15.000');
    });

    it('sends a settlement payload without a discount key', () => {
        renderDialog(1, { [METHOD]: 'Transfer' });

        clickConfirm();

        const data = apiCalls.find((call) => call.method === 'settle')?.data ?? {};

        expect(data).not.toHaveProperty('discount');
    });
});

describe('CheckoutDialog F8 payment marker', () => {
    it('marks Jumlah Pembayaran (not DP-mode cash received) in DP mode', () => {
        const html = renderDialog(0);

        expect(countOccurrences(html, 'data-shortcut-payment="true"')).toBe(1);
        expect(html).toContain('aria-keyshortcuts="F8"');
        expect(html).not.toContain('aria-label="Pintasan F8"');
        expect(html).toContain('title="Pintasan F8"');
        expect(html).toContain('<span class="sr-only">Pintasan F8</span>');
        expect(html).toContain('aria-hidden="true">F8</span>');
        expect(html).toContain('coarse:min-h-12');

        const { label, inputTag } = markedInputLabelText(html);
        expect(label).toContain('Jumlah Pembayaran');
        expect(inputTag).toContain('aria-keyshortcuts="F8"');
    });

    it('marks Uang diterima in settlement Cash mode', () => {
        const html = renderDialog(1);

        expect(countOccurrences(html, 'data-shortcut-payment="true"')).toBe(1);

        const { label } = markedInputLabelText(html);
        expect(label).toContain('Uang diterima');
        expect(label).toContain('F8');
    });

    it('marks the read-only Nominal dibayar in settlement Transfer/QRIS mode', () => {
        for (const method of ['Transfer', 'QRIS']) {
            const html = renderDialog(1, { [METHOD]: method });

            expect(countOccurrences(html, 'data-shortcut-payment="true"')).toBe(1);

            const { label, inputTag } = markedInputLabelText(html);
            expect(label).toContain('Nominal dibayar');
            expect(inputTag).toContain('readOnly');
        }
    });
});

describe('CheckoutDialog F8 shortcut (live)', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let mounted = false;
    let liveQueryClient: QueryClient;

    function markedInput(): MiniElement {
        const element = container.querySelector('[data-shortcut-payment="true"]') as MiniElement | null;
        expect(element, 'marked payment input').toBeTruthy();

        return element!;
    }

    function labelTextFor(element: MiniElement): string {
        const labels = container.querySelectorAll('label') as MiniElement[];
        const label = labels.find(
            (candidate) => candidate.getAttribute('for') !== null
                && candidate.getAttribute('for') === element.getAttribute('id')
        );

        return label?.textContent ?? '';
    }

    async function mountDialog(status: number, overrides: Record<number, unknown> = {}): Promise<void> {
        stateOverrides = overrides;
        stateCall = 2;
        liveState = true;
        buttonProps.length = 0;
        selectProps.length = 0;
        mutations.length = 0;
        apiCalls.length = 0;
        navigateSpy.mockClear();
        onCloseSpy.mockClear();
        mutationPending.value = false;
        liveQueryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

        await act(async () => {
            root.render(
                <QueryClientProvider client={liveQueryClient}>
                    <CheckoutDialog invoice={invoice(status)} onClose={onCloseSpy} />
                </QueryClientProvider>
            );
        });
        mounted = true;
    }

    async function rerenderDialog(status: number): Promise<void> {
        await act(async () => {
            root.render(
                <QueryClientProvider client={liveQueryClient}>
                    <CheckoutDialog invoice={invoice(status)} onClose={onCloseSpy} />
                </QueryClientProvider>
            );
        });
    }

    async function unmountDialog(): Promise<void> {
        if (!mounted) {
            return;
        }
        await act(async () => {
            root.unmount();
        });
        mounted = false;
    }

    function pressF8(init: Record<string, unknown> = {}): boolean {
        return fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'F8', ...init });
    }

    function pressF9(init: Record<string, unknown> = {}): boolean {
        return fireEvent(dom.document.body as unknown as MiniElement, 'keydown', { key: 'F9', ...init });
    }

    function receiptButton(): MiniElement {
        const buttons = container.querySelectorAll('button') as MiniElement[];
        const button = buttons.find((candidate) => candidate.textContent.includes('Bayar & Cetak Nota'));
        expect(button, 'Bayar & Cetak Nota button').toBeDefined();

        return button!;
    }

    function confirmButton(): MiniElement {
        const buttons = container.querySelectorAll('button') as MiniElement[];
        const button = buttons.find((candidate) => candidate.textContent.trim() === 'Konfirmasi');
        expect(button, 'Konfirmasi button').toBeDefined();

        return button!;
    }

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
        mounted = false;
        dom.document.activeElement = dom.document.body;
    });

    afterEach(async () => {
        await unmountDialog().catch(() => undefined);
        liveState = false;
        mutationPending.value = false;
        container.remove();
        for (const child of [...dom.document.body.childNodes]) {
            if (child !== (container as unknown as MiniElement)) {
                dom.document.body.removeChild(child);
            }
        }
        dom.document.activeElement = dom.document.body;
    });

    it('focuses Jumlah Pembayaran on F8 in DP mode', async () => {
        await mountDialog(0);
        const target = markedInput();

        expect(labelTextFor(target)).toContain('Jumlah Pembayaran');

        const result = pressF8();

        expect(result).toBe(false);
        expect(dom.document.activeElement).toBe(target);
    });

    it('focuses Uang diterima on F8 in settlement Cash mode, even from another dialog input', async () => {
        await mountDialog(1);
        const target = markedInput();

        expect(labelTextFor(target)).toContain('Uang diterima');

        const result = pressF8();

        expect(result).toBe(false);
        expect(dom.document.activeElement).toBe(target);
    });

    it('focuses Jumlah Pembayaran on F8 even when focus is in the DP-mode cash input', async () => {
        await mountDialog(0);
        const target = markedInput();
        const inputs = container.querySelectorAll('input') as MiniElement[];
        const cashInput = inputs.find(
            (input) => input !== target && labelTextFor(input).includes('Uang diterima')
        );
        expect(cashInput, 'DP-mode cash input').toBeDefined();

        cashInput!.focus();
        expect(dom.document.activeElement).toBe(cashInput);

        const result = fireEvent(cashInput!, 'keydown', { key: 'F8' });

        expect(result).toBe(false);
        expect(dom.document.activeElement).toBe(target);
    });

    it('focuses the read-only Nominal dibayar on F8 in settlement Transfer mode', async () => {
        await mountDialog(1, { [METHOD]: 'Transfer' });
        const target = markedInput();

        expect(labelTextFor(target)).toContain('Nominal dibayar');

        const result = pressF8();

        expect(result).toBe(false);
        expect(dom.document.activeElement).toBe(target);
    });

    it('ignores F8 with modifiers, repeat, or composing', async () => {
        await mountDialog(0);
        const target = markedInput();

        for (const init of [
            { ctrlKey: true },
            { altKey: true },
            { metaKey: true },
            { repeat: true },
            { isComposing: true },
        ]) {
            dom.document.activeElement = dom.document.body;
            const result = pressF8(init);
            expect(result).toBe(true);
            expect(dom.document.activeElement).not.toBe(target);
        }
    });

    it('is a no-op after the dialog unmounts (closed)', async () => {
        await mountDialog(0);
        const target = markedInput();
        await unmountDialog();

        dom.document.activeElement = dom.document.body;
        const result = pressF8();

        expect(result).toBe(true);
        expect(dom.document.activeElement).not.toBe(target);
    });

    it('pays and navigates to the receipt when Bayar & Cetak Nota is clicked (live)', async () => {
        await mountDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

        await act(async () => {
            clickElement(receiptButton());
        });

        expect(apiCalls.find((call) => call.method === 'downPayment')?.data).toMatchObject({
            amount: 70000,
        });
        expect(navigateSpy).not.toHaveBeenCalled();

        await act(async () => {
            mutations[0]?.onSuccess?.();
        });

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).toHaveBeenCalledWith('/orders/inv-1/receipt');
    });

    it('submits with receipt intent on F9 and navigates on success', async () => {
        await mountDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

        const result = pressF9();

        expect(result).toBe(false);
        expect(apiCalls.find((call) => call.method === 'downPayment')).toBeDefined();
        expect(navigateSpy).not.toHaveBeenCalled();

        await act(async () => {
            mutations[0]?.onSuccess?.();
        });

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).toHaveBeenCalledWith('/orders/inv-1/receipt');
    });

    it('ignores F9 with modifiers, repeat, or composing', async () => {
        await mountDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

        for (const init of [
            { ctrlKey: true },
            { altKey: true },
            { metaKey: true },
            { repeat: true },
            { isComposing: true },
        ]) {
            const result = pressF9(init);
            expect(result).toBe(true);
            expect(apiCalls).toHaveLength(0);
            expect(navigateSpy).not.toHaveBeenCalled();
        }
    });

    it('settles and navigates to the receipt on F9 in settlement mode (live)', async () => {
        await mountDialog(1, { [MODE]: 'settlement', [METHOD]: 'Transfer' });

        const result = pressF9();

        expect(result).toBe(false);
        expect(apiCalls.find((call) => call.method === 'settle')?.data).toMatchObject({
            payment_method: 'Transfer',
            cash_received: 100000,
        });
        expect(navigateSpy).not.toHaveBeenCalled();
        expect(onCloseSpy).not.toHaveBeenCalled();

        await act(async () => {
            mutations.at(-1)?.onSuccess?.();
        });

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).toHaveBeenCalledWith('/orders/inv-1/receipt');
    });

    it('preserves close intent when F9 is pressed while a submit is pending (live)', async () => {
        await mountDialog(0, { [MODE]: 'down_payment', [AMOUNT]: '70000' });

        await act(async () => {
            clickElement(confirmButton());
        });

        expect(apiCalls).toHaveLength(1);
        expect(apiCalls[0]?.method).toBe('downPayment');
        expect(navigateSpy).not.toHaveBeenCalled();
        expect(onCloseSpy).not.toHaveBeenCalled();

        mutationPending.value = true;

        try {
            await rerenderDialog(0);

            const result = pressF9();

            expect(result).toBe(false);
            expect(apiCalls).toHaveLength(1);
            expect(navigateSpy).not.toHaveBeenCalled();
            expect(onCloseSpy).not.toHaveBeenCalled();
        } finally {
            mutationPending.value = false;
        }

        await rerenderDialog(0);

        await act(async () => {
            mutations.at(-1)?.onSuccess?.();
        });

        expect(onCloseSpy).toHaveBeenCalledTimes(1);
        expect(navigateSpy).not.toHaveBeenCalled();
    });
});
