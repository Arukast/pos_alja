import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, type ReactNode } from 'react';
import type { Root } from 'react-dom/client';
import { renderToStaticMarkup } from 'react-dom/server';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Branch, Order, OutsourceQueueItem, Paginated, Supplier } from '../../api/types';
import { AuthProvider } from '../../auth/AuthProvider';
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
import { buildOutsourceQueueParams, OutsourceQueuePage } from './OutsourceQueuePage';

type ResourceTableProps = {
    queryKey: readonly unknown[];
    queryFn: (params: {
        page: number;
        sort?: string;
        direction?: 'asc' | 'desc';
    }) => Promise<unknown>;
    [key: string]: unknown;
};

const resourceTables: ResourceTableProps[] = [];

vi.mock('../../components/ResourceTable', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ResourceTable')>();

    return {
        ...actual,
        ResourceTable: (props: ResourceTableProps) => {
            resourceTables.push(props);

            return (actual.ResourceTable as unknown as (props: ResourceTableProps) => ReactNode)(
                props
            );
        },
    };
});

const pageLinks = { first: null, last: null, prev: null, next: null };
const pageMeta = { current_page: 1, last_page: 1, per_page: 20, total: 0 };
const defaultQueryKey = ['outsource', 'queue', 'at_vendor', '', '', '', '', 1] as const;
const ownerQueryKey = ['outsource', 'queue', 'at_vendor', '', '', 'all', '', '', 1] as const;

const branch = (overrides: Partial<Branch> = {}): Branch => ({
    id: 'branch-1',
    name: 'Cabang Alja',
    code: 'ALJ',
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '0.00',
    min_dp_percent: '70.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    ...overrides,
});

const branchTwo = branch({ id: 'branch-2', name: 'Cabang Dua', code: 'DUA' });

function authUser(role: 'owner' | 'manager'): AuthUser {
    return {
        id: `u-${role}`,
        name: role === 'owner' ? 'Owner' : 'Manajer',
        username: role,
        email: null,
        role,
        phone: null,
        address: null,
        branch: role === 'owner'
            ? null
            : { id: 'branch-1', name: 'Cabang Alja', code: 'ALJ' },
        must_change_password: false,
        last_login_at: null,
    };
}

function page<T>(data: T[]): Paginated<T> {
    return {
        data,
        links: pageLinks,
        meta: { ...pageMeta, total: data.length },
    };
}

const queueItem = (overrides: Partial<OutsourceQueueItem> = {}): OutsourceQueueItem => ({
    id: 'order-1',
    order_id: 'order-1',
    invoice_id: 'inv-1',
    invoice_number: 'INV-001',
    branch: { id: 'branch-1', name: 'Cabang Alja' },
    customer: { id: 'cust-1', name: 'Toko Sinar', phone: '081234567890' },
    product: 'Buku Offset',
    file_name: 'buku.pdf',
    notes: null,
    quantity: '100',
    order_status: 1,
    outsource_status: 'at_vendor',
    outsource_vendor_name: 'CV Offset Jaya',
    outsource_supplier_id: 'sup-1',
    outsource_cost: '75000.00',
    outsource_sent_at: '2026-12-01T09:00:00+07:00',
    outsource_received_at: null,
    outsource_notes: null,
    ordered_at: '2026-11-30',
    effective_deadline: '2026-12-10',
    ...overrides,
});

const supplier = (overrides: Partial<Supplier> = {}): Supplier => ({
    id: 'sup-1',
    name: 'CV Offset Jaya',
    code: 'OFF',
    phone: null,
    email: null,
    address: null,
    payment_terms_days: 0,
    notes: null,
    is_active: true,
    outstanding_payable: '0.00',
    purchase_count: 0,
    created_at: '2026-12-01T00:00:00Z',
    updated_at: '2026-12-01T00:00:00Z',
    ...overrides,
});

beforeEach(() => {
    vi.spyOn(api, 'outsourceQueue').mockResolvedValue(page<OutsourceQueueItem>([]));
    vi.spyOn(api, 'suppliers').mockResolvedValue(page([supplier()]));
    vi.spyOn(api, 'branches').mockResolvedValue(page([branch(), branchTwo]));
    vi.spyOn(api, 'receiveOutsource').mockResolvedValue({ order: {} as Order });
    vi.spyOn(api, 'cancelOutsource').mockResolvedValue({ order: {} as Order });
});

