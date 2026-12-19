import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { ActivityLog, Branch } from '../../api/types';
import { formatLocalDateTime } from '../../lib/dates';

type CapturedButton = {
    children?: ReactNode;
    onClick?: () => void | Promise<void>;
    'aria-label'?: string;
};

type ResourceColumn = {
    header: string;
    sortKey?: string;
    className?: string;
    cell: (row: ActivityLog) => ReactNode;
};

type ResourceTableProps = {
    queryKey: readonly unknown[];
    queryFn: (params: { page: number; sort?: string; direction?: string }) => Promise<unknown>;
    columns: ResourceColumn[];
    cardActions?: ReactNode;
};

type DetailModalProps = {
    logId: string | null;
    open: boolean;
    onClose: () => void;
};

const state = vi.hoisted(() => ({
    authUser: { id: 'u1', role: 'owner' } as { id: string; role: string },
    branches: [] as Branch[],
    branchesEnabled: null as boolean | null,
    resourceTable: null as ResourceTableProps | null,
    detailModal: null as DetailModalProps | null,
    buttons: [] as CapturedButton[],
    react: {
        call: 0,
        overrides: {} as Record<number, unknown>,
        writes: new Map<number, unknown>(),
    },
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.react.call++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.react.overrides ? state.react.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    state.react.writes.set(index, updated);
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: state.authUser }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled = true) => {
        state.branchesEnabled = enabled;

        return { data: { data: state.branches } };
    },
}));

vi.mock('../../api/queries', () => ({
    api: {
        auditLogs: vi.fn(),
        exportAuditLogs: vi.fn(),
    },
}));

vi.mock('../../components/ResourceTable', () => ({
    ResourceTable: (props: ResourceTableProps) => {
        state.resourceTable = props;

        return (
            <div>
                <div data-filter-bar="true">{props.cardActions}</div>
                <ul>
                    {props.columns.map((column) => (
                        <li key={column.header}>{column.header}</li>
                    ))}
                </ul>
            </div>
        );
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: CapturedButton) => {
        state.buttons.push(props);

        return (
            <button type="button" onClick={props.onClick}>
                {props.children}
            </button>
        );
    },
}));

vi.mock('./AuditDetailModal', () => ({
    AuditDetailModal: (props: DetailModalProps) => {
        state.detailModal = props;

        return (
            <div
                data-detail-modal={props.logId ?? ''}
                data-detail-open={String(props.open)}
            />
        );
    },
}));

import { api } from '../../api/queries';
import { AuditPage } from './AuditPage';

const mockedAuditLogs = vi.mocked(api.auditLogs);
const mockedExportAuditLogs = vi.mocked(api.exportAuditLogs);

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
    ...overrides,
});

const log = (overrides: Partial<ActivityLog> = {}): ActivityLog => ({
    id: 'log-1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    user: { id: 'u2', name: 'Staf' },
    username: 'staf',
    role: 'cashier',
    action: 'CREATE',
    description: 'Membuat pesanan',
    model_type: 'App\\Models\\Order',
    model_id: 'o1',
    ip_address: '127.0.0.1',
    has_payload: true,
    created_at: '2026-12-14T10:00:00Z',
    ...overrides,
});

function renderPage(overrides: Record<number, unknown> = {}): string {
    state.react.call = 0;
    state.react.overrides = overrides;
    state.react.writes.clear();
    state.buttons.length = 0;
    state.resourceTable = null;
    state.detailModal = null;

    return renderToStaticMarkup(<AuditPage />);
}

beforeEach(() => {
    state.authUser = { id: 'u1', role: 'owner' };
    state.branches = [branch()];
    state.branchesEnabled = null;
    mockedAuditLogs.mockReset();
    mockedAuditLogs.mockResolvedValue({
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
    });
    mockedExportAuditLogs.mockReset();
    mockedExportAuditLogs.mockResolvedValue('jejak-audit-cabang.xlsx');
});

