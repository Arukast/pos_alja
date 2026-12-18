import { useMutation, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { Check, Hand, Play, RotateCcw, Unlink } from 'lucide-react';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { DesignQueueItem } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { FileProofCard } from '../../components/orders/FileProofCard';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { DesignStatusBadge, InvoiceStatusBadge, PriorityBadge } from '../../components/StatusBadge';
import { whatsAppRowAction } from '../../components/WhatsAppButton';
import type { RowAction } from '../../components/ui/RowActions';
import { Button } from '../../components/ui/Button';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { SearchInput } from '../../components/ui/SearchInput';
import { FilterGrid } from '../../components/ui/FilterBar';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Textarea } from '../../components/ui/Textarea';
import { TruncatedText } from '../../components/ui/TruncatedText';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { formatDate } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatQuantity } from '../../lib/money';
import { waDesignAccMessage } from '../../lib/whatsapp';
import { releaseDescription } from './designQueueCopy';

interface NoticeState {
    message: string;
    tone: ToastTone;
}

function invalidateDesignQueries(queryClient: QueryClient) {
    void queryClient.invalidateQueries({ queryKey: ['design'] });
    void queryClient.invalidateQueries({ queryKey: ['invoice'] });
    void queryClient.invalidateQueries({ queryKey: ['production'] });
    void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
}