afterEach(() => {
    vi.restoreAllMocks();
});

function renderPage({
    items = [],
    suppliers = [supplier()],
    user,
    branches = [branch(), branchTwo],
}: {
    items?: OutsourceQueueItem[];
    suppliers?: Supplier[];
    user?: AuthUser;
    branches?: Branch[];
} = {}): string {
    resourceTables.length = 0;
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    queryClient.setQueryData(user?.role === 'owner' ? ownerQueryKey : defaultQueryKey, page(items));
    queryClient.setQueryData(['suppliers', 'outsource-filter'], page(suppliers));
    queryClient.setQueryData(['branches', 'selector'], page(branches));

    const content = (
        <MemoryRouter>
            <OutsourceQueuePage />
        </MemoryRouter>
    );

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            {user ? (
                <AuthContext.Provider
                    value={{
                        user,
                        loading: false,
                        login: async () => user,
                        logout: async () => undefined,
                        refresh: async () => undefined,
                    }}
                >
                    {content}
                </AuthContext.Provider>
            ) : (
                <AuthProvider>{content}</AuthProvider>
            )}
        </QueryClientProvider>
    );
}

describe('OutsourceQueuePage filters and empty state', () => {
    it('renders the Makloon title, filters, supplier options, and the default empty state', () => {
        const html = renderPage();

        expect(html).toContain('Makloon / Vendor Luar');
        expect(html).toContain('Status makloon');
        expect(html).toMatch(/<option value="at_vendor" selected="">Menunggu Vendor<\/option>/);
        expect(html).toContain('<option value="received">Sudah Diterima</option>');
        expect(html).toContain('<option value="all">Semua</option>');
        expect(html).toContain('Cari invoice, pelanggan, atau vendor');
        expect(html).toContain('Pemasok');
        expect(html).toContain('CV Offset Jaya');
        expect(html).toContain('Belum ada pesanan makloon yang menunggu vendor.');
    });

    it('requests at_vendor items by default through the ResourceTable query', async () => {
        renderPage();

        const table = resourceTables.at(-1);

        expect(table).toBeDefined();
        expect(table!.queryKey).toEqual(['outsource', 'queue', 'at_vendor', '', '']);
        await table!.queryFn({ page: 1 });
        expect(api.outsourceQueue).toHaveBeenCalledWith({
            page: 1,
            outsource_status: 'at_vendor',
        });
    });

    it('builds queue params with default status, trimmed search, supplier, and sorting', () => {
        expect(
            buildOutsourceQueueParams(
                { outsourceStatus: 'at_vendor', search: '   ', supplierId: '  ' },
                { page: 1 }
            )
        ).toEqual({ page: 1, outsource_status: 'at_vendor' });

        expect(
            buildOutsourceQueueParams(
                { outsourceStatus: 'all', search: ' toko ', supplierId: ' sup-1 ' },
                { page: 3, sort: 'outsource_sent_at', direction: 'desc' }
            )
        ).toEqual({
            page: 3,
            sort: 'outsource_sent_at',
            direction: 'desc',
            outsource_status: 'all',
            search: 'toko',
            supplier_id: 'sup-1',
        });
    });

    it('includes branch_id only for owner with a specific branch', () => {
        expect(
            buildOutsourceQueueParams(
                { outsourceStatus: 'all', search: '', supplierId: '', branchId: 'branch-1' },
                { page: 1 },
                true
            )
        ).toEqual({
            page: 1,
            outsource_status: 'all',
            branch_id: 'branch-1',
        });

        expect(
            buildOutsourceQueueParams(
                { outsourceStatus: 'all', search: '', supplierId: '', branchId: 'all' },
                { page: 1 },
                true
            )
        ).toEqual({ page: 1, outsource_status: 'all' });

        expect(
            buildOutsourceQueueParams(
                { outsourceStatus: 'all', search: '', supplierId: '', branchId: 'branch-1' },
                { page: 1 },
                false
            )
        ).toEqual({ page: 1, outsource_status: 'all' });
    });

    it('shows the Cabang filter and column only for owner', () => {
        const ownerHtml = renderPage({
            user: authUser('owner'),
            items: [queueItem()],
        });

        expect(ownerHtml).toContain('>Cabang<');
        expect(ownerHtml).toContain('Semua Cabang');
        expect(ownerHtml).toContain('<option value="branch-1">Cabang Alja</option>');
        expect(ownerHtml).toContain('<option value="branch-2">Cabang Dua</option>');
        expect(ownerHtml).toContain('Cabang Alja');

        const managerHtml = renderPage({
            user: authUser('manager'),
            items: [queueItem()],
        });

        expect(managerHtml).not.toContain('>Cabang<');
        expect(managerHtml).not.toContain('Semua Cabang');
        expect(managerHtml).not.toContain('Cabang:');
    });
});

