import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { api, type Quote, type QuoteOptions } from '../../api/queries';
import type { Attribute, AttributeType, Customer, Product } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import {
    activeQuoteRequest,
    cartLineTotal,
    createDebouncer,
    dimensionDisplay,
    dimensionToMeters,
    draftValidationError,
    emptyItem,
    geometricArea,
    invoiceItemRequestBody,
    isValidDimension,
    normalizeAttributeCount,
    priorityFeeEstimate,
    quoteRequestBody,
    sameQuoteRequest,
    type CartLine,
    type DraftItemState,
} from './attributeQuantities';
import { AttributeQuantityInput, DesignerNewOrderPage } from './DesignerNewOrderPage';
import {
    buildInvoiceDeliveryPayload,
    deliveryFeeEstimate,
    normalizeDeliveryFee,
} from './delivery';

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
type CustomerModalProps = {
    open: boolean;
    onClose: () => void;
    onCreated: (customer: Customer) => void;
};

type MutationConfig = { mutationFn: () => Promise<unknown> };

const buttonProps: ButtonProps[] = [];
const selectProps: SelectProps[] = [];
const inputProps: InputProps[] = [];
const checkboxProps: CheckboxProps[] = [];
const customerModalProps: CustomerModalProps[] = [];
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

vi.mock('../customers/CustomerCreateModal', () => ({
    CustomerCreateModal: (props: CustomerModalProps) => {
        customerModalProps.push(props);

        return null;
    },
}));

// AuthProvider owns the first two useState calls; the page owns the rest in declaration order.
const CUSTOMER = 2;
const CUSTOMER_SEARCH = 3;
const ITEM = 5;
const ITEM_ERROR = 6;
const CART = 7;
const PRIORITY = 10;
const SUBMIT_ERRORS = 12;
const PRODUCT_CATEGORY = 13;
const CUSTOMER_MODAL_OPEN = 14;
const DIMENSION_UNIT = 15;
const DELIVERY_METHOD = 17;
const DELIVERY_FEE = 18;
const DELIVERY_ADDRESS = 19;
const DELIVERY_COURIER = 20;
const DELIVERY_TRACKING_NUMBER = 21;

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

const countedAttribute: Attribute = {
    id: 'attr-1',
    name: 'Laminasi',
    type: 'finishing',
    type_name: 'Finishing',
    price: '10000.00',
    cost: '4000.00',
    is_active: true,
    branch_id: null,
    branch: null,
    pricing_unit: 'per_pcs',
    material_id: 'm-laminate',
};

const uncountedAttribute: Attribute = {
    ...countedAttribute,
    id: 'attr-2',
    name: 'Warna',
    material_id: null,
};

const options: QuoteOptions = {
    categories: [],
    products: [],
    materials: [],
    attributes: [],
    attribute_types: [],
    priority_surcharges: {
        high: { type: 'percent', value: '0.00' },
        urgent: { type: 'percent', value: '0.00' },
    },
};

const categories = [
    { id: 'cat-1', name: 'Kategori A', description: null, is_active: true },
    { id: 'cat-2', name: 'Kategori B', description: null, is_active: true },
];

function product(id: string, name: string, categoryId: string | null): Product {
    return {
        id,
        name,
        selling_unit: 'pcs',
        price: '10000.00',
        branch_id: 'branch-1',
        branch_name: null,
        is_active: true,
        category: categoryId ? { id: categoryId, name: '', is_active: true } : null,
        materials: [],
        material_ids: [],
        requires_material: false,
        requires_design: false,
        uses_attributes: false,
        attribute_types: [],
        attribute_type_ids: [],
        compatible_attributes: [],
        attribute_ids: [],
    };
}

const optionsWithCategories: QuoteOptions = {
    ...options,
    categories,
    products: [
        product('p-1', 'Kartu Nama', 'cat-1'),
        product('p-2', 'Spanduk', 'cat-2'),
        product('p-3', 'Tanpa Kategori', null),
    ],
};

const optionsWithPrioritySurcharges: QuoteOptions = {
    ...optionsWithCategories,
    priority_surcharges: {
        high: { type: 'percent', value: '10.00' },
        urgent: { type: 'flat', value: '25000.00' },
    },
};

const attributeTypes: AttributeType[] = [
    { id: 'type-finishing', name: 'Finishing', slug: 'finishing', sort_order: 1, is_active: true },
    { id: 'type-potong', name: 'Potong', slug: 'potong', sort_order: 2, is_active: true },
    { id: 'type-display', name: 'Display', slug: 'display', sort_order: 3, is_active: true },
];

const optionsWithAttributeTypes: QuoteOptions = {
    ...optionsWithCategories,
    attribute_types: attributeTypes,
    products: [
        {
            ...product('p-1', 'Kartu Nama', 'cat-1'),
            requires_material: true,
            uses_attributes: true,
            attribute_type_ids: attributeTypes.map((type) => type.id),
        },
    ],
};

const quote: Quote = {
    unit_price: '10000.00',
    charge_multiplier: 2,
    area: 1,
    quantity: 2,
    quantity_discount_percent: '0.00',
    discount_amount: '0.00',
    subtotal: '20000.00',
};

const cartLine: CartLine = {
    quote,
    product_id: 'p-1',
    material_id: '',
    variant_id: null,
    sides: 1,
    page_count: 1,
    product_name: 'Kartu Nama',
    material_name: 'Kertas',
    attribute_labels: ['Laminasi'],
    selected_attributes: [],
    attribute_quantities: {},
    file_name: 'desain.cdr',
    notes: '',
    width: 0,
    length: 0,
    quantity: 2,
    design_mode: 'design_service',
    design_fee: 0,
    deadline: '',
};

const createdCustomer: Customer = {
    id: 'customer-new',
    name: 'Pelanggan Baru',
    phone: '08123',
    email: null,
    address: null,
    institution: 'Masyarakat/Retail',
    institutions: ['Masyarakat/Retail'],
    type: 'Reseller',
};

function quoteRequestFor(item: DraftItemState, quoteOptions: QuoteOptions) {
    const selected = quoteOptions.products.find((product) => product.id === item.product_id);

    if (!selected) {
        return null;
    }

    const requiresMaterial = selected.requires_material ?? true;

    if (requiresMaterial && !item.material_id) {
        return null;
    }

    const isArea = selected.selling_unit === 'm2';
    const isMeterLari = selected.selling_unit === 'meter_lari';
    const flags = {
        requiresMaterial,
        needsWidth: isArea,
        needsLength: isArea || isMeterLari,
        sellingUnit: selected.selling_unit,
        requiresVariant: (selected.variants ?? []).some((variant) => variant.is_active !== false),
        supportsDoubleSided: selected.supports_double_sided === true,
        supportsPages: selected.supports_pages === true,
    };

    if (draftValidationError(item, flags) !== null) {
        return null;
    }

    return quoteRequestBody(item, flags, 'Reguler');
}

function renderNewOrderPage(
    overrides: Record<number, unknown> = {},
    quoteOptions: QuoteOptions = options,
    previewQuote?: Quote
): string {
    stateOverrides = overrides;
    stateCall = 0;
    buttonProps.length = 0;
    selectProps.length = 0;
    inputProps.length = 0;
    checkboxProps.length = 0;
    customerModalProps.length = 0;
    mutations.length = 0;
    stateWrites.length = 0;

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(['quote-options'], quoteOptions);
    queryClient.setQueryData(['customers', 'search', 'tidak ada'], {
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 },
    });

    if (previewQuote) {
        const draft = (overrides[ITEM] as DraftItemState | undefined) ?? emptyItem;
        const request = quoteRequestFor(draft, quoteOptions);

        if (request) {
            queryClient.setQueryData(['quote-preview', request], { quote: previewQuote });
        }
    }

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <AuthProvider>
                <MemoryRouter initialEntries={['/designer/new-order']}>
                    <DesignerNewOrderPage />
                </MemoryRouter>
            </AuthProvider>
        </QueryClientProvider>
    );
}

afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
});

function clickButton(label: string): void {
    const button = buttonProps.find((props) => props.children === label);

    expect(button).toBeDefined();
    (button?.onClick as () => void)?.();
}

function changeSelect(label: string, value: string): void {
    const select = selectProps.find((props) => props.label === label);

    const onChange = select?.onChange as ((event: { target: { value: string } }) => void) | undefined;

    expect(onChange).toBeTypeOf('function');
    onChange!({ target: { value } });
}

function changeInput(label: string, value: string): void {
    const input = inputProps.find((props) => props.label === label);

    const onChange = input?.onChange as ((event: { target: { value: string } }) => void) | undefined;

    expect(onChange).toBeTypeOf('function');
    onChange!({ target: { value } });
}

function toggleCheckbox(label: string, checked: boolean): void {
    const checkbox = checkboxProps.find((props) => props.label === label);

    const onChange = checkbox?.onChange as ((event: { target: { checked: boolean } }) => void) | undefined;

    expect(onChange).toBeTypeOf('function');
    onChange!({ target: { checked } });
}

function reRenderWithWrites(
    base: Record<number, unknown> = {},
    quoteOptions: QuoteOptions = optionsWithCategories
): string {
    const overrides = { ...base };

    for (const [index, value] of stateWrites) {
        overrides[index] = value;
    }

    return renderNewOrderPage(overrides, quoteOptions);
}

describe('DesignerNewOrderPage attribute counts', () => {
    it('renders a bounded Indonesian number input defaulting to 1 for a counted attribute', () => {
        const html = renderToStaticMarkup(
            <AttributeQuantityInput attribute={countedAttribute} count={1} onChange={() => undefined} />
        );

        expect(html).toContain('Jumlah Laminasi');
        expect(html).toMatch(/type="number"/);
        expect(html).toMatch(/min="1"/);
        expect(html).toMatch(/max="1000"/);
        expect(html).toMatch(/value="1"/);
    });

    it('renders no count input when the selected attribute has no linked material', () => {
        const html = renderToStaticMarkup(
            <AttributeQuantityInput attribute={uncountedAttribute} count={1} onChange={() => undefined} />
        );

        expect(html).toBe('');
    });

    it('coerces the number input string to an integer within 1..1000', () => {
        expect(normalizeAttributeCount('4')).toBe(4);
        expect(typeof normalizeAttributeCount('4')).toBe('number');
        expect(normalizeAttributeCount('')).toBe(1);
        expect(normalizeAttributeCount('abc')).toBe(1);
        expect(normalizeAttributeCount('0')).toBe(1);
        expect(normalizeAttributeCount('1001')).toBe(1);
    });

    it('sends the changed count as an integer in the /quotes request body', () => {
        const body = quoteRequestBody(
            {
                product_id: 'p-1',
                material_id: 'm-1',
                variant_id: null,
                sides: 1,
                page_count: 1,
                selected_attributes: ['attr-1'],
                attribute_quantities: { 'attr-1': normalizeAttributeCount('4') },
                quantity: 2,
                width: 1,
                length: 1,
                file_name: '',
                notes: '',
                design_mode: 'design_service',
                design_fee: 0,
                deadline: '',
            },
            { requiresMaterial: true, needsWidth: false, needsLength: false },
            'Reguler'
        );

        expect(body.attribute_quantities).toEqual({ 'attr-1': 4 });
    });

    it('sends the changed count as an integer in the /invoices request item body', () => {
        const body = invoiceItemRequestBody({
            quote: {
                unit_price: '10000.00',
                charge_multiplier: 2,
                area: 1,
                quantity: 2,
                quantity_discount_percent: '0.00',
                discount_amount: '0.00',
                subtotal: '20000.00',
            },
            product_id: 'p-1',
            material_id: 'm-1',
            variant_id: null,
            sides: 1,
            page_count: 1,
            product_name: 'Produk',
            material_name: 'Bahan',
            attribute_labels: ['Laminasi'],
            selected_attributes: ['attr-1'],
            attribute_quantities: { 'attr-1': normalizeAttributeCount('4') },
            file_name: '',
            notes: '',
            width: 0,
            length: 0,
            quantity: 2,
            design_mode: 'design_service',
            design_fee: 0,
            deadline: '',
        });

        expect(body.attribute_quantities).toEqual({ 'attr-1': 4 });
        expect(body).not.toHaveProperty('priority');
    });

    it('renders one invoice-level Prioritas select with the three levels and defaults to 1', () => {
        const html = renderNewOrderPage({}, optionsWithPrioritySurcharges);

        expect(html).toContain('>Prioritas<');
        expect(html).toMatch(/<option value="1" selected="">1 Normal<\/option>/);
        expect(html).toMatch(/<option value="2">2 Tinggi \(\+10%\)<\/option>/);
        expect(html).toMatch(/<option value="3">3 Urgent \(\+Rp 25\.000\)<\/option>/);
        expect(html).not.toContain('<option value="0">');
        expect(html).not.toContain('<option value="4">');
        expect(selectProps.filter((props) => props.label === 'Prioritas')).toHaveLength(1);
    });
});

describe('DesignerNewOrderPage invoice priority', () => {
    it('sends the invoice-level priority and no per-item priority', async () => {
        const createInvoice = vi
            .spyOn(api, 'createInvoice')
            .mockResolvedValue({ invoice: { invoice_number: 'INV-1' } } as never);

        renderNewOrderPage(
            { [CUSTOMER]: createdCustomer, [CART]: [cartLine] },
            optionsWithPrioritySurcharges
        );
        captureStateWrites = true;
        changeSelect('Prioritas', '3');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([PRIORITY, 3]);

        reRenderWithWrites(
            { [CUSTOMER]: createdCustomer, [CART]: [cartLine] },
            optionsWithPrioritySurcharges
        );
        await mutations.at(-1)?.mutationFn();

        expect(createInvoice).toHaveBeenCalledWith(expect.objectContaining({ priority: 3 }));
        const payload = createInvoice.mock.calls[0][0] as { items: Array<Record<string, unknown>> };

        expect(payload.items[0]).not.toHaveProperty('priority');
    });

    it('shows surcharge hints only when the configured fee is positive', () => {
        const withFees = renderNewOrderPage({}, optionsWithPrioritySurcharges);
        const withoutFees = renderNewOrderPage();

        expect(withFees).toContain('2 Tinggi (+10%)');
        expect(withFees).toContain('3 Urgent (+Rp 25.000)');
        expect(withoutFees).toContain('2 Tinggi');
        expect(withoutFees).not.toContain('2 Tinggi (+');
    });

    it('estimates the fee from the subtotal for percent and from the configured value for flat', () => {
        const surcharges = optionsWithPrioritySurcharges.priority_surcharges;

        expect(priorityFeeEstimate(20000, 1, surcharges)).toBe(0);
        expect(priorityFeeEstimate(20000, 2, surcharges)).toBe(2000);
        expect(priorityFeeEstimate(20000, 3, surcharges)).toBe(25000);
        expect(priorityFeeEstimate(20000, 2, options.priority_surcharges)).toBe(0);
    });

    it('renders the estimated Biaya prioritas line between Subtotal and Total', () => {
        const html = renderNewOrderPage(
            { [CART]: [cartLine], [PRIORITY]: 2 },
            optionsWithPrioritySurcharges
        );

        expect(html).toContain('Biaya prioritas');
        expect(html).toContain('Rp 2.000');
        expect(html.lastIndexOf('Subtotal')).toBeLessThan(html.indexOf('Biaya prioritas'));
        expect(html.indexOf('Biaya prioritas')).toBeLessThan(html.lastIndexOf('Total'));
    });

    it('omits the Biaya prioritas line for normal priority', () => {
        const html = renderNewOrderPage(
            { [CART]: [cartLine], [PRIORITY]: 1 },
            optionsWithPrioritySurcharges
        );

        expect(html).not.toContain('Biaya prioritas');
    });
});

