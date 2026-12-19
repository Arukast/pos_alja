import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { api, type Quote, type QuoteOptions } from '../../api/queries';
import type { Attribute, Invoice, Order, Product } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import { formatDate } from '../../lib/dates';
import { ApiError } from '../../lib/errors';
import { editPriorityFeeEstimate } from './attributeQuantities';
import { DesignerEditOrderPage } from './DesignerEditOrderPage';
import { lockedItemSubmission } from './orderSpecs';
import { invoiceItemPreviewRequest } from './quotePreview';

type ButtonProps = { children?: ReactNode; onClick?: () => void; [key: string]: unknown };

type SelectProps = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
    [key: string]: unknown;
};

type InputProps = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
    [key: string]: unknown;
};

type CheckboxProps = {
    label?: string;
    checked?: boolean;
    onChange?: (event: { target: { checked: boolean } }) => void;
    [key: string]: unknown;
};

type MutationConfig = {
    mutationFn: () => Promise<unknown>;
    onError?: (error: unknown) => void;
};

const selectProps: SelectProps[] = [];
const inputProps: InputProps[] = [];
const checkboxProps: CheckboxProps[] = [];
const buttonProps: ButtonProps[] = [];
const mutations: MutationConfig[] = [];

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useMutation: (config: MutationConfig) => {
            mutations.push(config);

            return { mutate: vi.fn(() => config.mutationFn()), isPending: false };
        },
    };
});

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

vi.mock('../../components/ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Input')>();

    return {
        ...actual,
        Input: (props: InputProps) => {
            inputProps.push(props);

            return (actual.Input as unknown as (props: InputProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Checkbox', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Checkbox')>();

    return {
        ...actual,
        Checkbox: (props: CheckboxProps) => {
            checkboxProps.push(props);

            return (actual.Checkbox as unknown as (props: CheckboxProps) => ReactNode)(props);
        },
    };
});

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

// AuthProvider owns the first two useState calls; the form owns the rest in declaration order.
const ITEMS = 2;
const PRIORITY = 4;
const NOTICE = 6;
const DELIVERY_METHOD = 7;
const DELIVERY_FEE = 8;
const DELIVERY_ADDRESS = 9;
const DELIVERY_COURIER = 10;
const DELIVERY_TRACKING_NUMBER = 11;

let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};
const stateWrites: Array<[number, unknown]> = [];
let captureStateWrites = false;

// SSR cannot keep edited state between renders; capture setter writes and re-render with overrides.
vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in stateOverrides ? stateOverrides[index] : resolved;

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

afterEach(() => {
    vi.restoreAllMocks();
});

const invoice: Invoice = {
    id: 'inv-1',
    invoice_number: 'INV-001',
    branch: null,
    customer: null,
    designer: null,
    created_date: '2026-11-27',
    deadline: null,
    status: 0,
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
    orders: [{
        id: 'order-1',
        product_id: 'p-banner',
        material_id: 'm-flexy',
        material: 'Flexy',
        customer_type: 'Reguler',
        discount_amount: '0.00',
        file_name: 'banner.pdf',
        notes: null,
        area: '2.00',
        width: '2',
        length: '1',
        quantity: '1',
        selected_attributes: [],
        ordered_at: '2026-11-27',
        designer_id: null,
        status: 0,
        pickup_status: 0,
        requires_design: false,
        design_mode: 'design_service',
        design_status: 2,
        design_approved_at: null,
        priority: 1,
        is_manual_price: false,
    }],
};

const options: QuoteOptions = {
    categories: [],
    products: [{
        id: 'p-banner',
        name: 'Spanduk Flexy',
        selling_unit: 'm2',
        price: '0.00',
        branch_id: 'br-1',
        branch_name: null,
        is_active: true,
        category: null,
        materials: [{ id: 'm-flexy', name: 'Flexy', yield_quantity: '1' }],
        material_ids: ['m-flexy'],
        requires_material: true,
        requires_design: true,
        uses_attributes: false,
        attribute_types: [],
        attribute_type_ids: [],
        compatible_attributes: [],
        attribute_ids: [],
    }],
    materials: [{ id: 'm-flexy', name: 'Flexy', type: 'roll', dimensions: null }],
    attributes: [],
    attribute_types: [],
    priority_surcharges: {
        high: { type: 'percent', value: '0.00' },
        urgent: { type: 'percent', value: '0.00' },
    },
};

const optionsWithSurcharges: QuoteOptions = {
    ...options,
    priority_surcharges: {
        high: { type: 'percent', value: '10.00' },
        urgent: { type: 'flat', value: '25000.00' },
    },
};

