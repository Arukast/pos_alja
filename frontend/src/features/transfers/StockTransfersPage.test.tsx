import type { ReactElement, ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type {
    Branch,
    Material,
    StockTransfer,
    TransferBranchOption,
} from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';
import { ApiError } from '../../lib/errors';

type ResourceTableProps = {
    title: string;
    queryKey: readonly unknown[];
    queryFn: (params: {
        page: number;
        sort?: string;
        direction?: 'asc' | 'desc';
    }) => Promise<unknown>;
    columns: Array<{
        header: string;
        sortKey?: string;
        cell: (row: StockTransfer) => ReactNode;
    }>;
    actions?: (row: StockTransfer) => RowAction[];
    expandedRow?: (row: StockTransfer) => ReactNode;
    cardActions?: ReactNode;
    emptyMessage?: string;
};

type CapturedButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
    'aria-label'?: string;
};

type CapturedField = {
    label?: string;
    value?: unknown;
    onChange?: (event: { target: { value: string } }) => void;
    children?: ReactNode;
    disabled?: boolean;
    readOnly?: boolean;
    error?: string;
};

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: () => Promise<unknown>;
    enabled?: boolean;
};

type MutationConfig = {
    mutationFn: (variables?: unknown) => Promise<unknown>;
    onSuccess: () => void;
    onError?: (error: unknown) => void;
};

const hookState = vi.hoisted(() => ({
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
    capture: false,
}));

const state = vi.hoisted(() => ({
    auth: { role: 'manager', branch: null } as {
        role: string;
        branch: { id: string; name: string } | null;
    },
    table: null as ResourceTableProps | null,
    branchesCalls: [] as boolean[],
    buttons: [] as CapturedButtonProps[],
    fields: [] as CapturedField[],
    queries: [] as QueryConfig[],
    mutations: [] as MutationConfig[],
    mutateCalls: [] as unknown[],
    invalidateQueries: vi.fn(),
    branches: [] as Branch[],
    branchOptions: [] as TransferBranchOption[],
    materials: [] as Material[],
    api: {
        stockTransfers: vi.fn(),
        stockTransferBranchOptions: vi.fn(),
        materials: vi.fn(),
        createStockTransfer: vi.fn(),
        receiveStockTransfer: vi.fn(),
        cancelStockTransfer: vi.fn(),
    },
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = hookState.call++;
            const resolved =
                typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in hookState.overrides ? hookState.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    if (hookState.capture) {
                        hookState.writes.push([index, updated]);
                    }
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.auth }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled = true) => {
        state.branchesCalls.push(enabled);

        return { data: { data: state.branches } };
    },
}));

vi.mock('../../api/queries', () => ({
    api: state.api,
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: state.invalidateQueries }),
        useQuery: (config: QueryConfig) => {
            state.queries.push(config);

            if (config.queryKey.includes('branch-options')) {
                return {
                    data: state.branchOptions,
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            if (config.queryKey.includes('materials')) {
                return {
                    data: {
                        data: state.materials,
                        links: { first: null, last: null, prev: null, next: null },
                        meta: {
                            current_page: 1,
                            last_page: 1,
                            per_page: 100,
                            total: state.materials.length,
                        },
                    },
                    isLoading: false,
                    isError: false,
                    refetch: vi.fn(),
                };
            }

            return { data: undefined, isLoading: false, isError: false, refetch: vi.fn() };
        },
        useMutation: (config: MutationConfig) => {
            state.mutations.push(config);

            return {
                mutate: (variables?: unknown) => {
                    state.mutateCalls.push(variables);
                    void Promise.resolve(config.mutationFn(variables)).catch(() => {});
                },
                isPending: false,
                isError: false,
                error: null,
                variables: undefined,
            };
        },
    };
});