describe('AuditPage role awareness', () => {
    it('shows the Cabang filter and column for owners and renders Global when branch is null', () => {
        const html = renderPage();
        const columns = state.resourceTable?.columns ?? [];
        const branchColumn = columns.find((column) => column.header === 'Cabang');

        expect(branchColumn).toBeDefined();
        expect(branchColumn?.cell(log({ branch: null }))).toBe('Global');
        expect(branchColumn?.cell(log({ branch: { id: 'b1', name: 'Cabang Satu' } }))).toBe(
            'Cabang Satu'
        );
        expect(state.branchesEnabled).toBe(true);
        expect(html).toContain('>Cabang</label>');
        expect(html).toContain('>Semua cabang</option>');
        expect(html).toContain('>Cabang Satu</option>');
    });

    it('hides the Cabang filter and column for managers', () => {
        state.authUser = { id: 'u2', role: 'manager' };

        const html = renderPage();
        const columns = state.resourceTable?.columns ?? [];

        expect(columns.some((column) => column.header === 'Cabang')).toBe(false);
        expect(html).not.toContain('>Cabang</label>');
        expect(html).not.toContain('Semua cabang');
        expect(state.branchesEnabled).toBe(false);
    });
});

describe('AuditPage filters and formatting', () => {
    it('uses Indonesian action labels, role/user labels, and local timestamps in columns', () => {
        renderPage();
        const columns = state.resourceTable?.columns ?? [];
        const row = log({
            username: 'system',
            role: 'cashier',
            action: 'PASSWORD_RESET',
            description: 'Mereset kata sandi',
        });

        expect(columns.find((column) => column.header === 'Waktu')?.cell(row)).toBe(
            formatLocalDateTime(row.created_at)
        );
        expect(columns.find((column) => column.header === 'Pengguna')?.cell(row)).toBe('Sistem');
        expect(columns.find((column) => column.header === 'Peran')?.cell(row)).toBe('Kasir');
        expect(columns.find((column) => column.header === 'Aksi')?.cell(row)).toBe('Reset Sandi');
        expect(columns.find((column) => column.header === 'Deskripsi')?.cell(row)).toBe(
            'Mereset kata sandi'
        );
    });

    it('keeps compact columns nowrap and gives Deskripsi room before horizontal scrolling', () => {
        renderPage();
        const columns = state.resourceTable?.columns ?? [];

        for (const header of ['Waktu', 'Cabang', 'Pengguna', 'Peran', 'Aksi']) {
            expect(columns.find((column) => column.header === header)?.className).toContain(
                'whitespace-nowrap'
            );
        }

        expect(columns.find((column) => column.header === 'Deskripsi')?.className).toContain(
            'min-w-[16rem]'
        );
    });

    it('renders all filter controls with Indonesian labels and options', () => {
        const html = renderPage();

        for (const label of ['Dari', 'Sampai', 'Aksi', 'Peran', 'Cabang']) {
            expect(html).toContain(`>${label}</label>`);
        }

        expect(html).toContain('>Cari<kbd');
        expect(html).toContain('data-shortcut-search="true"');

        expect(html).toContain('placeholder="Cari pengguna, aksi, deskripsi"');
        expect(html).toContain('>Semua aksi</option>');
        expect(html).toContain('>Semua peran</option>');
        expect(html).toContain('>Semua cabang</option>');

        for (const label of [
            'Buat',
            'Ubah',
            'Hapus',
            'Pembayaran',
            'Pemakaian Stok',
            'Masuk',
            'Gagal Masuk',
            'Keluar',
            'Ubah Sandi',
            'Reset Sandi',
            'Keluar Paksa',
            'Ekspor',
            'Retensi',
            'Backup',
            'Unduh',
            'Sematkan',
            'Lepas Sematan',
            'Pulihkan',
        ]) {
            expect(html).toContain(`>${label}</option>`);
        }

        for (const label of ['Pemilik', 'Manajer', 'Kasir', 'Desainer', 'Produksi', 'Sistem']) {
            expect(html).toContain(`>${label}</option>`);
        }
    });

    it('scopes the owner query key and queryFn with all active filters and pagination', async () => {
        renderPage({
            1: 'kertas',
            2: '2026-12-01',
            3: '2026-12-15',
            4: 'UPDATE',
            5: 'cashier',
            6: 'b2',
        });

        const props = state.resourceTable;
        expect(props?.queryKey).toEqual([
            'audit-logs',
            'owner',
            'kertas',
            '2026-12-01',
            '2026-12-15',
            'UPDATE',
            'cashier',
            'b2',
        ]);

        await props?.queryFn({ page: 2, sort: 'created_at', direction: 'desc' });

        expect(mockedAuditLogs).toHaveBeenCalledWith({
            search: 'kertas',
            from: '2026-12-01',
            to: '2026-12-15',
            action: 'UPDATE',
            role: 'cashier',
            branch_id: 'b2',
            sort: 'created_at',
            direction: 'desc',
            page: 2,
        });
    });

    it('scopes the manager query without a branch filter', async () => {
        state.authUser = { id: 'u2', role: 'manager' };

        renderPage({
            1: 'kertas',
            2: '2026-12-01',
            3: '2026-12-15',
            4: 'UPDATE',
            5: 'cashier',
            6: 'b2',
        });

        const props = state.resourceTable;
        expect(props?.queryKey).toEqual([
            'audit-logs',
            'manager',
            'kertas',
            '2026-12-01',
            '2026-12-15',
            'UPDATE',
            'cashier',
            'own-branch',
        ]);

        await props?.queryFn({ page: 1, sort: 'action', direction: 'asc' });

        const call = mockedAuditLogs.mock.calls[0]?.[0] as Record<string, unknown>;
        expect(call).toEqual({
            search: 'kertas',
            from: '2026-12-01',
            to: '2026-12-15',
            action: 'UPDATE',
            role: 'cashier',
            sort: 'action',
            direction: 'asc',
            page: 1,
        });
        expect(call).not.toHaveProperty('branch_id');
    });
});

