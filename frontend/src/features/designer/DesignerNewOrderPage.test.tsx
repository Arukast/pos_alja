import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { api, type Quote, type QuoteOptions } from '../../api/queries';
import type { Attribute, AttributeType, Customer, Invoice, Product } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
import {
    emptyItem,
    invoiceItemRequestBody,
    normalizeAttributeCount,
    quoteRequestBody,
    type CartLine,
    type DraftItemState,
} from './attributeQuantities';
import { AttributeQuantityInput, DesignerNewOrderPage } from './DesignerNewOrderPage';

type ButtonProps = { children?: ReactNode; onClick?: () => void; [key: string]: unknown };
type SelectProps = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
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
const QUOTE = 7;
const CART = 8;
const PRODUCT_CATEGORY = 13;
const CUSTOMER_MODAL_OPEN = 14;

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
    priority: 1,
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

function renderNewOrderPage(
    overrides: Record<number, unknown> = {},
    quoteOptions: QuoteOptions = options
): string {
    stateOverrides = overrides;
    stateCall = 0;
    buttonProps.length = 0;
    selectProps.length = 0;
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
                selected_attributes: ['attr-1'],
                attribute_quantities: { 'attr-1': normalizeAttributeCount('4') },
                quantity: 2,
                width: 1,
                length: 1,
                file_name: '',
                notes: '',
                priority: 1,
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
                area: 1,
                quantity: 2,
                quantity_discount_percent: '0.00',
                discount_amount: '0.00',
                subtotal: '20000.00',
            },
            product_id: 'p-1',
            material_id: 'm-1',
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
            priority: 3,
        });

        expect(body.attribute_quantities).toEqual({ 'attr-1': 4 });
        expect(body.priority).toBe(3);
    });

    it('renders a Prioritas select with the three levels and defaults to 1', () => {
        const html = renderNewOrderPage();

        expect(html).toContain('>Prioritas<');
        expect(html).toMatch(/<option value="1" selected="">1 Normal<\/option>/);
        expect(html).toMatch(/<option value="3">3 Urgent<\/option>/);
        expect(html).not.toContain('<option value="0">');
        expect(html).not.toContain('<option value="4">');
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
            priority: 3,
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
            priority: 3,
            file_name: 'desain.cdr',
            notes: 'catatan',
        });
    });

    it('keeps the category filter when a line is added to the cart', () => {
        renderNewOrderPage(
            {
                [PRODUCT_CATEGORY]: 'cat-1',
                [ITEM]: { ...emptyItem, product_id: 'p-1', quantity: 2 },
                [QUOTE]: quote,
            },
            optionsWithCategories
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
            '<p class="text-light-muted-strong text-xs dark:text-gray-400">Kertas · Laminasi</p>'
        );
        expect(html).toContain(
            '<p class="text-light-muted-strong text-xs dark:text-gray-400">desain.cdr</p>'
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
            priority: 3,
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

    it('never sends the category filter in quote or invoice request bodies', async () => {
        const quoteCall = vi.spyOn(api, 'quote').mockResolvedValue({ quote });
        const invoiceCall = vi.spyOn(api, 'createInvoice').mockResolvedValue({
            invoice: { invoice_number: 'INV-001' } as unknown as Invoice,
        });

        renderNewOrderPage(
            {
                [PRODUCT_CATEGORY]: 'cat-1',
                [ITEM]: { ...emptyItem, product_id: 'p-1', quantity: 2 },
            },
            optionsWithCategories
        );
        await mutations[0]!.mutationFn();

        const quoteBody = JSON.stringify(quoteCall.mock.calls[0]?.[0]);

        expect(quoteBody).not.toContain('cat-1');
        expect(quoteBody).not.toContain('category');

        renderNewOrderPage(
            {
                [PRODUCT_CATEGORY]: 'cat-1',
                [CUSTOMER]: createdCustomer,
                [CART]: [cartLine],
            },
            optionsWithCategories
        );
        await mutations[1]!.mutationFn();

        const invoiceBody = JSON.stringify(invoiceCall.mock.calls[0]?.[0]);

        expect(invoiceBody).not.toContain('cat-1');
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