vi.mock('../../components/ResourceTable', () => ({
    ResourceTable: (props: ResourceTableProps) => {
        state.table = props;

        return <div>{props.cardActions}</div>;
    },
}));

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: CapturedButtonProps) => {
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

vi.mock('../../components/ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Input')>();

    return {
        ...actual,
        Input: (props: CapturedField) => {
            state.fields.push({
                label: props.label,
                value: props.value,
                onChange: props.onChange,
                disabled: props.disabled,
                readOnly: props.readOnly,
                error: props.error,
            });

            return (actual.Input as unknown as (props: CapturedField) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: CapturedField) => {
            state.fields.push({
                label: props.label,
                value: props.value,
                onChange: props.onChange,
                children: props.children,
                disabled: props.disabled,
                error: props.error,
            });

            return (actual.Select as unknown as (props: CapturedField) => ReactNode)(props);
        },
    };
});

import { CancelStockTransferDialog, validateStockTransferCancelReason } from './CancelStockTransferDialog';
import { CreateStockTransferModal } from './CreateStockTransferModal';
import {
    StockTransfersPage,
    stockTransferFilterParams,
    type StockTransferFilterState,
} from './StockTransfersPage';

const branch = (overrides: Partial<Branch> = {}): Branch => ({
    id: 'b1',
    name: 'Cabang Satu',
    code: 'CBG-1',
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '0.00',
    min_dp_percent: '70.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    settings: null,
    ...overrides,
});

const material = (overrides: Partial<Material> = {}): Material => ({
    id: 'm1',
    name: 'Flexi',
    type: null,
    dimensions: null,
    unit: 'm2',
    cost: '1000',
    price: '2000',
    is_active: true,
    category: null,
    purchase_unit: null,
    conversion_factor: '1.0000',
    current_stock: '10.00',
    min_stock: '0.00',
    is_low_stock: false,
    stocks: [],
    ...overrides,
});

const transfer = (overrides: Partial<StockTransfer> = {}): StockTransfer => ({
    id: 't1',
    transfer_number: 'TRF-20261215-0001',
    source_branch: { id: 'b1', name: 'Cabang Satu' },
    destination_branch: { id: 'b2', name: 'Cabang Dua' },
    status: 'in_transit',
    created_by: { id: 'u1', name: 'Manajer Satu' },
    received_by: null,
    cancelled_by: null,
    sent_at: '2026-12-15T08:00:00+00:00',
    received_at: null,
    cancelled_at: null,
    notes: 'Mutasi rutin',
    cancel_reason: null,
    items: [
        {
            id: 'ti1',
            material: { id: 'm1', name: 'Flexi', unit: 'm2' },
            quantity: '10.00',
            unit_cost: '1000.00',
        },
    ],
    ...overrides,
});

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

function renderElement(
    element: ReactElement,
    overrides: Record<number, unknown> = {}
): string {
    hookState.call = 0;
    hookState.overrides = overrides;
    hookState.writes = [];
    hookState.capture = false;
    state.buttons = [];
    state.fields = [];
    state.queries = [];
    state.mutations = [];
    state.mutateCalls = [];
    state.branchesCalls = [];
    state.table = null;

    return renderToStaticMarkup(element);
}

function captureWrites(action: () => void): Array<[number, unknown]> {
    hookState.writes = [];
    hookState.capture = true;
    action();
    hookState.capture = false;

    return hookState.writes;
}

function nodeText(node: ReactNode): string {
    if (typeof node === 'string' || typeof node === 'number') {
        return String(node);
    }

    if (Array.isArray(node)) {
        return node.map(nodeText).join('');
    }

    if (node && typeof node === 'object' && 'props' in node) {
        return nodeText(
            (node as { props: { children?: ReactNode } }).props.children
        );
    }

    return '';
}

function findButton(label: string): CapturedButtonProps {
    const button = state.buttons.find((item) => nodeText(item.children) === label);

    expect(button).toBeDefined();

    return button!;
}

function clickButton(label: string): void {
    findButton(label).onClick?.();
}