describe('DesignerNewOrderPage product category filter', () => {
    it('renders Kategori Produk before Produk with Semua kategori and every product by default', () => {
        const html = renderNewOrderPage({}, optionsWithCategories);

        expect(html).toContain('Kategori Produk');
        expect(html).toContain('<option value="" selected="">Semua kategori</option>');
        expect(html).toContain('<option value="cat-1">Kategori A</option>');
        expect(html).toContain('<option value="cat-2">Kategori B</option>');
        expect(html).toContain('<option value="p-1">Kartu Nama</option>');
        expect(html).toContain('<option value="p-2">Spanduk</option>');
        expect(html).toContain('<option value="p-3">Tanpa Kategori</option>');
        expect(selectProps.findIndex((props) => props.label === 'Kategori Produk')).toBeLessThan(
            selectProps.findIndex((props) => props.label === 'Produk')
        );
    });

    it('filters products client-side and hints when the category has none', () => {
        const html = renderNewOrderPage({ [PRODUCT_CATEGORY]: 'cat-2' }, optionsWithCategories);

        expect(html).toContain('<option value="cat-2" selected="">Kategori B</option>');
        expect(html).toContain('<option value="p-2">Spanduk</option>');
        expect(html).not.toContain('<option value="p-1">Kartu Nama</option>');
        expect(html).not.toContain('<option value="p-3">Tanpa Kategori</option>');

        const empty = renderNewOrderPage({ [PRODUCT_CATEGORY]: 'cat-empty' }, optionsWithCategories);

        expect(empty).toContain('Tidak ada produk pada kategori ini.');
    });

    it('clears the selected product and its dependants when the new category excludes it', () => {
        const draft: DraftItemState = {
            ...emptyItem,
            product_id: 'p-1',
            material_id: 'material-1',
            selected_attributes: ['attr-1'],
            attribute_quantities: { 'attr-1': 4 },
            quantity: 7,
            file_name: 'desain.cdr',
            notes: 'catatan',
        };

        renderNewOrderPage({ [ITEM]: draft }, optionsWithCategories);
        captureStateWrites = true;
        changeSelect('Kategori Produk', 'cat-2');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([PRODUCT_CATEGORY, 'cat-2']);
        expect(stateWrites.find(([index]) => index === ITEM)?.[1]).toMatchObject({
            product_id: '',
            material_id: '',
            selected_attributes: [],
            attribute_quantities: {},
            quantity: 7,
            file_name: 'desain.cdr',
            notes: 'catatan',
        });
    });

    it('keeps the category filter when a line is added to the cart', () => {
        renderNewOrderPage(
            {
                [PRODUCT_CATEGORY]: 'cat-1',
                [ITEM]: { ...emptyItem, product_id: 'p-1', quantity: 2 },
            },
            optionsWithCategories,
            quote
        );
        captureStateWrites = true;
        clickButton('Tambah ke keranjang');
        captureStateWrites = false;

        expect(stateWrites.some(([index]) => index === PRODUCT_CATEGORY)).toBe(false);
        expect(stateWrites.find(([index]) => index === ITEM)?.[1]).toMatchObject({
            file_name: '',
            notes: '',
        });
    });
});

describe('DesignerNewOrderPage customer creation', () => {
    it('opens the shared customer modal from the header button', () => {
        renderNewOrderPage();

        captureStateWrites = true;
        clickButton('Tambah Pelanggan');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([CUSTOMER_MODAL_OPEN, true]);
        reRenderWithWrites();
        expect(customerModalProps.at(-1)?.open).toBe(true);
    });

    it('opens the same modal from the no-results entry point', () => {
        renderNewOrderPage({ [CUSTOMER_SEARCH]: 'tidak ada' });

        expect(buttonProps.some((props) => props.children === 'Buat pelanggan baru')).toBe(true);

        captureStateWrites = true;
        clickButton('Buat pelanggan baru');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([CUSTOMER_MODAL_OPEN, true]);
    });

    it('auto-selects the created customer while preserving the cart', () => {
        renderNewOrderPage({ [CART]: [cartLine] }, optionsWithCategories);

        captureStateWrites = true;
        customerModalProps.at(-1)?.onCreated(createdCustomer);
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([CUSTOMER, createdCustomer]);

        const html = reRenderWithWrites({ [CART]: [cartLine] });

        expect(html).toContain('Pelanggan Baru');
        expect(html).toContain('<p class="font-medium">Kartu Nama</p>');
    });
});

describe('DesignerNewOrderPage cart item label', () => {
    it('shows the product first with muted material/attributes and a separate file name line', () => {
        const html = renderNewOrderPage({ [CART]: [cartLine] });

        expect(html).toContain('<p class="font-medium">Kartu Nama</p>');
        expect(html).toContain(
            '<p class="text-on-surface-variant text-xs">Kertas · Laminasi</p>'
        );
        expect(html).toContain(
            '<p class="text-on-surface-variant text-xs">desain.cdr</p>'
        );
        expect(html).not.toContain('<p class="font-medium">desain.cdr</p>');
    });

    it('omits both muted lines when material, attributes and file name are empty', () => {
        const html = renderNewOrderPage({
            [CART]: [{ ...cartLine, material_name: '', attribute_labels: [], file_name: '' }],
        });

        expect(html).toContain('<p class="font-medium">Kartu Nama</p>');
        expect(html).not.toContain(' · ');
        expect(html).not.toContain('desain.cdr');
    });
});

describe('DesignerNewOrderPage category payload isolation', () => {
    it('leaves the draft untouched when the new category still contains the selected product', () => {
        const draft: DraftItemState = {
            ...emptyItem,
            product_id: 'p-1',
            material_id: 'material-1',
            selected_attributes: ['attr-1'],
            attribute_quantities: { 'attr-1': 4 },
            quantity: 7,
            file_name: 'desain.cdr',
            notes: 'catatan',
        };

        renderNewOrderPage({ [ITEM]: draft }, optionsWithCategories);
        captureStateWrites = true;
        changeSelect('Kategori Produk', 'cat-1');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([PRODUCT_CATEGORY, 'cat-1']);
        expect(stateWrites.some(([index]) => index === ITEM)).toBe(false);
    });

    it('never sends the category filter in quote or invoice request bodies', () => {
        const quoteBody = JSON.stringify(
            quoteRequestBody(
                { ...emptyItem, product_id: 'p-1', quantity: 2 },
                { requiresMaterial: false, needsWidth: false, needsLength: false },
                'Reguler'
            )
        );
        const invoiceBody = JSON.stringify(invoiceItemRequestBody(cartLine));

        expect(quoteBody).not.toContain('category');
        expect(invoiceBody).not.toContain('category');
    });
});

