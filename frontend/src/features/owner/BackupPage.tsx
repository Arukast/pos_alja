import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Pin, PinOff } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';

import { api } from '../../api/queries';
import type { Backup, BackupSettings } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { apiDownload } from '../../lib/api';
import {
    backupDestinationLabel,
    backupDisplayName,
    backupStatusLabel,
    backupStatusTone,
    backupTriggerLabel,
    canDeleteBackup,
    canPinBackup,
    formatBackupTime,
    formatBytes,
    isBackupActive,
    isBackupStale,
    manualBlocked,
    POLL_INTERVAL_MS,
    retentionBounds,
    shouldPoll,
    validateRetention,
    workerOverdue,
    type RetentionKey,
} from '../../lib/backups';
import { cn } from '../../lib/cn';
import { errorMessage, mapApiErrors } from '../../lib/errors';

function percentLabel(value: number): string {
    return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 1 }).format(value)}%`;
}

function pinActionLabel(backup: Backup): string {
    return `${backup.is_pinned ? 'Lepas sematan' : 'Sematkan'} backup ${backupDisplayName(backup.filename, backup.created_at)}`;
}

function shortSha256(value: string): string {
    return `${value.slice(0, 12)}…`;
}

function pruneErrorDetails(errors: Record<string, string>): string {
    return Object.entries(errors)
        .filter(([, message]) => message.trim() !== '')
        .map(([destination, message]) => {
            const label =
                destination === 'local'
                    ? 'Lokal'
                    : destination === 'remote'
                      ? 'R2'
                      : destination;

            return `${label}: ${message}`;
        })
        .join(' ');
}

interface SettingsForm {
    local_enabled: boolean;
    local_time: string;
    remote_enabled: boolean;
    remote_time: string;
    local_daily_days: string;
    local_weekly_weeks: string;
    local_monthly_months: string;
    local_yearly_years: string;
    remote_daily_days: string;
    remote_weekly_weeks: string;
    remote_monthly_months: string;
    remote_yearly_years: string;
}

const retentionKeys = Object.keys(retentionBounds) as RetentionKey[];

function lowersRetention(form: SettingsForm, settings: BackupSettings): boolean {
    return retentionKeys.some((key) => Number(form[key]) < settings[key]);
}

const retentionLabels: Record<RetentionKey, string> = {
    local_daily_days: 'Lokal harian (hari)',
    local_weekly_weeks: 'Lokal mingguan (minggu)',
    local_monthly_months: 'Lokal bulanan (bulan)',
    local_yearly_years: 'Lokal tahunan (tahun)',
    remote_daily_days: 'R2 harian (hari)',
    remote_weekly_weeks: 'R2 mingguan (minggu)',
    remote_monthly_months: 'R2 bulanan (bulan)',
    remote_yearly_years: 'R2 tahunan (tahun)',
};

function retentionChanges(form: SettingsForm, settings: BackupSettings): string {
    return retentionKeys
        .filter((key) => Number(form[key]) < settings[key])
        .map((key) => `${retentionLabels[key]}: ${settings[key]} → ${form[key]}`)
        .join('; ');
}

function formFromSettings(settings: BackupSettings): SettingsForm {
    return {
        local_enabled: settings.local_enabled,
        local_time: settings.local_time,
        remote_enabled: settings.remote_enabled,
        remote_time: settings.remote_time,
        local_daily_days: String(settings.local_daily_days),
        local_weekly_weeks: String(settings.local_weekly_weeks),
        local_monthly_months: String(settings.local_monthly_months),
        local_yearly_years: String(settings.local_yearly_years),
        remote_daily_days: String(settings.remote_daily_days),
        remote_weekly_weeks: String(settings.remote_weekly_weeks),
        remote_monthly_months: String(settings.remote_monthly_months),
        remote_yearly_years: String(settings.remote_yearly_years),
    };
}

function SettingsCard({
    settings,
    onNotice,
    action,
}: {
    settings: BackupSettings;
    onNotice: (message: string, tone: ToastTone) => void;
    action?: ReactNode;
}) {
    const queryClient = useQueryClient();
    const [form, setForm] = useState<SettingsForm>(() => formFromSettings(settings));
    const [dirty, setDirty] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [pendingSave, setPendingSave] = useState<(() => void) | null>(null);
    const [pruneOpen, setPruneOpen] = useState(false);
    const activeForm = dirty ? form : formFromSettings(settings);

    const update = <K extends keyof SettingsForm>(key: K, value: SettingsForm[K]): void => {
        setForm((current) => ({
            ...(dirty ? current : formFromSettings(settings)),
            [key]: value,
        }));
        setDirty(true);
        setErrors((current) => {
            if (!(key in current)) {
                return current;
            }

            const next = { ...current };
            delete next[key];

            return next;
        });
    };

    const save = useMutation({
        mutationFn: () =>
            api.updateBackupSettings({
                local_enabled: activeForm.local_enabled,
                local_time: activeForm.local_time,
                remote_enabled: activeForm.remote_enabled,
                remote_time: activeForm.remote_time,
                local_daily_days: Number(activeForm.local_daily_days),
                local_weekly_weeks: Number(activeForm.local_weekly_weeks),
                local_monthly_months: Number(activeForm.local_monthly_months),
                local_yearly_years: Number(activeForm.local_yearly_years),
                remote_daily_days: Number(activeForm.remote_daily_days),
                remote_weekly_weeks: Number(activeForm.remote_weekly_weeks),
                remote_monthly_months: Number(activeForm.remote_monthly_months),
                remote_yearly_years: Number(activeForm.remote_yearly_years),
            }),
        onSuccess: () => {
            setDirty(false);
            void queryClient.invalidateQueries({ queryKey: ['backups'] });
            void queryClient.invalidateQueries({ queryKey: ['backup-settings'] });
            setErrors({});
            onNotice('Pengaturan backup disimpan.', 'success');
        },
        onError: (error) => {
            const fieldErrors = mapApiErrors(error);
            setErrors(fieldErrors);

            if (Object.keys(fieldErrors).length === 0) {
                onNotice(errorMessage(error), 'error');
            }
        },
    });

    const testR2 = useMutation({
        mutationFn: () => api.testR2(),
        onSuccess: (data) => onNotice(data.message, data.ok ? 'success' : 'error'),
        onError: (error) => onNotice(errorMessage(error), 'error'),
    });

    const prune = useMutation({
        mutationFn: () => api.pruneBackups(),
        onSuccess: (data) => {
            void queryClient.invalidateQueries({ queryKey: ['backups'] });
            void queryClient.invalidateQueries({ queryKey: ['backup-settings'] });
            const details = pruneErrorDetails(data.errors);

            if (details !== '') {
                onNotice(`${data.message} ${details}`, 'error');
            } else {
                onNotice(data.message, 'success');
            }
        },
        onError: (error) => onNotice(errorMessage(error), 'error'),
    });

    const submit = (): void => {
        const fieldErrors = validateRetention(activeForm);
        setErrors(fieldErrors);

        if (Object.keys(fieldErrors).length > 0) {
            return;
        }

        if (lowersRetention(activeForm, settings)) {
            setPendingSave(() => () => save.mutate());

            return;
        }

        save.mutate();
    };

    const usageTone =
        settings.remote_usage_percent >= 100
            ? 'text-red-700 dark:text-red-300'
            : settings.remote_usage_percent >= 80
              ? 'text-amber-700 dark:text-amber-300'
              : 'text-light-text dark:text-gray-100';

    return (
        <Card>
            <CardHeader className="flex-col gap-3 sm:flex-row">
                <div className="min-w-0">
                    <h2 className="text-light-text text-sm font-semibold dark:text-gray-100">
                        Pengaturan Backup
                    </h2>
                    <p className="text-light-muted mt-0.5 text-xs dark:text-gray-400">
                        Jadwal baru berlaku pada pemeriksaan berikutnya. Retensi diterapkan setelah
                        backup berikutnya berhasil; menurunkan retensi menghapus arsip yang lebih
                        lama dan tidak dapat dibatalkan.
                    </p>
                </div>
                {action ? <div className="ml-auto shrink-0">{action}</div> : null}
            </CardHeader>
            <CardBody className="space-y-6">
                <div className="space-y-1">
                    <p className={cn('text-sm font-semibold', usageTone)}>
                        Penggunaan R2: {formatBytes(settings.remote_usage_bytes)} dari{' '}
                        {formatBytes(settings.remote_quota_bytes)} (
                        {percentLabel(settings.remote_usage_percent)})
                    </p>
                    <p className="text-light-text text-sm font-semibold dark:text-gray-100">
                        Penggunaan Lokal: {formatBytes(settings.local_usage_bytes)}
                    </p>
                    <p className="text-light-muted text-xs dark:text-gray-400">
                        Perkiraan dari baris backup yang tercatat. {settings.pinned_count} backup
                        disematkan.
                    </p>
                </div>

                {!settings.remote_enabled ? (
                    <p className="rounded-xl bg-sky-50 px-3 py-2 text-xs text-sky-800 dark:bg-sky-500/10 dark:text-sky-300">
                        R2 nonaktif, backup lokal saja.
                    </p>
                ) : !settings.remote_configured ? (
                    <p
                        role="status"
                        className="rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300"
                    >
                        R2 belum dikonfigurasi. Backup R2 akan gagal sampai kredensial diatur
                        operator.
                    </p>
                ) : null}

                <div className="grid gap-6 sm:grid-cols-2">
                    <fieldset className="min-w-0 space-y-3">
                        <legend className="text-light-text text-xs font-semibold uppercase tracking-wider dark:text-gray-200">
                            Backup Lokal
                        </legend>
                        <Checkbox
                            label="Aktifkan backup lokal harian"
                            checked={activeForm.local_enabled}
                            error={errors.local_enabled}
                            onChange={(event) => update('local_enabled', event.target.checked)}
                        />
                        <Input
                            label="Waktu lokal"
                            type="time"
                            value={activeForm.local_time}
                            error={errors.local_time}
                            onChange={(event) => update('local_time', event.target.value)}
                        />
                        <div className="grid grid-cols-2 gap-3">
                            <Input
                                label="Harian (hari)"
                                type="number"
                                min="7"
                                max="90"
                                value={activeForm.local_daily_days}
                                error={errors.local_daily_days}
                                onChange={(event) =>
                                    update('local_daily_days', event.target.value)
                                }
                            />
                            <Input
                                label="Mingguan (minggu)"
                                type="number"
                                min="4"
                                max="52"
                                value={activeForm.local_weekly_weeks}
                                error={errors.local_weekly_weeks}
                                onChange={(event) =>
                                    update('local_weekly_weeks', event.target.value)
                                }
                            />
                            <Input
                                label="Bulanan (bulan)"
                                type="number"
                                min="6"
                                max="24"
                                value={activeForm.local_monthly_months}
                                error={errors.local_monthly_months}
                                onChange={(event) =>
                                    update('local_monthly_months', event.target.value)
                                }
                            />
                            <Input
                                label="Tahunan (tahun)"
                                type="number"
                                min="1"
                                max="10"
                                value={activeForm.local_yearly_years}
                                error={errors.local_yearly_years}
                                onChange={(event) =>
                                    update('local_yearly_years', event.target.value)
                                }
                            />
                        </div>
                    </fieldset>

                    <fieldset className="min-w-0 space-y-3">
                        <legend className="text-light-text text-xs font-semibold uppercase tracking-wider dark:text-gray-200">
                            Backup R2
                        </legend>
                        <Checkbox
                            label="Aktifkan backup R2 harian"
                            checked={activeForm.remote_enabled}
                            error={errors.remote_enabled}
                            onChange={(event) => update('remote_enabled', event.target.checked)}
                        />
                        <Input
                            label="Waktu R2"
                            type="time"
                            value={activeForm.remote_time}
                            error={errors.remote_time}
                            onChange={(event) => update('remote_time', event.target.value)}
                        />
                        <div className="grid grid-cols-2 gap-3">
                            <Input
                                label="Harian (hari)"
                                type="number"
                                min="7"
                                max="90"
                                value={activeForm.remote_daily_days}
                                error={errors.remote_daily_days}
                                onChange={(event) =>
                                    update('remote_daily_days', event.target.value)
                                }
                            />
                            <Input
                                label="Mingguan (minggu)"
                                type="number"
                                min="4"
                                max="52"
                                value={activeForm.remote_weekly_weeks}
                                error={errors.remote_weekly_weeks}
                                onChange={(event) =>
                                    update('remote_weekly_weeks', event.target.value)
                                }
                            />
                            <Input
                                label="Bulanan (bulan)"
                                type="number"
                                min="6"
                                max="24"
                                value={activeForm.remote_monthly_months}
                                error={errors.remote_monthly_months}
                                onChange={(event) =>
                                    update('remote_monthly_months', event.target.value)
                                }
                            />
                            <Input
                                label="Tahunan (tahun)"
                                type="number"
                                min="1"
                                max="10"
                                value={activeForm.remote_yearly_years}
                                error={errors.remote_yearly_years}
                                onChange={(event) =>
                                    update('remote_yearly_years', event.target.value)
                                }
                            />
                        </div>
                    </fieldset>
                </div>

                <div className="flex flex-col gap-3 border-t border-light-border pt-4 sm:flex-row sm:items-center sm:justify-between dark:border-surface-300">
                    <p className="text-light-muted text-xs dark:text-gray-400">
                        Kredensial R2 diatur operator melalui .env.
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            size="sm"
                            variant="secondary"
                            disabled={!settings.remote_configured}
                            loading={testR2.isPending}
                            onClick={() => testR2.mutate()}
                        >
                            Uji Koneksi R2
                        </Button>
                        <Button
                            size="sm"
                            variant="secondary"
                            loading={prune.isPending}
                            onClick={() => setPruneOpen(true)}
                        >
                            Terapkan Retensi Sekarang
                        </Button>
                        <Button loading={save.isPending} onClick={submit}>
                            Simpan Pengaturan
                        </Button>
                    </div>
                </div>
            </CardBody>
            <ConfirmDialog
                open={pendingSave !== null}
                onClose={() => setPendingSave(null)}
                onConfirm={() => {
                    const saveNow = pendingSave;
                    setPendingSave(null);
                    saveNow?.();
                }}
                title="Turunkan retensi backup?"
                description={`Retensi turun: ${retentionChanges(activeForm, settings)}. Arsip backup lama akan dihapus permanen dan tidak dapat dikembalikan.`}
                confirmLabel="Hapus arsip lama"
                loading={save.isPending}
            />
            <ConfirmDialog
                open={pruneOpen}
                onClose={() => setPruneOpen(false)}
                onConfirm={() => {
                    setPruneOpen(false);
                    prune.mutate();
                }}
                title="Terapkan retensi sekarang?"
                description="Arsip backup yang melewati batas retensi akan dihapus permanen dan tidak dapat dikembalikan."
                confirmLabel="Terapkan Retensi"
                loading={prune.isPending}
            />
        </Card>
    );
}

function StatusCell({ backup }: { backup: Backup }) {
    const stale = isBackupStale(backup);

    return (
        <>
            <div className="flex flex-wrap items-center gap-1.5">
                <Badge tone={backupStatusTone(backup.status)}>
                    {backupStatusLabel(backup.status)}
                </Badge>
                {stale ? <Badge tone="warning">Mungkin macet</Badge> : null}
                {backup.meta?.remote_skipped ? <Badge tone="info">R2 dilewati</Badge> : null}
            </div>
            {backup.sha256 || backup.verified_at ? (
                <div className="mt-1 flex flex-wrap items-center gap-1.5">
                    {backup.sha256 ? (
                        <span
                            title={backup.sha256}
                            className="text-light-muted font-mono text-[11px] select-all dark:text-gray-400"
                        >
                            {shortSha256(backup.sha256)}
                        </span>
                    ) : null}
                    {backup.verified_at ? (
                        <Badge
                            tone="success"
                            title={`Terverifikasi ${formatBackupTime(backup.verified_at)}`}
                        >
                            Terverifikasi
                        </Badge>
                    ) : null}
                </div>
            ) : null}
            {backup.meta?.retention_error ? (
                <p className="mt-1 max-w-[18rem] text-xs break-words text-amber-700 dark:text-amber-300">
                    Retensi gagal: {backup.meta.retention_error}
                </p>
            ) : null}
            {backup.error ? (
                <p className="mt-1 max-w-[18rem] text-xs break-words text-red-600 dark:text-red-400">
                    {backup.error}
                </p>
            ) : null}
        </>
    );
}

export function BackupPage() {
    const queryClient = useQueryClient();
    const [notice, setNotice] = useState<{ message: string; tone: ToastTone } | null>(null);
    const [unpinTarget, setUnpinTarget] = useState<Backup | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<Backup | null>(null);
    const [downloadingId, setDownloadingId] = useState<string | null>(null);
    const [statusFilter, setStatusFilter] = useState('');
    const [triggerFilter, setTriggerFilter] = useState('');
    const [pinnedFilter, setPinnedFilter] = useState('');

    const filterParams = {
        status: statusFilter || undefined,
        trigger: triggerFilter || undefined,
        is_pinned: pinnedFilter === '' ? undefined : pinnedFilter === 'true',
    };

    // Guard, monitoring, and active -> idle state use an unfiltered snapshot so list filters
    // cannot hide running backups. Its key stays under ['backups'] for shared invalidation.
    const monitor = useQuery({
        queryKey: ['backups', 'monitor'],
        queryFn: () => api.backups({ page: 1 }),
        refetchInterval: (query) =>
            shouldPoll(query.state.data?.data ?? []) ? POLL_INTERVAL_MS : false,
    });

    const rows = monitor.data?.data ?? [];
    const monitorPolling = shouldPoll(rows);

    // Shares ResourceTable's filtered default sort/page cache entry for filtered list updates.
    useQuery({
        queryKey: ['backups', statusFilter, triggerFilter, pinnedFilter, '', '', 1],
        queryFn: () => api.backups({ page: 1, ...filterParams }),
        refetchInterval: monitorPolling ? POLL_INTERVAL_MS : false,
    });

    const settings = useQuery({
        queryKey: ['backup-settings'],
        queryFn: () => api.backupSettings(),
    });

    const activeRows = rows.filter((row) => isBackupActive(row.status));
    const hasActiveRows = activeRows.length > 0;
    const previousHasActiveRows = useRef(false);

    // A finished run changes usage and list state, so refresh both on the active -> idle transition.
    useEffect(() => {
        if (previousHasActiveRows.current && !hasActiveRows) {
            void queryClient.invalidateQueries({ queryKey: ['backups'] });
            void queryClient.invalidateQueries({ queryKey: ['backup-settings'] });
        }

        previousHasActiveRows.current = hasActiveRows;
    }, [hasActiveRows, queryClient]);

    const notify = (message: string, tone: ToastTone): void => setNotice({ message, tone });

    const download = async (backup: Backup): Promise<void> => {
        if (downloadingId !== null) {
            return;
        }

        setDownloadingId(backup.id);
        setNotice(null);

        try {
            const filename = await apiDownload(
                `/backups/${backup.id}/download`,
                backup.filename ?? `backup-${backup.id}.dump`
            );
            notify(`Backup berhasil diunduh: ${filename}`, 'success');
        } catch (error) {
            notify(errorMessage(error), 'error');
        } finally {
            setDownloadingId(null);
        }
    };

    const create = useMutation({
        mutationFn: () => api.createBackup(),
        onSuccess: (data) => {
            void queryClient.invalidateQueries({ queryKey: ['backups'] });
            void queryClient.invalidateQueries({ queryKey: ['backup-settings'] });
            notify(data.message, 'success');
        },
        onError: (error) => notify(errorMessage(error), 'error'),
    });

    const pin = useMutation({
        mutationFn: ({ id, pinned }: { id: string; pinned: boolean }) =>
            api.pinBackup(id, pinned),
        onSuccess: (data) => {
            void queryClient.invalidateQueries({ queryKey: ['backups'] });
            void queryClient.invalidateQueries({ queryKey: ['backup-settings'] });
            notify(
                data.backup.is_pinned ? 'Backup disematkan.' : 'Sematan backup dilepas.',
                'success'
            );
        },
        onError: (error) => notify(errorMessage(error), 'error'),
    });

    const deleteBackup = useMutation({
        mutationFn: (id: string) => api.deleteBackup(id),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['backups'] });
            void queryClient.invalidateQueries({ queryKey: ['backup-settings'] });
            notify('Backup dihapus.', 'success');
        },
        onError: (error) => notify(errorMessage(error), 'error'),
    });

    const blocked = manualBlocked(rows);
    const overdue = workerOverdue(rows);
    const settingsData = settings.data?.settings;
    const remoteUnconfigured = Boolean(
        settingsData && settingsData.remote_enabled && !settingsData.remote_configured
    );

    const confirmUnpin = (): void => {
        if (unpinTarget === null) {
            return;
        }

        pin.mutate({ id: unpinTarget.id, pinned: false });
        setUnpinTarget(null);
    };

    const confirmDelete = (): void => {
        if (deleteTarget === null) {
            return;
        }

        const id = deleteTarget.id;
        setDeleteTarget(null);
        deleteBackup.mutate(id);
    };

    const columns: Array<ResourceColumn<Backup>> = [
        {
            header: 'Waktu',
            sortKey: 'created_at',
            className: 'whitespace-nowrap',
            cell: (backup) => formatBackupTime(backup.created_at),
        },
        { header: 'Jenis', sortKey: 'trigger', cell: (backup) => backupTriggerLabel(backup.trigger) },
        {
            header: 'Tujuan',
            sortKey: 'destination',
            cell: (backup) => backupDestinationLabel(backup.destination),
        },
        { header: 'Status', sortKey: 'status', cell: (backup) => <StatusCell backup={backup} /> },
        {
            header: 'Ukuran',
            sortKey: 'size_bytes',
            className: 'whitespace-nowrap',
            cell: (backup) => formatBytes(backup.size_bytes),
        },
        {
            header: 'Aksi',
            cell: (backup) => (
                <div className="flex flex-wrap items-center gap-2">
                    {backup.local_available || backup.remote_available ? (
                        <Button
                            size="sm"
                            variant="secondary"
                            loading={downloadingId === backup.id}
                            disabled={downloadingId !== null && downloadingId !== backup.id}
                            aria-label={`Unduh backup ${backupDisplayName(backup.filename, backup.created_at)}`}
                            onClick={() => download(backup)}
                        >
                            Unduh
                        </Button>
                    ) : (
                        <span className="text-light-muted text-xs whitespace-nowrap dark:text-gray-400">
                            Tidak tersedia
                        </span>
                    )}
                    <Button
                        size="sm"
                        variant="secondary"
                        aria-label={pinActionLabel(backup)}
                        aria-pressed={backup.is_pinned}
                        title={
                            canPinBackup(backup)
                                ? pinActionLabel(backup)
                                : 'Hanya backup berhasil dan tersedia yang dapat disematkan.'
                        }
                        disabled={!canPinBackup(backup)}
                        loading={pin.isPending && pin.variables?.id === backup.id}
                        onClick={() => {
                            if (backup.is_pinned) {
                                setUnpinTarget(backup);

                                return;
                            }

                            pin.mutate({ id: backup.id, pinned: true });
                        }}
                    >
                        {backup.is_pinned ? (
                            <PinOff className="h-4 w-4" aria-hidden="true" />
                        ) : (
                            <Pin className="h-4 w-4" aria-hidden="true" />
                        )}
                    </Button>
                    {canDeleteBackup(backup) ? (
                        <Button
                            size="sm"
                            variant="danger-outline"
                            aria-label={`Hapus backup ${backupDisplayName(backup.filename, backup.created_at)}`}
                            onClick={() => setDeleteTarget(backup)}
                        >
                            Hapus
                        </Button>
                    ) : null}
                </div>
            ),
        },
    ];

    return (
        <div className="space-y-6">
            {settings.isLoading ? (
                <Card>
                    <div role="status" className="flex items-center justify-center px-5 py-12">
                        <Spinner className="text-brand-primary h-6 w-6" />
                    </div>
                </Card>
            ) : settings.isError ? (
                <EmptyState
                    title="Pengaturan backup gagal dimuat"
                    description="Periksa koneksi lalu coba lagi."
                    action={
                        <Button variant="secondary" onClick={() => settings.refetch()}>
                            Coba lagi
                        </Button>
                    }
                />
            ) : settings.data ? (
                <SettingsCard
                    settings={settings.data.settings}
                    onNotice={notify}
                    action={
                        <div className="flex flex-col items-end gap-1">
                            <Button
                                loading={create.isPending}
                                disabled={blocked || remoteUnconfigured}
                                onClick={() => create.mutate()}
                            >
                                Jalankan Backup
                            </Button>
                            {remoteUnconfigured ? (
                                <p
                                    role="status"
                                    className="max-w-xs text-right text-xs text-amber-700 dark:text-amber-300"
                                >
                                    R2 belum dikonfigurasi. Nonaktifkan backup R2 atau atur
                                    kredensial operator untuk menjalankan backup manual.
                                </p>
                            ) : null}
                        </div>
                    }
                />
            ) : null}

            <ResourceTable
                eyebrow="Administrasi"
                title="Backup Data"
                description="Jalankan backup manual, atur jadwal dan retensi, unduh arsip database."
                queryKey={['backups', statusFilter, triggerFilter, pinnedFilter]}
                queryFn={({ page, sort, direction }) =>
                    api.backups({ page, sort, direction, ...filterParams })
                }
                columns={columns}
                cardActions={
                    <>
                        <div className="min-w-0">
                            <p className="text-light-text text-sm font-semibold dark:text-gray-100">
                                Riwayat Backup
                            </p>
                            <p className="text-light-muted mt-0.5 max-w-xl text-xs dark:text-gray-400">
                                Backup yang disematkan tidak dihapus oleh retensi. Melepas sematan
                                membuat backup ini dapat dihapus pada backup berikutnya.
                            </p>
                        </div>
                        <div className="grid w-full gap-2 sm:grid-cols-3">
                            <Select
                                label="Status"
                                value={statusFilter}
                                onChange={(event) => setStatusFilter(event.target.value)}
                            >
                                <option value="">Semua status</option>
                                {(
                                    ['queued', 'running', 'success', 'partial', 'failed'] as const
                                ).map((value) => (
                                    <option key={value} value={value}>
                                        {backupStatusLabel(value)}
                                    </option>
                                ))}
                            </Select>
                            <Select
                                label="Jenis"
                                value={triggerFilter}
                                onChange={(event) => setTriggerFilter(event.target.value)}
                            >
                                <option value="">Semua jenis</option>
                                {(['manual', 'scheduled'] as const).map((value) => (
                                    <option key={value} value={value}>
                                        {backupTriggerLabel(value)}
                                    </option>
                                ))}
                            </Select>
                            <Select
                                label="Disematkan"
                                value={pinnedFilter}
                                onChange={(event) => setPinnedFilter(event.target.value)}
                            >
                                <option value="">Semua</option>
                                <option value="true">Disematkan</option>
                                <option value="false">Tidak disematkan</option>
                            </Select>
                        </div>
                        {activeRows.length > 0 ? (
                            <p className="text-light-muted text-xs dark:text-gray-400">
                                Memantau {activeRows.length} backup aktif.
                            </p>
                        ) : null}
                        {overdue ? (
                            <p
                                role="status"
                                className="w-full rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300"
                            >
                                Belum ada hasil. Periksa worker.
                            </p>
                        ) : null}
                    </>
                }
                emptyMessage="Belum ada backup. Jalankan backup pertama."
            />

            <Modal
                open={unpinTarget !== null}
                onClose={() => setUnpinTarget(null)}
                size="sm"
                title="Lepas sematan backup?"
                description="Backup ini tidak lagi dilindungi retensi dan dapat dihapus pada backup berikutnya."
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setUnpinTarget(null)}>
                            Batal
                        </Button>
                        <Button variant="danger" onClick={confirmUnpin}>
                            Lepas sematan
                        </Button>
                    </>
                }
            >
                {unpinTarget ? (
                    <p className="text-sm">
                        {backupDisplayName(unpinTarget.filename, unpinTarget.created_at)}
                    </p>
                ) : null}
            </Modal>

            <ConfirmDialog
                open={deleteTarget !== null}
                onClose={() => setDeleteTarget(null)}
                onConfirm={confirmDelete}
                title="Hapus data backup?"
                description={
                    deleteTarget
                        ? `Baris backup ${backupDisplayName(deleteTarget.filename, deleteTarget.created_at)} akan dihapus permanen dari riwayat.`
                        : undefined
                }
                confirmLabel="Hapus"
                loading={deleteBackup.isPending}
            />

            {notice ? (
                <Toast
                    message={notice.message}
                    tone={notice.tone}
                    onClose={() => setNotice(null)}
                />
            ) : null}
        </div>
    );
}
