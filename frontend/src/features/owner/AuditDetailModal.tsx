import { useQuery } from '@tanstack/react-query';
import { useState, type ReactNode } from 'react';

import { api } from '../../api/queries';
import type { ActivityLog } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Checkbox } from '../../components/ui/Checkbox';
import { EmptyState } from '../../components/ui/EmptyState';
import { Modal } from '../../components/ui/Modal';
import { Spinner } from '../../components/ui/Spinner';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeaderCell,
    TableRow,
} from '../../components/ui/Table';
import { auditPayloadView, type AuditComparisonRow, type AuditFieldRow } from '../../lib/audit';
import { formatLocalDateTime } from '../../lib/dates';
import {
    auditActionLabel,
    modelTypeLabel,
    roleLabel,
    usernameLabel,
} from '../../lib/labels';

function MetadataRow({ label, children }: { label: string; children: ReactNode }) {
    return (
        <>
            <dt className="text-light-muted dark:text-gray-400">{label}</dt>
            <dd className="min-w-0 font-medium break-words">{children}</dd>
        </>
    );
}

function ComparisonTable({ rows }: { rows: AuditComparisonRow[] }) {
    const hasChanges = rows.some((row) => row.changed);
    const [onlyChanged, setOnlyChanged] = useState(hasChanges);
    const visibleRows = onlyChanged && hasChanges ? rows.filter((row) => row.changed) : rows;

    return (
        <div className="space-y-3">
            <Checkbox
                label="Hanya yang berubah"
                checked={onlyChanged}
                onChange={(event) => setOnlyChanged(event.target.checked)}
            />
            <Table ariaLabel="Perbandingan payload sebelum dan sesudah">
                <TableHead>
                    <TableRow>
                        <TableHeaderCell>Bidang</TableHeaderCell>
                        <TableHeaderCell>Sebelum</TableHeaderCell>
                        <TableHeaderCell>Sesudah</TableHeaderCell>
                    </TableRow>
                </TableHead>
                <TableBody>
                    {visibleRows.map((row) => (
                        <TableRow
                            key={row.key}
                            className={
                                row.changed
                                    ? 'bg-amber-50/70 dark:bg-amber-500/10'
                                    : undefined
                            }
                        >
                            <TableCell className="font-medium whitespace-nowrap">{row.key}</TableCell>
                            <TableCell className="min-w-40 break-words">{row.before}</TableCell>
                            <TableCell className="min-w-40 break-words">{row.after}</TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}

function FieldsTable({ rows }: { rows: AuditFieldRow[] }) {
    return (
        <Table ariaLabel="Payload jejak audit">
            <TableHead>
                <TableRow>
                    <TableHeaderCell>Bidang</TableHeaderCell>
                    <TableHeaderCell>Nilai</TableHeaderCell>
                </TableRow>
            </TableHead>
            <TableBody>
                {rows.map((row) => (
                    <TableRow key={row.key}>
                        <TableCell className="font-medium whitespace-nowrap">{row.key}</TableCell>
                        <TableCell className="break-words">{row.value}</TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

function PayloadSection({ payload }: { payload: ActivityLog['payload'] }) {
    const view = auditPayloadView(payload);

    if (view.kind === 'empty') {
        return <p className="text-light-muted text-sm dark:text-gray-400">Tidak ada payload.</p>;
    }

    if (view.kind === 'comparison') {
        return <ComparisonTable rows={view.rows} />;
    }

    return <FieldsTable rows={view.rows} />;
}

export function AuditDetailModal({
    logId,
    open,
    onClose,
}: {
    logId: string | null;
    open: boolean;
    onClose: () => void;
}) {
    const query = useQuery({
        queryKey: ['audit-log', logId],
        queryFn: () => api.auditLog(logId as string),
        enabled: open && Boolean(logId),
    });
    const log = query.data?.activity_log ?? null;
    const userAgent = log?.user_agent?.trim() ?? '';

    return (
        <Modal
            open={open && logId !== null}
            onClose={onClose}
            size="xl"
            title="Detail Jejak Audit"
            footer={
                <Button variant="secondary" onClick={onClose}>
                    Tutup
                </Button>
            }
        >
            {query.isLoading ? (
                <div
                    role="status"
                    aria-busy="true"
                    className="flex items-center justify-center py-10"
                >
                    <Spinner className="text-brand-primary h-6 w-6" />
                </div>
            ) : query.isError ? (
                <EmptyState
                    title="Detail gagal dimuat"
                    description="Periksa koneksi lalu coba lagi."
                    action={
                        <Button variant="secondary" onClick={() => query.refetch()}>
                            Coba lagi
                        </Button>
                    }
                />
            ) : log ? (
                <div key={logId ?? log.id} className="space-y-5">
                    <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[7rem_minmax(0,1fr)]">
                        <MetadataRow label="Waktu">
                            {formatLocalDateTime(log.created_at)}
                        </MetadataRow>
                        <MetadataRow label="Cabang">{log.branch?.name ?? 'Global'}</MetadataRow>
                        <MetadataRow label="Pengguna">{usernameLabel(log.username)}</MetadataRow>
                        <MetadataRow label="Peran">{roleLabel(log.role)}</MetadataRow>
                        <MetadataRow label="Aksi">{auditActionLabel(log.action)}</MetadataRow>
                        <MetadataRow label="Entitas">
                            {log.model_type
                                ? `${modelTypeLabel(log.model_type)}${log.model_id ? ` (${log.model_id})` : ''}`
                                : '-'}
                        </MetadataRow>
                        <MetadataRow label="Deskripsi">{log.description}</MetadataRow>
                        <MetadataRow label="IP">{log.ip_address ?? '-'}</MetadataRow>
                        {userAgent !== '' ? (
                            <MetadataRow label="User Agent">
                                <details className="min-w-0">
                                    <summary className="text-light-muted cursor-pointer text-xs font-normal select-none dark:text-gray-400">
                                        Tampilkan user agent
                                    </summary>
                                    <span className="text-light-muted mt-1 block font-normal break-all dark:text-gray-400">
                                        {userAgent}
                                    </span>
                                </details>
                            </MetadataRow>
                        ) : null}
                    </dl>

                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">Payload</h3>
                        <PayloadSection payload={log.payload} />
                    </section>
                </div>
            ) : null}
        </Modal>
    );
}