function renderEditPage(
    currentInvoice: Invoice = invoice,
    currentOptions: QuoteOptions = options,
    preview?: { key: string; data: Array<{ quote: Quote }> },
    overrides: Record<number, unknown> = {}
): string {
    stateOverrides = overrides;
    stateCall = 0;
    selectProps.length = 0;
    inputProps.length = 0;
    checkboxProps.length = 0;
    buttonProps.length = 0;
    mutations.length = 0;
    stateWrites.length = 0;

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['invoice', 'detail', 'inv-1'], { invoice: currentInvoice });
    queryClient.setQueryData(['quote-options', 'edit'], currentOptions);

    if (preview) {
        queryClient.setQueryData(['invoice-items-preview', preview.key], preview.data);
    }

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter initialEntries={['/designer/orders/inv-1/edit']}>
                    <Routes>
                        <Route path="/designer/orders/:id/edit" element={<DesignerEditOrderPage />} />
                    </Routes>
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

function changeSelect(label: string, value: string): void {
    const select = selectProps.find((props) => props.label === label);

    expect(select?.onChange).toBeTypeOf('function');
    select!.onChange!({ target: { value } });
}

function changeInput(label: string, value: string): void {
    const input = inputProps.find((props) => props.label === label);

    expect(input?.onChange).toBeTypeOf('function');
    input!.onChange!({ target: { value } });
}

function toggleCheckbox(label: string, checked: boolean): void {
    const checkbox = checkboxProps.find((props) => props.label === label);

    expect(checkbox?.onChange).toBeTypeOf('function');
    checkbox!.onChange!({ target: { checked } });
}

function clickButton(label: string): void {
    const button = buttonProps.find((props) => props.children === label);

    expect(button).toBeDefined();
    (button?.onClick as (() => void) | undefined)?.();
}

function previewFor(subtotal: string, order: Order = (invoice.orders ?? [])[0]) {
    const width = String(order.width ?? '1');
    const length = String(order.length ?? (Number(order.area) > 0 ? order.area : '1'));
    const requests = [invoiceItemPreviewRequest(
        {
            product_id: order.product_id ?? '',
            material_id: order.material_id,
            selected_attributes: order.selected_attributes,
            quantity: order.quantity,
            width,
            length,
            variant_id: order.variant_id ?? null,
            sides: Number(order.sides ?? 1),
            page_count: Number(order.page_count ?? 1),
        },
        order.attribute_quantities ?? {},
        'Reguler'
    )];

    return {
        key: JSON.stringify(requests),
        data: [{
            quote: {
                subtotal,
                area: 2,
                quantity: 1,
                unit_price: '45000.00',
                charge_multiplier: 1,
                quantity_discount_percent: '0.00',
                discount_amount: '0.00',
            },
        }],
    };
}

function reRenderWithWrites(
    invoiceToRender: Invoice = invoice,
    base: Record<number, unknown> = {},
    currentOptions: QuoteOptions = options
): string {
    const overrides = { ...base };

    for (const [index, value] of stateWrites) {
        overrides[index] = value;
    }

    return renderEditPage(invoiceToRender, currentOptions, undefined, overrides);
}

