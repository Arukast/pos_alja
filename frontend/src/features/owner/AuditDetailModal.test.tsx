import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { ActivityLog } from '../../api/types';
import { formatLocalDateTime } from '../../lib/dates';

type CapturedButton = {
    children?: ReactNode;
    onClick?: () => void;
};

type CapturedCheckbox = {
    label: string;
    checked?: boolean;
    onChange?: (event: { target: { checked: boolean } }) => void;
};

type QueryConfig = {
    queryKey: readonly unknown[];
    queryFn: () => Promise<unknown>;
    enabled?: boolean;
};

type QueryResult = {
    data?: { activity_log: ActivityLog };
    isLoading: boolean;
    isError: boolean;
    refetch: ReturnType<typeof vi.fn>;
};

const state = vi.hoisted(() => ({
    queryConfig: null as QueryConfig | null,
    queryResult: {
        data: undefined,
        isLoading: false,
        isError: false,
        refetch: () => undefined,
    } as QueryResult,
    buttons: [] as CapturedButton[],
    checkboxes: [] as CapturedCheckbox[],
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

vi.mock('@tanstack/react-query', () => ({
    useQuery: (config: QueryConfig) => {
        state.queryConfig = config;

        return state.queryResult;
    },
}));

vi.mock('../../api/queries', () => ({
    api: {
        auditLog: vi.fn(),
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

vi.mock('../../components/ui/Checkbox', () => ({
    Checkbox: (props: CapturedCheckbox) => {
        state.checkboxes.push(props);

        return (
            <input
                type="checkbox"
                aria-label={props.label}
                checked={Boolean(props.checked)}
                readOnly
            />
        );
    },
}));

import { api } from '../../api/queries';
import { AuditDetailModal } from './AuditDetailModal';

const mockedAuditLog = vi.mocked(api.auditLog);

const detailLog = (overrides: Partial<ActivityLog> = {}): ActivityLog => ({
    id: 'log-1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    user: { id: 'u2', name: 'Staf' },
    username: 'staf',
    role: 'cashier',
    action: 'UPDATE',
    description: 'Memperbarui data',
    model_type: 'App\\Models\\User',
    model_id: 'u2',
    payload: { before: { name: 'Lama', quantity: 2 }, after: { name: 'Baru', quantity: 2 } },
    ip_address: '203.0.113.7',
    user_agent: 'Mozilla/5.0 Test Agent',
    has_payload: true,
    created_at: '2026-12-14T10:00:00Z',
    ...overrides,
});

function renderModal(
    props: { logId: string | null; open: boolean },
    overrides: Record<number, unknown> = {}
): string {
    state.react.call = 0;
    state.react.overrides = overrides;
    state.react.writes.clear();
    state.buttons.length = 0;
    state.checkboxes.length = 0;
    state.queryConfig = null;

    return renderToStaticMarkup(
        <AuditDetailModal
            logId={props.logId}
            open={props.open}
            onClose={() => undefined}
        />
    );
}

beforeEach(() => {
    state.queryResult = {
        data: undefined,
        isLoading: false,
        isError: false,
        refetch: vi.fn(),
    };
    mockedAuditLog.mockReset();
    mockedAuditLog.mockResolvedValue({ activity_log: detailLog() });
});

describe('AuditDetailModal lazy detail query', () => {
    it('disables the query when closed and enables it keyed by logId when open', async () => {
        renderModal({ logId: 'log-1', open: false });

        expect(state.queryConfig).toMatchObject({
            queryKey: ['audit-log', 'log-1'],
            enabled: false,
        });

        renderModal({ logId: 'log-2', open: true });
        expect(state.queryConfig).toMatchObject({
            queryKey: ['audit-log', 'log-2'],
            enabled: true,
        });
        await state.queryConfig?.queryFn();
        expect(mockedAuditLog).toHaveBeenCalledWith('log-2');

        renderModal({ logId: null, open: true });
        expect(state.queryConfig?.enabled).toBe(false);
    });

    it('shows a loading spinner while detail loads', () => {
        state.queryResult = {
            data: undefined,
            isLoading: true,
            isError: false,
            refetch: vi.fn(),
        };

        const html = renderModal({ logId: 'log-1', open: true });

        expect(html).toContain('role="status"');
        expect(html).toContain('aria-label="Memuat"');
    });

    it('renders an error state with a retry button', () => {
        const refetch = vi.fn();
        state.queryResult = {
            data: undefined,
            isLoading: false,
            isError: true,
            refetch,
        };

        const html = renderModal({ logId: 'log-1', open: true });
        expect(html).toContain('Coba lagi');

        const retry = state.buttons.find((button) => button.children === 'Coba lagi');
        expect(retry).toBeDefined();
        retry?.onClick?.();
        expect(refetch).toHaveBeenCalledTimes(1);
    });
});

describe('AuditDetailModal metadata and payload', () => {
    it('renders metadata including IP and user agent with local timestamp and labels', () => {
        const log = detailLog({
            branch: null,
            username: 'system',
            role: 'owner',
            action: 'PASSWORD_RESET',
            model_type: 'App\\Models\\User',
            model_id: 'u9',
            ip_address: '203.0.113.7',
            user_agent: 'Mozilla/5.0 Test Agent',
        });
        state.queryResult = {
            data: { activity_log: log },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };

        const html = renderModal({ logId: log.id, open: true });

        expect(html).toContain(formatLocalDateTime(log.created_at));
        expect(html).toContain('Global');
        expect(html).toContain('Sistem');
        expect(html).toContain('Pemilik');
        expect(html).toContain('Reset Sandi');
        expect(html).toContain('Pengguna (u9)');
        expect(html).toContain('203.0.113.7');
        expect(html).toContain('User Agent');
        expect(html).toContain('Mozilla/5.0 Test Agent');
    });

    it('omits the user agent when empty and shows a dash for missing IP', () => {
        const log = detailLog({ ip_address: null, user_agent: null, payload: null });
        state.queryResult = {
            data: { activity_log: log },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };

        const html = renderModal({ logId: log.id, open: true });

        expect(html).not.toContain('User Agent');
        expect(html).toContain('Tidak ada payload.');
        expect(html).toMatch(/<dt[^>]*>IP<\/dt><dd[^>]*>-<\/dd>/);
    });

    it('defaults Hanya yang berubah to checked, filters to changed rows, and highlights them', () => {
        const log = detailLog({
            id: 'log-1',
            payload: {
                before: { name: 'Lama', quantity: 2, same: 'Sama' },
                after: { name: 'Baru', quantity: 2, same: 'Sama' },
            },
        });
        state.queryResult = {
            data: { activity_log: log },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };

        const html = renderModal({ logId: log.id, open: true });
        const checkbox = state.checkboxes.find(
            (candidate) => candidate.label === 'Hanya yang berubah'
        );

        expect(checkbox?.checked).toBe(true);
        expect(html).toContain('name');
        expect(html).toContain('Lama');
        expect(html).toContain('Baru');
        expect(html).not.toContain('quantity');
        expect(html).not.toContain('same');
        expect(html).toContain('bg-warning-container');

        checkbox?.onChange?.({ target: { checked: false } });

        const writes = Object.fromEntries(state.react.writes.entries());
        const htmlAll = renderModal({ logId: log.id, open: true }, writes);
        const unchecked = state.checkboxes.find(
            (candidate) => candidate.label === 'Hanya yang berubah'
        );

        expect(unchecked?.checked).toBe(false);
        expect(htmlAll).toContain('quantity');
        expect(htmlAll).toContain('same');
        expect(htmlAll).toContain('bg-warning-container');
    });

    it('shows all rows when before/after are identical', () => {
        const log = detailLog({
            id: 'log-1',
            payload: {
                before: { name: 'Sama' },
                after: { name: 'Sama' },
            },
        });
        state.queryResult = {
            data: { activity_log: log },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };

        const html = renderModal({ logId: log.id, open: true });
        const checkbox = state.checkboxes.find(
            (candidate) => candidate.label === 'Hanya yang berubah'
        );

        expect(checkbox?.checked).toBe(false);
        expect(html).toContain('name');
        expect(html.match(/Sama/g)?.length).toBeGreaterThanOrEqual(2);
        expect(html).not.toContain('bg-warning-container');

        checkbox?.onChange?.({ target: { checked: true } });
        const writes = Object.fromEntries(state.react.writes.entries());
        const htmlChecked = renderModal({ logId: log.id, open: true }, writes);

        expect(htmlChecked).toContain('name');
        expect(htmlChecked.match(/Sama/g)?.length).toBeGreaterThanOrEqual(2);
    });

    it('resets the changed-only checkbox when the selected log changes', () => {
        const first = detailLog({
            id: 'log-1',
            payload: { before: { name: 'Lama' }, after: { name: 'Baru' } },
        });
        state.queryResult = {
            data: { activity_log: first },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };
        renderModal({ logId: first.id, open: true });
        state.checkboxes[0]?.onChange?.({ target: { checked: false } });

        const second = detailLog({
            id: 'log-2',
            payload: { before: { name: 'Lama' }, after: { name: 'Baru' } },
        });
        state.queryResult = {
            data: { activity_log: second },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };
        renderModal({ logId: second.id, open: true });

        expect(state.checkboxes[0]?.checked).toBe(true);
    });
});
