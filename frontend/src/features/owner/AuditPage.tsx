import { useState } from 'react';

import { api } from '../../api/queries';
import type { ActivityLog } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { formatDate } from '../../lib/dates';
import { roleLabel, usernameLabel } from '../../lib/labels';
import { AuditDetailModal } from './AuditDetailModal';

export function AuditPage() {
    const [search, setSearch] = useState('');
    const [selected, setSelected] = useState<ActivityLog | null>(null);
    const [detailOpen, setDetailOpen] = useState(false);

    const columns: Array<ResourceColumn<ActivityLog>> = [
        {
            header: 'Waktu',
            sortKey: 'created_at',
            className: 'whitespace-nowrap',
            cell: (log) => formatDate(log.created_at),
        },
        { header: 'Pengguna', sortKey: 'username', cell: (log) => usernameLabel(log.username) },
        { header: 'Peran', sortKey: 'role', cell: (log) => roleLabel(log.role) },
        { header: 'Aksi', sortKey: 'action', cell: (log) => log.action },
        { header: 'Deskripsi', cell: (log) => log.description },
        {
            header: 'Detail',
            cell: (log) => (
                <Button
                    size="sm"
                    variant="secondary"
                    aria-label={`Lihat detail ${log.action} oleh ${usernameLabel(log.username)}`}
                    onClick={() => {
                        setSelected(log);
                        setDetailOpen(true);
                    }}
                >
                    Lihat
                </Button>
            ),
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Analitik Pemilik"
                title="Jejak Audit"
                description="Catatan perubahan penting pada sistem yang dapat dicari."
                queryKey={['audit-logs', search]}
                queryFn={({ page, sort, direction }) => api.auditLogs({ search, sort, direction, page })}
                columns={columns}
                cardActions={
                    <div className="w-full min-w-0 sm:max-w-sm">
                        <Input
                            label="Cari"
                            placeholder="Cari pengguna, aksi, deskripsi"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </div>
                }
                emptyMessage="Tidak ada entri jejak audit yang cocok."
            />

            <AuditDetailModal
                log={selected}
                open={detailOpen}
                onClose={() => setDetailOpen(false)}
            />
        </div>
    );
}