describe('AuditPage export and detail', () => {
    it('exports active filters as xlsx and csv and shows a success toast', async () => {
        renderPage({
            1: 'kertas',
            2: '2026-12-01',
            3: '2026-12-15',
            4: 'UPDATE',
            5: 'cashier',
            6: 'b2',
        });

        const excel = state.buttons.find((button) => button.children === 'Ekspor Excel');
        const csv = state.buttons.find((button) => button.children === 'Ekspor CSV');
        expect(excel).toBeDefined();
        expect(csv).toBeDefined();

        await excel?.onClick?.();
        expect(mockedExportAuditLogs).toHaveBeenCalledWith({
            search: 'kertas',
            from: '2026-12-01',
            to: '2026-12-15',
            action: 'UPDATE',
            role: 'cashier',
            branch_id: 'b2',
            format: 'xlsx',
        });

        await csv?.onClick?.();
        expect(mockedExportAuditLogs).toHaveBeenCalledWith({
            search: 'kertas',
            from: '2026-12-01',
            to: '2026-12-15',
            action: 'UPDATE',
            role: 'cashier',
            branch_id: 'b2',
            format: 'csv',
        });

        const writes = Object.fromEntries(state.react.writes.entries());
        const html = renderPage(writes);
        expect(html).toContain('Jejak audit berhasil diekspor: jejak-audit-cabang.xlsx');
        expect(html).toContain('role="status"');
    });

    it('shows an error toast when export fails', async () => {
        mockedExportAuditLogs.mockRejectedValueOnce(new Error('Ekspor gagal'));
        renderPage();

        const excel = state.buttons.find((button) => button.children === 'Ekspor Excel');
        await excel?.onClick?.();

        const writes = Object.fromEntries(state.react.writes.entries());
        const html = renderPage(writes);
        expect(html).toContain('role="alert"');
        expect(html).toContain('Ekspor gagal');
    });

    it('opens the detail modal with the selected log id', () => {
        renderPage();
        const detailColumn = state.resourceTable?.columns.find(
            (column) => column.header === 'Detail'
        );
        expect(detailColumn).toBeDefined();

        renderToStaticMarkup(<>{detailColumn?.cell(log({ id: 'log-42' }))}</>);
        const detailButton = state.buttons.at(-1);
        expect(detailButton?.['aria-label']).toBe('Lihat detail Buat oleh staf');
        expect(detailButton?.children).not.toBe('Lihat');

        detailButton?.onClick?.();

        const writes = Object.fromEntries(state.react.writes.entries());
        renderPage(writes);
        expect(state.detailModal).toMatchObject({ logId: 'log-42', open: true });
    });
});
