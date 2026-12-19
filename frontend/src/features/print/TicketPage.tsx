import { useQuery } from '@tanstack/react-query';
import { useNavigate, useParams } from 'react-router';

import { api } from '../../api/queries';
import { PrintHeader } from '../../components/PrintHeader';
import { Button } from '../../components/ui/Button';
import { Spinner } from '../../components/ui/Spinner';
import { formatDate } from '../../lib/dates';
import { priorityLabel } from '../../lib/labels';
import { formatQuantity } from '../../lib/money';
import { ticketDimensions, ticketFinishingLabels } from '../../lib/ticket';

const productionStages = [
    { status: 0, label: 'Antrean' },
    { status: 1, label: 'Diproses' },
    { status: 2, label: 'Selesai' },
];

const labelClassName = 'text-[10px] font-semibold uppercase tracking-wider';
const cellClassName = 'min-w-0 border-black p-2';
const leftCellClassName = `${cellClassName} border-r border-b`;
const rightCellClassName = `${cellClassName} border-b`;

export function TicketPage() {
    const { id = '' } = useParams();
    const navigate = useNavigate();
    const query = useQuery({ queryKey: ['invoice', 'ticket', id], queryFn: () => api.ticket(id) });
    const invoice = query.data?.invoice;

    if (query.isLoading) {
        return (
            <div className="flex min-h-screen items-center justify-center">
                <Spinner className="text-print-magenta h-6 w-6" />
            </div>
        );
    }

    if (!invoice) {
        return (
            <div className="p-8">
                <p>Tidak dapat memuat tiket pekerjaan.</p>
                <Button className="mt-4" onClick={() => navigate(-1)}>
                    Kembali
                </Button>
            </div>
        );
    }

    const orders = invoice.orders ?? [];
    const stageCounts = productionStages.map((stage) => ({
        ...stage,
        count: orders.filter((order) => order.status === stage.status).length,
    }));

    return (
        <main className="print-backdrop min-h-screen p-4 text-white sm:p-8 print:min-h-0 print:p-0">
            <style>{`@media print { @page { size: A5 portrait; margin: 8mm; } }`}</style>
            <div className="no-print mx-auto mb-4 flex max-w-[148mm] justify-end gap-2">
                <Button variant="secondary" onClick={() => navigate(-1)}>
                    Kembali
                </Button>
                <Button onClick={() => window.print()}>Cetak tiket</Button>
            </div>

            <div className="spk-job-ticket-a5 print-color-exact mx-auto flex min-h-[210mm] w-full max-w-[148mm] flex-col bg-white text-black shadow-2xl">
                <div className="print-brand-stripe-bar print-color-exact" aria-hidden="true" />
                <div className="flex flex-1 flex-col p-6 sm:p-8 print:p-0">
                    <header className="flex flex-wrap items-start justify-between gap-4">
                        <div className="min-w-0">
                            <PrintHeader />
                            <h1 className="mt-2 text-2xl font-extrabold tracking-tight">
                                Tiket Perintah Kerja
                            </h1>
                            <p className="text-sm">{invoice.branch?.name ?? '-'}</p>
                            <span
                                title={`Prioritas ${invoice.priority}`}
                                className="mt-2 inline-flex items-center rounded border border-black px-2 py-0.5 text-[11px] font-bold tracking-wider uppercase"
                            >
                                {priorityLabel(invoice.priority)}
                            </span>
                        </div>
                        <dl className="grid w-full min-w-0 grid-cols-2 border border-black text-sm sm:w-80">
                            <div className={`${cellClassName} col-span-2 border-b`}>
                                <dt className={labelClassName}>Invoice</dt>
                                <dd className="text-2xl font-bold break-words tabular-nums">
                                    {invoice.invoice_number}
                                </dd>
                            </div>
                            <div className={`${cellClassName} border-r`}>
                                <dt className={labelClassName}>Tenggat</dt>
                                <dd className="font-semibold tabular-nums">
                                    {formatDate(invoice.deadline ?? '-')}
                                </dd>
                            </div>
                            <div className={cellClassName}>
                                <dt className={labelClassName}>Dibuat</dt>
                                <dd className="tabular-nums">{formatDate(invoice.created_date)}</dd>
                            </div>
                        </dl>
                    </header>

                    <section className="mt-4 grid grid-cols-1 border border-black text-sm sm:grid-cols-2">
                        <div className={`${cellClassName} border-b sm:border-r sm:border-b-0`}>
                            <p className={labelClassName}>Pelanggan</p>
                            <p className="text-base font-semibold break-words">
                                {invoice.customer?.name ?? '-'}
                            </p>
                            <p className="break-words">{invoice.customer?.phone ?? '-'}</p>
                        </div>
                        <div className={cellClassName}>
                            <p className={labelClassName}>Diinput oleh</p>
                            <p className="text-base font-semibold break-words">
                                {invoice.designer?.name ?? '-'}
                            </p>
                            <p>Sumber: {invoice.source === 1 ? 'Online' : 'Offline'}</p>
                        </div>
                    </section>

                    {orders.length === 0 ? (
                        <div className="mt-6 border border-black p-6 text-center text-sm">
                            Belum ada item.
                        </div>
                    ) : (
                        orders.map((order) => {
                            const finishingLabels = ticketFinishingLabels(order);
                            const notes =
                                (order.notes ?? '').trim() !== '' ? order.notes : null;

                            return (
                                <section
                                    key={order.id}
                                    className="print-avoid-break mt-6 border border-black"
                                >
                                    <div className="flex flex-wrap items-center gap-1.5 border-b border-black px-3 py-2">
                                        <h2 className="min-w-0 font-bold break-words">
                                            {order.product ?? order.file_name ?? '-'}
                                        </h2>
                                        {order.is_outsourced === true ? (
                                            <span className="inline-flex items-center rounded border border-black px-1.5 py-0.5 text-[10px] font-bold tracking-wide uppercase">
                                                Makloon
                                            </span>
                                        ) : null}
                                    </div>
                                    <dl className="grid grid-cols-2 text-sm">
                                        <div className={leftCellClassName}>
                                            <dt className={labelClassName}>Bahan</dt>
                                            <dd className="break-words">{order.material ?? '-'}</dd>
                                        </div>
                                        <div className={rightCellClassName}>
                                            <dt className={labelClassName}>Dimensi</dt>
                                            <dd className="tabular-nums">
                                                {ticketDimensions(order) || '-'}
                                            </dd>
                                        </div>
                                        <div className={leftCellClassName}>
                                            <dt className={labelClassName}>Jml</dt>
                                            <dd className="tabular-nums">
                                                {formatQuantity(order.quantity)}
                                            </dd>
                                        </div>
                                        <div className={rightCellClassName}>
                                            <dt className={labelClassName}>Tenggat</dt>
                                            <dd className="tabular-nums">
                                                {formatDate(
                                                    order.effective_deadline ??
                                                        invoice.deadline ??
                                                        '-',
                                                )}
                                            </dd>
                                        </div>
                                        <div
                                            className={`${cellClassName} col-span-2 border-b`}
                                        >
                                            <dt className={labelClassName}>Finishing</dt>
                                            <dd>
                                                {finishingLabels.length > 0 ? (
                                                    <ul className="flex flex-col gap-1">
                                                        {finishingLabels.map((label) => (
                                                            <li
                                                                key={label}
                                                                className="flex min-w-0 items-center gap-2"
                                                            >
                                                                <span
                                                                    aria-hidden="true"
                                                                    className="inline-block h-3.5 w-3.5 shrink-0 border border-black"
                                                                />
                                                                <span className="min-w-0 break-words">
                                                                    {label}
                                                                </span>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                ) : (
                                                    '-'
                                                )}
                                            </dd>
                                        </div>
                                        <div className={leftCellClassName}>
                                            <dt className={labelClassName}>File</dt>
                                            <dd className="break-all">
                                                {order.file_name?.trim() || '-'}
                                            </dd>
                                        </div>
                                        <div className={rightCellClassName}>
                                            <dt className={labelClassName}>Operator</dt>
                                            <dd className="break-words">
                                                {order.operator?.name ?? '-'}
                                            </dd>
                                        </div>
                                        {notes ? (
                                            <div
                                                className={`${cellClassName} col-span-2 border-t border-black`}
                                            >
                                                <dt className={labelClassName}>Catatan</dt>
                                                <dd className="break-words">{notes}</dd>
                                            </div>
                                        ) : null}
                                    </dl>
                                </section>
                            );
                        })
                    )}

                    <section className="mt-auto flex flex-col gap-4 pt-8 text-sm">
                        <div className="print-avoid-break border border-black">
                            <h2
                                className={`${labelClassName} border-b border-black px-3 py-2`}
                            >
                                Daftar periksa produksi
                            </h2>
                            <ul>
                                {stageCounts.map((stage) => (
                                    <li
                                        key={stage.status}
                                        className="flex items-center justify-between gap-3 border-b border-black px-3 py-2 last:border-b-0"
                                    >
                                        <span className="flex min-w-0 items-center gap-2">
                                            <span
                                                aria-hidden="true"
                                                className="flex h-4 w-4 shrink-0 items-center justify-center rounded-[3px] border border-black text-[11px] leading-none font-bold"
                                            >
                                                {stage.count > 0 ? '✓' : ''}
                                            </span>
                                            <span className="break-words">{stage.label}</span>
                                        </span>
                                        <span className="shrink-0 tabular-nums">
                                            {stage.count} item
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                        <div className="print-avoid-break border border-black">
                            <h2
                                className={`${labelClassName} border-b border-black px-3 py-2`}
                            >
                                Tanda tangan
                            </h2>
                            <div className="grid min-w-0 grid-cols-3 gap-3 p-3">
                                <div className="min-w-0 border border-black p-2">
                                    <p className="font-semibold break-words">Desainer</p>
                                    <div className="mt-10 border-b border-black" />
                                </div>
                                <div className="min-w-0 border border-black p-2">
                                    <p className="font-semibold break-words">Produksi</p>
                                    <div className="mt-10 border-b border-black" />
                                </div>
                                <div className="min-w-0 border border-black p-2">
                                    <p className="font-semibold break-words">Operator</p>
                                    <div className="mt-10 border-b border-black" />
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </main>
    );
}