function itemLabel(item: DesignQueueItem): string {
    const invoiceNumber = item.invoice_number ?? '-';
    const detail = item.product_name ?? item.file_name ?? '';

    return detail ? `${invoiceNumber} ${detail}` : invoiceNumber;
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
                        className="rounded-button border border-error/20 bg-error-container px-3 py-2 text-body-sm text-on-error-container"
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
    const { user } = useAuth();
    const [statusFilter, setStatusFilter] = useState('');
    const [search, setSearch] = useState('');
    const [notice, setNotice] = useState<NoticeState | null>(null);
    const [revision, setRevision] = useState<DesignQueueItem | null>(null);
    const [releaseTarget, setReleaseTarget] = useState<DesignQueueItem | null>(null);
    const [releaseDialogOpen, setReleaseDialogOpen] = useState(false);
    const trimmedSearch = search.trim();
    const isDesigner = user?.role === 'designer';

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
        onError: (error) => {
            void queryClient.invalidateQueries({ queryKey: ['design'] });
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    const claim = useMutation({
        mutationFn: ({ id }: { id: string; status: number }) => api.claimDesign(id),
        onSuccess: (_data, variables) => {
            invalidateDesignQueries(queryClient);
            setNotice({
                message:
                    variables.status === 0
                        ? 'Desain diambil. Status berubah menjadi Sedang Desain.'
                        : 'Desain diambil. Pesanan kini terkunci untuk Anda.',
                tone: 'success',
            });
        },
        onError: (error) => {
            void queryClient.invalidateQueries({ queryKey: ['design'] });
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    const release = useMutation({
        mutationFn: (item: DesignQueueItem) => api.releaseDesign(item.id),
        onSuccess: (_data, item) => {
            invalidateDesignQueries(queryClient);
            setNotice({
                message: item.design_status === 2
                    ? 'Persetujuan desain dibatalkan. Pesanan kembali ke antrean menunggu desain.'
                    : 'Klaim desain dilepas. Pesanan kembali ke antrean.',
                tone: 'success',
            });
        },
        onError: (error) => {
            void queryClient.invalidateQueries({ queryKey: ['design'] });
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
        onSettled: () => setReleaseTarget(null),
    });

    const renderActions = (item: DesignQueueItem): RowAction[] => {
        const isClaimant = Boolean(user && item.designer && item.designer.id === user.id);
        const claimed = item.designer_id != null;
        const lockedByOther = isDesigner && claimed && !isClaimant;
        const label = itemLabel(item);
        const accAction =
            item.design_status === 1 && item.customer_phone
                ? whatsAppRowAction({
                      phone: item.customer_phone,
                      message: waDesignAccMessage({
                          invoiceNumber: item.invoice_number ?? '',
                          customerName: item.customer_name ?? '',
                          productName: item.product_name ?? item.file_name,
                      }),
                      label: 'ACC Desain',
                      key: 'acc-desain',
                  })
                : null;

        return [
            ...(isDesigner && !lockedByOther && !isClaimant
                && (item.design_status === 0 || item.design_status === 1)
                ? [
                      {
                          key: 'ambil-desain',
                          label: 'Ambil Desain',
                          ariaLabel: `Ambil desain ${label}`,
                          icon: Hand,
                          loading: claim.isPending && claim.variables?.id === item.id,
                          onSelect: () => claim.mutate({ id: item.id, status: item.design_status }),
                      },
                  ]
                : []),
            ...(item.design_status === 0 && !isDesigner
                ? [
                      {
                          key: 'mulai',
                          label: 'Mulai',
                          ariaLabel: `Mulai ${label}`,
                          icon: Play,
                          loading: update.isPending && update.variables?.id === item.id,
                          onSelect: () => update.mutate({ id: item.id, status: 1 }),
                      },
                  ]
                : []),
            ...(item.design_status === 1 && (!isDesigner || isClaimant)
                ? [
                      {
                          key: 'setujui',
                          label: 'Setujui',
                          ariaLabel: `Setujui ${label}`,
                          icon: Check,
                          loading: update.isPending && update.variables?.id === item.id,
                          onSelect: () => update.mutate({ id: item.id, status: 2 }),
                      },
                  ]
                : []),
            ...(item.design_status === 2 && (!isDesigner || isClaimant)
                ? [
                      {
                          key: 'revisi',
                          label: 'Revisi',
                          ariaLabel: `Revisi ${label}`,
                          icon: RotateCcw,
                          onSelect: () => setRevision(item),
                      },
                  ]
                : []),
            ...(claimed && (!isDesigner || (isClaimant && item.status === 0 && item.design_status === 1))
                ? [
                      {
                          key: 'lepas',
                          label: 'Lepas',
                          ariaLabel: `Lepas ${label}`,
                          icon: Unlink,
                          destructive: true,
                          loading: release.isPending && releaseTarget?.id === item.id,
                          onSelect: () => {
                              setReleaseTarget(item);
                              setReleaseDialogOpen(true);
                          },
                      },
                  ]
                : []),
            ...(accAction ? [accAction] : []),
        ];
    };

    const columns: Array<ResourceColumn<DesignQueueItem>> = [
        {
            header: 'Invoice',
            className: 'font-medium break-all sm:whitespace-nowrap',
            cell: (item) => (
                <>
                    {item.invoice_number ?? '-'}
                    {item.invoice_designer?.name ? (
                        <span className="text-on-surface-variant mt-1 hidden text-xs lg:block">
                            Diinput oleh {item.invoice_designer.name}
                        </span>
                    ) : null}
                    {isDesigner && item.designer_id != null
                    && !(user && item.designer && item.designer.id === user.id) ? (
                        <span className="text-on-surface-variant mt-1 block text-xs">
                            Dikerjakan oleh {item.designer?.name ?? 'desainer ini'}
                        </span>
                    ) : null}
                    <span className="text-on-surface-variant mt-1 block text-xs">
                        {item.customer_name ?? '-'}
                    </span>
                    {item.product_name ? (
                        <TruncatedText
                            text={item.product_name}
                            className="mt-1 text-xs lg:hidden"
                        />
                    ) : !item.file_name ? (
                        <span className="mt-1 block text-xs lg:hidden">-</span>
                    ) : null}
                    {item.file_name ? (
                        <div className="mt-1 block lg:hidden">
                            <FileProofCard fileName={item.file_name} compact />
                        </div>
                    ) : null}
                    {item.designer?.name && item.designer.id !== item.invoice_designer?.id ? (
                        <span className="text-on-surface-variant mt-1 block text-xs">
                            Desainer: {item.designer.name}
                        </span>
                    ) : null}
                    {item.invoice_designer?.name ? (
                        <span className="text-on-surface-variant mt-1 block text-xs lg:hidden">
                            Diinput oleh: {item.invoice_designer.name}
                        </span>
                    ) : null}
                    <span className="text-on-surface-variant mt-1 block text-xs tabular-nums lg:hidden">
                        Jml: {formatQuantity(item.quantity)}
                    </span>
                    <span className="mt-1 flex flex-wrap items-center gap-2 lg:hidden">
                        <PriorityBadge priority={item.priority} />
                        <InvoiceStatusBadge status={item.invoice_status ?? 0} />
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs whitespace-nowrap lg:hidden">
                        Tenggat: {formatDate(item.effective_deadline ?? item.deadline ?? '-')}
                    </span>
                    <span className="mt-1 block lg:hidden">
                        <DesignStatusBadge status={item.design_status} />
                    </span>
                </>
            ),
        },
        {
            header: 'Item',
            className: 'hidden xl:table-cell',
            cell: (item) => (
                <>
                    {item.product_name ? (
                        <TruncatedText text={item.product_name} className="max-w-[10rem]" />
                    ) : null}
                    {item.file_name ? (
                        <FileProofCard fileName={item.file_name} compact />
                    ) : null}
                    {!item.product_name && !item.file_name ? '-' : null}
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
            cell: (item) => formatDate(item.effective_deadline ?? item.deadline ?? '-'),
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
                density="compact"
                eyebrow="Desainer"
                title="Antrean Desain"
                heading="Pekerjaan desain"
                description="Antrean desain diurutkan berdasarkan prioritas dan tenggat."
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
                rowLabel={(item) => itemLabel(item)}
                cardBreakpoint="lg"
                cardActions={
                    <FilterGrid className="sm:grid-cols-2">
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
                        <SearchInput
                            label="Cari invoice, pelanggan, atau file"
                            placeholder="Nomor invoice, nama, atau file..."
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </FilterGrid>
                }
                emptyMessage={
                    statusFilter !== '' || trimmedSearch !== ''
                        ? 'Belum ada pekerjaan desain yang cocok.'
                        : 'Belum ada pekerjaan desain dalam antrean.'
                }
            />

            <ConfirmDialog
                open={releaseDialogOpen}
                onClose={() => setReleaseDialogOpen(false)}
                onConfirm={() => {
                    const item = releaseTarget;
                    setReleaseDialogOpen(false);
                    if (item) {
                        release.mutate(item);
                    }
                }}
                title="Lepas desain?"
                description={releaseTarget ? releaseDescription(releaseTarget, releaseTarget.designer) : undefined}
                confirmLabel="Lepas"
                loading={release.isPending}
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
