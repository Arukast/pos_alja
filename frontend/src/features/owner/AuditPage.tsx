import { useState } from 'react';

import { api } from '../../api/queries';
import type { ActivityLog } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { useBranches } from '../../hooks/useBranches';
import { formatDate } from '../../lib/dates';
import { roleLabel, usernameLabel } from '../../lib/labels';
import { AuditDetailModal } from './AuditDetailModal';

export function AuditPage() {
    const [search, setSearch] = useState('');
    const [branch, setBranch] = useState('all');
    const [selected, setSelected] = useState<ActivityLog | null>(null);
    const [detailOpen, setDetailOpen] = useState(false);
    const branchesQuery = useBranches();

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
                queryKey={['audit-logs', search, branch]}
                queryFn={({ page, sort, direction }) =>
                    api.auditLogs({ search, branch_id: branch, sort, direction, page })
                }
                columns={columns}
                cardActions={
                    <div className="flex w-full min-w-0 flex-col gap-2 sm:flex-row sm:items-end">
                        <div className="w-full min-w-0 sm:max-w-sm">
                            <Input
                                label="Cari"
                                placeholder="Cari pengguna, aksi, deskripsi"
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                            />
                        </div>
                        <div className="w-full sm:w-52">
                            <Select
                                label="Cabang"
                                value={branch}
                                onChange={(event) => setBranch(event.target.value)}
                            >
                                <option value="all">Semua cabang</option>
                                {(branchesQuery.data?.data ?? []).map((item) => (
                                    <option key={item.id} value={item.id}>
                                        {item.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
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
