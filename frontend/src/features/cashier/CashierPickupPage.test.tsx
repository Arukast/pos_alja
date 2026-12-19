import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Invoice, Order } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import type { RowAction } from '../../components/ui/RowActions';
import { formatDateTime } from '../../lib/dates';
import { buildWhatsAppUrl, waOrderReadyMessage } from '../../lib/whatsapp';
import {
    buildPickupPayload,
    CashierPickupPage,
    defaultPickupAt,
    isPickupInFuture,
    pickupEligibility,
} from './CashierPickupPage';

type ButtonProps = {
    children?: ReactNode;
    disabled?: boolean;
    loading?: boolean;
    onClick?: () => void;
    [key: string]: unknown;
};

type CheckboxProps = {
    label: string;
    checked?: boolean;
    onChange?: (event: { target: { checked: boolean } }) => void;
    [key: string]: unknown;
};

type MutationConfig = {
    mutationFn: (variables: unknown) => Promise<unknown>;
    onSuccess?: (data: unknown, variables: unknown) => void;
    onError?: (error: unknown, variables: unknown) => void;
};

type ResourceTableProps = {
    queryKey: readonly unknown[];
    queryFn: (params: {
        page: number;
        sort?: string;
        direction?: 'asc' | 'desc';
    }) => Promise<unknown>;
    [key: string]: unknown;
};

const buttons: ButtonProps[] = [];
const checkboxes: CheckboxProps[] = [];
const mutations: MutationConfig[] = [];
const resourceTables: ResourceTableProps[] = [];
const stateOverrides = new Map<number, unknown>();
let stateCalls = 0;

// AuthProvider owns the first two useState calls; then search, pickupStatus, confirmTarget,
// pickupAt, selectedOrderIds, notice. ResourceTable owns later state calls.
const CONFIRM_TARGET = 4;
const PICKUP_AT = 5;
const SELECTED_ORDER_IDS = 6;

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: <T,>(initial: T | (() => T)) => {
            const index = stateCalls++;
            const resolved = typeof initial === 'function' ? (initial as () => T)() : initial;
            const value = stateOverrides.has(index) ? (stateOverrides.get(index) as T) : resolved;

            return [
                value,
                (next: T | ((current: T) => T)) => {
                    const updated = typeof next === 'function'
                        ? (next as (current: T) => T)(value)
                        : next;

                    stateOverrides.set(index, updated);
                },
            ];
        },
    };
});

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useMutation: (config: MutationConfig) => {
            mutations.push(config);

            return {
                mutate: (variables: unknown) => {
                    void config.mutationFn(variables).then(
                        (data) => config.onSuccess?.(data, variables),
                        (error) => config.onError?.(error, variables)
                    );
                },
                isPending: false,
                variables: undefined,
            };
        },
    };
});

const navigateSpy = vi.hoisted(() => vi.fn());

vi.mock('react-router', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react-router')>();

    return {
        ...actual,
        useNavigate: () => navigateSpy,
    };
});