describe('DesignerEditOrderPage', () => {
    it('offers a separate product select and material select for an editable invoice', () => {
        const html = renderEditPage();

        expect(html).toContain('>Produk<');
        expect(html).not.toContain('>Produk dan bahan<');
        expect(html).toContain('>Bahan<');
        expect(html).toMatch(/<option value="m-flexy"[^>]*>Flexy<\/option>/);
    });

    it('keeps a saved inactive material in the Bahan select', () => {
        const savedInvoice: Invoice = {
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], material_id: 'm-lama', material: 'Bahan Lama' }],
        };

        const html = renderEditPage(savedInvoice);

        expect(html).toMatch(/<option value="m-lama"[^>]*>Bahan Lama \(nonaktif\)<\/option>/);
    });

    it('keeps a saved material that is no longer compatible with the product', () => {
        const savedInvoice: Invoice = {
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], material_id: 'm-kertas', material: 'Kertas' }],
        };
        const compatibleOptions: QuoteOptions = {
            ...options,
            products: [{ ...options.products[0], material_ids: ['m-flexy'] }],
            materials: [...options.materials, { id: 'm-kertas', name: 'Kertas', type: null, dimensions: null }],
        };

        const html = renderEditPage(savedInvoice, compatibleOptions);

        expect(html).toMatch(/<option value="m-kertas"[^>]*>Kertas \(tidak kompatibel\)<\/option>/);
    });

    it('offers one invoice-level Prioritas select initialized from the saved invoice', () => {
        const html = renderEditPage({ ...invoice, priority: 3 });

        expect(html).toContain('>Prioritas<');
        expect(html).toMatch(/<option value="3" selected="">3 Urgent<\/option>/);
        expect(selectProps.filter((props) => props.label === 'Prioritas')).toHaveLength(1);
    });

    it('shows the surcharge hints in the invoice-level Prioritas select', () => {
        const html = renderEditPage(invoice, optionsWithSurcharges);

        expect(html).toContain('2 Tinggi (+10%)');
        expect(html).toContain('3 Urgent (+Rp 25.000)');
    });

    it('sends the invoice-level priority and no per-item priority', async () => {
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice } as never);

        renderEditPage(invoice);
        captureStateWrites = true;
        changeSelect('Prioritas', '2');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([PRIORITY, 2]);

        reRenderWithWrites();
        await mutations.at(-1)?.mutationFn();

        expect(updateInvoiceItems).toHaveBeenCalledWith(
            'inv-1',
            expect.objectContaining({ priority: 2 })
        );

        const payload = updateInvoiceItems.mock.calls[0][1] as { items: Array<Record<string, unknown>> };

        expect(payload.items[0]).not.toHaveProperty('priority');
        expect(payload.items[0]).toMatchObject({
            variant_id: null,
            sides: 1,
            page_count: 1,
        });
    });

    it('keeps the pinned priority fee snapshot over the preview total including the locked subtotal', () => {
        const partiallyLocked: Invoice = {
            ...invoice,
            priority: 2,
            priority_fee_type: 'percent',
            priority_fee_value: '5.00',
            orders: [
                { ...(invoice.orders ?? [])[0], status: 1, subtotal: '100000.00' },
                { ...(invoice.orders ?? [])[0], id: 'order-2' },
            ],
        };
        const editableOrder = (partiallyLocked.orders ?? [])[1];

        const html = renderEditPage(partiallyLocked, optionsWithSurcharges, previewFor('90000.00', editableOrder));

        expect(html).toContain('Biaya prioritas');
        expect(html).toContain('Rp 9.500');
        expect(html).not.toContain('Rp 19.000');
    });

    it('renders the server 409 message when a priority change is rejected on a locked invoice', () => {
        const message = 'Prioritas invoice tidak dapat diubah karena terdapat item yang sudah dikerjakan.';

        renderEditPage();

        captureStateWrites = true;
        mutations.at(-1)?.onError?.(new ApiError(409, { message }));
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([NOTICE, message]);

        const html = reRenderWithWrites();

        expect(html).toContain(message);
    });

    it('offers design mode and fee controls and hides the fee for a file-ready line', () => {
        const designInvoice: Invoice = {
            ...invoice,
            orders: [{
                ...(invoice.orders ?? [])[0],
                requires_design: true,
                design_mode: 'design_service',
                design_status: 0,
                design_approved_at: null,
            }],
        };

        const html = renderEditPage(designInvoice);

        expect(html).toContain('>Mode desain<');
        expect(html).toContain('>Biaya desain<');
        expect(html).toContain('>Jasa desain<');
        expect(html).toContain('>File siap cetak<');

        const fileReadyInvoice: Invoice = {
            ...designInvoice,
            orders: [{ ...(designInvoice.orders ?? [])[0], design_mode: 'file_ready' }],
        };

        const fileReadyHtml = renderEditPage(fileReadyInvoice);

        expect(fileReadyHtml).toContain('>Mode desain<');
        expect(fileReadyHtml).not.toContain('>Biaya desain<');
        expect(fileReadyHtml).toMatch(/<option value="file_ready" selected="">File siap cetak<\/option>/);
    });

    it('shows the debounced recalculated total before saving', () => {
        const order = (invoice.orders ?? [])[0];
        const requests = [invoiceItemPreviewRequest(
            {
                product_id: order.product_id ?? '',
                material_id: order.material_id,
                selected_attributes: order.selected_attributes,
                quantity: order.quantity,
                width: String(order.width ?? '1'),
                length: String(order.length ?? (Number(order.area) > 0 ? order.area : '1')),
                variant_id: order.variant_id ?? null,
                sides: Number(order.sides ?? 1),
                page_count: Number(order.page_count ?? 1),
            },
            order.attribute_quantities ?? {},
            invoice.customer?.type ?? 'Reguler'
        )];

        const html = renderEditPage(invoice, options, {
            key: JSON.stringify(requests),
            data: [{
                quote: {
                    subtotal: '90000.00',
                    area: 2,
                    quantity: 1,
                    unit_price: '45000.00',
                    charge_multiplier: 1,
                    quantity_discount_percent: '0.00',
                    discount_amount: '0.00',
                },
            }],
        });

        expect(html).toContain('Perkiraan total');
        expect(html).toContain('Rp 90.000');
    });

    it('shows Subtotal, Biaya prioritas, and Perkiraan total including the fee', () => {
        const html = renderEditPage(invoice, optionsWithSurcharges, previewFor('90000.00'), {
            [PRIORITY]: 2,
        });

        expect(html).toContain('Subtotal');
        expect(html).toContain('Biaya prioritas');
        expect(html).toContain('Rp 90.000');
        expect(html).toContain('Rp 9.000');
        expect(html).toContain('Rp 99.000');
    });

    it('omits the fee row and keeps Perkiraan total at the subtotal when the fee is zero', () => {
        const html = renderEditPage(invoice, options, previewFor('90000.00'));

        expect(html).toContain('Subtotal');
        expect(html).not.toContain('Biaya prioritas');
        expect(html).toContain('Perkiraan total');
        expect(html).toContain('Rp 90.000');
    });

    it('disables the Prioritas select and explains why while a line is locked', () => {
        const lockedInvoice: Invoice = {
            ...invoice,
            priority: 2,
            orders: [{ ...(invoice.orders ?? [])[0], status: 1 }],
        };

        const html = renderEditPage(lockedInvoice);

        expect(selectProps.find((props) => props.label === 'Prioritas')?.disabled).toBe(true);
        expect(html).toContain('Prioritas tidak dapat diubah karena ada item yang sudah dikerjakan.');
    });

    it('keeps the Prioritas select editable without the lock hint when no line is locked', () => {
        const html = renderEditPage();

        expect(selectProps.find((props) => props.label === 'Prioritas')?.disabled).toBeFalsy();
        expect(html).not.toContain('Prioritas tidak dapat diubah');
    });

    it('renders a production-locked line read-only with a lock badge', () => {
        const lockedInvoice: Invoice = {
            ...invoice,
            orders: [{ ...(invoice.orders ?? [])[0], status: 1 }],
        };

        const html = renderEditPage(lockedInvoice);

        expect(html).toContain('Terkunci: Sudah diproduksi');
        expect(html).toContain('Tambah item');
        expect(html).not.toContain('>Produk<');
        expect(html).not.toContain('>Hapus<');
    });

    it('renders a design-approved line read-only and keeps the other line editable', () => {
        const mixedInvoice: Invoice = {
            ...invoice,
            orders: [
                {
                    ...(invoice.orders ?? [])[0],
                    requires_design: true,
                    design_status: 2,
                    design_approved_at: '2026-11-28T10:00:00',
                },
                { ...(invoice.orders ?? [])[0], id: 'order-2' },
            ],
        };

        const html = renderEditPage(mixedInvoice);

        expect(html).toContain('Terkunci: Desain disetujui');
        expect(html.split('>Produk<').length - 1).toBe(1);
        expect(html.split('>Hapus<').length - 1).toBe(1);
        expect(html).toContain('Tambah item');
    });

    it('submits a locked line with its stored raw dimensions instead of the editable fallbacks', () => {
        const locked = {
            ...(invoice.orders ?? [])[0],
            status: 1,
            quantity: '2.00',
            width: null,
            length: null,
        } as Order;

        const payload = lockedItemSubmission(locked);

        expect(payload.id).toBe('order-1');
        expect(payload.quantity).toBe('2.00');
        expect(payload.width).toBeNull();
        expect(payload.length).toBeNull();
        expect(payload.variant_id).toBeNull();
        expect(payload.sides).toBe(1);
        expect(payload.page_count).toBe(1);
        expect(payload).not.toHaveProperty('priority');
    });
});