describe('OutsourceQueuePage rows', () => {
    it('shows invoice, customer, item/file, vendor, cost, sent time, status, and actions', () => {
        const item = queueItem();
        const html = renderPage({ items: [item] });

        expect(html).toContain('INV-001');
        expect(html).toContain('Toko Sinar');
        expect(html).toContain('Buku Offset');
        expect(html).toContain('buku.pdf');
        expect(html).toContain('CV Offset Jaya');
        expect(html).toContain('Rp 75.000');
        expect(html).toContain(formatDateTime(item.outsource_sent_at ?? ''));
        expect(html).toContain('>Dikirim ke Makloon</span>');
        expect(html).toContain('aria-label="Terima dari Vendor"');
        // Batalkan Makloon is destructive: overflow-only behind the trigger.
        expect(html).not.toContain('>Batalkan Makloon<');
        expect(html).toContain('aria-label="Aksi lainnya untuk INV-001"');
    });

    it('shows the file name as a compact proof card in the item cell and keeps the file_name sort key', () => {
        const html = renderPage({ items: [queueItem()] });
        const table = resourceTables.at(-1);
        const columns = table!.columns as Array<{ header: string; sortKey?: string }>;
        const itemColumn = columns.find((column) => column.header === 'Item');

        expect(html).toContain('Buku Offset');
        expect(html).toContain('>PDF<');
        expect(html).toContain('title="buku.pdf"');
        // Desktop card title+visible plus the mobile item label text.
        expect(html.match(/buku\.pdf/g)).toHaveLength(3);
        expect(itemColumn?.sortKey).toBe('file_name');
        expect(table!.density).toBe('compact');
        // Invoice and cost stay fully visible, never truncated.
        expect(html).not.toContain('title="INV-001"');
        expect(html).toContain('Rp 75.000');
    });

    it('shows the product without a file badge when no file is attached', () => {
        const html = renderPage({ items: [queueItem({ file_name: null })] });

        expect(html).toContain('Buku Offset');
        expect(html).not.toContain('>PDF<');
        expect(html).not.toContain('title="buku.pdf"');
    });

    it('shows the Diterima badge and received time without actions for received items', () => {
        const item = queueItem({
            outsource_status: 'received',
            outsource_received_at: '2026-12-02T10:00:00+07:00',
        });
        const html = renderPage({ items: [item] });

        expect(html).toContain('>Diterima</span>');
        expect(html).toContain(formatDateTime(item.outsource_received_at ?? ''));
        expect(html).not.toContain('>Dikirim ke Makloon</span>');
        expect(html).not.toContain('>Terima dari Vendor<');
        expect(html).not.toContain('>Batalkan Makloon<');
    });

    it('shows the Dibatalkan badge without actions for cancelled items', () => {
        const html = renderPage({
            items: [queueItem({ outsource_status: 'cancelled' })],
        });

        expect(html).toContain('>Dibatalkan</span>');
        expect(html).not.toContain('>Terima dari Vendor<');
        expect(html).not.toContain('>Batalkan Makloon<');
    });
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
        (element) => element.localName === 'label' && element.textContent.trim().startsWith(labelText)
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

describe('OutsourceQueuePage receive and cancel interactions', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: Root;
    let createRootFn: typeof import('react-dom/client').createRoot;
    let queryClient: QueryClient;

    const authUser: AuthUser = {
        id: 'u-1',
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

    async function mount(items: OutsourceQueueItem[]): Promise<void> {
        queryClient.setQueryData(ownerQueryKey, page(items));
        queryClient.setQueryData(['suppliers', 'outsource-filter'], page([supplier()]));
        queryClient.setQueryData(['branches', 'selector'], page([branch(), branchTwo]));

        await act(async () => {
            root.render(
                <QueryClientProvider client={queryClient}>
                    <AuthContext.Provider
                        value={{
                            user: authUser,
                            loading: false,
                            login: async () => authUser,
                            logout: async () => undefined,
                            refresh: async () => undefined,
                        }}
                    >
                        <OutsourceQueuePage />
                    </AuthContext.Provider>
                </QueryClientProvider>
            );
        });
    }

    function findByAriaLabel(root: MiniElement, label: string): MiniElement {
        const found = elementsOf(root).find(
            (element) => element.getAttribute('aria-label') === label
        );
        expect(found, `element ${label}`).toBeDefined();

        return found!;
    }

    async function clickMenuItem(label: string): Promise<void> {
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
                && element.textContent.trim() === label
        );
        expect(item, `menuitem ${label}`).toBeDefined();

        await act(async () => {
            clickElement(item!);
        });
    }

    it('passes changed status and supplier filters to the queue query', async () => {
        await mount([queueItem()]);
        await act(async () => {
            setFieldValue(container, 'Status makloon', 'received');
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
        await act(async () => {
            setFieldValue(container, 'Pemasok', 'sup-1');
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.outsourceQueue).toHaveBeenLastCalledWith({
            page: 1,
            outsource_status: 'received',
            supplier_id: 'sup-1',
        });
    });

    it('sends branch_id for owner branch selection and omits it for Semua Cabang', async () => {
        await mount([queueItem()]);
        await act(async () => {
            setFieldValue(container, 'Cabang', 'branch-2');
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.outsourceQueue).toHaveBeenLastCalledWith({
            page: 1,
            outsource_status: 'at_vendor',
            branch_id: 'branch-2',
        });

        queryClient.removeQueries({ queryKey: ownerQueryKey });
        await act(async () => {
            setFieldValue(container, 'Cabang', 'all');
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.outsourceQueue).toHaveBeenLastCalledWith({
            page: 1,
            outsource_status: 'at_vendor',
        });
    });

    it('submits receive payload with optional actual cost and notes, then invalidates queries', async () => {
        const invalidateSpy = vi.spyOn(queryClient, 'invalidateQueries');

        await mount([queueItem()]);
        await act(async () => {
            clickElement(findByAriaLabel(container, 'Terima dari Vendor'));
        });
        await act(async () => {
            setFieldValue(container, 'Biaya aktual', '175000');
        });
        await act(async () => {
            setFieldValue(container, 'Catatan', '  Sesuai  ');
        });
        await act(async () => {
            clickElement(findButton(container, 'Terima dari Vendor', 'last'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.receiveOutsource).toHaveBeenCalledWith('order-1', {
            actual_cost: 175000,
            notes: 'Sesuai',
        });
        for (const key of [['outsource'], ['orders'], ['invoice'], ['dashboard']]) {
            expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: key });
        }
    });

    it('submits an empty receive payload when optional fields are blank', async () => {
        await mount([queueItem()]);
        await act(async () => {
            clickElement(findByAriaLabel(container, 'Terima dari Vendor'));
        });
        await act(async () => {
            clickElement(findButton(container, 'Terima dari Vendor', 'last'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.receiveOutsource).toHaveBeenCalledWith('order-1', {});
    });

    it('rejects a negative actual cost without calling the API', async () => {
        await mount([queueItem()]);
        await act(async () => {
            clickElement(findByAriaLabel(container, 'Terima dari Vendor'));
        });
        await act(async () => {
            setFieldValue(container, 'Biaya aktual', '-5');
        });
        await act(async () => {
            clickElement(findButton(container, 'Terima dari Vendor', 'last'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.receiveOutsource).not.toHaveBeenCalled();
        expect(container.textContent).toContain('Biaya aktual harus berupa angka 0 atau lebih.');
    });

    it('confirms Batalkan Makloon and calls cancelOutsource with invalidation', async () => {
        const invalidateSpy = vi.spyOn(queryClient, 'invalidateQueries');

        await mount([queueItem()]);
        await clickMenuItem('Batalkan Makloon');
        await act(async () => {
            clickElement(findButton(container, 'Batalkan Makloon', 'last'));
        });
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(api.cancelOutsource).toHaveBeenCalledWith('order-1');
        for (const key of [['outsource'], ['orders'], ['invoice'], ['dashboard']]) {
            expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: key });
        }
    });
});