function findField(label: string): CapturedField {
    const field = state.fields.find((item) => item.label === label);

    expect(field).toBeDefined();

    return field!;
}

function expectInvalidations(): void {
    for (const key of [
        ['stock-transfers'],
        ['materials'],
        ['owner', 'materials'],
        ['manager', 'materials'],
        ['owner', 'ledgers'],
        ['manager', 'ledgers'],
        ['dashboard'],
        ['inventory-valuation'],
    ]) {
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: key });
    }
}

const filterDefaults: StockTransferFilterState = { status: '', branch: 'all' };

function renderPage(
    role: 'owner' | 'manager',
    userBranch: { id: string; name: string } | null,
    filters: Partial<StockTransferFilterState> = {},
    overrides: Record<number, unknown> = {}
): string {
    state.auth = { role, branch: userBranch };

    return renderElement(<StockTransfersPage />, {
        0: { ...filterDefaults, ...filters },
        ...overrides,
    });
}

function renderActionsCell(row: StockTransfer): string {
    const actions = state.table!.actions!;
    state.buttons = [];

    return actions(row).map((action) => action.label).join(' ');
}

function renderColumnCell(header: string, row: StockTransfer): string {
    const column = state.table!.columns.find((item) => item.header === header);
    expect(column).toBeDefined();

    return renderToStaticMarkup(<>{column!.cell(row)}</>);
}

beforeEach(() => {
    state.auth = { role: 'manager', branch: null };
    state.branches = [
        branch(),
        branch({ id: 'b2', name: 'Cabang Dua', code: 'CBG-2' }),
        branch({ id: 'b3', name: 'Cabang Tiga', code: 'CBG-3', is_active: false }),
    ];
    state.branchOptions = [
        { id: 'b1', name: 'Cabang Satu', code: 'CBG-1' },
        { id: 'b2', name: 'Cabang Dua', code: 'CBG-2' },
    ];
    state.materials = [
        material(),
        material({ id: 'm2', name: 'Kertas', unit: 'lembar' }),
    ];
    state.invalidateQueries.mockClear();

    state.api.stockTransfers.mockReset();
    state.api.stockTransfers.mockResolvedValue({
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
    });
    state.api.stockTransferBranchOptions.mockReset();
    state.api.stockTransferBranchOptions.mockResolvedValue(state.branchOptions);
    state.api.materials.mockReset();
    state.api.materials.mockResolvedValue({
        data: state.materials,
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 100, total: state.materials.length },
    });
    state.api.createStockTransfer.mockReset();
    state.api.createStockTransfer.mockResolvedValue({ transfer: transfer() });
    state.api.receiveStockTransfer.mockReset();
    state.api.receiveStockTransfer.mockResolvedValue({ transfer: transfer({ status: 'received' }) });
    state.api.cancelStockTransfer.mockReset();
    state.api.cancelStockTransfer.mockResolvedValue({
        transfer: transfer({ status: 'cancelled' }),
    });
});