describe('editPriorityFeeEstimate', () => {
    const surcharges = optionsWithSurcharges.priority_surcharges;
    const snapshot = (priority: number, type: 'percent' | 'flat' | null, value: string) => ({
        priority,
        priority_fee_type: type,
        priority_fee_value: value,
    });

    it('returns zero for an unchanged priority on a legacy invoice', () => {
        expect(editPriorityFeeEstimate(100000, 2, snapshot(2, null, '0.00'), true, surcharges)).toBe(0);
    });

    it('keeps the pinned snapshot for an unchanged priority on a partially locked invoice', () => {
        expect(editPriorityFeeEstimate(200000, 2, snapshot(2, 'percent', '5.00'), true, surcharges)).toBe(10000);
        expect(editPriorityFeeEstimate(200000, 3, snapshot(3, 'flat', '15000.00'), true, surcharges)).toBe(15000);
    });

    it('uses the current branch rate when the priority changes or no line is locked', () => {
        expect(editPriorityFeeEstimate(100000, 2, snapshot(1, null, '0.00'), true, surcharges)).toBe(10000);
        expect(editPriorityFeeEstimate(100000, 2, snapshot(2, 'percent', '5.00'), false, surcharges)).toBe(10000);
    });

    it('returns zero when the pinned value cannot produce a fee', () => {
        expect(editPriorityFeeEstimate(100000, 2, snapshot(2, 'percent', '0.00'), true, surcharges)).toBe(0);
    });
});

const baseOrder = (invoice.orders ?? [])[0];

