import { useQuery } from '@tanstack/react-query';
import { Fragment, useState, type ReactNode } from 'react';
import { useNavigate, useParams } from 'react-router';

import { api } from '../../api/queries';
import { Button } from '../../components/ui/Button';
import { Spinner } from '../../components/ui/Spinner';
import { formatDate, formatDateTime } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { priorityLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import {
    RECEIPT_COLUMNS,
    resolveReceiptSettings,
    type ReceiptSettings,
} from '../../lib/receiptSettings';
import {
    cancellationSummary,
    deliveryFeeRow,
    latestPayment,
    receiptItemRows,
    receiptItemSpec,
    receiptPaymentRows,
    receiptStatusStamp,
    receiptTotals,
    showInputter,
} from '../../lib/receipt';
import { Code128Barcode } from './Code128Barcode';

const articleWidthClasses: Record<ReceiptSettings['paper_width'], string> = {
    '80mm': 'w-[80mm] text-[11px] leading-snug',
    '58mm': 'w-[58mm] text-[10.5px] leading-tight',
};

const logoWidthClasses: Record<ReceiptSettings['paper_width'], string> = {
    '80mm': 'w-[55mm]',
    '58mm': 'w-[40mm]',
};

const headerWidthClasses: Record<ReceiptSettings['paper_width'], string> = {
    '80mm': 'max-w-[80mm]',
    '58mm': 'max-w-[58mm]',
};

function renderFormula(formula: string): ReactNode {
    const tokens = formula.split(' ');
    const groups: Array<{ text: string; nowrap: boolean }> = [];

    for (let index = 0; index < tokens.length;) {
        const token = tokens[index];
        const next = tokens[index + 1];

        if (token === 'Rp' && next !== undefined) {
            let text = `Rp ${next}`;
            index += 2;

            if (tokens[index] === '(Harga' && tokens[index + 1] === 'grosir)') {
                text += ' (Harga grosir)';
                index += 2;
            }

            groups.push({ text, nowrap: true });
            continue;
        }

        if (token === '(Harga' && next === 'grosir)') {
            groups.push({ text: '(Harga grosir)', nowrap: true });
            index += 2;
            continue;
        }

        groups.push({ text: token ?? '', nowrap: false });
        index += 1;
    }

    return groups.map((group, groupIndex) => (
        <Fragment key={`${group.text}-${groupIndex}`}>
            {groupIndex > 0 ? ' ' : null}
            {group.nowrap ? <span className="whitespace-nowrap">{group.text}</span> : group.text}
        </Fragment>
    ));
}

export function ReceiptPage() {
    const { id = '' } = useParams();
    const navigate = useNavigate();
    const [previewWidth, setPreviewWidth] = useState<ReceiptSettings['paper_width'] | null>(null);
    const query = useQuery({ queryKey: ['invoice', 'receipt', id], queryFn: () => api.receipt(id) });
    const invoice = query.data?.invoice;

    if (query.isLoading) {
        return (
            <div className="flex min-h-screen items-center justify-center">
                <Spinner className="text-print-magenta h-6 w-6" />
            </div>
        );
    }

    if (query.isError || !invoice) {
        return (
            <div className="p-8">
                <p>Tidak dapat memuat nota.</p>
                {query.error != null ? <p className="mt-2">{errorMessage(query.error)}</p> : null}
                <div className="mt-4 flex gap-2">
                    <Button onClick={() => void query.refetch()}>Coba lagi</Button>
                    <Button variant="secondary" onClick={() => navigate(-1)}>
                        Kembali
                    </Button>
                </div>
            </div>
        );
    }

    const orders = invoice.orders ?? [];
    const totals = receiptTotals(invoice);
    const payment = latestPayment(invoice);
    const settings = resolveReceiptSettings(invoice.branch?.receipt_settings);
    const paperWidth = previewWidth ?? settings.paper_width;
    const deliveryFee = deliveryFeeRow(invoice);
    const deliveryCourier = invoice.delivery_courier?.trim() ?? '';
    const deliveryTrackingNumber = invoice.delivery_tracking_number?.trim() ?? '';
    const cancellationLines = invoice.status === 3 ? cancellationSummary(invoice) : [];
    const paymentRows = receiptPaymentRows(invoice);
    const customerPhone = invoice.customer?.phone?.trim() ?? '';
    const showInputterLine = showInputter(invoice, payment) && invoice.designer?.name;

    return (
        <main className="print-backdrop min-h-screen p-4 text-white sm:p-6 print:min-h-0 print:p-0">
            <h1 className="sr-only">Nota</h1>
            <div
                className={`no-print mx-auto mb-4 flex ${headerWidthClasses[paperWidth]} flex-wrap items-center justify-between gap-2`}
            >
                <div className="flex flex-wrap items-center gap-2">
                    <span className="inline-flex min-h-10 items-center rounded-button border border-control-border bg-surface px-3 text-label-md font-semibold text-on-surface">
                        Kertas {paperWidth}
                    </span>
                    <Button
                        size="sm"
                        variant={paperWidth === '80mm' ? 'primary' : 'secondary'}
                        aria-label="Pratinjau 80mm"
                        aria-pressed={paperWidth === '80mm'}
                        onClick={() => setPreviewWidth('80mm')}
                    >
                        80mm
                    </Button>
                    <Button
                        size="sm"
                        variant={paperWidth === '58mm' ? 'primary' : 'secondary'}
                        aria-label="Pratinjau 58mm"
                        aria-pressed={paperWidth === '58mm'}
                        onClick={() => setPreviewWidth('58mm')}
                    >
                        58mm
                    </Button>
                </div>
                <div className="flex gap-2">
                    <Button variant="secondary" onClick={() => navigate(-1)}>
                        Kembali
                    </Button>
                    <Button onClick={() => window.print()}>Cetak nota</Button>
                </div>
            </div>

            <article
                data-columns={RECEIPT_COLUMNS[paperWidth]}
                className={`receipt-sheet ${paperWidth === '58mm' ? 'receipt-thermal-58mm receipt-58mm' : 'receipt-thermal-80mm'} mx-auto ${articleWidthClasses[paperWidth]} break-words bg-white ${paperWidth === '58mm' ? 'p-1.5' : 'p-2'} font-mono text-black shadow-2xl print-color-exact print:shadow-none`}
            >
                <style>{`@media print { @page { size: ${paperWidth} auto; margin: 2mm; } }`}</style>
                <header className="text-center">
                    <img
                        src="/images/logo-alja-print.png"
                        alt="Alja Digital Printing"
                        className={`mx-auto ${logoWidthClasses[paperWidth]}`}
                    />
                    {invoice.branch?.name ? <p className="mt-1">{invoice.branch.name}</p> : null}
                    {invoice.branch?.address ? <p>{invoice.branch.address}</p> : null}
                    {invoice.branch?.phone ? <p>{invoice.branch.phone}</p> : null}
                    {settings.header_note ? <p>{settings.header_note}</p> : null}
                </header>

                <div className="my-2 border-y border-dashed border-black py-1.5">
                    <p>{`No. Nota  : ${invoice.invoice_number}`}</p>
                    <p>{`Tgl. Pesan: ${formatDateTime(invoice.created_date)}`}</p>
                    <p>{`Pelanggan : ${invoice.customer?.name ?? '-'}${customerPhone ? ` (${customerPhone})` : ''}`}</p>
                    {invoice.deadline ? <p>{`Tenggat   : ${formatDate(invoice.deadline)}`}</p> : null}
                    {invoice.priority !== 1 ? <p>{`Prioritas : ${priorityLabel(invoice.priority)}`}</p> : null}
                    {invoice.delivery_method === 'delivery'
                        && (deliveryCourier !== '' || deliveryTrackingNumber !== '') ? (
                        <>
                            {deliveryCourier ? <p>Pengiriman: {deliveryCourier}</p> : null}
                            {deliveryTrackingNumber ? <p>Resi: {deliveryTrackingNumber}</p> : null}
                        </>
                    ) : null}
                </div>

                {invoice.status === 3 ? (
                    <>
                        <p
                            data-testid="cancelled-banner"
                            className="my-2 border-2 border-black py-2 text-center text-base font-bold tracking-[0.2em]"
                        >
                            DIBATALKAN
                        </p>
                        {cancellationLines.length > 0 ? (
                            <div data-testid="cancellation-summary" className="my-2 space-y-0.5">
                                {cancellationLines.map((line) => (
                                    <p key={line}>{line}</p>
                                ))}
                            </div>
                        ) : null}
                    </>
                ) : null}

                <section>
                    <p className="font-semibold">{`RINCIAN PESANAN (${orders.length} Item)`}</p>
                    {orders.length === 0 ? (
                        <p className="py-1 text-center">Belum ada item.</p>
                    ) : (
                        <ul className="space-y-2">
                            {orders.map((order, index) => {
                                const spec = receiptItemSpec(order);
                                const rows = receiptItemRows(order);

                                return (
                                    <li
                                        key={order.id}
                                        className={
                                            index < orders.length - 1
                                                ? 'break-words border-b border-dashed border-black pb-2'
                                                : 'break-words'
                                        }
                                    >
                                        <p className="font-semibold">
                                            {`${index + 1}. ${order.product ?? order.material ?? 'Item'}`}
                                        </p>
                                        {spec ? <p>{spec}</p> : null}
                                        {rows.map((row, rowIndex) => {
                                            if (row.formula) {
                                                return (
                                                    <div key={`${row.label}-${rowIndex}`}>
                                                        <p>{row.label}</p>
                                                        <p className="flex flex-wrap justify-between gap-2 pl-2 tabular-nums">
                                                            <span className="min-w-0">{renderFormula(row.formula)}</span>
                                                            <span className="ml-auto text-right whitespace-nowrap tabular-nums">
                                                                {row.amount}
                                                            </span>
                                                        </p>
                                                    </div>
                                                );
                                            }

                                            if (row.amount !== undefined) {
                                                return (
                                                    <p
                                                        key={`${row.label}-${rowIndex}`}
                                                        className="flex justify-between gap-2 tabular-nums"
                                                    >
                                                        <span>{row.label}</span>
                                                        <span className="text-right whitespace-nowrap">
                                                            {row.amount}
                                                        </span>
                                                    </p>
                                                );
                                            }

                                            return <p key={`${row.label}-${rowIndex}`}>{row.label}</p>;
                                        })}
                                        {order.notes ? <p>Catatan: {order.notes}</p> : null}
                                        {order.subtotal ? (
                                            <p className="flex justify-between gap-2 tabular-nums">
                                                <span className="font-semibold">Subtotal item</span>
                                                <span className="text-right whitespace-nowrap font-semibold">
                                                    {formatMoney(order.subtotal)}
                                                </span>
                                            </p>
                                        ) : null}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </section>

                <div className="mt-2 space-y-0.5 border-t border-dashed border-black pt-2">
                    {Number(invoice.discount) > 0 || totals.priorityFee !== null || deliveryFee !== null ? (
                        <p className="flex justify-between gap-2">
                            <span>Harga Jual</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{totals.hargaJual}</span>
                        </p>
                    ) : null}
                    {totals.priorityFee !== null && totals.priorityLabel !== null ? (
                        <p className="flex justify-between gap-2">
                            <span>{totals.priorityLabel}</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{totals.priorityFee}</span>
                        </p>
                    ) : null}
                    {deliveryFee !== null ? (
                        <p className="flex justify-between gap-2">
                            <span>{deliveryFee.label}</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{deliveryFee.amount}</span>
                        </p>
                    ) : null}
                    {Number(invoice.discount) > 0 ? (
                        <p className="flex justify-between gap-2">
                            <span>Diskon</span>
                            <span className="text-right whitespace-nowrap tabular-nums">-{totals.diskon}</span>
                        </p>
                    ) : null}
                    <p
                        className={`flex justify-between gap-2 border-y-2 border-black py-1 font-bold${paperWidth === '80mm' ? ' text-xs' : ''}`}
                    >
                        <span>TOTAL</span>
                        <span className="text-right whitespace-nowrap tabular-nums">{totals.total}</span>
                    </p>
                    {paymentRows.map((row, index) => (
                        row.detail ? (
                            <div key={`${row.label}-${index}`}>
                                <p>{row.label}</p>
                                <p className="flex flex-wrap justify-between gap-2 pl-2 tabular-nums">
                                    <span className="min-w-0">{row.detail}</span>
                                    <span className="ml-auto text-right whitespace-nowrap tabular-nums">{row.amount}</span>
                                </p>
                            </div>
                        ) : (
                            <p key={`${row.label}-${index}`} className="flex justify-between gap-2">
                                <span>{row.label}</span>
                                <span className="text-right whitespace-nowrap tabular-nums">{row.amount}</span>
                            </p>
                        )
                    ))}
                    {paymentRows.length === 0 && invoice.status !== 3 ? <p>Belum ada pembayaran.</p> : null}
                    {Number(invoice.accounts_receivable) > 0 && invoice.status !== 3 ? (
                        <p className="flex justify-between gap-2 font-bold">
                            <span>Sisa Tagihan</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{totals.sisa}</span>
                        </p>
                    ) : null}
                </div>

                <p
                    data-testid="receipt-status-stamp"
                    className="mt-2 border border-black py-1 text-center font-bold tracking-wider"
                >
                    {receiptStatusStamp(invoice.status)}
                </p>

                {settings.payment_info !== null && (invoice.status === 0 || invoice.status === 1) ? (
                    <div
                        data-testid="payment-info"
                        className="mt-2 border border-dashed border-black p-2 whitespace-pre-line"
                    >
                        {settings.payment_info}
                    </div>
                ) : null}

                {payment || showInputterLine ? (
                    <div data-testid="receipt-staff" className="mt-2 border-t border-dashed border-black pt-2">
                        {payment ? <p>Kasir: {payment.cashier_name}</p> : null}
                        {showInputterLine ? <p>Diinput oleh: {invoice.designer?.name}</p> : null}
                    </div>
                ) : null}

                <footer className="mt-3 border-t border-dashed border-black pt-2 text-center">
                    <div className="mt-1 text-left">
                        <p className="font-semibold">Syarat &amp; Ketentuan:</p>
                        {settings.terms.map((term, index) => (
                            <p key={`${index}-${term}`}>{term}</p>
                        ))}
                    </div>
                    <p className="mt-1">{settings.footer}</p>
                </footer>
                <div className="receipt-barcode-wrap mt-2 border-t border-dashed border-black pt-2 text-center">
                    <Code128Barcode
                        value={invoice.invoice_number}
                        className={
                            paperWidth === '58mm'
                                ? 'mx-auto h-[10mm] w-full max-w-[48mm]'
                                : 'mx-auto h-[10mm] w-full max-w-[68mm]'
                        }
                    />
                </div>
            </article>
        </main>
    );
}
