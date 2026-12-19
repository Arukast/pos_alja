import { Eye } from 'lucide-react';
import { useEffect, useState } from 'react';

import { api } from '../../api/queries';
import type { ActivityLog } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { SearchInput } from '../../components/ui/SearchInput';
import { FilterGrid } from '../../components/ui/FilterBar';
import { RowActions } from '../../components/ui/RowActions';
import { Select } from '../../components/ui/Select';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { useBranches } from '../../hooks/useBranches';
import { formatLocalDateTime } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import {
    auditActionCodes,
    auditActionLabel,
    roleLabel,
    usernameLabel,
} from '../../lib/labels';
import { AuditDetailModal } from './AuditDetailModal';

const auditRoleOptions = ['owner', 'manager', 'cashier', 'designer', 'production', 'system'].map(
    (value) => ({ value, label: roleLabel(value) })
);

export function AuditPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const [action, setAction] = useState('');
    const [role, setRole] = useState('');
    const [branch, setBranch] = useState('all');
    const [selectedLogId, setSelectedLogId] = useState<string | null>(null);
    const [detailOpen, setDetailOpen] = useState(false);
    const [notice, setNotice] = useState<{ message: string; tone: ToastTone } | null>(null);
    const [exporting, setExporting] = useState<'xlsx' | 'csv' | null>(null);
    const branchesQuery = useBranches(isOwner);

    useEffect(() => {
        const timer = window.setTimeout(() => setSearch(searchInput.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const filterParams = {
        search,
        from,
        to,
        action,
        role,
        ...(isOwner ? { branch_id: branch } : {}),
    };

    const runExport = async (format: 'xlsx' | 'csv'): Promise<void> => {
        if (exporting !== null) {
            return;
        }

        setExporting(format);
        setNotice(null);

        try {
            const filename = await api.exportAuditLogs({ ...filterParams, format });
            setNotice({
                message: `Jejak audit berhasil diekspor: ${filename}`,
                tone: 'success',
            });
        } catch (error) {
            setNotice({ message: errorMessage(error), tone: 'error' });
        } finally {
            setExporting(null);
        }
    };

    const columns: Array<ResourceColumn<ActivityLog>> = [
        {
            header: 'Waktu',
            sortKey: 'created_at',
            className: 'whitespace-nowrap',
            cell: (log) => formatLocalDateTime(log.created_at),
        },
        ...(isOwner
            ? [
                  {
                      header: 'Cabang',
                      className: 'whitespace-nowrap',
                      cell: (log: ActivityLog) => log.branch?.name ?? 'Global',
                  },
              ]
            : []),
        {
            header: 'Pengguna',
            sortKey: 'username',
            className: 'whitespace-nowrap',
            cell: (log) => usernameLabel(log.username),
        },
        {
            header: 'Peran',
            sortKey: 'role',
            className: 'whitespace-nowrap',
            cell: (log) => roleLabel(log.role),
        },
        {
            header: 'Aksi',
            sortKey: 'action',
            className: 'whitespace-nowrap',
            cell: (log) => auditActionLabel(log.action),
        },
        { header: 'Deskripsi', className: 'min-w-[16rem]', cell: (log) => log.description },
        {
            header: 'Detail',
            cell: (log) => (
                <RowActions
                    actions={[
                        {
                            key: 'lihat',
                            label: 'Lihat',
                            ariaLabel: `Lihat detail ${auditActionLabel(log.action)} oleh ${usernameLabel(log.username)}`,
                            icon: Eye,
                            onSelect: () => {
                                setSelectedLogId(log.id);
                                setDetailOpen(true);
                            },
                        },
                    ]}
                />
            ),
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow={isOwner ? 'Analitik Pemilik' : 'Analitik Manajer'}
                title="Jejak Audit"
                description="Catatan perubahan penting pada sistem yang dapat dicari."
                queryKey={[
                    'audit-logs',
                    isOwner ? 'owner' : 'manager',
                    search,
                    from,
                    to,
                    action,
                    role,
                    isOwner ? branch : 'own-branch',
                ]}
                queryFn={({ page, sort, direction }) =>
                    api.auditLogs({ ...filterParams, sort, direction, page })
                }
                columns={columns}
                cardActions={
                    <div className="flex w-full min-w-0 flex-col gap-3">
                        <FilterGrid className="gap-2 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                            <SearchInput
                                label="Cari"
                                type="search"
                                placeholder="Cari pengguna, aksi, deskripsi"
                                value={searchInput}
                                onChange={(event) => setSearchInput(event.target.value)}
                            />
                            <Input
                                label="Dari"
                                type="date"
                                value={from}
                                onChange={(event) => setFrom(event.target.value)}
                            />
                            <Input
                                label="Sampai"
                                type="date"
                                value={to}
                                onChange={(event) => setTo(event.target.value)}
                            />
                            <Select
                                label="Aksi"
                                value={action}
                                onChange={(event) => setAction(event.target.value)}
                            >
                                <option value="">Semua aksi</option>
                                {auditActionCodes.map((code) => (
                                    <option key={code} value={code}>
                                        {auditActionLabel(code)}
                                    </option>
                                ))}
                            </Select>
                            <Select
                                label="Peran"
                                value={role}
                                onChange={(event) => setRole(event.target.value)}
                            >
                                <option value="">Semua peran</option>
                                {auditRoleOptions.map((option) => (
                                    <option key={option.value} value={option.value}>
                                        {option.label}
                                    </option>
                                ))}
                            </Select>
                            {isOwner ? (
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
                            ) : null}
                        </FilterGrid>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                size="sm"
                                variant="secondary"
                                loading={exporting === 'xlsx'}
                                disabled={exporting !== null}
                                onClick={() => runExport('xlsx')}
                            >
                                Ekspor Excel
                            </Button>
                            <Button
                                size="sm"
                                variant="secondary"
                                loading={exporting === 'csv'}
                                disabled={exporting !== null}
                                onClick={() => runExport('csv')}
                            >
                                Ekspor CSV
                            </Button>
                        </div>
                    </div>
                }
                emptyMessage="Tidak ada entri jejak audit yang cocok."
            />

            <AuditDetailModal
                logId={selectedLogId}
                open={detailOpen}
                onClose={() => setDetailOpen(false)}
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