const variantProduct: Product = {
    ...options.products[0],
    id: 'p-shirt',
    name: 'Kaos',
    selling_unit: 'pcs',
    requires_material: false,
    uses_attributes: true,
    supports_double_sided: true,
    supports_pages: true,
    default_pages: 10,
    variants: [
        { id: 'v-1', name: 'Merah', sku: null, price_delta: '0.00', is_active: true },
        { id: 'v-2', name: 'Biru', sku: null, price_delta: '0.00', is_active: true },
    ],
    attribute_type_ids: ['t-fin'],
    attribute_types: [{
        id: 't-fin',
        name: 'Finishing',
        slug: 'finishing',
        allow_multiple: true,
        is_required: false,
    }],
    attribute_ids: ['a-1', 'a-2'],
};

const finishingAttributes: Attribute[] = [
    {
        id: 'a-1',
        name: 'Glossy',
        type: 'finishing',
        type_name: 'Finishing',
        price: '5000.00',
        is_active: true,
        branch_id: 'br-1',
        branch: null,
        material_id: null,
        pricing_unit: 'per_pcs',
    },
    {
        id: 'a-2',
        name: 'Matte',
        type: 'finishing',
        type_name: 'Finishing',
        price: '5000.00',
        is_active: true,
        branch_id: 'br-1',
        branch: null,
        material_id: null,
        pricing_unit: 'per_pcs',
    },
];

const optionsWithVariantProduct: QuoteOptions = {
    ...options,
    products: [variantProduct],
    attributes: finishingAttributes,
    attribute_types: [{
        id: 't-fin',
        name: 'Finishing',
        slug: 'finishing',
        sort_order: 1,
        is_active: true,
        allow_multiple: true,
    }],
};

const optionsWithVariantAndBanner: QuoteOptions = {
    ...optionsWithVariantProduct,
    products: [...optionsWithVariantProduct.products, ...options.products],
};

function variantOrder(overrides: Partial<Order> = {}): Order {
    return {
        ...baseOrder,
        id: 'order-variant',
        product_id: 'p-shirt',
        product: 'Kaos',
        material_id: null,
        material: null,
        variant_id: 'v-1',
        variant_name: 'Merah',
        sides: 2,
        page_count: 12,
        selected_attributes: [],
        width: null,
        length: null,
        area: '0.00',
        requires_design: false,
        design_mode: 'file_ready',
        design_fee: '0.00',
        ...overrides,
    };
}

