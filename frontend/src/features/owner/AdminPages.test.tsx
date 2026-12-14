import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, UserRecord } from '../../api/types';

const state = vi.hoisted(() => ({
    authUser: { id: 'u1', role: 'owner' },
    branches: [] as Branch[],
    users: [] as UserRecord[],
    invalidateQueries: vi.fn(),
    createBranch: vi.fn(),
    updateBranch: vi.fn(),
    crudProps: null as Record<string, unknown> | null,
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.authUser }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({ data: { data: state.branches } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        users: vi.fn(() =>
            Promise.resolve({
                data: state.users,
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 1, per_page: 15, total: state.users.length },
            })
        ),
        branches: vi.fn(() =>
            Promise.resolve({
                data: state.branches,
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 1, per_page: 15, total: state.branches.length },
            })
        ),
        admin: {
            createBranch: (...args: unknown[]) => state.createBranch(...args),
            updateBranch: (...args: unknown[]) => state.updateBranch(...args),
            toggleBranch: vi.fn(),
            createUser: vi.fn(),
            updateUser: vi.fn(),
            toggleUser: vi.fn(),
        },
    },
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
    };
});

vi.mock('../../components/admin/CrudPage', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/admin/CrudPage')>();

    return {
        ...actual,
        CrudPage: (props: Record<string, unknown>) => {
            state.crudProps = props;

            return (actual.CrudPage as unknown as (props: Record<string, unknown>) => ReactNode)(props);
        },
    };
});

import { BranchesPage, OwnerUsersPage } from './AdminPages';

const branch = (overrides: Partial<Branch> = {}): Branch => ({
    id: 'b1',
    name: 'Cabang Satu',
    code: 'CBG-1',
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '5.00',
    min_dp_percent: '70.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    settings: null,
    ...overrides,
});

const user = (overrides: Partial<UserRecord> = {}): UserRecord => ({
    id: 'u2',
    name: 'Staf Cabang',
    username: 'staf',
    email: 'staf@example.test',
    email_verified_at: null,
    role: 'cashier',
    is_active: true,
    phone: null,
    address: null,
    branch: { id: 'b1', name: 'Cabang Satu', code: 'CBG-1' },
    ...overrides,
});

const page = <T,>(data: T[]) => ({
    data,
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, per_page: 15, total: data.length },
});

function renderOwnerUsers(): string {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['owner', 'users', '', '', '', '', 1], page(state.users));

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <OwnerUsersPage />
        </QueryClientProvider>
    );
}

function renderBranches(): string {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['owner', 'branches', '', '', 1], page(state.branches));

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <BranchesPage />
        </QueryClientProvider>
    );
}

beforeEach(() => {
    state.authUser = { id: 'u1', role: 'owner' };
    state.branches = [branch()];
    state.users = [];
    state.crudProps = null;
    state.invalidateQueries.mockClear();
    state.createBranch.mockReset();
    state.updateBranch.mockReset();
    state.createBranch.mockResolvedValue({ branch: branch() });
    state.updateBranch.mockResolvedValue({ branch: branch() });
});

describe('OwnerUsersPage', () => {
    it('test_owner_row_has_no_edit_action', () => {
        state.users = [
            user({ id: 'u1', name: 'Pemilik Utama', role: 'owner', branch: null }),
            user({ id: 'u2', name: 'Staf Cabang' }),
        ];

        const html = renderOwnerUsers();

        expect(html).toContain('aria-label="Ubah Staf Cabang"');
        expect(html).not.toContain('aria-label="Ubah Pemilik Utama"');
    });

    it('test_create_user_branch_options_exclude_inactive', () => {
        const inactive = branch({ id: 'b2', name: 'Cabang Dua', is_active: false });
        state.branches = [branch(), inactive];
        renderOwnerUsers();

        const fields = state.crudProps!.fields as Array<{
            key: string;
            options?: Array<{ value: string; label: string }> | ((row: UserRecord | null, values: Record<string, unknown>) => Array<{ value: string; label: string }>);
        }>;
        const branchField = fields.find((field) => field.key === 'branch_id');
        expect(branchField?.options).toBeTypeOf('function');

        const options = branchField!.options as (row: UserRecord | null, values: Record<string, unknown>) => Array<{ value: string; label: string }>;

        expect(options(null, {})).toEqual([{ value: 'b1', label: 'Cabang Satu' }]);
        expect(
            options(
                user({
                    id: 'u3',
                    branch: { id: 'b2', name: 'Cabang Dua', code: 'CBG-2' },
                }),
                {}
            )
        ).toEqual([
            { value: 'b1', label: 'Cabang Satu' },
            { value: 'b2', label: 'Cabang Dua (nonaktif)' },
        ]);
    });

    it('test_create_user_required_fields', () => {
        renderOwnerUsers();

        const fields = state.crudProps!.fields as Array<{ key: string; required?: boolean }>;
        for (const key of ['email', 'password', 'password_confirmation', 'role']) {
            expect(fields.find((field) => field.key === key)?.required).toBe(true);
        }
    });
});

describe('BranchesPage', () => {
    it('test_branch_create_invalidates_selector_and_dashboard', async () => {
        renderBranches();

        const create = state.crudProps!.create as (values: Record<string, unknown>) => Promise<unknown>;
        await create({
            name: 'Cabang Baru',
            code: '',
            phone: '',
            address: '',
            reseller_discount_percent: '5',
            min_dp_percent: '70',
            priority_high_fee_type: 'percent',
            priority_high_fee_value: '0',
            priority_urgent_fee_type: 'percent',
            priority_urgent_fee_value: '0',
        });

        expect(state.createBranch).toHaveBeenCalledTimes(1);
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['branches', 'selector'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });

        state.invalidateQueries.mockClear();
        const update = state.crudProps!.update as (
            id: string,
            values: Record<string, unknown>
        ) => Promise<unknown>;
        await update('b1', { name: 'Cabang Satu', reseller_discount_percent: '5' });

        expect(state.updateBranch).toHaveBeenCalledTimes(1);
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['branches', 'selector'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['dashboard'] });
    });

    it('test_branch_fields_have_bounds_and_step', () => {
        const html = renderBranches();
        const fields = state.crudProps!.fields as Array<{
            key: string;
            min?: string | number;
            max?: string | number;
            step?: string | number;
        }>;

        expect(fields.find((field) => field.key === 'reseller_discount_percent')).toMatchObject({
            min: 0,
            max: 100,
            step: '0.01',
        });
        expect(fields.find((field) => field.key === 'min_dp_percent')).toMatchObject({
            min: 0,
            max: 100,
            step: '0.01',
        });
        expect(fields.find((field) => field.key === 'priority_high_fee_value')).toMatchObject({
            min: 0,
            step: '0.01',
        });
        expect(fields.find((field) => field.key === 'priority_urgent_fee_value')).toMatchObject({
            min: 0,
            step: '0.01',
        });

        const inputs = html.match(/<input[^>]*>/g) ?? [];
        expect(
            inputs.some(
                (input) =>
                    input.includes('min="0"')
                    && input.includes('max="100"')
                    && input.includes('step="0.01"')
            )
        ).toBe(true);
        expect(
            inputs.some(
                (input) =>
                    input.includes('min="0"')
                    && !input.includes('max=')
                    && input.includes('step="0.01"')
            )
        ).toBe(true);
    });
});