describe('StockTransfersPage', () => {
    it('renders status filter, manager view without branch filter, and Indonesian columns', () => {
        const html = renderPage('manager', { id: 'b2', name: 'Cabang Dua' });
        const table = state.table!;
        const headers = table.columns.map((column) => column.header);

        expect(table.title).toBe('Mutasi Stok');
        expect(table.queryKey[0]).toBe('stock-transfers');
        expect(headers).toEqual([
            'No. Transfer',
            'Tanggal Kirim',
            'Asal',
            'Tujuan',
            'Status',
            'Item',
        ]);
        expect(html).toContain('>Status</label>');
        expect(html).toContain('>Semua</option>');
        expect(html).toContain('>Dikirim</option>');
        expect(html).toContain('>Diterima</option>');
        expect(html).toContain('>Dibatalkan</option>');
        expect(html).not.toContain('>Cabang</label>');
        expect(html).not.toContain('Semua cabang');
        expect(state.branchesCalls).toEqual([false]);

        expect(renderColumnCell('Status', transfer({ status: 'in_transit' }))).toContain('Dikirim');
        expect(renderColumnCell('Status', transfer({ status: 'received' }))).toContain('Diterima');
        expect(renderColumnCell('Status', transfer({ status: 'cancelled' }))).toContain(
            'Dibatalkan'
        );
        expect(renderColumnCell('No. Transfer', transfer())).toContain('TRF-20261215-0001');
        expect(renderColumnCell('Item', transfer())).toContain('1');
    });

    it('renders owner branch filter and builds filter params per role', async () => {
        const html = renderPage('owner', null, { status: 'received', branch: 'b2' });

        expect(html).toContain('>Cabang</label>');
        expect(html).toContain('>Semua cabang</option>');
        expect(html).toContain('>Cabang Satu</option>');
        expect(html).toContain('>Cabang Dua</option>');
        expect(state.branchesCalls).toEqual([true]);

        const ownerParams = stockTransferFilterParams(
            { status: 'received', branch: 'b2' },
            true
        );
        const managerParams = stockTransferFilterParams(
            { status: 'received', branch: 'b2' },
            false
        );

        expect(ownerParams).toEqual({ status: 'received', branch_id: 'b2' });
        expect(managerParams).toEqual({ status: 'received' });
        expect(stockTransferFilterParams({ status: '', branch: 'all' }, true)).toEqual({
            branch_id: 'all',
        });
        expect(stockTransferFilterParams({ status: '', branch: 'all' }, false)).toEqual({});

        const table = state.table!;
        const signature = JSON.stringify(ownerParams);
        expect(table.queryKey).toContain(signature);

        await table.queryFn({ page: 2, sort: 'sent_at', direction: 'desc' });
        expect(state.api.stockTransfers).toHaveBeenCalledWith({
            ...ownerParams,
            page: 2,
            sort: 'sent_at',
            direction: 'desc',
        });
    });

    it('shows Terima and Batalkan only for the matching branch role', () => {
        const row = transfer();
        const sourceManager = { id: 'b1', name: 'Cabang Satu' };
        const destinationManager = { id: 'b2', name: 'Cabang Dua' };
        const unrelatedManager = { id: 'b3', name: 'Cabang Tiga' };

        renderPage('manager', destinationManager);
        let actionHtml = renderActionsCell(row);
        expect(actionHtml).toContain('Terima');
        expect(actionHtml).not.toContain('Batalkan');

        renderPage('manager', sourceManager);
        actionHtml = renderActionsCell(row);
        expect(actionHtml).not.toContain('Terima');
        expect(actionHtml).toContain('Batalkan');

        renderPage('manager', unrelatedManager);
        actionHtml = renderActionsCell(row);
        expect(actionHtml).not.toContain('Terima');
        expect(actionHtml).not.toContain('Batalkan');

        renderPage('owner', null);
        actionHtml = renderActionsCell(row);
        expect(actionHtml).toContain('Terima');
        expect(actionHtml).toContain('Batalkan');
        expect(state.table!.actions!(row).find((action) => action.label === 'Batalkan')?.destructive).toBe(true);

        renderPage('owner', null);
        expect(renderActionsCell(transfer({ status: 'received' }))).not.toContain('Terima');
        expect(renderActionsCell(transfer({ status: 'received' }))).not.toContain('Batalkan');
        expect(renderActionsCell(transfer({ status: 'cancelled' }))).not.toContain('Terima');
        expect(renderActionsCell(transfer({ status: 'cancelled' }))).not.toContain('Batalkan');
    });

    it('renders expanded row item cost and received/cancelled metadata', () => {
        renderPage('owner', null);
        const expandedRow = state.table!.expandedRow!;

        const receivedHtml = renderToStaticMarkup(
            <>
                {expandedRow(
                    transfer({
                        status: 'received',
                        received_at: '2026-12-16T09:00:00+00:00',
                        received_by: { id: 'u2', name: 'Manajer Dua' },
                    })
                )}
            </>
        );
        expect(receivedHtml).toContain('Flexi');
        expect(receivedHtml).toContain('10 m²');
        expect(receivedHtml).toContain('Rp 1.000');
        expect(receivedHtml).toContain('Mutasi rutin');
        expect(receivedHtml).toContain('Manajer Dua');

        const cancelledHtml = renderToStaticMarkup(
            <>
                {expandedRow(
                    transfer({
                        status: 'cancelled',
                        cancelled_at: '2026-12-16T10:00:00+00:00',
                        cancelled_by: { id: 'u1', name: 'Manajer Satu' },
                        cancel_reason: 'Salah kirim',
                    })
                )}
            </>
        );
        expect(cancelledHtml).toContain('Salah kirim');
        expect(cancelledHtml).toContain('Manajer Satu');
    });

    it('confirms receipt, calls receiveStockTransfer, and invalidates stock queries', async () => {
        const row = transfer();
        const onClose = vi.fn();
        const html = renderPage('owner', null, {}, { 2: row });

        expect(html).toContain('Terima Mutasi Stok');
        const confirm = findButton('Terima Stok');
        const writes = captureWrites(() => confirm.onClick?.());

        expect(state.api.receiveStockTransfer).toHaveBeenCalledWith('t1');

        const mutation = state.mutations[0];
        await mutation.mutationFn('t1');
        mutation.onSuccess();

        expectInvalidations();
        expect(onClose).not.toHaveBeenCalled();
        expect(writes).toEqual([]);
    });

    it('shows receive errors in the confirmation dialog', () => {
        renderPage('owner', null, {}, { 2: transfer() });
        const mutation = state.mutations[0];
        const writes = captureWrites(() =>
            mutation.onError?.(
                new ApiError(422, { message: 'Mutasi sudah diterima.' })
            )
        );
        const html = renderElement(<StockTransfersPage />, {
            0: filterDefaults,
            2: transfer(),
            ...overridesFromWrites({}, writes),
        });

        expect(html).toContain('Mutasi sudah diterima.');
    });
});

