import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Backup, BackupSettings } from '../../api/types';
import type { RowAction } from '../../components/ui/RowActions';
import { POLL_INTERVAL_MS } from '../../lib/backups';

type FieldProps = {
    label?: string;
    type?: string;
    value?: string | number | boolean;
    checked?: boolean;
    disabled?: boolean;
    onChange?: (event: { target: { value: string; checked: boolean } }) => void;
};

type ButtonProps = {
    children?: ReactNode;
    onClick?: () => void | Promise<void>;
    loading?: boolean;
    disabled?: boolean;
    variant?: string;
    size?: string;
    'aria-label'?: string;
    'aria-pressed'?: boolean;
    title?: string;
};

type SelectProps = {
    label?: string;
    value?: string;
    onChange?: (event: { target: { value: string } }) => void;
    children?: ReactNode;
};

type ConfirmProps = {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: string;
    confirmLabel: string;
    confirmVariant?: string;
    loading?: boolean;
    children?: ReactNode;
};

type ModalProps = {
    open: boolean;
    onClose: () => void;
    title: string;
    description?: string;
    children?: ReactNode;
    footer?: ReactNode;
};

type ResourceColumn = {
    header: string;
    sortKey?: string;
    cell: (row: Backup) => ReactNode;
    className?: string;
};

type TableQueryParams = { page: number; sort?: string; direction?: 'asc' | 'desc' };

type ResourceTableProps = {
    eyebrow?: string;
    title?: string;
    description?: string;
    hideBanner?: boolean;
    queryKey: readonly unknown[];
    queryFn: (params: TableQueryParams) => Promise<unknown>;
    columns: ResourceColumn[];
    actions?: (row: Backup) => RowAction[];
    cardActions?: ReactNode;
};

type QueryConfig = {
    queryKey: readonly unknown[];
    queryFn?: () => unknown;
    refetchInterval?: unknown;
};

type MutationConfig = {
    mutationFn: (variables?: unknown) => Promise<unknown>;
    onSuccess?: (data: unknown, variables?: unknown) => void;
    onError?: (error: unknown, variables?: unknown) => void;
};

const state = vi.hoisted(() => ({
    react: {
        call: 0,
        values: [] as unknown[],
        refCall: 0,
        refs: [] as Array<{ current: unknown }>,
        effects: [] as Array<() => void | (() => void)>,
    },
    buttons: [] as ButtonProps[],
    fields: [] as FieldProps[],
    checkboxes: [] as FieldProps[],
    selects: [] as SelectProps[],
    confirmDialogs: [] as ConfirmProps[],
    modals: [] as ModalProps[],
    resourceTable: null as ResourceTableProps | null,
    queryCalls: [] as QueryConfig[],
    currentSettings: null as BackupSettings | null,
    backups: [] as Backup[],
    monitorBackups: null as Backup[] | null,
    invalidateQueries: vi.fn(),
    queryClient: null as unknown,
    pending: [] as Promise<unknown>[],
    mutations: [] as Array<{ config: MutationConfig; mutate: ReturnType<typeof vi.fn> }>,
    mutationCalls: [] as Array<{ config: MutationConfig; variables?: unknown }>,
}));

const retentionKeys = [
    'local_daily_days',
    'local_weekly_weeks',
    'local_monthly_months',
    'local_yearly_years',
    'remote_daily_days',
    'remote_weekly_weeks',
    'remote_monthly_months',
    'remote_yearly_years',
] as const;
type RetentionKey = (typeof retentionKeys)[number];

const description = 'Arsip backup lama akan dihapus permanen dan tidak dapat dikembalikan.';
const destructiveLabel = 'Hapus arsip lama';

const settings: BackupSettings = {
    local_enabled: true,
    local_time: '02:00',
    remote_enabled: true,
    remote_time: '03:00',
    local_daily_days: 30,
    local_weekly_weeks: 20,
    local_monthly_months: 12,
    local_yearly_years: 5,
    remote_daily_days: 31,
    remote_weekly_weeks: 21,
    remote_monthly_months: 13,
    remote_yearly_years: 6,
    local_usage_bytes: 0,
    remote_usage_bytes: 1024,
    remote_quota_bytes: 100000,
    remote_usage_percent: 1,
    remote_configured: true,
    pinned_count: 0,
};