describe('DesignerNewOrderPage product-first options', () => {
    const dependentLabels = ['Bahan', ...attributeTypes.map((type) => type.name)];

    function dependentSelects(): SelectProps[] {
        return dependentLabels.map((label) => {
            const select = selectProps.find((props) => props.label === label);

            expect(select).toBeDefined();

            return select!;
        });
    }

    it('locks material and attribute selects with a hint until a product is chosen', () => {
        renderNewOrderPage({}, optionsWithAttributeTypes);

        expect(dependentSelects().every((props) => props.disabled === true)).toBe(true);
        expect(selectProps.find((props) => props.label === 'Bahan')?.hint).toBe('Pilih produk terlebih dahulu.');
        expect(selectProps.find((props) => props.label === 'Kategori Produk')?.disabled).not.toBe(true);
        expect(selectProps.find((props) => props.label === 'Produk')?.disabled).not.toBe(true);
        expect(buttonProps.find((props) => props.children === 'Hitung penawaran')?.disabled).not.toBe(true);
    });

    it('unlocks material and attribute selects after a product is chosen', () => {
        renderNewOrderPage({}, optionsWithAttributeTypes);
        captureStateWrites = true;
        changeSelect('Produk', 'p-1');
        captureStateWrites = false;

        const html = reRenderWithWrites({}, optionsWithAttributeTypes);

        expect(dependentSelects().every((props) => props.disabled === false)).toBe(true);
        expect(selectProps.find((props) => props.label === 'Bahan')?.hint).toBeUndefined();
        expect(html).not.toContain('Pilih produk terlebih dahulu.');
    });
});

const areaProduct: Product = {
    ...product('p-area', 'Spanduk', 'cat-2'),
    selling_unit: 'm2',
    requires_material: false,
};

const optionsWithArea: QuoteOptions = {
    ...options,
    products: [areaProduct],
};

const designProduct: Product = {
    ...product('p-design', 'Desain Logo', 'cat-1'),
    requires_design: true,
};

const optionsWithDesignMode: QuoteOptions = {
    ...optionsWithCategories,
    products: [product('p-1', 'Kartu Nama', 'cat-1'), designProduct],
};

const dimensionFlags = { requiresMaterial: false, needsWidth: true, needsLength: true };

describe('DesignerNewOrderPage quote debounce and validation', () => {
    it('coalesces rapid changes into one debounced call with the latest value', () => {
        vi.useFakeTimers();
        const calls: string[] = [];
        const debouncer = createDebouncer<string>(350, (value) => calls.push(value));

        debouncer.push('a');
        debouncer.push('b');
        debouncer.push('c');

        expect(calls).toEqual([]);
        vi.advanceTimersByTime(349);
        expect(calls).toEqual([]);
        vi.advanceTimersByTime(1);
        expect(calls).toEqual(['c']);
    });

    it('cancels a pending debounced call', () => {
        vi.useFakeTimers();
        const calls: string[] = [];
        const debouncer = createDebouncer<string>(350, (value) => calls.push(value));

        debouncer.push('a');
        debouncer.cancel();
        vi.advanceTimersByTime(350);

        expect(calls).toEqual([]);
    });

    it('treats a response for another request as stale', () => {
        const flags = { requiresMaterial: false, needsWidth: false, needsLength: false };
        const current = quoteRequestBody(
            { ...emptyItem, product_id: 'p-1', quantity: 2 },
            flags,
            'Reguler'
        );
        const stale = quoteRequestBody(
            { ...emptyItem, product_id: 'p-1', quantity: 3 },
            flags,
            'Reguler'
        );

        expect(sameQuoteRequest(stale, current)).toBe(false);
        expect(sameQuoteRequest(current, current)).toBe(true);
    });

    it('uses the manual current request immediately instead of a stale debounced key', () => {
        const flags = { requiresMaterial: false, needsWidth: false, needsLength: false };
        const current = quoteRequestBody(
            { ...emptyItem, product_id: 'p-1', quantity: 2 },
            flags,
            'Reguler'
        );
        const stale = quoteRequestBody(
            { ...emptyItem, product_id: 'p-1', quantity: 3 },
            flags,
            'Reguler'
        );

        expect(activeQuoteRequest(current, stale, current)).toBe(current);
        expect(activeQuoteRequest(null, stale, current)).toBe(stale);
    });

    it('shows the manual validation error inline for an out-of-range dimension', () => {
        renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-area', width: 1000, length: 2 } },
            optionsWithArea
        );
        captureStateWrites = true;
        clickButton('Hitung penawaran');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([
            ITEM_ERROR,
            'Lebar harus lebih dari 0 dan paling besar 999 meter.',
        ]);
    });

    it('renders the inline dimension error and keeps the cart button disabled without a current quote', () => {
        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-area', width: 0, length: 2 } },
            optionsWithArea
        );

        expect(html).toContain('Lebar harus lebih dari 0 dan paling besar 999 meter.');
        expect(html).not.toContain('Menunggu penawaran');
        expect(buttonProps.find((props) => props.children === 'Tambah ke keranjang')?.disabled).toBe(true);
    });

    it('names the active unit in the dimension error', () => {
        const html = renderNewOrderPage(
            {
                [ITEM]: { ...emptyItem, product_id: 'p-area', width: 0, length: 2 },
                [DIMENSION_UNIT]: 'cm',
            },
            optionsWithArea
        );

        expect(html).toContain('Lebar (cm)');
        expect(html).toContain('Lebar harus lebih dari 0 dan paling besar 99.900 cm.');
    });

    it('disables Tambah ke keranjang while the current quote is still pending', () => {
        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-1', quantity: 2 } },
            optionsWithCategories
        );

        expect(html).toContain('Menghitung...');
        expect(html).toMatch(/aria-live="polite"/);
        expect(html).toContain('Menunggu penawaran');
        expect(buttonProps.find((props) => props.children === 'Tambah ke keranjang')?.disabled).toBe(true);
    });

    it('enables Tambah ke keranjang once the quote belongs to the current request', () => {
        renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-1', quantity: 2 } },
            optionsWithCategories,
            quote
        );

        expect(buttonProps.find((props) => props.children === 'Tambah ke keranjang')?.disabled).toBe(false);
    });
});

describe('DesignerNewOrderPage dimensions and area', () => {
    it('converts cm input to meters rounded to three decimals', () => {
        expect(dimensionToMeters(250, 'cm')).toBe(2.5);
        expect(dimensionToMeters(33.333, 'cm')).toBe(0.333);
        expect(dimensionToMeters(2.5, 'm')).toBe(2.5);
        expect(dimensionDisplay(2.5, 'cm')).toBe(250);
        expect(dimensionDisplay(0.333, 'cm')).toBe(33.3);
    });

    it('switches the dimension input unit to cm', () => {
        renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-area', width: 1, length: 1 } },
            optionsWithArea
        );
        captureStateWrites = true;
        changeSelect('Satuan dimensi', 'cm');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([DIMENSION_UNIT, 'cm']);
    });

    it('sends meters in the quote body after a cm conversion', () => {
        const body = quoteRequestBody(
            {
                ...emptyItem,
                product_id: 'p-area',
                width: dimensionToMeters(250, 'cm'),
                length: dimensionToMeters(150, 'cm'),
            },
            { requiresMaterial: false, needsWidth: true, needsLength: true },
            'Reguler'
        );

        expect(body.width).toBe(2.5);
        expect(body.length).toBe(1.5);
    });

    it('rejects zero and values above 999 meters', () => {
        expect(isValidDimension(0)).toBe(false);
        expect(isValidDimension(999)).toBe(true);
        expect(isValidDimension(999.001)).toBe(false);
        expect(
            draftValidationError({ ...emptyItem, product_id: 'p-area', width: 0, length: 1 }, dimensionFlags)
        ).toBe('Lebar harus lebih dari 0 dan paling besar 999 meter.');
        expect(
            draftValidationError({ ...emptyItem, product_id: 'p-area', width: 1, length: 1000 }, dimensionFlags)
        ).toBe('Panjang harus lebih dari 0 dan paling besar 999 meter.');
        expect(
            draftValidationError(
                { ...emptyItem, product_id: 'p-area', width: 1, length: 1000 },
                dimensionFlags,
                'cm'
            )
        ).toBe('Panjang harus lebih dari 0 dan paling besar 99.900 cm.');
    });

    it('computes the area immediately without waiting for the server quote', () => {
        expect(geometricArea(3, 2)).toBe(6);
        expect(geometricArea(0, 2)).toBeNull();

        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-area', width: 3, length: 2 } },
            optionsWithArea
        );

        expect(html).toContain('6 m²');
        expect(html).toContain('Menghitung...');
    });
});

