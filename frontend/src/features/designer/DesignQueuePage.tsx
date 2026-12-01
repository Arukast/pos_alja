import { useMutation, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { DesignQueueItem } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { DesignStatusBadge, InvoiceStatusBadge, PriorityBadge } from '../../components/StatusBadge';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Textarea } from '../../components/ui/Textarea';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { formatDate } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatQuantity } from '../../lib/money';

interface NoticeState {
    message: string;
    tone: ToastTone;
}

function invalidateDesignQueries(queryClient: QueryClient) {
    void queryClient.invalidateQueries({ queryKey: ['design'] });
    void queryClient.invalidateQueries({ queryKey: ['production'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
}

function itemLabel(item: DesignQueueItem): string {
    const invoiceNumber = item.invoice_number ?? '-';

    return item.file_name ? `${invoiceNumber} ${item.file_name}` : invoiceNumber;
}

/** Revisi returns an approved design to the in-progress state, so it requires a note. */
function RevisionModal({
    item,
    onClose,
    onRevised,
}: {
    item: DesignQueueItem;
    onClose: () => void;
    onRevised: () => void;
}) {
    const queryClient = useQueryClient();
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [message, setMessage] = useState<string | null>(null);

    const revise = useMutation({
        mutationFn: () => api.updateDesignStatus(item.id, { status: 1, note: note.trim() }),
        onSuccess: () => {
            invalidateDesignQueries(queryClient);
            onRevised();
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setMessage(errorMessage(error));
        },
    });

    const canSubmit = note.trim().length >= 3 && note.trim().length <= 255;

    const close = () => {
        if (!revise.isPending) {
            onClose();
        }
    };

    return (
        <Modal
            open
            onClose={close}
            title="Revisi Desain"
            description={
                item.invoice_number
                    ? `Invoice ${item.invoice_number}${item.file_name ? ` · ${item.file_name}` : ''}`
                    : undefined
            }
            initialFocusSelector="textarea"
            footer={
                <>
                    <Button variant="secondary" disabled={revise.isPending} onClick={close}>
                        Batal
                    </Button>
                    <Button
                        variant="danger"
                        disabled={!canSubmit}
                        loading={revise.isPending}
                        onClick={() => revise.mutate()}
                    >
                        Minta Revisi
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                {message ? (
                    <p
                        role="alert"
                        className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300"
                    >
                        {message}
                    </p>
                ) : null}
                <Textarea
                    label="Catatan"
                    hint="Minimal 3 karakter, maksimal 255."
                    maxLength={255}
                    value={note}
                    error={errors.note ?? errors.design_status}
                    onChange={(event) => setNote(event.target.value)}
                />
            </div>
        </Modal>
    );
}

/** Branch-scoped design queue for the designer role (FR8). */
export function DesignQueuePage() {
    const queryClient = useQueryClient();
    const [statusFilter, setStatusFilter] = useState('');
    const [search, setSearch] = useState('');
    const [notice, setNotice] = useState<NoticeState | null>(null);
    const [revision, setRevision] = useState<DesignQueueItem | null>(null);
    const trimmedSearch = search.trim();

    const update = useMutation({
        mutationFn: ({ id, status }: { id: string; status: number }) =>
            api.updateDesignStatus(id, { status }),
        onSuccess: (_data, variables) => {
            invalidateDesignQueries(queryClient);
            setNotice({
                message: variables.status === 1 ? 'Desain mulai dikerjakan.' : 'Desain disetujui.',
                tone: 'success',
            });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const renderActions = (item: DesignQueueItem) => (
        <>
            {item.design_status === 0 ? (
                <Button
                    size="sm"
                    aria-label={`Mulai ${itemLabel(item)}`}
                    loading={update.isPending && update.variables?.id === item.id}
                    onClick={() => update.mutate({ id: item.id, status: 1 })}
                >
                    Mulai
                </Button>
            ) : null}
            {item.design_status === 1 ? (
                <Button
                    size="sm"
                    variant="secondary"
                    aria-label={`Setujui ${itemLabel(item)}`}
                    loading={update.isPending && update.variables?.id === item.id}
                    onClick={() => update.mutate({ id: item.id, status: 2 })}
                >
                    Setujui
                </Button>
            ) : null}
            {item.design_status === 2 ? (
                <Button
                    size="sm"
                    variant="secondary"
                    aria-label={`Revisi ${itemLabel(item)}`}
                    onClick={() => setRevision(item)}
                >
                    Revisi
                </Button>
            ) : null}
        </>
    );

    const columns: Array<ResourceColumn<DesignQueueItem>> = [
        {
            header: 'Invoice',
            className: 'font-medium break-all sm:whitespace-nowrap',
            cell: (item) => (
                <>
                    {item.invoice_number ?? '-'}
                    <span className="text-light-muted mt-1 block text-xs lg:hidden">
                        {item.customer_name ?? '-'}
                    </span>
                    <span className="text-light-muted mt-1 block text-xs lg:hidden">
                        {item.file_name ?? item.product_name ?? '-'}
                    </span>
                    {item.product_name && item.file_name ? (
                        <span className="text-light-muted mt-1 block text-xs lg:hidden">
                            {item.product_name}
                        </span>
                    ) : null}
                    <span className="text-light-muted mt-1 block text-xs tabular-nums lg:hidden">
                        Jml: {formatQuantity(item.quantity)}
                    </span>
                    <span className="mt-1 flex flex-wrap items-center gap-2 lg:hidden">
                        <PriorityBadge priority={item.priority} />
                        <InvoiceStatusBadge status={item.invoice_status ?? 0} />
                    </span>
                    <span className="text-light-muted mt-1 block text-xs whitespace-nowrap lg:hidden">
                        Tenggat: {item.deadline ? formatDate(item.deadline) : '-'}
                    </span>
                    <span className="mt-1 block lg:hidden">
                        <DesignStatusBadge status={item.design_status} />
                    </span>
                </>
            ),
        },
        {
            header: 'Pelanggan',
            className: 'hidden xl:table-cell',
            cell: (item) => item.customer_name ?? '-',
        },
        {
            header: 'Item',
            className: 'hidden xl:table-cell',
            cell: (item) => (
                <>
                    <span className="block max-w-[10rem] truncate" title={item.file_name ?? undefined}>
                        {item.file_name ?? item.product_name ?? '-'}
                    </span>
                    {item.product_name && item.file_name ? (
                        <span className="text-light-muted block text-xs">{item.product_name}</span>
                    ) : null}
                </>
            ),
        },
        {
            header: 'Jml',
            className: 'hidden text-right tabular-nums whitespace-nowrap xl:table-cell',
            cell: (item) => formatQuantity(item.quantity),
        },
        {
            header: 'Tenggat',
            sortKey: 'deadline',
            className: 'hidden whitespace-nowrap lg:table-cell',
            cell: (item) => (item.deadline ? formatDate(item.deadline) : '-'),
        },
        {
            header: 'Prioritas',
            sortKey: 'priority',
            className: 'hidden whitespace-nowrap lg:table-cell',
            cell: (item) => <PriorityBadge priority={item.priority} />,
        },
        {
            header: 'Pembayaran',
            className: 'hidden lg:table-cell',
            cell: (item) => <InvoiceStatusBadge status={item.invoice_status ?? 0} />,
        },
        {
            header: 'Status Desain',
            sortKey: 'design_status',
            className: 'hidden lg:table-cell',
            cell: (item) => <DesignStatusBadge status={item.design_status} />,
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Desainer"
                title="Antrean Desain"
                heading="Pekerjaan desain"
                description="Antrean desain cabang Anda diurutkan berdasarkan prioritas dan tenggat."
                queryKey={['design', 'queue', statusFilter, trimmedSearch]}
                queryFn={({ page, sort, direction }) =>
                    api.designQueue({
                        page,
                        sort,
                        direction,
                        status: statusFilter || undefined,
                        search: trimmedSearch || undefined,
                    })
                }
                columns={columns}
                actions={renderActions}
                cardBreakpoint="lg"
                cardActions={
                    <div className="grid w-full gap-3 sm:grid-cols-2">
                        <Select
                            label="Status desain"
                            value={statusFilter}
                            onChange={(event) => setStatusFilter(event.target.value)}
                        >
                            <option value="">Menunggu &amp; Sedang Desain</option>
                            <option value="0">Menunggu Desain</option>
                            <option value="1">Sedang Desain</option>
                            <option value="2">Disetujui</option>
                        </Select>
                        <Input
                            label="Cari invoice, pelanggan, atau file"
                            placeholder="Nomor invoice, nama, atau file..."
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </div>
                }
                emptyMessage={
                    statusFilter !== '' || trimmedSearch !== ''
                        ? 'Belum ada pekerjaan desain yang cocok.'
                        : 'Belum ada pekerjaan desain dalam antrean.'
                }
            />

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={() => setNotice(null)} />
            ) : null}
            {revision ? (
                <RevisionModal
                    item={revision}
                    onClose={() => setRevision(null)}
                    onRevised={() => {
                        setRevision(null);
                        setNotice({ message: 'Desain diminta revisi.', tone: 'success' });
                    }}
                />
            ) : null}
        </div>
    );
}
