import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { BackupSettings } from '../../api/types';

type FormState = Record<string, string | boolean>;

type FieldProps = {
    label?: string;
    type?: string;
    value?: string | number | boolean;
    checked?: boolean;
    onChange?: (event: { target: { value: string; checked: boolean } }) => void;
};

type ButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    loading?: boolean;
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

type MutationConfig = {
    mutationFn: () => Promise<unknown>;
    onSuccess: () => void;
    onError: (error: unknown) => void;
};

const description = 'Arsip backup lama akan dihapus permanen dan tidak dapat dikembalikan.';
const destructiveLabel = 'Hapus arsip lama';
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

let currentSettings: BackupSettings;
let formState: FormState;
let mutationConfig: MutationConfig;
let mutate: ReturnType<typeof vi.fn>;
let confirmProps: ConfirmProps;
let stateIndex = 0;
let stateValues: unknown[] = [];
const buttonProps: ButtonProps[] = [];
const fieldProps: FieldProps[] = [];
const checkboxProps: FieldProps[] = [];

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateIndex++;
            const resolved = typeof initial === 'function' ? initial() : initial;

            if (typeof resolved === 'object' && resolved !== null && 'local_daily_days' in resolved) {
                return [
                    formState,
                    (next: unknown) => {
                        formState =
                            typeof next === 'function'
                                ? (next as (current: FormState) => FormState)(formState)
                                : (next as FormState);
                    },
                ];
            }

            if (!(index in stateValues)) {
                stateValues[index] = initial;
            }

            return [
                stateValues[index],
                (next: unknown) => {
                    stateValues[index] =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(stateValues[index])
                            : next;
                },
            ];
        },
    };
});

vi.mock('@tanstack/react-query', () => ({
    useQueryClient: () => ({ invalidateQueries: vi.fn() }),
    useQuery: ({ queryKey }: { queryKey: readonly unknown[] }) =>
        queryKey[0] === 'backup-settings'
            ? {
                  data: { settings: currentSettings },
                  isLoading: false,
                  isError: false,
                  refetch: vi.fn(),
              }
            : {
                  data: {
                      data: [],
                      meta: { current_page: 1, last_page: 1, total: 0, per_page: 15 },
                  },
                  isLoading: false,
                  isError: false,
                  refetch: vi.fn(),
              },
    useMutation: (config: MutationConfig) => {
        mutationConfig = config;

        return { mutate, isPending: false };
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
        backupDownloadUrl: vi.fn(() => ''),
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: ButtonProps) => {
        buttonProps.push(props);

        return (
            <button type="button" onClick={props.onClick}>
                {props.children}
            </button>
        );
    },
}));

vi.mock('../../components/ui/Input', () => ({
    Input: (props: FieldProps) => {
        fieldProps.push(props);

        return <input value={String(props.value ?? '')} readOnly />;
    },
}));

vi.mock('../../components/ui/Checkbox', () => ({
    Checkbox: (props: FieldProps) => {
        checkboxProps.push(props);

        return <input type="checkbox" checked={Boolean(props.checked)} readOnly />;
    },
}));

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: ConfirmProps) => {
        confirmProps = props;

        return (
            <div>
                {props.title}
                {props.description}
            </div>
        );
    },
}));

import { api } from '../../api/queries';
import { BackupPage } from './BackupPage';

function formFromSettings(value: BackupSettings): FormState {
    return {
        local_enabled: value.local_enabled,
        local_time: value.local_time,
        remote_enabled: value.remote_enabled,
        remote_time: value.remote_time,
        ...Object.fromEntries(retentionKeys.map((key) => [key, String(value[key])])),
    };
}

function renderPage(): ButtonProps {
    buttonProps.length = 0;
    fieldProps.length = 0;
    checkboxProps.length = 0;
    confirmProps = undefined as unknown as ConfirmProps;
    stateIndex = 0;

    renderToStaticMarkup(<BackupPage />);

    const save = buttonProps.find((props) => props.children === 'Simpan Pengaturan');
    expect(save).toBeDefined();

    return save as ButtonProps;
}

function changeRetention(key: RetentionKey, value: number): void {
    const input = fieldProps.filter((props) => props.type === 'number')[retentionKeys.indexOf(key)];
    expect(input).toBeDefined();
    input?.onChange?.({ target: { value: String(value), checked: false } });
}

describe('BackupPage retention confirmation', () => {
    beforeEach(() => {
        currentSettings = { ...settings };
        formState = formFromSettings(settings);
        mutationConfig = undefined as unknown as MutationConfig;
        mutate = vi.fn(() => mutationConfig.mutationFn());
        confirmProps = undefined as unknown as ConfirmProps;
        stateIndex = 0;
        stateValues = [];
        vi.mocked(api.updateBackupSettings).mockClear();
    });

    it('test_lowering_retention_waits_for_confirmation_and_keeps_payload', () => {
        renderPage();
        changeRetention('local_daily_days', 29);
        const save = renderPage();

        save.onClick?.();

        expect(mutate).not.toHaveBeenCalled();
        expect(api.updateBackupSettings).not.toHaveBeenCalled();
        expect(confirmProps.title).toBe('Turunkan retensi backup?');
        expect(confirmProps.description).toContain('Lokal harian (hari): 30 → 29');
        expect(confirmProps.description).toContain(description);
        expect(confirmProps.confirmLabel).toBe(destructiveLabel);

        renderPage();
        confirmProps.onConfirm();

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(api.updateBackupSettings).toHaveBeenCalledWith({
            ...basePayload,
            local_daily_days: 29,
        });
    });

    it('test_cancel_does_not_save_lowered_retention', () => {
        renderPage();
        changeRetention('local_daily_days', 29);
        const save = renderPage();

        save.onClick?.();
        renderPage();
        confirmProps.onClose();

        expect(mutate).not.toHaveBeenCalled();
        expect(api.updateBackupSettings).not.toHaveBeenCalled();
    });

    it.each(retentionKeys)('test_lowering_%s_is_gated', (key) => {
        renderPage();
        changeRetention(key, settings[key] - 1);
        const save = renderPage();

        save.onClick?.();

        expect(mutate).not.toHaveBeenCalled();
        expect(confirmProps.description).toContain(description);
        expect(confirmProps.description).toMatch(/\d+ → \d+/);
        expect(confirmProps.confirmLabel).toBe(destructiveLabel);
    });

    it('test_increased_retention_saves_immediately', () => {
        renderPage();
        changeRetention('local_daily_days', 31);
        const save = renderPage();

        save.onClick?.();

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(confirmProps.open).toBe(false);
        expect(api.updateBackupSettings).toHaveBeenCalledWith({
            ...basePayload,
            local_daily_days: 31,
        });
    });

    it('test_non_retention_change_saves_immediately', () => {
        renderPage();
        fieldProps[0]?.onChange?.({ target: { value: '04:00', checked: false } });
        const save = renderPage();

        save.onClick?.();

        expect(mutate).toHaveBeenCalledTimes(1);
        expect(confirmProps.open).toBe(false);
        expect(api.updateBackupSettings).toHaveBeenCalledWith({
            ...basePayload,
            local_time: '04:00',
        });
    });
});