const basePayload = {
    local_enabled: true,
    local_time: '02:00',
    remote_enabled: true,
    remote_time: '03:00',
    local_daily_days: 30,
    local_weekly_weeks: 20,
    local_monthly_months: 12,
    local_yearly_years: 5,
    remote_daily_days: 31,
    remote_weekly_weeks: 21,
    remote_monthly_months: 13,
    remote_yearly_years: 6,
};

const emptyPage = {
    data: [],
    links: { first: null, last: null, prev: null, next: null },
    meta: { current_page: 1, last_page: 1, total: 0, per_page: 15 },
};

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.react.call++;
            if (!(index in state.react.values)) {
                state.react.values[index] =
                    typeof initial === 'function' ? (initial as () => unknown)() : initial;
            }

            const value = state.react.values[index];

            return [
                value,
                (next: unknown) => {
                    state.react.values[index] =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;
                },
            ];
        },
        useRef: (initial: unknown) => {
            const index = state.react.refCall++;
            if (!(index in state.react.refs)) {
                state.react.refs[index] = { current: initial };
            }

            return state.react.refs[index];
        },
        useEffect: (effect: () => void | (() => void)) => {
            state.react.effects.push(effect);
        },
    };
});

vi.mock('@tanstack/react-query', () => ({
    useQueryClient: () => state.queryClient,
    useQuery: (config: QueryConfig) => {
        state.queryCalls.push(config);

        if (config.queryKey[0] === 'backup-settings') {
            return state.currentSettings === null
                ? { data: undefined, isLoading: true, isError: false, refetch: vi.fn() }
                : {
                      data: { settings: state.currentSettings },
                      isLoading: false,
                      isError: false,
                      refetch: vi.fn(),
                  };
        }

        const rows =
            config.queryKey[1] === 'monitor'
                ? (state.monitorBackups ?? state.backups)
                : state.backups;

        return {
            data: {
                data: rows,
                meta: {
                    current_page: 1,
                    last_page: 1,
                    total: rows.length,
                    per_page: 15,
                },
            },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };
    },
    useMutation: (config: MutationConfig) => {
        const mutate = vi.fn((variables?: unknown) => {
            state.mutationCalls.push({ config, variables });

            let result: Promise<unknown>;

            try {
                result = Promise.resolve(config.mutationFn(variables));
            } catch (error) {
                result = Promise.reject(error);
            }

            const promise = result.then(
                (data) => {
                    config.onSuccess?.(data, variables);

                    return data;
                },
                (error) => {
                    config.onError?.(error, variables);

                    return undefined;
                }
            );

            state.pending.push(promise);

            return promise;
        });

        state.mutations.push({ config, mutate });

        return { mutate, isPending: false, variables: undefined };
    },
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        backups: vi.fn(),
        backupSettings: vi.fn(),
        updateBackupSettings: vi.fn().mockResolvedValue({}),
        createBackup: vi.fn(),
        pinBackup: vi.fn(),
        pruneBackups: vi.fn(),
        testR2: vi.fn(),
        deleteBackup: vi.fn().mockResolvedValue(undefined),
    },
}));

vi.mock('../../lib/api', () => ({
    apiDownload: vi.fn(),
}));