vi.mock('../../api/queries', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../api/queries')>();

    return {
        ...actual,
        api: {
            ...actual.api,
            pickup: vi.fn().mockResolvedValue({
                invoice: {
                    id: 'inv-1',
                    invoice_number: 'INV-001',
                    pickup_status: 1,
                    pickup_date: '2025-01-01 10:00:00',
                } as Invoice,
            }),
            invoices: vi.fn().mockResolvedValue({
                data: [],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
            }),
        },
    };
});

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            buttons.push(props);

            return (actual.Button as unknown as (props: ButtonProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Checkbox', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Checkbox')>();

    return {
        ...actual,
        Checkbox: (props: CheckboxProps) => {
            checkboxes.push(props);

            return (actual.Checkbox as unknown as (props: CheckboxProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ResourceTable', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ResourceTable')>();

    return {
        ...actual,
        ResourceTable: (props: ResourceTableProps) => {
            resourceTables.push(props);

            return (actual.ResourceTable as unknown as (props: ResourceTableProps) => ReactNode)(props);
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

function button(label: string): ButtonProps {
    const found = buttons.find(
        (props) => props.children === label || props['aria-label'] === label
    );

    expect(found, `button ${label}`).toBeDefined();

    return found!;
}

function checkbox(labelPart: string): CheckboxProps {
    const found = checkboxes.find((props) => props.label.includes(labelPart));

    expect(found, `checkbox ${labelPart}`).toBeDefined();

    return found!;
}

function renderPickup({
    invoices = [],
    initialPickupStatus,
    overrides = {},
    keepState = false,
}: {
    invoices?: Invoice[];
    initialPickupStatus?: 'pending' | 0 | 1 | 2;
    overrides?: Record<number, unknown>;
    keepState?: boolean;
} = {}): string {
    if (!keepState) {
        stateOverrides.clear();
    }

    for (const [key, value] of Object.entries(overrides)) {
        stateOverrides.set(Number(key), value);
    }

    stateCalls = 0;
    buttons.length = 0;
    checkboxes.length = 0;
    mutations.length = 0;
    resourceTables.length = 0;

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const status = initialPickupStatus ?? 'pending';

    queryClient.setQueryData(['cashier', 'pickup', status, '', '', '', 1], {
        data: invoices,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: invoices.length },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter>
                    <CashierPickupPage initialPickupStatus={initialPickupStatus} />
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

function renderPickedUp(picked: Invoice): string {
    return renderPickup({ invoices: [picked], initialPickupStatus: 1 });
}

function renderPending(
    pending: Invoice,
    overrides: Record<number, unknown> = {},
    keepState = false
): string {
    return renderPickup({ invoices: [pending], overrides, keepState });
}

beforeEach(() => {
    vi.mocked(api.pickup).mockClear();
    vi.mocked(api.invoices).mockClear();
});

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
    it('requires a fully paid invoice before any item can be picked up', () => {
        for (const status of [0, 1, 3]) {
            expect(
                pickupEligibility(
                    invoice({
                        status,
                        pickup_status: 0,
                        orders: [order({ status: 2 })],
                    })
                )
            ).toEqual({
                allowed: false,
                hint: 'Hanya invoice yang sudah lunas yang dapat diambil',
            });
        }
    });

    it('allows partial pickup when at least one completed item remains unpicked', () => {
        expect(
            pickupEligibility(
                invoice({
                    pickup_status: 0,
                    orders: [order({ id: 'a', status: 2 }), order({ id: 'b', status: 1 })],
                })
            )
        ).toEqual({ allowed: true, hint: null });
    });

    it('waits when there are no completed items left to pick up', () => {
        expect(pickupEligibility(invoice({ pickup_status: 0, orders: [] }))).toEqual({
            allowed: false,
            hint: 'Menunggu produksi selesai',
        });

        expect(
            pickupEligibility(invoice({ pickup_status: 0, orders: [order({ status: 1 })] }))
        ).toEqual({ allowed: false, hint: 'Menunggu produksi selesai' });
    });

    it('allows continuing partial pickup on remaining completed items', () => {
        expect(
            pickupEligibility(
                invoice({
                    pickup_status: 2,
                    orders: [
                        order({ id: 'a', status: 2, pickup_status: 1 }),
                        order({ id: 'b', status: 2, pickup_status: 0 }),
                    ],
                })
            )
        ).toEqual({ allowed: true, hint: null });

        expect(
            pickupEligibility(
                invoice({
                    pickup_status: 2,
                    orders: [
                        order({ id: 'a', status: 2, pickup_status: 1 }),
                        order({ id: 'b', status: 1, pickup_status: 0 }),
                    ],
                })
            )
        ).toEqual({ allowed: false, hint: 'Menunggu produksi selesai' });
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
        expect(html).toContain('aria-label="Tandai diambil"');
        expect(html).toContain('title="Menunggu produksi selesai"');
        expect(button('Tandai diambil').disabled).toBe(true);
    });

    it('renders the pickup button once at least one order is completed', () => {
        const html = renderPending(
            invoice({
                pickup_status: 0,
                orders: [order({ id: 'a', status: 2 }), order({ id: 'b', status: 1 })],
            })
        );

        expect(html).toContain('aria-label="Tandai diambil"');
        expect(html).not.toContain('Menunggu produksi selesai');
        expect(button('Tandai diambil').disabled).toBeFalsy();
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

    it('keeps partial pickup disabled until a completed item is selected', () => {
        const partial = invoice({
            pickup_status: 0,
            orders: [order({ id: 'a', status: 2 }), order({ id: 'b', status: 1 })],
        });

        renderPending(partial, { [CONFIRM_TARGET]: partial, [PICKUP_AT]: '' });

        expect(button('Ambil Item Terpilih').disabled).toBe(true);
        expect(buttons.some((props) => props.children === 'Ambil Semua')).toBe(false);
    });
});

describe('CashierPickupPage filter and partial pickup', () => {
    it('defaults to pending and requests pickup_status pending', async () => {
        renderPickup({ invoices: [] });

        expect(resourceTables.at(-1)).toBeDefined();
        await resourceTables.at(-1)!.queryFn({ page: 1 });

        expect(api.invoices).toHaveBeenCalledWith(
            expect.objectContaining({ status: 2, pickup_status: 'pending' })
        );
    });

    it('supports the pending, unpicked, partial, and picked filter options', async () => {
        const html = renderPickup({ invoices: [] });

        expect(html).toContain('Belum Diambil / Diambil Sebagian');
        expect(html).toContain('>Belum Diambil</option>');
        expect(html).toContain('>Diambil Sebagian</option>');
        expect(html).toContain('>Sudah Diambil</option>');

        renderPickup({ invoices: [], initialPickupStatus: 2 });
        await resourceTables.at(-1)!.queryFn({ page: 1 });

        expect(api.invoices).toHaveBeenCalledWith(
            expect.objectContaining({ pickup_status: 2 })
        );
    });

    it('shows the Diambil Sebagian badge and allows continuing with remaining items', () => {
        const partial = invoice({
            pickup_status: 2,
            orders: [
                order({ id: 'ord-a', status: 2, pickup_status: 1, file_name: 'sudah.pdf' }),
                order({ id: 'ord-b', status: 2, pickup_status: 0, file_name: 'sisa.pdf' }),
            ],
        });
        const html = renderPending(partial, {
            [CONFIRM_TARGET]: partial,
            [PICKUP_AT]: '',
        });

        expect(html).toContain('Diambil Sebagian');
        expect(button('Tandai diambil').disabled).toBeFalsy();
    });

    it('shows the shared delivery edit form in the pickup confirmation modal', () => {
        const target = invoice({
            pickup_status: 0,
            delivery_method: 'delivery',
            delivery_fee: '15000.00',
            delivery_address: 'Jl. Mawar 1',
            delivery_courier: 'JNE',
            delivery_tracking_number: 'JNE-123',
            orders: [order({ status: 2 })],
        });
        const html = renderPending(target, { [CONFIRM_TARGET]: target, [PICKUP_AT]: '' });

        expect(html).toContain('Pengiriman');
        expect(html).toMatch(/<option value="delivery" selected="">/);
        expect(html).toContain('Jl. Mawar 1');
        expect(html).toContain('value="JNE"');
        expect(html).toContain('JNE-123');
        expect(html).toContain('Simpan Pengiriman');
    });

    it('shows per-item checklist states for picked, completed, and uncompleted orders', () => {
        const target = invoice({
            pickup_status: 2,
            orders: [
                order({ id: 'ord-picked', status: 2, pickup_status: 1, file_name: 'sudah.pdf' }),
                order({ id: 'ord-ready', status: 2, pickup_status: 0, file_name: 'siap.pdf' }),
                order({ id: 'ord-waiting', status: 1, pickup_status: 0, file_name: 'proses.pdf' }),
            ],
        });
        const html = renderPending(target, { [CONFIRM_TARGET]: target, [PICKUP_AT]: '' });

        expect(html).toContain('Sudah diambil');
        expect(html).toContain('Belum selesai');
        expect(checkbox('siap.pdf')).toBeDefined();
        expect(checkboxes.some((props) => props.label.includes('sudah.pdf'))).toBe(false);
        expect(checkboxes.some((props) => props.label.includes('proses.pdf'))).toBe(false);
    });

    it('sends order_ids with only the selected completed unpicked items', () => {
        const target = invoice({
            id: 'inv-1',
            pickup_status: 0,
            orders: [
                order({ id: 'ord-a', status: 2, pickup_status: 0, file_name: 'a.pdf' }),
                order({ id: 'ord-b', status: 2, pickup_status: 0, file_name: 'b.pdf' }),
                order({ id: 'ord-c', status: 1, pickup_status: 0, file_name: 'c.pdf' }),
            ],
        });

        renderPending(target, {
            [CONFIRM_TARGET]: target,
            [PICKUP_AT]: '2025-01-01T10:00',
        });

        checkbox('a.pdf').onChange?.({ target: { checked: true } });
        expect(stateOverrides.get(SELECTED_ORDER_IDS)).toEqual(['ord-a']);

        renderPending(
            target,
            {
                [CONFIRM_TARGET]: target,
                [PICKUP_AT]: '2025-01-01T10:00',
            },
            true
        );
        button('Ambil Item Terpilih').onClick?.();

        expect(api.pickup).toHaveBeenCalledWith('inv-1', {
            pickup_date: '2025-01-01 10:00:00',
            order_ids: ['ord-a'],
        });
    });

    it('sends only order_ids when the pickup time is empty', () => {
        const partial = invoice({
            pickup_status: 2,
            orders: [
                order({ id: 'ord-a', status: 2, pickup_status: 1, file_name: 'sudah.pdf' }),
                order({ id: 'ord-b', status: 2, pickup_status: 0, file_name: 'sisa.pdf' }),
            ],
        });

        renderPending(partial, {
            [CONFIRM_TARGET]: partial,
            [PICKUP_AT]: '',
            [SELECTED_ORDER_IDS]: ['ord-b'],
        });
        button('Ambil Item Terpilih').onClick?.();

        expect(api.pickup).toHaveBeenCalledWith('inv-1', { order_ids: ['ord-b'] });
    });

    it('offers Ambil Semua only when all remaining items are completed and omits order_ids', () => {
        const withWaiting = invoice({
            pickup_status: 0,
            orders: [
                order({ id: 'ord-a', status: 2, pickup_status: 0, file_name: 'a.pdf' }),
                order({ id: 'ord-b', status: 1, pickup_status: 0, file_name: 'b.pdf' }),
            ],
        });

        renderPending(withWaiting, {
            [CONFIRM_TARGET]: withWaiting,
            [PICKUP_AT]: '2025-01-01T10:00',
        });
        expect(buttons.some((props) => props.children === 'Ambil Semua')).toBe(false);

        const allReady = invoice({
            pickup_status: 0,
            orders: [
                order({ id: 'ord-a', status: 2, pickup_status: 0, file_name: 'a.pdf' }),
                order({ id: 'ord-b', status: 2, pickup_status: 0, file_name: 'b.pdf' }),
            ],
        });

        renderPending(allReady, {
            [CONFIRM_TARGET]: allReady,
            [PICKUP_AT]: '2025-01-01T10:00',
        });
        const full = button('Ambil Semua');
        expect(full.disabled).toBeFalsy();
        full.onClick?.();

        expect(api.pickup).toHaveBeenCalledWith('inv-1', {
            pickup_date: '2025-01-01 10:00:00',
        });
        const [, payload] = vi.mocked(api.pickup).mock.calls.at(-1)!;
        expect(payload).not.toHaveProperty('order_ids');
    });
});

describe('CashierPickupPage WhatsApp ready action', () => {
    const readyInvoice = (overrides: Partial<Invoice> = {}): Invoice =>
        invoice({
            pickup_status: 0,
            customer: { id: 'cust-1', name: 'Toko Sinar', phone: '081234567890' },
            branch: { id: 'branch-1', name: 'Cabang Alja' },
            orders: [order({ id: 'ord-a', status: 2, pickup_status: 0 })],
            ...overrides,
        });

    it('shows Pesanan Selesai only with a completed unpicked order and phone', () => {
        const html = renderPending(readyInvoice());
        const expected = buildWhatsAppUrl(
            '081234567890',
            waOrderReadyMessage({
                invoiceNumber: 'INV-001',
                customerName: 'Toko Sinar',
                branchName: 'Cabang Alja',
            })
        );

        expect(html).toContain('aria-label="Pesanan Selesai"');
        expect(html).toContain('Pesanan Selesai');
        expect(expected).not.toBeNull();
        expect(html).toContain(expected!);

        expect(
            renderPending(
                readyInvoice({ orders: [order({ id: 'ord-a', status: 1, pickup_status: 0 })] })
            )
        ).not.toContain('Pesanan Selesai');

        expect(
            renderPending(
                readyInvoice({ orders: [order({ id: 'ord-a', status: 2, pickup_status: 1 })] })
            )
        ).not.toContain('Pesanan Selesai');

        expect(
            renderPending(
                readyInvoice({
                    customer: { id: 'cust-1', name: 'Toko Sinar', phone: null },
                })
            )
        ).not.toContain('Pesanan Selesai');
    });

    it('navigates client-side for the Nota row action without a raw anchor', () => {
        const ready = readyInvoice();
        const html = renderPending(ready);
        const actions = resourceTables.at(-1)!.actions as (row: Invoice) => RowAction[];
        const nota = actions(ready).find((action) => action.label === 'Nota');

        expect(nota).toBeDefined();
        expect(nota!.href).toBeUndefined();
        expect(html).not.toContain('href="/orders/inv-1/receipt"');

        navigateSpy.mockClear();
        nota!.onSelect!();
        expect(navigateSpy).toHaveBeenCalledWith('/orders/inv-1/receipt');
    });

    it('includes delivery courier and tracking in the ready message', () => {
        const html = renderPending(
            readyInvoice({
                delivery_method: 'delivery',
                delivery_courier: 'JNE',
                delivery_tracking_number: 'TRK-1',
            })
        );
        const expected = buildWhatsAppUrl(
            '081234567890',
            waOrderReadyMessage({
                invoiceNumber: 'INV-001',
                customerName: 'Toko Sinar',
                deliveryMethod: 'delivery',
                branchName: 'Cabang Alja',
                deliveryCourier: 'JNE',
                deliveryTrackingNumber: 'TRK-1',
            })
        );

        expect(expected).not.toBeNull();
        expect(html).toContain(expected!);
    });
});