describe('DesignerNewOrderPage design mode and fee', () => {
    it('defaults the design mode from the selected product and clears the fee on product change', () => {
        renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-1',
                    design_mode: 'design_service',
                    design_fee: 5000,
                },
            },
            optionsWithDesignMode
        );
        captureStateWrites = true;
        changeSelect('Produk', 'p-design');
        captureStateWrites = false;

        expect(stateWrites.find(([index]) => index === ITEM)?.[1]).toMatchObject({
            product_id: 'p-design',
            design_mode: 'design_service',
            design_fee: 0,
        });
    });

    it('resets to file_ready when switching to a product without design', () => {
        renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-design',
                    design_mode: 'design_service',
                    design_fee: 5000,
                },
            },
            optionsWithDesignMode
        );
        captureStateWrites = true;
        changeSelect('Produk', 'p-1');
        captureStateWrites = false;

        expect(stateWrites.find(([index]) => index === ITEM)?.[1]).toMatchObject({
            product_id: 'p-1',
            design_mode: 'file_ready',
            design_fee: 0,
        });
    });

    it('hides the fee input for file_ready and sends zero', () => {
        const html = renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-1',
                    design_mode: 'file_ready',
                    design_fee: 5000,
                },
            },
            optionsWithCategories
        );

        expect(html).not.toContain('Biaya desain (flat per baris)');
        expect(
            invoiceItemRequestBody({ ...cartLine, design_mode: 'file_ready', design_fee: 5000 }).design_fee
        ).toBe(0);
    });

    it('adds the design fee once per line, not multiplied by quantity', () => {
        const body = invoiceItemRequestBody({
            ...cartLine,
            quantity: 5,
            design_mode: 'design_service',
            design_fee: 1000,
            deadline: '',
        });

        expect(body.quantity).toBe(5);
        expect(body.design_fee).toBe(1000);
        expect(cartLineTotal({ ...cartLine, design_mode: 'design_service', design_fee: 1000 })).toBe(21000);
    });

    it('renders subtotal from the server quote plus the design fee', () => {
        const html = renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-1',
                    quantity: 2,
                    design_mode: 'design_service',
                    design_fee: 25000,
                },
            },
            optionsWithCategories,
            quote
        );

        expect(html).toContain('Rp 45.000');
        expect(html).toContain('termasuk jasa desain');
        expect(html).toContain('Jasa desain');
    });

    it('shows the design fee row in the cart when positive', () => {
        const html = renderNewOrderPage({
            [CART]: [{ ...cartLine, design_mode: 'design_service', design_fee: 5000 }],
        });

        expect(html).toContain('Jasa desain · Rp 5.000');
        expect(html).toContain('Rp 25.000');
    });
});

const meterLariProduct: Product = {
    ...product('p-meter', 'DTF 60cm', 'cat-1'),
    selling_unit: 'meter_lari',
    fixed_roll_width: '0.6000',
    requires_material: false,
};

const optionsWithMeterLari: QuoteOptions = {
    ...options,
    products: [meterLariProduct],
};

const configurableProduct: Product = {
    ...product('p-config', 'Buku', 'cat-1'),
    requires_material: false,
    uses_attributes: false,
    supports_double_sided: true,
    supports_pages: true,
    default_pages: 40,
    variants: [
        { id: 'v-1', name: 'Merah', sku: null, price_delta: '0.00', is_active: true },
        { id: 'v-2', name: 'Biru', sku: null, price_delta: '0.00', is_active: true },
    ],
};

const optionsWithConfigurableProduct: QuoteOptions = {
    ...options,
    products: [configurableProduct],
};

const glossyAttribute: Attribute = {
    ...countedAttribute,
    id: 'attr-1',
    name: 'Glossy',
    type: 'finishing',
    type_name: 'Finishing',
    branch_id: 'branch-1',
    material_id: 'm-laminate',
    pricing_unit: 'per_pcs',
};

const matteAttribute: Attribute = {
    ...glossyAttribute,
    id: 'attr-3',
    name: 'Matte',
    material_id: null,
};

const multiAttributeProduct: Product = {
    ...product('p-multi', 'Spanduk', 'cat-1'),
    requires_material: false,
    uses_attributes: true,
    attribute_type_ids: ['type-finishing'],
    attribute_types: [{
        id: 'type-finishing',
        name: 'Finishing',
        slug: 'finishing',
        allow_multiple: true,
        is_required: false,
    }],
    attribute_ids: ['attr-1', 'attr-3'],
};

const optionsWithMultiAttribute: QuoteOptions = {
    ...options,
    products: [multiAttributeProduct],
    attributes: [glossyAttribute, matteAttribute],
    attribute_types: [{ ...attributeTypes[0], allow_multiple: true }],
};

const requiredAttributeProduct: Product = {
    ...multiAttributeProduct,
    id: 'p-required',
    name: 'Kartu Wajib',
    attribute_types: [{
        id: 'type-finishing',
        name: 'Finishing',
        slug: 'finishing',
        allow_multiple: false,
        is_required: true,
    }],
};

const optionsWithRequiredAttribute: QuoteOptions = {
    ...options,
    products: [requiredAttributeProduct],
    attributes: [glossyAttribute, matteAttribute],
    attribute_types: [attributeTypes[0]],
};

