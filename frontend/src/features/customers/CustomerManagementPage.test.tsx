import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Customer, Paginated } from '../../api/types';
import type { FormValues } from '../../components/admin/CrudPage';
import { ApiError } from '../../lib/errors';
import { DUPLICATE_CONFIRMATION } from './customerForm';

const DUPLICATE_MESSAGE = DUPLICATE_CONFIRMATION;

type ModalMutation = {
    mutationFn: () => Promise<unknown>;
    onSuccess?: (response: unknown) => void;
    onError?: (error: unknown) => void;
};

const mutations: ModalMutation[] = [];
let savePending = false;

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useMutation: (config: ModalMutation) => {
            mutations.push(config);

            return { mutate: vi.fn(() => config.mutationFn()), isPending: savePending };
        },
    };
});

let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};
const stateWrites: Array<[number, unknown]> = [];

// SSR cannot keep edited state between renders; re-render with the writes captured from callbacks.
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

                    stateWrites.push([index, updated]);
                },
            ];
        },
    };
});

const { captured, auth } = vi.hoisted(() => ({
    captured: {
        create: null as null | ((values: FormValues) => Promise<unknown>),
        update: null as null | ((id: string, values: FormValues) => Promise<unknown>),
    },
    auth: { current: { role: 'owner' } as { role: string } },
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: auth.current }),
}));

vi.mock('../../components/admin/CrudPage', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/admin/CrudPage')>();

    return {
        ...actual,
        CrudPage: ({
            create,
            update,
        }: {
            create?: (values: FormValues) => Promise<unknown>;
            update?: (id: string, values: FormValues) => Promise<unknown>;
        }) => {
            captured.create = create ?? null;
            captured.update = update ?? null;

            return <div />;
        },
    };
});

import { CustomerCreateModal } from './CustomerCreateModal';
import { CUSTOMER_FIELDS, DEFAULT_INSTITUTION, customerCreateDefaults, createCustomerWithDuplicateCheck } from './customerForm';
import { CustomerManagementPage } from './CustomerManagementPage';

const customer = (overrides: Partial<Customer> = {}): Customer => ({
    id: 'c1',
    name: 'Sama',
    phone: '08123',
    email: null,
    address: null,
    institution: 'Masyarakat/Retail',
    institutions: ['Masyarakat/Retail'],
    type: 'Reguler',
    ...overrides,
});

const paginated = (rows: Customer[]): Paginated<Customer> => ({
    data: rows,
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, per_page: 10, total: rows.length },
});

/** Mirrors the endpoint: rows are keyed by the exact search term, so an unsearched term returns nothing. */
function mockSearch(rowsByTerm: Record<string, Customer[]>) {
    return vi.spyOn(api, 'customers').mockImplementation(async (params = {}) =>
        paginated(rowsByTerm[String(params.search ?? '')] ?? [])
    );
}

const values: FormValues = { name: 'Sama', phone: '08123' };

function renderPage(role = 'owner'): void {
    auth.current = { role };
    captured.create = null;
    captured.update = null;
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <CustomerManagementPage />
        </QueryClientProvider>
    );
}

function mockCreate() {
    return vi.spyOn(api, 'createCustomer').mockResolvedValue({ customer: customer() });
}

const modalCallbacks = { onClose: vi.fn(), onCreated: vi.fn() };

function renderModal(overrides: Record<number, unknown> = {}): ModalMutation {
    stateOverrides = overrides;
    stateCall = 0;
    mutations.length = 0;
    stateWrites.length = 0;
    savePending = false;
    modalCallbacks.onClose.mockClear();
    modalCallbacks.onCreated.mockClear();

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <CustomerCreateModal open onClose={modalCallbacks.onClose} onCreated={modalCallbacks.onCreated} />
        </QueryClientProvider>
    );

    const config = mutations.at(-1);

    expect(config).toBeDefined();

    return config!;
}

function reRenderModal(): string {
    const overrides = { ...stateOverrides };

    for (const [index, value] of stateWrites) {
        overrides[index] = value;
    }

    stateOverrides = overrides;
    stateCall = 0;

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>
            <CustomerCreateModal open onClose={modalCallbacks.onClose} onCreated={modalCallbacks.onCreated} />
        </QueryClientProvider>
    );
}

