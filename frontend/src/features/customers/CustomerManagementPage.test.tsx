import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { Customer, Paginated } from '../../api/types';
import type { FormValues } from '../../components/admin/CrudPage';

const DUPLICATE_MESSAGE = 'Pelanggan dengan nama atau telepon ini sudah ada. Tetap simpan sebagai pelanggan baru?';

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

vi.mock('../../components/admin/CrudPage', () => ({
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
}));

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

const values: FormValues = { name: 'Sama', phone: '08123' };

function renderPage(role = 'owner'): void {
    auth.current = { role };
    captured.create = null;
    captured.update = null;
    renderToStaticMarkup(<CustomerManagementPage />);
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
        const customers = vi.spyOn(api, 'customers').mockResolvedValue(paginated([customer()]));
        const createCustomer = vi
            .spyOn(api, 'createCustomer')
            .mockResolvedValue({ customer: customer() });

        renderPage();

        await expect(captured.create!(values)).rejects.toThrow(DUPLICATE_MESSAGE);
        expect(customers).toHaveBeenCalledWith({ search: 'Sama' });
        expect(window.confirm).toHaveBeenCalledWith(DUPLICATE_MESSAGE);
        expect(createCustomer).not.toHaveBeenCalled();
    });

    it('saves a suspected duplicate after explicit confirmation', async () => {
        vi.mocked(window.confirm).mockReturnValue(true);
        vi.spyOn(api, 'customers').mockResolvedValue(paginated([customer()]));
        const createCustomer = vi
            .spyOn(api, 'createCustomer')
            .mockResolvedValue({ customer: customer() });

        renderPage();

        await captured.create!(values);
        expect(window.confirm).toHaveBeenCalledWith(DUPLICATE_MESSAGE);
        expect(createCustomer).toHaveBeenCalledWith(values);
    });

    it('saves a customer with no matching name or phone without prompting', async () => {
        vi.spyOn(api, 'customers').mockResolvedValue(
            paginated([customer({ name: 'Berbeda', phone: '09999' })])
        );
        const createCustomer = vi
            .spyOn(api, 'createCustomer')
            .mockResolvedValue({ customer: customer() });

        renderPage();

        await captured.create!(values);
        expect(window.confirm).not.toHaveBeenCalled();
        expect(createCustomer).toHaveBeenCalledWith(values);
    });

    it('treats a case-insensitive name match as a suspected duplicate', async () => {
        vi.mocked(window.confirm).mockReturnValue(false);
        vi.spyOn(api, 'customers').mockResolvedValue(
            paginated([customer({ name: 'SAMA', phone: '09999' })])
        );
        const createCustomer = vi
            .spyOn(api, 'createCustomer')
            .mockResolvedValue({ customer: customer() });

        renderPage();

        await expect(
            captured.create!({ name: 'sama', phone: '08123' })
        ).rejects.toThrow(DUPLICATE_MESSAGE);
        expect(window.confirm).toHaveBeenCalledWith(DUPLICATE_MESSAGE);
        expect(createCustomer).not.toHaveBeenCalled();
    });

    it('treats an equal non-empty phone as a suspected duplicate', async () => {
        vi.mocked(window.confirm).mockReturnValue(false);
        vi.spyOn(api, 'customers').mockResolvedValue(
            paginated([customer({ name: 'Berbeda', phone: '08123' })])
        );
        const createCustomer = vi
            .spyOn(api, 'createCustomer')
            .mockResolvedValue({ customer: customer() });

        renderPage();

        await expect(
            captured.create!({ name: 'Baru', phone: '08123' })
        ).rejects.toThrow(DUPLICATE_MESSAGE);
        expect(window.confirm).toHaveBeenCalledWith(DUPLICATE_MESSAGE);
        expect(createCustomer).not.toHaveBeenCalled();
    });

    it('does not treat empty phone numbers as a duplicate', async () => {
        vi.spyOn(api, 'customers').mockResolvedValue(
            paginated([customer({ name: 'Berbeda', phone: '' })])
        );
        const createCustomer = vi
            .spyOn(api, 'createCustomer')
            .mockResolvedValue({ customer: customer() });

        renderPage();

        await captured.create!({ name: 'Baru', phone: '' });
        expect(window.confirm).not.toHaveBeenCalled();
        expect(createCustomer).toHaveBeenCalledWith({ name: 'Baru', phone: '' });
    });

    it('saves when the duplicate lookup fails', async () => {
        vi.spyOn(api, 'customers').mockRejectedValue(new Error('jaringan'));
        const createCustomer = vi
            .spyOn(api, 'createCustomer')
            .mockResolvedValue({ customer: customer() });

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