describe('DesignerNewOrderPage pricing v2 adaptation', () => {
    it('shows only Panjang and a read-only roll width hint for meter_lari products', () => {
        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-meter', width: 5, length: 2 } },
            optionsWithMeterLari
        );

        expect(html).toContain('Panjang (m)');
        expect(html).not.toContain('Lebar (m)');
        expect(html).toContain('Lebar roll');
        expect(html).toContain('0.6 m');
        expect(inputProps.find((props) => props.label === 'Lebar roll')?.readOnly).toBe(true);
    });

    it('resets variant, sides, and pages on product change and renders the controls', () => {
        renderNewOrderPage({}, optionsWithConfigurableProduct);
        captureStateWrites = true;
        changeSelect('Produk', 'p-config');
        captureStateWrites = false;

        expect(stateWrites.find(([index]) => index === ITEM)?.[1]).toMatchObject({
            product_id: 'p-config',
            variant_id: null,
            sides: 1,
            page_count: 40,
        });

        renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-config',
                    variant_id: 'v-1',
                    sides: 1,
                    page_count: 40,
                },
            },
            optionsWithConfigurableProduct
        );

        expect(selectProps.find((props) => props.label === 'Varian')).toBeDefined();
        expect(selectProps.find((props) => props.label === 'Sisi')).toBeDefined();
        expect(selectProps.find((props) => props.label === 'Sisi')?.value).toBe(1);
        expect(inputProps.find((props) => props.label === 'Jumlah Halaman')?.value).toBe(40);
        expect(renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-config',
                    variant_id: 'v-1',
                    sides: 1,
                    page_count: 40,
                },
            },
            optionsWithConfigurableProduct
        )).toContain('1 Sisi');

        captureStateWrites = true;
        changeSelect('Sisi', '2');
        changeSelect('Varian', 'v-2');
        changeInput('Jumlah Halaman', '20');
        captureStateWrites = false;

        expect(stateWrites.some(
            ([index, value]) => index === ITEM && (value as Record<string, unknown>).sides === 2
        )).toBe(true);
        expect(stateWrites.some(
            ([index, value]) => index === ITEM && (value as Record<string, unknown>).variant_id === 'v-2'
        )).toBe(true);
        expect(stateWrites.some(
            ([index, value]) => index === ITEM && (value as Record<string, unknown>).page_count === 20
        )).toBe(true);
    });

    it('renders a required Varian placeholder and blocks quoting until a variant is chosen', () => {
        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-config', variant_id: null } },
            optionsWithConfigurableProduct
        );

        expect(html).toContain('<option value="" selected="">Pilih varian</option>');
        expect(html).toMatch(/<option value="v-1">Merah<\/option>/);
        expect(buttonProps.find((props) => props.children === 'Tambah ke keranjang')?.disabled).toBe(true);

        captureStateWrites = true;
        clickButton('Hitung penawaran');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([ITEM_ERROR, 'Pilih varian terlebih dahulu.']);

        const withVariant = renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-config',
                    variant_id: 'v-1',
                    sides: 2,
                    page_count: 12,
                },
            },
            optionsWithConfigurableProduct,
            quote
        );

        expect(withVariant).toMatch(/<option value="v-1" selected="">Merah<\/option>/);
        expect(withVariant).toMatch(/<option value="2" selected="">2 Sisi<\/option>/);
        expect(withVariant).toMatch(/value="12"/);
        expect(withVariant).toContain('Rp 20.000');
        expect(buttonProps.find((props) => props.children === 'Tambah ke keranjang')?.disabled).toBe(false);
    });

    it('renders allow_multiple attribute types as checkboxes with quantity inputs', () => {
        renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-multi',
                    selected_attributes: ['attr-1'],
                },
            },
            optionsWithMultiAttribute
        );

        expect(selectProps.find((props) => props.label === 'Finishing')).toBeUndefined();
        expect(checkboxProps.map((props) => props.label)).toEqual(
            expect.arrayContaining(['Glossy', 'Matte'])
        );
        expect(inputProps.find((props) => props.label === 'Jumlah Glossy')?.value).toBe(1);
        expect(inputProps.find((props) => props.label === 'Jumlah Matte')).toBeUndefined();

        renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-multi',
                    selected_attributes: [],
                },
            },
            optionsWithMultiAttribute
        );
        captureStateWrites = true;
        toggleCheckbox('Glossy', true);
        captureStateWrites = false;

        expect(stateWrites.find(([index]) => index === ITEM)?.[1]).toMatchObject({
            selected_attributes: ['attr-1'],
            attribute_quantities: { 'attr-1': 1 },
        });

        renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-multi',
                    selected_attributes: ['attr-1'],
                    attribute_quantities: { 'attr-1': 4 },
                },
            },
            optionsWithMultiAttribute
        );
        captureStateWrites = true;
        toggleCheckbox('Glossy', false);
        captureStateWrites = false;

        expect(stateWrites.find(([index]) => index === ITEM)?.[1]).toMatchObject({
            selected_attributes: [],
            attribute_quantities: {},
        });
    });

    it('marks required attribute types with (Wajib) and blocks quoting until selected', () => {
        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-required' } },
            optionsWithRequiredAttribute
        );

        expect(html).toContain('Finishing (Wajib)');

        captureStateWrites = true;
        clickButton('Hitung penawaran');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([
            ITEM_ERROR,
            'Tipe atribut Finishing wajib dipilih untuk produk ini.',
        ]);

        renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-required',
                    selected_attributes: ['attr-1'],
                },
            },
            optionsWithRequiredAttribute
        );
        captureStateWrites = true;
        clickButton('Hitung penawaran');
        captureStateWrites = false;

        expect(stateWrites.some(
            ([index, value]) => index === ITEM_ERROR
                && value === 'Tipe atribut Finishing wajib dipilih untuk produk ini.'
        )).toBe(false);
    });

    it('shows Biaya setup and the minimum charge badge in the live preview only when applied', () => {
        const setupQuote: Quote = {
            ...quote,
            subtotal: '35000.00',
            setup_fee: '15000.00',
            min_charge_applied: true,
        };
        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-1', quantity: 2 } },
            optionsWithCategories,
            setupQuote
        );

        expect(html).toContain('Biaya setup');
        expect(html).toContain('Rp 15.000');
        expect(html).toContain('Min. tagihan diterapkan');

        const plain = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-1', quantity: 2 } },
            optionsWithCategories,
            quote
        );

        expect(plain).not.toContain('Biaya setup');
        expect(plain).not.toContain('Min. tagihan diterapkan');
    });

    it('adds new fields to cart lines and invoice submission', async () => {
        const draft: DraftItemState = {
            ...emptyItem,
            product_id: 'p-config',
            variant_id: 'v-1',
            sides: 2,
            page_count: 12,
        };

        renderNewOrderPage({ [ITEM]: draft }, optionsWithConfigurableProduct, quote);
        captureStateWrites = true;
        clickButton('Tambah ke keranjang');
        captureStateWrites = false;

        const cartWrite = stateWrites.find(([index]) => index === CART)?.[1] as CartLine[] | undefined;

        expect(cartWrite?.[0]).toMatchObject({
            variant_id: 'v-1',
            sides: 2,
            page_count: 12,
        });

        const createInvoice = vi
            .spyOn(api, 'createInvoice')
            .mockResolvedValue({ invoice: { invoice_number: 'INV-1' } } as never);
        const line: CartLine = {
            ...cartLine,
            variant_id: 'v-1',
            sides: 2,
            page_count: 12,
        };

        renderNewOrderPage(
            { [CUSTOMER]: createdCustomer, [CART]: [line] },
            optionsWithConfigurableProduct
        );
        await mutations.at(-1)?.mutationFn();

        const payload = createInvoice.mock.calls[0][0] as { items: Array<Record<string, unknown>> };

        expect(payload.items[0]).toMatchObject({
            variant_id: 'v-1',
            sides: 2,
            page_count: 12,
        });
    });
});