beforeEach(() => {
    vi.stubGlobal('window', { confirm: vi.fn() });
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('CustomerManagementPage duplicate warning', () => {
    it('warns and blocks a suspected duplicate customer until confirmed', async () => {
        vi.mocked(window.confirm).mockReturnValue(false);
        const customers = mockSearch({ Sama: [customer()], '08123': [customer()] });
        const createCustomer = mockCreate();

        renderPage();

        await expect(captured.create!(values)).rejects.toThrow(DUPLICATE_MESSAGE);
        expect(customers).toHaveBeenCalledWith({ search: 'Sama' });
        expect(customers).toHaveBeenCalledWith({ search: '08123' });
        expect(window.confirm).toHaveBeenCalledWith(DUPLICATE_MESSAGE);
        expect(createCustomer).not.toHaveBeenCalled();
    });

    it('saves a suspected duplicate after explicit confirmation', async () => {
        vi.mocked(window.confirm).mockReturnValue(true);
        mockSearch({ Sama: [customer()], '08123': [customer()] });
        const createCustomer = mockCreate();

        renderPage();

        await captured.create!(values);
        expect(window.confirm).toHaveBeenCalledWith(DUPLICATE_MESSAGE);
        expect(createCustomer).toHaveBeenCalledWith(values);
    });

    it('saves a customer with no matching name or phone without prompting', async () => {
        mockSearch({});
        const createCustomer = mockCreate();

        renderPage();

        await captured.create!(values);
        expect(window.confirm).not.toHaveBeenCalled();
        expect(createCustomer).toHaveBeenCalledWith(values);
    });

    it('treats a case-insensitive name match as a suspected duplicate', async () => {
        vi.mocked(window.confirm).mockReturnValue(false);
        const customers = mockSearch({ sama: [customer({ name: 'SAMA', phone: '09999' })] });
        const createCustomer = mockCreate();

        renderPage();

        await expect(
            captured.create!({ name: 'sama', phone: '08123' })
        ).rejects.toThrow(DUPLICATE_MESSAGE);
        expect(customers).toHaveBeenCalledWith({ search: 'sama' });
        expect(customers).toHaveBeenCalledWith({ search: '08123' });
        expect(window.confirm).toHaveBeenCalledWith(DUPLICATE_MESSAGE);
        expect(createCustomer).not.toHaveBeenCalled();
    });

    it('treats an equal non-empty phone as a suspected duplicate', async () => {
        vi.mocked(window.confirm).mockReturnValue(false);
        const customers = mockSearch({
            '08123': [customer({ name: 'Berbeda', phone: '08123' })],
        });
        const createCustomer = mockCreate();

        renderPage();

        await expect(
            captured.create!({ name: 'Baru', phone: '08123' })
        ).rejects.toThrow(DUPLICATE_MESSAGE);
        expect(customers).toHaveBeenCalledWith({ search: 'Baru' });
        expect(customers).toHaveBeenCalledWith({ search: '08123' });
        expect(window.confirm).toHaveBeenCalledWith(DUPLICATE_MESSAGE);
        expect(createCustomer).not.toHaveBeenCalled();
    });

    it('asks once when both searches return the same customer', async () => {
        vi.mocked(window.confirm).mockReturnValue(false);
        mockSearch({ Sama: [customer()], '08123': [customer()] });
        const createCustomer = mockCreate();

        renderPage();

        await expect(captured.create!(values)).rejects.toThrow(DUPLICATE_MESSAGE);
        expect(window.confirm).toHaveBeenCalledTimes(1);
        expect(createCustomer).not.toHaveBeenCalled();
    });

    it('does not treat empty phone numbers as a duplicate', async () => {
        mockSearch({ Baru: [customer({ name: 'Baru Sekolah', phone: '' })] });
        const createCustomer = mockCreate();
        const customers = vi.mocked(api.customers);

        renderPage();

        await captured.create!({ name: 'Baru', phone: '' });
        expect(customers).toHaveBeenCalledWith({ search: 'Baru' });
        expect(customers).not.toHaveBeenCalledWith({ search: '' });
        expect(window.confirm).not.toHaveBeenCalled();
        expect(createCustomer).toHaveBeenCalledWith({ name: 'Baru', phone: '' });
    });

    it('saves when the duplicate lookup fails', async () => {
        vi.spyOn(api, 'customers').mockRejectedValue(new Error('jaringan'));
        const createCustomer = mockCreate();

        renderPage();

        await captured.create!(values);
        expect(window.confirm).not.toHaveBeenCalled();
        expect(createCustomer).toHaveBeenCalledWith(values);
    });

    it('leaves update behavior unchanged', async () => {
        vi.spyOn(api, 'customers');
        const updateCustomer = vi
            .spyOn(api, 'updateCustomer')
            .mockResolvedValue({ customer: customer() });

        renderPage();

        await captured.update!('c1', values);
        expect(updateCustomer).toHaveBeenCalledWith('c1', values);
        expect(api.customers).not.toHaveBeenCalled();
        expect(window.confirm).not.toHaveBeenCalled();
    });
});

describe('shared customer create form', () => {
    it('exposes the six fields with unchanged labels, required flags and institution default', () => {
        expect(CUSTOMER_FIELDS.map((field) => field.key)).toEqual([
            'name',
            'institutions',
            'type',
            'phone',
            'email',
            'address',
        ]);
        expect(CUSTOMER_FIELDS[0]?.required).toBe(true);
        expect(CUSTOMER_FIELDS[1]).toMatchObject({
            type: 'multiselect',
            required: true,
            defaultValue: [DEFAULT_INSTITUTION],
        });
        expect(CUSTOMER_FIELDS[2]?.defaultValue).toBe('Reguler');
    });

    it('builds create defaults from the field definitions', () => {
        expect(customerCreateDefaults()).toEqual({
            name: '',
            institutions: [DEFAULT_INSTITUTION],
            type: 'Reguler',
            phone: '',
            email: '',
            address: '',
        });
    });

    it('wires the extracted duplicate-check function into the management page', () => {
        mockSearch({});
        renderPage();

        expect(captured.create).toBe(createCustomerWithDuplicateCheck);
    });

    it('renders the shared fields and footer actions in the create modal', () => {
        renderModal();
        const html = reRenderModal();

        expect(html).toContain('Tambah Pelanggan');
        expect(html).toContain('Nama');
        expect(html).toContain('Institusi');
        expect(html).toContain('Tipe');
        expect(html).toContain('Telepon');
        expect(html).toContain('Email');
        expect(html).toContain('Alamat');
        expect(html).toContain('Batal');
        expect(html).toContain('Simpan pelanggan');
        expect(html).toContain(`<span class="text-light-text dark:text-gray-200">${DEFAULT_INSTITUTION}</span>`);
        expect(html).toMatch(/type="checkbox"[^>]*checked=""/);
        expect(html).toContain('<option value="Reseller">Reseller</option>');
    });
});

describe('CustomerCreateModal save callbacks', () => {
    it('invalidates customers, closes and reports the created customer on success', () => {
        const invalidate = vi.spyOn(QueryClient.prototype, 'invalidateQueries');
        const config = renderModal();
        const created = customer({ id: 'customer-new', name: 'Pelanggan Baru' });

        config.onSuccess?.({ customer: created });

        expect(invalidate).toHaveBeenCalledWith({ queryKey: ['customers'] });
        expect(modalCallbacks.onClose).toHaveBeenCalledTimes(1);
        expect(modalCallbacks.onCreated).toHaveBeenCalledWith(created);
    });

    it('maps 422 messages onto the matching fields', () => {
        const config = renderModal();

        config.onError?.(new ApiError(422, {
            errors: {
                name: ['Nama wajib diisi.'],
                'institutions.0': ['Institusi tidak dikenal.'],
            },
        }));

        const html = reRenderModal();

        expect(html).toContain('Nama wajib diisi.');
        expect(html).toContain('Institusi tidak dikenal.');
    });

    it('shows a form-level message when the failure has no field errors', () => {
        const config = renderModal();

        config.onError?.(new Error('Jaringan terputus.'));

        const html = reRenderModal();

        expect(html).toMatch(/<p role="alert"[^>]*>Jaringan terputus\.<\/p>/);
    });

    it('does not render an error note after the user declines the duplicate confirmation', () => {
        const config = renderModal();

        config.onError?.(new Error(DUPLICATE_CONFIRMATION));

        const html = reRenderModal();

        expect(html).not.toContain(DUPLICATE_CONFIRMATION);
        expect(html).not.toMatch(/<p role="alert"/);
    });
});