describe('DesignerEditOrderPage pricing v2', () => {
    it('loads persisted variant, sides, and page_count from the order', () => {
        const html = renderEditPage(
            { ...invoice, orders: [variantOrder()] },
            optionsWithVariantProduct
        );

        expect(html).toContain('>Varian<');
        expect(html).toMatch(/<option value="v-1" selected="">Merah<\/option>/);
        expect(html).toContain('>Sisi<');
        expect(html).toMatch(/<option value="2" selected="">2 Sisi<\/option>/);
        expect(html).toContain('Jumlah Halaman');
        expect(inputProps.find((props) => props.label === 'Jumlah Halaman')?.value).toBe(12);
    });

    it('resets variant, sides, and pages when the product changes', () => {
        const bannerOrder: Order = {
            ...baseOrder,
            id: 'order-banner',
            product_id: 'p-banner',
        };

        renderEditPage(
            { ...invoice, orders: [variantOrder(), bannerOrder] },
            optionsWithVariantAndBanner
        );
        captureStateWrites = true;
        changeSelect('Produk', 'p-banner');
        captureStateWrites = false;

        const itemsWrite = stateWrites.find(([index]) => index === ITEMS)?.[1] as
            | Array<Record<string, unknown>>
            | undefined;

        expect(itemsWrite?.[0]).toMatchObject({
            product_id: 'p-banner',
            variant_id: null,
            sides: 1,
            page_count: 1,
        });
    });

    it('submits locked lines with exact stored values including legacy defaults', async () => {
        const locked = {
            ...baseOrder,
            status: 1,
            variant_id: undefined,
            sides: undefined,
            page_count: undefined,
            quantity: '2.00',
            width: null,
            length: null,
        } as Order;
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice } as never);

        renderEditPage({ ...invoice, orders: [locked] });
        await mutations.at(-1)?.mutationFn();

        const payload = updateInvoiceItems.mock.calls[0][1] as { items: Array<Record<string, unknown>> };

        expect(payload.items[0]).toMatchObject({
            id: 'order-1',
            quantity: '2.00',
            width: null,
            length: null,
            variant_id: null,
            sides: 1,
            page_count: 1,
        });
    });

    it('keeps an inactive stored variant visible and submitted for an unchanged line', async () => {
        const storedInactive = variantOrder({
            variant_id: 'v-old',
            variant_name: 'Warna Lama',
        });
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice } as never);
        const html = renderEditPage(
            { ...invoice, orders: [storedInactive] },
            optionsWithVariantProduct
        );

        expect(html).toMatch(/<option value="v-old" selected="">Warna Lama<\/option>/);

        await mutations.at(-1)?.mutationFn();

        const payload = updateInvoiceItems.mock.calls[0][1] as { items: Array<Record<string, unknown>> };

        expect(payload.items[0]).toMatchObject({
            variant_id: 'v-old',
            sides: 2,
            page_count: 12,
        });
    });

    it('renders allow_multiple attributes as checkboxes and marks required types', () => {
        renderEditPage(
            {
                ...invoice,
                orders: [variantOrder({ selected_attributes: [] })],
            },
            optionsWithVariantProduct
        );

        expect(selectProps.find((props) => props.label === 'Finishing')).toBeUndefined();
        expect(checkboxProps.map((props) => props.label)).toEqual(
            expect.arrayContaining(['Glossy', 'Matte'])
        );

        captureStateWrites = true;
        toggleCheckbox('Matte', true);
        captureStateWrites = false;

        const itemsWrite = stateWrites.find(([index]) => index === ITEMS)?.[1] as
            | Array<Record<string, unknown>>
            | undefined;

        expect(itemsWrite?.[0]?.selected_attributes).toEqual(['a-2']);

        const requiredOptions: QuoteOptions = {
            ...optionsWithVariantProduct,
            products: [{
                ...variantProduct,
                attribute_types: [{
                    id: 't-fin',
                    name: 'Finishing',
                    slug: 'finishing',
                    allow_multiple: false,
                    is_required: true,
                }],
            }],
        };
        const requiredHtml = renderEditPage(
            { ...invoice, orders: [variantOrder({ selected_attributes: [] })] },
            requiredOptions
        );

        expect(requiredHtml).toContain('Finishing (Wajib)');
    });

    it('previews and submits persisted v2 fields for unlocked lines', async () => {
        const order = variantOrder();
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice } as never);
        const html = renderEditPage(
            { ...invoice, orders: [order] },
            optionsWithVariantProduct,
            previewFor('90000.00', order)
        );

        expect(html).toContain('Perkiraan total');
        expect(html).toContain('Rp 90.000');

        renderEditPage({ ...invoice, orders: [order] }, optionsWithVariantProduct);
        await mutations.at(-1)?.mutationFn();

        const payload = updateInvoiceItems.mock.calls[0][1] as { items: Array<Record<string, unknown>> };

        expect(payload.items[0]).toMatchObject({
            variant_id: 'v-1',
            sides: 2,
            page_count: 12,
        });
    });

    it('maps item-level v2 validation errors to the matching controls', () => {
        renderEditPage(
            { ...invoice, orders: [variantOrder()] },
            optionsWithVariantProduct
        );

        captureStateWrites = true;
        mutations.at(-1)?.onError?.(new ApiError(422, {
            errors: {
                'items.0.variant_id': ['Varian wajib dipilih untuk produk ini.'],
                'items.0.page_count': ['Jumlah halaman harus lebih besar dari nol.'],
            },
        }));
        captureStateWrites = false;

        const html = reRenderWithWrites(
            { ...invoice, orders: [variantOrder()] },
            {},
            optionsWithVariantProduct
        );

        expect(html).toContain('Varian wajib dipilih untuk produk ini.');
        expect(html).toContain('Jumlah halaman harus lebih besar dari nol.');
    });
});