vi.mock('../../components/ResourceTable', () => ({
    ResourceTable: (props: ResourceTableProps) => {
        state.resourceTable = props;

        return (
            <div>
                <div>{props.cardActions}</div>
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
    Button: (props: ButtonProps) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                disabled={Boolean(props.disabled || props.loading)}
                aria-label={props['aria-label']}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

vi.mock('../../components/ui/Input', () => ({
    Input: (props: FieldProps) => {
        state.fields.push(props);

        return <input value={String(props.value ?? '')} readOnly />;
    },
}));

vi.mock('../../components/ui/Checkbox', () => ({
    Checkbox: (props: FieldProps) => {
        state.checkboxes.push(props);

        return <input type="checkbox" checked={Boolean(props.checked)} readOnly />;
    },
}));

vi.mock('../../components/ui/Select', () => ({
    Select: (props: SelectProps) => {
        state.selects.push(props);

        return <select value={String(props.value ?? '')}>{props.children}</select>;
    },
}));

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: ConfirmProps) => {
        state.confirmDialogs.push(props);

        return (
            <div>
                {props.title}
                {props.description}
            </div>
        );
    },
}));

vi.mock('../../components/ui/Modal', () => ({
    Modal: (props: ModalProps) => {
        state.modals.push(props);

        return props.open ? <div>{props.title}</div> : null;
    },
}));

import { api } from '../../api/queries';
import { apiDownload } from '../../lib/api';
import { BackupPage } from './BackupPage';

const mockedBackups = vi.mocked(api.backups);
const mockedUpdate = vi.mocked(api.updateBackupSettings);
const mockedPrune = vi.mocked(api.pruneBackups);
const mockedTestR2 = vi.mocked(api.testR2);
const mockedDelete = vi.mocked(api.deleteBackup);
const mockedDownload = vi.mocked(apiDownload);

function resetCapture(): void {
    state.buttons.length = 0;
    state.fields.length = 0;
    state.checkboxes.length = 0;
    state.selects.length = 0;
    state.confirmDialogs.length = 0;
    state.modals.length = 0;
    state.resourceTable = null;
    state.queryCalls.length = 0;
    state.mutations.length = 0;
    state.react.call = 0;
    state.react.refCall = 0;
    state.react.effects = [];
}

function renderPage(): string {
    resetCapture();

    const html = renderToStaticMarkup(<BackupPage />);

    for (const effect of state.react.effects) {
        effect();
    }

    return html;
}

function renderNode(node: ReactNode): string {
    return renderToStaticMarkup(<>{node}</>);
}

function findButton(label: string): ButtonProps | undefined {
    return state.buttons.find((props) => props.children === label);
}

function findField(label: string): FieldProps | undefined {
    return state.fields.find((props) => props.label === label);
}

function findSelect(label: string): SelectProps | undefined {
    return state.selects.find((props) => props.label === label);
}

function findDialog(title: string): ConfirmProps | undefined {
    return state.confirmDialogs.find((props) => props.title === title);
}

function column(header: string): ResourceColumn | undefined {
    return state.resourceTable?.columns.find((item) => item.header === header);
}

function refetchIntervalOf(config: QueryConfig | undefined, rows: Backup[]): unknown {
    if (typeof config?.refetchInterval === 'function') {
        return (
            config.refetchInterval as (query: {
                state: { data: { data: Backup[] } };
            }) => unknown
        )({ state: { data: { data: rows } } });
    }

    return config?.refetchInterval;
}

async function settle(): Promise<void> {
    for (let index = 0; index < 5; index += 1) {
        await Promise.resolve();
    }

    await Promise.all(state.pending.splice(0));
}

function changeRetention(key: RetentionKey, value: number): void {
    const input = state.fields.filter((props) => props.type === 'number')[
        retentionKeys.indexOf(key)
    ];
    expect(input).toBeDefined();
    input?.onChange?.({ target: { value: String(value), checked: false } });
}

function backupRow(overrides: Partial<Backup> = {}): Backup {
    return {
        id: 'backup-1',
        trigger: 'manual',
        destination: 'local',
        status: 'success',
        filename: 'pos_alja.dump',
        size_bytes: 2048,
        sha256: null,
        verified_at: null,
        local_available: true,
        remote_available: false,
        is_pinned: false,
        error: null,
        user: null,
        started_at: null,
        finished_at: null,
        created_at: '2026-12-15T01:00:00Z',
        meta: null,
        ...overrides,
    };
}

beforeEach(() => {
    state.react.values = [];
    state.react.refs = [];
    state.currentSettings = { ...settings };
    state.backups = [];
    state.monitorBackups = null;
    state.invalidateQueries.mockReset();
    state.queryClient = { invalidateQueries: state.invalidateQueries };
    state.pending = [];
    state.mutationCalls = [];

    mockedBackups.mockReset();
    mockedBackups.mockResolvedValue(emptyPage);
    mockedUpdate.mockReset();
    mockedUpdate.mockResolvedValue({ settings });
    mockedPrune.mockReset();
    mockedTestR2.mockReset();
    mockedDelete.mockReset();
    mockedDelete.mockResolvedValue(undefined);
    mockedDownload.mockReset();
});

describe('BackupPage retention confirmation', () => {
    it('test_lowering_retention_waits_for_confirmation_and_keeps_payload', async () => {
        renderPage();
        changeRetention('local_daily_days', 29);
        renderPage();
        const save = findButton('Simpan Pengaturan');

        expect(save).toBeDefined();
        save?.onClick?.();

        expect(state.mutationCalls).toHaveLength(0);
        expect(api.updateBackupSettings).not.toHaveBeenCalled();
        const confirm = findDialog('Turunkan retensi backup?');
        expect(confirm?.description).toContain('Lokal harian (hari): 30 → 29');
        expect(confirm?.description).toContain(description);
        expect(confirm?.confirmLabel).toBe(destructiveLabel);

        renderPage();
        findDialog('Turunkan retensi backup?')?.onConfirm();
        await settle();

        expect(state.mutationCalls).toHaveLength(1);
        expect(api.updateBackupSettings).toHaveBeenCalledWith({
            ...basePayload,
            local_daily_days: 29,
        });
    });

    it('test_cancel_does_not_save_lowered_retention', () => {
        renderPage();
        changeRetention('local_daily_days', 29);
        renderPage();
        findButton('Simpan Pengaturan')?.onClick?.();
        renderPage();
        findDialog('Turunkan retensi backup?')?.onClose();

        expect(state.mutationCalls).toHaveLength(0);
        expect(api.updateBackupSettings).not.toHaveBeenCalled();
    });

    it.each(retentionKeys)('test_lowering_%s_is_gated', (key) => {
        renderPage();
        changeRetention(key, settings[key] - 1);
        renderPage();
        findButton('Simpan Pengaturan')?.onClick?.();

        expect(state.mutationCalls).toHaveLength(0);
        const confirm = findDialog('Turunkan retensi backup?');
        expect(confirm?.description).toContain(description);
        expect(confirm?.description).toMatch(/\d+ → \d+/);
        expect(confirm?.confirmLabel).toBe(destructiveLabel);
    });

    it('test_increased_retention_saves_immediately', async () => {
        renderPage();
        changeRetention('local_daily_days', 31);
        renderPage();
        findButton('Simpan Pengaturan')?.onClick?.();
        await settle();

        expect(state.mutationCalls).toHaveLength(1);
        expect(findDialog('Turunkan retensi backup?')?.open).toBe(false);
        expect(api.updateBackupSettings).toHaveBeenCalledWith({
            ...basePayload,
            local_daily_days: 31,
        });
    });

    it('test_non_retention_change_saves_immediately', async () => {
        renderPage();
        state.fields[0]?.onChange?.({ target: { value: '04:00', checked: false } });
        renderPage();
        findButton('Simpan Pengaturan')?.onClick?.();
        await settle();

        expect(state.mutationCalls).toHaveLength(1);
        expect(findDialog('Turunkan retensi backup?')?.open).toBe(false);
        expect(api.updateBackupSettings).toHaveBeenCalledWith({
            ...basePayload,
            local_time: '04:00',
        });
    });

    it('syncs pristine fields from new settings props and preserves dirty edits', () => {
        renderPage();
        expect(findField('Waktu lokal')?.value).toBe('02:00');

        state.currentSettings = { ...settings, local_time: '05:00', local_daily_days: 45 };
        renderPage();
        expect(findField('Waktu lokal')?.value).toBe('05:00');
        expect(state.fields.filter((props) => props.type === 'number')[0]?.value).toBe('45');

        findField('Waktu lokal')?.onChange?.({ target: { value: '04:00', checked: false } });
        renderPage();
        state.currentSettings = { ...settings, local_time: '06:00', local_daily_days: 60 };
        renderPage();

        expect(findField('Waktu lokal')?.value).toBe('04:00');
        expect(state.fields.filter((props) => props.type === 'number')[0]?.value).toBe('45');
    });
});

describe('BackupPage operations', () => {
    it('renders a single Backup Data banner before SettingsCard and hides the history table banner', () => {
        const html = renderPage();

        expect(html.split('Backup Data')).toHaveLength(2);
        expect(html).toContain('Administrasi');
        expect(html).toContain(
            'Jalankan backup manual, atur jadwal dan retensi, unduh arsip database.'
        );
        expect(html.indexOf('Backup Data')).toBeLessThan(html.indexOf('Pengaturan Backup'));
        expect(html.indexOf('Backup Data')).toBeLessThan(html.indexOf('Riwayat Backup'));
        // History table still renders below the banner/settings.
        expect(html).toContain('Riwayat Backup');
        expect(html).toContain('Waktu');
        expect(state.resourceTable?.title).toBe('Backup Data');
        expect(state.resourceTable?.hideBanner).toBe(true);
        expect(state.resourceTable?.eyebrow).toBeUndefined();
        expect(state.resourceTable?.description).toBeUndefined();
    });

    it('downloads through a button with apiDownload and shows an error toast on failure', async () => {
        const backup = backupRow({ id: 'b-1', filename: 'pos.dump' });
        state.backups = [backup];
        renderPage();
        expect(column('Aksi')).toBeUndefined();
        const rowActions = state.resourceTable!.actions!;
        expect(rowActions).toBeTypeOf('function');

        const download = rowActions(backup).find((action) => action.label === 'Unduh');
        expect(download).toBeDefined();
        expect(download!.href).toBeUndefined();
        expect(download!.ariaLabel).toContain('Unduh backup');

        mockedDownload.mockResolvedValueOnce('pos.dump');
        await download!.onSelect?.();
        await settle();
        expect(mockedDownload).toHaveBeenCalledWith('/backups/b-1/download', 'pos.dump');

        mockedDownload.mockRejectedValueOnce(new Error('Berkas tidak tersedia.'));
        await rowActions(backup).find((action) => action.label === 'Unduh')!.onSelect?.();
        await settle();

        const html = renderPage();
        expect(html).toContain('role="alert"');
        expect(html).toContain('Berkas tidak tersedia.');
    });

    it('shows local disk usage with formatted bytes', () => {
        state.currentSettings = { ...settings, local_usage_bytes: 1536 };

        const html = renderPage();

        expect(html).toContain('Penggunaan Lokal: 1,5 KB');
    });

    it('disables Uji Koneksi R2 when unconfigured and shows success and error toasts', async () => {
        state.currentSettings = { ...settings, remote_configured: false };
        renderPage();
        expect(findButton('Uji Koneksi R2')?.disabled).toBe(true);

        state.currentSettings = { ...settings, remote_configured: true };
        renderPage();
        const configured = findButton('Uji Koneksi R2');
        expect(configured?.disabled).toBe(false);

        mockedTestR2.mockResolvedValueOnce({ ok: true, message: 'Koneksi R2 berhasil.' });
        await configured?.onClick?.();
        await settle();
        expect(mockedTestR2).toHaveBeenCalledTimes(1);
        let html = renderPage();
        expect(html).toContain('Koneksi R2 berhasil.');
        expect(html).toContain('role="status"');

        mockedTestR2.mockRejectedValueOnce(new Error('Koneksi R2 gagal.'));
        await findButton('Uji Koneksi R2')?.onClick?.();
        await settle();
        html = renderPage();
        expect(html).toContain('Koneksi R2 gagal.');
        expect(html).toContain('role="alert"');
    });

    it('confirms prune, surfaces destination errors, and still invalidates settings and backups', async () => {
        mockedPrune.mockResolvedValueOnce({
            message: 'Retensi selesai sebagian. Periksa pesan kesalahan.',
            pruned: { local: 2, remote: 0 },
            errors: { remote: 'Bucket tidak dapat diakses.' },
            settings,
        });
        renderPage();
        const pruneButton = findButton('Terapkan Retensi Sekarang');
        expect(pruneButton).toBeDefined();
        pruneButton?.onClick?.();

        renderPage();
        const dialog = findDialog('Terapkan retensi sekarang?');
        expect(dialog?.open).toBe(true);
        expect(mockedPrune).not.toHaveBeenCalled();

        state.invalidateQueries.mockClear();
        dialog?.onConfirm();
        await settle();

        expect(mockedPrune).toHaveBeenCalledTimes(1);
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['backups'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['backup-settings'] });

        const html = renderPage();
        expect(html).toContain('Retensi selesai sebagian. Periksa pesan kesalahan.');
        expect(html).toContain('R2: Bucket tidak dapat diakses.');
        expect(html).toContain('role="alert"');
    });

    it('disables Jalankan Backup when blocked or R2 is enabled but unconfigured with a hint', () => {
        state.currentSettings = { ...settings, remote_enabled: true, remote_configured: false };
        let html = renderPage();
        expect(findButton('Jalankan Backup')?.disabled).toBe(true);
        expect(html).toContain(
            'Nonaktifkan backup R2 atau atur kredensial operator untuk menjalankan backup manual.'
        );

        state.currentSettings = { ...settings, remote_enabled: false, remote_configured: true };
        state.backups = [
            backupRow({
                status: 'queued',
                created_at: new Date().toISOString(),
                local_available: false,
            }),
        ];
        renderPage();
        expect(findButton('Jalankan Backup')?.disabled).toBe(true);

        state.backups = [];
        renderPage();
        expect(findButton('Jalankan Backup')?.disabled).toBe(false);
    });

    it('sends status, trigger, and pinned filters in list and polling queries', async () => {
        renderPage();
        expect(findSelect('Status')).toBeDefined();
        expect(findSelect('Jenis')).toBeDefined();
        expect(findSelect('Disematkan')).toBeDefined();

        findSelect('Status')?.onChange?.({ target: { value: 'success' } });
        findSelect('Jenis')?.onChange?.({ target: { value: 'manual' } });
        findSelect('Disematkan')?.onChange?.({ target: { value: 'true' } });
        renderPage();

        const table = state.resourceTable;
        expect(table?.queryKey).toEqual(['backups', 'success', 'manual', 'true']);

        mockedBackups.mockClear();
        await table?.queryFn({ page: 2, sort: 'size_bytes', direction: 'desc' });
        expect(mockedBackups).toHaveBeenCalledWith({
            page: 2,
            sort: 'size_bytes',
            direction: 'desc',
            status: 'success',
            trigger: 'manual',
            is_pinned: true,
        });

        const monitorQuery = state.queryCalls.find(
            (call) => call.queryKey[0] === 'backups' && call.queryKey[1] === 'monitor'
        );
        expect(monitorQuery?.queryKey).toEqual(['backups', 'monitor']);
        mockedBackups.mockClear();
        await monitorQuery?.queryFn?.();
        expect(mockedBackups).toHaveBeenCalledWith({ page: 1 });

        const polling = state.queryCalls.find(
            (call) => call.queryKey[0] === 'backups' && call.queryKey[1] !== 'monitor'
        );
        expect(polling?.queryKey).toEqual([
            'backups',
            'success',
            'manual',
            'true',
            '',
            '',
            1,
        ]);

        mockedBackups.mockClear();
        await polling?.queryFn?.();
        expect(mockedBackups).toHaveBeenCalledWith({
            page: 1,
            status: 'success',
            trigger: 'manual',
            is_pinned: true,
        });
    });

    it('keeps guard, monitoring, overdue, polling, and idle invalidation on the unfiltered snapshot under an active filter', () => {
        const successRow = backupRow({ id: 'success-1', status: 'success' });
        state.monitorBackups = [
            backupRow({
                id: 'active-fresh',
                status: 'running',
                created_at: new Date().toISOString(),
                local_available: false,
                remote_available: false,
            }),
        ];
        state.backups = [successRow];
        renderPage();
        findSelect('Status')?.onChange?.({ target: { value: 'success' } });
        let html = renderPage();

        expect(findButton('Jalankan Backup')?.disabled).toBe(true);
        expect(html).toContain('Memantau 1 backup aktif.');

        const monitorQuery = state.queryCalls.find(
            (call) => call.queryKey[0] === 'backups' && call.queryKey[1] === 'monitor'
        );
        const filteredQuery = state.queryCalls.find(
            (call) => call.queryKey[0] === 'backups' && call.queryKey[1] !== 'monitor'
        );
        expect(monitorQuery?.queryKey).toEqual(['backups', 'monitor']);
        expect(filteredQuery?.queryKey).toEqual(['backups', 'success', '', '', '', '', 1]);
        expect(refetchIntervalOf(monitorQuery, state.monitorBackups ?? [])).toBe(
            POLL_INTERVAL_MS
        );
        expect(filteredQuery?.refetchInterval).toBe(POLL_INTERVAL_MS);

        state.monitorBackups = [
            backupRow({
                id: 'active-old',
                status: 'running',
                created_at: new Date(Date.now() - 5 * 60_000).toISOString(),
                local_available: false,
                remote_available: false,
            }),
        ];
        html = renderPage();
        expect(html).toContain('Belum ada hasil. Periksa worker.');
        expect(findButton('Jalankan Backup')?.disabled).toBe(true);

        state.invalidateQueries.mockClear();
        state.monitorBackups = [successRow];
        renderPage();

        expect(findButton('Jalankan Backup')?.disabled).toBe(false);
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['backups'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['backup-settings'] });
    });

    it('makes Ukuran sortable by size_bytes', () => {
        renderPage();
        const ukuran = column('Ukuran');

        expect(ukuran?.sortKey).toBe('size_bytes');
        expect(ukuran?.cell(backupRow({ size_bytes: 1536 }))).toBe('1,5 KB');
    });

    it('disables pin for failed unavailable backups and keeps pinned rows unpinnable', () => {
        const failed = backupRow({
            status: 'failed',
            local_available: false,
            remote_available: false,
        });
        const pinnedFailed = backupRow({
            id: 'backup-2',
            status: 'failed',
            local_available: false,
            remote_available: false,
            is_pinned: true,
        });
        const success = backupRow({ id: 'backup-3', local_available: true });
        renderPage();
        const rowActions = state.resourceTable!.actions!;

        const failedPin = rowActions(failed).find((action) =>
            action.ariaLabel?.startsWith('Sematkan backup')
        );
        expect(failedPin?.disabled).toBe(true);
        expect(failedPin?.pressed).toBe(false);
        expect(failedPin?.tooltip).toBe(
            'Hanya backup berhasil dan tersedia yang dapat disematkan.'
        );

        const successPin = rowActions(success).find((action) =>
            action.ariaLabel?.startsWith('Sematkan backup')
        );
        expect(successPin?.disabled).toBeFalsy();
        expect(successPin?.pressed).toBe(false);

        const unpin = rowActions(pinnedFailed).find((action) =>
            action.ariaLabel?.startsWith('Lepas sematan backup')
        );
        expect(unpin?.label).toBe('Lepas sematan');
        expect(unpin?.destructive).toBe(true);
        expect(unpin?.pressed).toBe(true);
        expect(unpin?.disabled).toBeFalsy();
    });

    it('shows Hapus only for deletable rows and deletes after confirmation', async () => {
        const deletable = backupRow({
            id: 'b-del',
            status: 'failed',
            local_available: false,
            remote_available: false,
        });
        const kept = backupRow({
            id: 'b-keep',
            status: 'failed',
            local_available: true,
            remote_available: false,
        });
        renderPage();
        const rowActions = state.resourceTable!.actions!;

        expect(rowActions(kept).find((action) => action.label === 'Hapus')).toBeUndefined();

        const hapus = rowActions(deletable).find((action) => action.label === 'Hapus');
        expect(hapus).toBeDefined();
        expect(hapus!.destructive).toBe(true);
        expect(hapus!.ariaLabel).toContain('Hapus backup');
        hapus!.onSelect?.();

        renderPage();
        const dialog = findDialog('Hapus data backup?');
        expect(dialog?.open).toBe(true);
        state.invalidateQueries.mockClear();
        dialog?.onConfirm();
        await settle();

        expect(mockedDelete).toHaveBeenCalledWith('b-del');
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['backups'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['backup-settings'] });
        const html = renderPage();
        expect(html).toContain('Backup dihapus.');
    });

    it('renders sha256 prefix with full title, Terverifikasi badge, and stale queued marker', () => {
        const hash = 'abcdef1234567890abcdef1234567890abcdef1234567890abcdef1234567890';
        const verified = backupRow({
            status: 'success',
            sha256: hash,
            verified_at: '2026-12-15T02:00:00Z',
        });
        const staleQueued = backupRow({
            status: 'queued',
            created_at: '2020-01-01T00:00:00Z',
            local_available: false,
            remote_available: false,
        });
        renderPage();
        const status = column('Status');
        expect(status).toBeDefined();

        const html = renderNode(status?.cell(verified));
        expect(html).toContain('abcdef123456…');
        expect(html).toContain(`title="${hash}"`);
        expect(html).toContain('Terverifikasi');

        const staleHtml = renderNode(status?.cell(staleQueued));
        expect(staleHtml).toContain('Mungkin macet');
    });

    it('invalidates backups and backup settings when active rows finish', () => {
        state.backups = [
            backupRow({ status: 'running', created_at: new Date().toISOString() }),
        ];
        renderPage();
        state.invalidateQueries.mockClear();

        state.backups = [
            backupRow({ status: 'success', created_at: new Date().toISOString() }),
        ];
        renderPage();

        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['backups'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['backup-settings'] });
    });
});