describe('DesignerNewOrderPage per-item deadline', () => {
    it('renders an optional per-item deadline date input defaulting to blank', () => {
        const html = renderNewOrderPage({}, optionsWithCategories);
        const input = inputProps.find((props) => props.label === 'Tenggat item (opsional)');

        expect(html).toContain('Tenggat item (opsional)');
        expect(input?.type).toBe('date');
        expect(input?.value).toBe('');
    });

    it('updates the draft item deadline from the date input', () => {
        renderNewOrderPage({}, optionsWithCategories);
        captureStateWrites = true;
        changeInput('Tenggat item (opsional)', '2026-12-21');
        captureStateWrites = false;

        expect(stateWrites.find(([index]) => index === ITEM)?.[1]).toMatchObject({
            deadline: '2026-12-21',
        });
    });

    it('includes the item deadline in the cart line and invoice payload', async () => {
        const draft: DraftItemState = {
            ...emptyItem,
            product_id: 'p-1',
            quantity: 2,
            deadline: '2026-12-20',
        };

        renderNewOrderPage({ [ITEM]: draft }, optionsWithCategories, quote);
        captureStateWrites = true;
        clickButton('Tambah ke keranjang');
        captureStateWrites = false;

        const cartWrite = stateWrites.find(([index]) => index === CART)?.[1] as CartLine[] | undefined;

        expect(cartWrite?.[0]?.deadline).toBe('2026-12-20');

        const createInvoice = vi
            .spyOn(api, 'createInvoice')
            .mockResolvedValue({ invoice: { invoice_number: 'INV-1' } } as never);

        renderNewOrderPage(
            { [CUSTOMER]: createdCustomer, [CART]: [{ ...cartLine, deadline: '2026-12-20' }] },
            optionsWithCategories
        );
        await mutations.at(-1)?.mutationFn();

        const payload = createInvoice.mock.calls[0][0] as { items: Array<Record<string, unknown>> };

        expect(payload.items[0]).toMatchObject({ deadline: '2026-12-20' });
    });

    it('sends null deadline when the cart line deadline is blank', async () => {
        const createInvoice = vi
            .spyOn(api, 'createInvoice')
            .mockResolvedValue({ invoice: { invoice_number: 'INV-1' } } as never);

        renderNewOrderPage(
            { [CUSTOMER]: createdCustomer, [CART]: [{ ...cartLine, deadline: '   ' }] },
            optionsWithCategories
        );
        await mutations.at(-1)?.mutationFn();

        const payload = createInvoice.mock.calls[0][0] as { items: Array<Record<string, unknown>> };

        expect(payload.items[0].deadline).toBeNull();
    });
});

describe('DesignerNewOrderPage delivery fields', () => {
    it('renders delivery controls with pickup defaults and disabled logistics inputs', () => {
        const html = renderNewOrderPage({}, optionsWithCategories);
        const fee = inputProps.find((props) => props.label === 'Biaya Kirim');
        const address = inputProps.find((props) => props.label === 'Alamat Pengiriman');
        const courier = inputProps.find((props) => props.label === 'Kurir');
        const tracking = inputProps.find((props) => props.label === 'No. Resi');

        expect(html).toContain('Metode Pengiriman');
        expect(html).toMatch(/<option value="pickup" selected="">Ambil di Toko<\/option>/);
        expect(html).toContain('<option value="delivery">Kirim Kurir/Ekspedisi</option>');
        expect(fee).toMatchObject({ type: 'number', min: '0', step: '0.01', disabled: true });
        expect(address).toMatchObject({ type: 'text', maxLength: 500, disabled: true });
        expect(courier).toMatchObject({ type: 'text', maxLength: 100, disabled: true });
        expect(tracking).toMatchObject({ type: 'text', maxLength: 100, disabled: true });
    });

    it('enables logistics inputs when delivery is selected', () => {
        renderNewOrderPage({ [DELIVERY_METHOD]: 'delivery' }, optionsWithCategories);

        expect(inputProps.find((props) => props.label === 'Biaya Kirim')?.disabled).toBe(false);
        expect(inputProps.find((props) => props.label === 'Alamat Pengiriman')?.disabled).toBe(false);
        expect(inputProps.find((props) => props.label === 'Kurir')?.disabled).toBe(false);
        expect(inputProps.find((props) => props.label === 'No. Resi')?.disabled).toBe(false);
    });

    it('clears the delivery fee input when switching to pickup', () => {
        renderNewOrderPage(
            { [DELIVERY_METHOD]: 'delivery', [DELIVERY_FEE]: '15000' },
            optionsWithCategories
        );
        captureStateWrites = true;
        changeSelect('Metode Pengiriman', 'pickup');
        captureStateWrites = false;

        expect(stateWrites).toContainEqual([DELIVERY_METHOD, 'pickup']);
        expect(stateWrites).toContainEqual([DELIVERY_FEE, '']);

        reRenderWithWrites(
            { [DELIVERY_METHOD]: 'delivery', [DELIVERY_FEE]: '15000' },
            optionsWithCategories
        );

        expect(inputProps.find((props) => props.label === 'Biaya Kirim')?.value).toBe('');
        expect(inputProps.find((props) => props.label === 'Biaya Kirim')?.disabled).toBe(true);
    });

    it('sends pickup delivery payload clearing fee, address, courier, and tracking', async () => {
        const createInvoice = vi
            .spyOn(api, 'createInvoice')
            .mockResolvedValue({ invoice: { invoice_number: 'INV-1' } } as never);

        renderNewOrderPage(
            {
                [CUSTOMER]: createdCustomer,
                [CART]: [cartLine],
                [DELIVERY_METHOD]: 'pickup',
                [DELIVERY_FEE]: '15000',
                [DELIVERY_ADDRESS]: 'Jl. Mawar 1',
                [DELIVERY_COURIER]: 'JNE',
                [DELIVERY_TRACKING_NUMBER]: 'JNE-1',
            },
            optionsWithCategories
        );
        await mutations.at(-1)?.mutationFn();

        expect(createInvoice).toHaveBeenCalledWith(expect.objectContaining({
            delivery_method: 'pickup',
            delivery_fee: 0,
            delivery_address: null,
            delivery_courier: null,
            delivery_tracking_number: null,
        }));
    });

    it('sends delivery payload with numeric fee and trimmed logistics fields', async () => {
        const createInvoice = vi
            .spyOn(api, 'createInvoice')
            .mockResolvedValue({ invoice: { invoice_number: 'INV-1' } } as never);

        renderNewOrderPage(
            {
                [CUSTOMER]: createdCustomer,
                [CART]: [cartLine],
                [DELIVERY_METHOD]: 'delivery',
                [DELIVERY_FEE]: ' 12500.5 ',
                [DELIVERY_ADDRESS]: '  Jl. Melati 2  ',
                [DELIVERY_COURIER]: '  SiCepat  ',
                [DELIVERY_TRACKING_NUMBER]: '   ',
            },
            optionsWithCategories
        );
        await mutations.at(-1)?.mutationFn();

        expect(createInvoice).toHaveBeenCalledWith(expect.objectContaining({
            delivery_method: 'delivery',
            delivery_fee: 12500.5,
            delivery_address: 'Jl. Melati 2',
            delivery_courier: 'SiCepat',
            delivery_tracking_number: null,
        }));
    });

    it('normalizes blank and invalid fees to zero and never sends NaN', () => {
        expect(normalizeDeliveryFee('')).toBe(0);
        expect(normalizeDeliveryFee('   ')).toBe(0);
        expect(normalizeDeliveryFee('abc')).toBe(0);
        expect(normalizeDeliveryFee('-5')).toBe(0);
        expect(normalizeDeliveryFee(' 12500.50 ')).toBe(12500.5);
        expect(deliveryFeeEstimate('pickup', '15000')).toBe(0);
        expect(deliveryFeeEstimate('delivery', '')).toBe(0);

        expect(buildInvoiceDeliveryPayload({
            deliveryMethod: 'delivery',
            deliveryFee: '',
            deliveryAddress: 'Jl. Mawar 1',
            deliveryCourier: '',
            deliveryTrackingNumber: 'TRK-1',
        })).toEqual({
            delivery_method: 'delivery',
            delivery_fee: 0,
            delivery_address: 'Jl. Mawar 1',
            delivery_courier: null,
            delivery_tracking_number: 'TRK-1',
        });
    });

    it('includes delivery fee in the estimated row and total only for delivery', () => {
        const deliveryHtml = renderNewOrderPage(
            {
                [CART]: [cartLine],
                [DELIVERY_METHOD]: 'delivery',
                [DELIVERY_FEE]: '15000',
            },
            optionsWithCategories
        );

        expect(deliveryHtml).toContain('Biaya kirim');
        expect(deliveryHtml).toContain('Rp 15.000');
        expect(deliveryHtml).toContain('Rp 35.000');
        expect(deliveryHtml.indexOf('Biaya kirim')).toBeLessThan(deliveryHtml.lastIndexOf('Total'));

        const pickupHtml = renderNewOrderPage(
            {
                [CART]: [cartLine],
                [DELIVERY_METHOD]: 'pickup',
                [DELIVERY_FEE]: '15000',
            },
            optionsWithCategories
        );

        expect(pickupHtml).not.toContain('Biaya kirim');
        expect(pickupHtml).toContain('Rp 20.000');
    });
});