describe('DesignerEditOrderPage per-item deadline', () => {
    it('loads the stored per-item deadline into the date input', () => {
        renderEditPage(
            { ...invoice, orders: [variantOrder({ deadline: '2026-12-20' })] },
            optionsWithVariantProduct
        );

        const input = inputProps.find((props) => props.label === 'Tenggat item (opsional)');

        expect(input).toBeDefined();
        expect(input?.type).toBe('date');
        expect(input?.value).toBe('2026-12-20');
    });

    it('submits a changed per-item deadline and sends null when cleared', async () => {
        const stored = variantOrder({ deadline: '2026-12-20' });
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice } as never);

        renderEditPage({ ...invoice, orders: [stored] }, optionsWithVariantProduct);
        captureStateWrites = true;
        changeInput('Tenggat item (opsional)', '2026-12-25');
        captureStateWrites = false;

        reRenderWithWrites({ ...invoice, orders: [stored] }, {}, optionsWithVariantProduct);
        await mutations.at(-1)?.mutationFn();

        const payload = updateInvoiceItems.mock.calls[0][1] as { items: Array<Record<string, unknown>> };
        expect(payload.items[0]).toMatchObject({ deadline: '2026-12-25' });

        renderEditPage({ ...invoice, orders: [stored] }, optionsWithVariantProduct);
        captureStateWrites = true;
        changeInput('Tenggat item (opsional)', '');
        captureStateWrites = false;

        reRenderWithWrites({ ...invoice, orders: [stored] }, {}, optionsWithVariantProduct);
        await mutations.at(-1)?.mutationFn();

        const cleared = updateInvoiceItems.mock.calls[1][1] as { items: Array<Record<string, unknown>> };
        expect(cleared.items[0]).toMatchObject({ deadline: null });
    });

    it('preserves the stored deadline when submitting a locked line', async () => {
        const locked = variantOrder({ status: 1, deadline: '2026-12-22' });
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice } as never);

        renderEditPage({ ...invoice, orders: [locked] }, optionsWithVariantProduct);
        await mutations.at(-1)?.mutationFn();

        const payload = updateInvoiceItems.mock.calls[0][1] as { items: Array<Record<string, unknown>> };
        expect(payload.items[0]).toMatchObject({ deadline: '2026-12-22' });
    });

    it('resets the per-item deadline when adding a new line', () => {
        renderEditPage(
            { ...invoice, orders: [variantOrder({ deadline: '2026-12-20' })] },
            optionsWithVariantProduct
        );
        captureStateWrites = true;
        clickButton('Tambah item');
        captureStateWrites = false;

        const itemsWrite = stateWrites.find(([index]) => index === ITEMS)?.[1] as
            | Array<Record<string, unknown>>
            | undefined;

        expect(itemsWrite).toHaveLength(2);
        expect(itemsWrite?.[1]).toMatchObject({ deadline: '', file_name: '', notes: '' });
    });

    it('shows effective deadline on locked cards with deadline fallbacks', () => {
        const withEffective = renderEditPage(
            {
                ...invoice,
                deadline: '2026-12-30',
                orders: [variantOrder({
                    status: 1,
                    deadline: '2026-12-20',
                    effective_deadline: '2026-12-15',
                })],
            },
            optionsWithVariantProduct
        );

        expect(withEffective).toContain(`Tenggat: ${formatDate('2026-12-15')}`);

        const withOrderDeadline = renderEditPage(
            {
                ...invoice,
                deadline: '2026-12-30',
                orders: [variantOrder({
                    status: 1,
                    deadline: '2026-12-20',
                    effective_deadline: null,
                })],
            },
            optionsWithVariantProduct
        );

        expect(withOrderDeadline).toContain(`Tenggat: ${formatDate('2026-12-20')}`);

        const withInvoiceDeadline = renderEditPage(
            {
                ...invoice,
                deadline: '2026-12-30',
                orders: [variantOrder({
                    status: 1,
                    deadline: null,
                    effective_deadline: null,
                })],
            },
            optionsWithVariantProduct
        );

        expect(withInvoiceDeadline).toContain(`Tenggat: ${formatDate('2026-12-30')}`);
    });
});