describe('CancelStockTransferDialog', () => {
    it('validates reason length and displays the stock reversal note', () => {
        expect(validateStockTransferCancelReason('ab')).toBe('Alasan wajib 3-255 karakter.');
        expect(validateStockTransferCancelReason('   ')).toBe('Alasan wajib 3-255 karakter.');
        expect(validateStockTransferCancelReason('  Salah kirim  ')).toBeNull();

        const html = renderElement(
            <CancelStockTransferDialog transfer={transfer()} onClose={() => {}} />
        );

        expect(html).toContain('Batalkan Mutasi Stok');
        expect(html).toContain('Stok sumber akan dikembalikan.');
        expect(findButton('Batalkan Mutasi').disabled).toBe(true);
    });

    it('blocks short reasons and submits the trimmed reason', async () => {
        const onClose = vi.fn();
        const element = <CancelStockTransferDialog transfer={transfer()} onClose={onClose} />;

        renderElement(element, { 0: 'ab' });
        expect(findButton('Batalkan Mutasi').disabled).toBe(true);
        let writes = captureWrites(() => clickButton('Batalkan Mutasi'));
        expect(state.api.cancelStockTransfer).not.toHaveBeenCalled();

        const invalidHtml = renderElement(
            element,
            overridesFromWrites({ 0: 'ab' }, writes)
        );
        expect(invalidHtml).toContain('Alasan wajib 3-255 karakter.');

        renderElement(element, { 0: '  Salah kirim  ' });
        expect(findButton('Batalkan Mutasi').disabled).toBe(false);
        writes = captureWrites(() => clickButton('Batalkan Mutasi'));
        expect(writes.every(([, value]) => value === null)).toBe(true);

        expect(state.api.cancelStockTransfer).toHaveBeenCalledWith('t1', {
            reason: 'Salah kirim',
        });

        const mutation = state.mutations[0];
        await mutation.mutationFn('Salah kirim');
        mutation.onSuccess();

        expectInvalidations();
        expect(onClose).toHaveBeenCalled();
    });

    it('maps and displays cancel 422 errors', () => {
        const element = <CancelStockTransferDialog transfer={transfer()} onClose={() => {}} />;
        renderElement(element);
        const mutation = state.mutations[0];
        const writes = captureWrites(() =>
            mutation.onError?.(
                new ApiError(422, {
                    message: 'Mutasi tidak dapat dibatalkan.',
                    errors: { reason: ['Alasan tidak valid.'] },
                })
            )
        );
        const html = renderElement(element, overridesFromWrites({}, writes));

        expect(html).toContain('Alasan tidak valid.');
    });
});