describe('DesignerNewOrderPage POS split workspace', () => {
    it('renders the height-locked split classes in customer, catalog, cart DOM order', () => {
        const html = renderNewOrderPage({}, optionsWithCategories);

        expect(html).toContain('xl:grid-cols-[minmax(0,1fr)_400px]');
        expect(html).toContain('2xl:grid-cols-[minmax(0,1fr)_440px]');
        expect(html).toContain('xl:h-[calc(100dvh-44px)]');
        expect(html).toContain('2xl:h-[calc(100dvh-52px)]');
        expect(html).not.toContain('100vh-56px');
        expect(html).toContain('aria-label="Pelanggan"');
        expect(html).toContain('aria-label="Katalog dan kalkulator"');
        expect(html).toContain('aria-label="Keranjang"');
        expect(html.indexOf('aria-label="Pelanggan"')).toBeLessThan(
            html.indexOf('aria-label="Katalog dan kalkulator"')
        );
        expect(html.indexOf('aria-label="Katalog dan kalkulator"')).toBeLessThan(
            html.indexOf('aria-label="Keranjang"')
        );
        expect(html.indexOf('>Pelanggan</h2>')).toBeLessThan(html.indexOf('>Item</h2>'));
        expect(html.indexOf('>Item</h2>')).toBeLessThan(html.indexOf('>Keranjang</h2>'));
    });

    it('places the cart item table before invoice-level fields in the scrollable cart middle', () => {
        const emptyHtml = renderNewOrderPage();

        expect(emptyHtml.indexOf('Tambahkan minimal satu item.')).toBeGreaterThan(-1);
        // Cart items render above the invoice fields so a newly added line is visible above the fold.
        expect(emptyHtml.indexOf('Tambahkan minimal satu item.')).toBeLessThan(
            emptyHtml.indexOf('Tenggat selesai')
        );
        expect(emptyHtml.indexOf('>Subtotal</th>')).toBeLessThan(emptyHtml.indexOf('>Prioritas<'));
        expect(emptyHtml).toMatch(/<th[^>]*class="(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>Aksi<\/th>/);
        // Pinned footer still present after both.
        expect(emptyHtml.indexOf('Total Tagihan')).toBeGreaterThan(emptyHtml.indexOf('Prioritas'));
    });

    it('registers Cari pelanggan as a shortcut search target', () => {
        const html = renderNewOrderPage();

        expect(html).toContain('data-shortcut-search="true"');
        expect(html).toContain('Cari pelanggan');
        expect(inputProps.find((props) => props.label === 'Cari pelanggan')).toMatchObject({
            'data-shortcut-search': 'true',
        });
    });

    it('pins Total Tagihan and Buat invoice in the cart footer without a duplicate tfoot Total', () => {
        const html = renderNewOrderPage(
            {
                [CART]: [cartLine],
                [DELIVERY_METHOD]: 'delivery',
                [DELIVERY_FEE]: '15000',
                [SUBMIT_ERRORS]: { items: 'Minimal satu item valid.' },
            },
            optionsWithCategories
        );

        expect(html).toContain('Total Tagihan');
        expect(html).toContain('relative z-10 shrink-0 border-t border-outline-variant bg-surface px-5 py-4');
        expect(html).toContain('Rp 35.000');
        expect(html.match(/Rp 35\.000/g)).toHaveLength(1);
        expect(html).not.toMatch(/>\s*Total\s*<\/td>/);
        expect(html.match(/Minimal satu item valid\./g)).toHaveLength(1);
        expect(html.indexOf('Total Tagihan')).toBeLessThan(html.indexOf('Minimal satu item valid.'));
        expect(html.indexOf('Minimal satu item valid.')).toBeLessThan(html.indexOf('>Buat invoice<'));
        expect(buttonProps.find((props) => props.children === 'Buat invoice')).toMatchObject({
            className: expect.stringContaining('coarse:min-h-12'),
        });
        expect(buttonProps.find((props) => props.children === 'Buat invoice')?.className).toContain('w-full');
        expect(html).toContain('h-10 px-3 py-2');
        expect(html).toMatch(/<td[^>]*class="(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>\s*<button[^>]*>Hapus<\/button>/);
    });

    it('shows the server area badge when the quote is current and no badge for pcs products', () => {
        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-area', width: 3, length: 2 } },
            optionsWithArea,
            { ...quote, area: 7.5 }
        );

        expect(html).toContain('data-area-source="server"');
        expect(html).toContain('aria-label="Luas area: 7,5 m²"');
        expect(html).toContain('>7,5 m²</output>');
        expect(html).not.toContain('>Area</dt>');
        expect(html).not.toMatch(/Rp[^<]*\/m²/);
        expect(html).not.toContain('/m²');

        const pcs = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-1', quantity: 2 } },
            optionsWithCategories,
            quote
        );

        expect(pcs).not.toContain('data-area-source');
    });

    it('shows a dashed local area preview before the server quote arrives', () => {
        const html = renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-area', width: 3, length: 2 } },
            optionsWithArea
        );

        expect(html).toContain('data-area-source="local"');
        expect(html).toContain('border-dashed');
        expect(html).toContain('(perkiraan lokal)');
        expect(html).toContain('title="Pratinjau luas lokal"');
        expect(html).toContain('>6 m²</output>');
        expect(html).toContain('Menghitung...');
        expect(html).not.toContain('>Area</dt>');
    });

    it('uses pill checkboxes only for allow_multiple attributes inside a labelled group', () => {
        const html = renderNewOrderPage(
            {
                [ITEM]: {
                    ...emptyItem,
                    product_id: 'p-multi',
                    selected_attributes: ['attr-1'],
                },
            },
            optionsWithMultiAttribute
        );

        expect(html).toContain('role="group"');
        expect(checkboxProps.find((props) => props.label === 'Glossy')).toMatchObject({
            variant: 'pill',
        });
        expect(checkboxProps.find((props) => props.label === 'Matte')).toMatchObject({
            variant: 'pill',
        });

        renderNewOrderPage(
            { [ITEM]: { ...emptyItem, product_id: 'p-required' } },
            optionsWithRequiredAttribute
        );

        expect(checkboxProps.find((props) => props.label === 'Glossy')).toBeUndefined();
        expect(selectProps.find((props) => props.label === 'Finishing (Wajib)')).toBeDefined();
    });
});