describe('DesignerEditOrderPage delivery fields', () => {
    it('loads saved delivery fields and disables logistics inputs for pickup', () => {
        const deliveryInvoice: Invoice = {
            ...invoice,
            delivery_method: 'delivery',
            delivery_fee: '20000.00',
            delivery_address: 'Jl. Mawar 1',
            delivery_courier: 'JNE',
            delivery_tracking_number: 'JNE-123',
        };
        const deliveryHtml = renderEditPage(deliveryInvoice, optionsWithVariantProduct);

        expect(deliveryHtml).toMatch(/<option value="delivery" selected="">Kirim Kurir\/Ekspedisi<\/option>/);
        expect(inputProps.find((props) => props.label === 'Biaya Kirim')?.value).toBe('20000.00');
        expect(inputProps.find((props) => props.label === 'Biaya Kirim')?.disabled).toBe(false);
        expect(inputProps.find((props) => props.label === 'Alamat Pengiriman')?.value).toBe('Jl. Mawar 1');
        expect(inputProps.find((props) => props.label === 'Kurir')?.value).toBe('JNE');
        expect(inputProps.find((props) => props.label === 'No. Resi')?.value).toBe('JNE-123');

        const pickupHtml = renderEditPage(invoice, optionsWithVariantProduct);

        expect(pickupHtml).toMatch(/<option value="pickup" selected="">Ambil di Toko<\/option>/);
        expect(inputProps.find((props) => props.label === 'Biaya Kirim')?.disabled).toBe(true);
        expect(inputProps.find((props) => props.label === 'Alamat Pengiriman')?.disabled).toBe(true);
        expect(inputProps.find((props) => props.label === 'Kurir')?.disabled).toBe(true);
        expect(inputProps.find((props) => props.label === 'No. Resi')?.disabled).toBe(true);
    });

    it('submits changed delivery fields alongside items', async () => {
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice } as never);

        renderEditPage(invoice, optionsWithVariantProduct);
        captureStateWrites = true;
        changeSelect('Metode Pengiriman', 'delivery');
        changeInput('Biaya Kirim', ' 15000 ');
        changeInput('Alamat Pengiriman', '  Jl. Melati 2  ');
        changeInput('Kurir', ' SiCepat ');
        changeInput('No. Resi', '   ');
        captureStateWrites = false;

        reRenderWithWrites(invoice, {}, optionsWithVariantProduct);
        await mutations.at(-1)?.mutationFn();

        expect(updateInvoiceItems).toHaveBeenCalledWith(
            'inv-1',
            expect.objectContaining({
                deadline: null,
                priority: 1,
                delivery_method: 'delivery',
                delivery_fee: 15000,
                delivery_address: 'Jl. Melati 2',
                delivery_courier: 'SiCepat',
                delivery_tracking_number: null,
            })
        );
    });

    it('clears the delivery fee input when switching to pickup', () => {
        const deliveryInvoice: Invoice = {
            ...invoice,
            delivery_method: 'delivery',
            delivery_fee: '20000.00',
            delivery_address: 'Jl. Mawar 1',
            delivery_courier: 'JNE',
            delivery_tracking_number: 'JNE-123',
        };

        renderEditPage(deliveryInvoice, optionsWithVariantProduct);
        captureStateWrites = true;
        changeSelect('Metode Pengiriman', 'pickup');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([DELIVERY_METHOD, 'pickup']);
        expect(stateWrites).toContainEqual([DELIVERY_FEE, '']);

        reRenderWithWrites(deliveryInvoice, {}, optionsWithVariantProduct);

        expect(inputProps.find((props) => props.label === 'Biaya Kirim')?.value).toBe('');
        expect(inputProps.find((props) => props.label === 'Biaya Kirim')?.disabled).toBe(true);
    });

    it('clears delivery fields in the payload when switching to pickup', async () => {
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice } as never);
        const deliveryInvoice: Invoice = {
            ...invoice,
            delivery_method: 'delivery',
            delivery_fee: '20000.00',
            delivery_address: 'Jl. Mawar 1',
            delivery_courier: 'JNE',
            delivery_tracking_number: 'JNE-123',
        };

        renderEditPage(deliveryInvoice, optionsWithVariantProduct, undefined, {
            [DELIVERY_METHOD]: 'pickup',
            [DELIVERY_FEE]: '20000.00',
            [DELIVERY_ADDRESS]: 'Jl. Mawar 1',
            [DELIVERY_COURIER]: 'JNE',
            [DELIVERY_TRACKING_NUMBER]: 'JNE-123',
        });
        await mutations.at(-1)?.mutationFn();

        expect(updateInvoiceItems).toHaveBeenCalledWith(
            'inv-1',
            expect.objectContaining({
                delivery_method: 'pickup',
                delivery_fee: 0,
                delivery_address: null,
                delivery_courier: null,
                delivery_tracking_number: null,
            })
        );
    });

    it('includes delivery fee in the estimate and preserves locked lines when saving', async () => {
        const lockedInvoice: Invoice = {
            ...invoice,
            deadline: '2026-12-30',
            delivery_method: 'delivery',
            delivery_fee: '20000.00',
            delivery_address: 'Jl. Mawar 1',
            delivery_courier: 'JNE',
            delivery_tracking_number: 'JNE-123',
            grand_total: '120000.00',
            accounts_receivable: '120000.00',
            orders: [variantOrder({
                status: 1,
                subtotal: '100000.00',
                deadline: '2026-12-22',
                effective_deadline: '2026-12-22',
            })],
        };
        const updateInvoiceItems = vi
            .spyOn(api, 'updateInvoiceItems')
            .mockResolvedValue({ invoice: lockedInvoice } as never);

        const html = renderEditPage(
            lockedInvoice,
            optionsWithVariantProduct,
            { key: '[]', data: [] }
        );

        expect(html).toContain('Biaya kirim');
        expect(html).toContain('Rp 20.000');
        expect(html).toContain('Rp 120.000');
        expect(html).toContain('Terkunci: Sudah diproduksi');

        renderEditPage(lockedInvoice, optionsWithVariantProduct);
        await mutations.at(-1)?.mutationFn();

        expect(updateInvoiceItems).toHaveBeenCalledWith(
            'inv-1',
            expect.objectContaining({
                delivery_method: 'delivery',
                delivery_fee: 20000,
                delivery_address: 'Jl. Mawar 1',
                delivery_courier: 'JNE',
                delivery_tracking_number: 'JNE-123',
            })
        );
        const payload = updateInvoiceItems.mock.calls[0][1] as { items: Array<Record<string, unknown>> };
        expect(payload.items[0]).toMatchObject({
            id: 'order-variant',
            quantity: '1',
            deadline: '2026-12-22',
        });
    });
});