describe('CreateStockTransferModal', () => {
    it('lets the owner pick active source and destination branches excluding the source', async () => {
        state.auth = { role: 'owner', branch: null };
        renderElement(<CreateStockTransferModal onClose={() => {}} />, {
            0: { source_branch_id: 'b1', destination_branch_id: '', notes: '' },
        });

        const source = findField('Cabang Asal');
        const destination = findField('Cabang Tujuan');
        const sourceHtml = renderToStaticMarkup(<>{source.children}</>);
        const destinationHtml = renderToStaticMarkup(<>{destination.children}</>);
        const materialsQuery = state.queries.find((query) =>
            query.queryKey.includes('materials')
        );
        const optionsQuery = state.queries.find((query) =>
            query.queryKey.includes('branch-options')
        );

        expect(sourceHtml).toContain('Cabang Satu');
        expect(sourceHtml).toContain('Cabang Dua');
        expect(sourceHtml).not.toContain('Cabang Tiga');
        expect(destinationHtml).toContain('Cabang Dua');
        expect(destinationHtml).not.toContain('Cabang Satu');
        expect(materialsQuery?.queryKey).toContain('b1');

        expect(materialsQuery).toBeDefined();
        await materialsQuery!.queryFn!();
        expect(state.api.materials).toHaveBeenCalledWith({
            branch_id: 'b1',
            page: 1,
            per_page: 100,
        });

        expect(optionsQuery).toBeDefined();
        await expect(optionsQuery!.queryFn!()).resolves.toEqual(state.branchOptions);
        expect(state.api.stockTransferBranchOptions).toHaveBeenCalled();
    });

    it('renders the manager source branch fixed and read-only', () => {
        state.auth = { role: 'manager', branch: { id: 'b1', name: 'Cabang Satu' } };
        const html = renderElement(<CreateStockTransferModal onClose={() => {}} />);
        const source = findField('Cabang Asal');

        expect(source.disabled).toBe(true);
        expect(source.readOnly).toBe(true);
        expect(source.value).toBe('Cabang Satu');
        expect(html).toContain('Cabang Satu');
    });

    it('adds and removes item lines up to 50 lines', () => {
        state.auth = { role: 'owner', branch: null };
        const element = <CreateStockTransferModal onClose={() => {}} />;
        const base = {
            0: { source_branch_id: 'b1', destination_branch_id: 'b2', notes: '' },
        };

        renderElement(element, {
            ...base,
            1: [{ material_id: '', quantity: '1' }],
        });
        let writes = captureWrites(() => clickButton('Tambah baris'));
        expect(writes[0]![0]).toBe(1);
        expect((writes[0]![1] as unknown[]).length).toBe(2);

        const overrides = overridesFromWrites(
            { ...base, 1: [{ material_id: '', quantity: '1' }] },
            writes
        );
        renderElement(element, overrides);
        const removeSecond = state.buttons.find(
            (button) => button['aria-label'] === 'Hapus baris 2'
        );
        expect(removeSecond).toBeDefined();

        writes = captureWrites(() => removeSecond!.onClick?.());
        expect((writes[0]![1] as unknown[]).length).toBe(1);

        const fiftyLines = Array.from({ length: 50 }, () => ({
            material_id: '',
            quantity: '1',
        }));
        renderElement(element, { ...base, 1: fiftyLines });
        expect(findButton('Tambah baris').disabled).toBe(true);
    });

    it('submits the transfer payload and invalidates stock queries', async () => {
        state.auth = { role: 'owner', branch: null };
        const onClose = vi.fn();
        renderElement(<CreateStockTransferModal onClose={onClose} />, {
            0: {
                source_branch_id: 'b1',
                destination_branch_id: 'b2',
                notes: ' Pindah stok ',
            },
            1: [
                { material_id: 'm1', quantity: '2' },
                { material_id: 'm2', quantity: '1.5' },
            ],
        });

        clickButton('Buat Mutasi');

        expect(state.api.createStockTransfer).toHaveBeenCalledWith({
            source_branch_id: 'b1',
            destination_branch_id: 'b2',
            notes: 'Pindah stok',
            items: [
                { material_id: 'm1', quantity: '2' },
                { material_id: 'm2', quantity: '1.5' },
            ],
        });

        const mutation = state.mutations[0];
        await mutation.mutationFn();
        mutation.onSuccess();

        expectInvalidations();
        expect(onClose).toHaveBeenCalled();
    });

    it('sends the manager own branch as source', () => {
        state.auth = { role: 'manager', branch: { id: 'b1', name: 'Cabang Satu' } };
        renderElement(<CreateStockTransferModal onClose={() => {}} />, {
            0: { source_branch_id: '', destination_branch_id: 'b2', notes: '' },
            1: [{ material_id: 'm1', quantity: '3' }],
        });

        clickButton('Buat Mutasi');

        expect(state.api.createStockTransfer).toHaveBeenCalledWith({
            source_branch_id: 'b1',
            destination_branch_id: 'b2',
            notes: null,
            items: [{ material_id: 'm1', quantity: '3' }],
        });
    });

    it('validates required fields before calling the API', () => {
        state.auth = { role: 'owner', branch: null };
        const element = <CreateStockTransferModal onClose={() => {}} />;
        const base = {
            0: { source_branch_id: 'b1', destination_branch_id: '', notes: '' },
            1: [{ material_id: '', quantity: '0' }],
        };
        renderElement(element, base);
        const writes = captureWrites(() => clickButton('Buat Mutasi'));

        expect(state.api.createStockTransfer).not.toHaveBeenCalled();

        const html = renderElement(element, overridesFromWrites(base, writes));
        expect(html).toContain('Cabang tujuan wajib dipilih.');
        expect(html).toContain('Bahan wajib dipilih.');
        expect(html).toContain('Jumlah wajib lebih dari 0.');
    });

    it('maps and displays 422 create errors', () => {
        state.auth = { role: 'owner', branch: null };
        const element = <CreateStockTransferModal onClose={() => {}} />;
        const base = {
            0: { source_branch_id: 'b1', destination_branch_id: 'b2', notes: '' },
            1: [{ material_id: 'm1', quantity: '2' }],
        };
        renderElement(element, base);
        const mutation = state.mutations[0];
        const writes = captureWrites(() =>
            mutation.onError?.(
                new ApiError(422, {
                    message: 'Data transfer tidak valid.',
                    errors: {
                        'items.0.quantity': ['Jumlah maksimal 2 angka desimal.'],
                        destination_branch_id: ['Cabang tujuan tidak aktif.'],
                        source_branch_id: ['Cabang asal tidak aktif.'],
                    },
                })
            )
        );
        const html = renderElement(
            element,
            overridesFromWrites({ ...base, 2: {} }, writes)
        );

        expect(html).toContain('Jumlah maksimal 2 angka desimal.');
        expect(html).toContain('Cabang tujuan tidak aktif.');
        expect(html).toContain('Cabang asal tidak aktif.');
    });
});
