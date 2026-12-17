import { useQuery } from '@tanstack/react-query';
import { useNavigate, useParams } from 'react-router';

import { api } from '../../api/queries';
import { Button } from '../../components/ui/Button';
import { Spinner } from '../../components/ui/Spinner';
import { formatDateTime } from '../../lib/dates';
import { paymentMethodLabel, paymentTypeLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import {
    RECEIPT_COLUMNS,
    resolveReceiptSettings,
    type ReceiptSettings,
} from '../../lib/receiptSettings';
import {
    attributeLine,
    attributePriceRows,
    basePriceRow,
    billingLine,
    cancellationSummary,
    deliveryFeeRow,
    designFeeRow,
    downPaymentLabel,
    latestPayment,
    materialLine,
    pelunasanAmount,
    receiptStatusLabel,
    receiptTotals,
    sameFormattedTime,
    setupFeeRow,
    showInputter,
    specV2Line,
    tenderedAndChange,
} from '../../lib/receipt';
import { Code128Barcode } from './Code128Barcode';

const articleWidthClasses: Record<ReceiptSettings['paper_width'], string> = {
    '80mm': 'w-[80mm] text-[11px]',
    '58mm': 'w-[58mm] text-[11px]',
};

const logoWidthClasses: Record<ReceiptSettings['paper_width'], string> = {
    '80mm': 'w-[55mm]',
    '58mm': 'w-[40mm]',
};

const headerWidthClasses: Record<ReceiptSettings['paper_width'], string> = {
    '80mm': 'max-w-[80mm]',
    '58mm': 'max-w-[58mm]',
};

export function ReceiptPage() {
    const { id = '' } = useParams();
    const navigate = useNavigate();
    const query = useQuery({ queryKey: ['invoice', 'receipt', id], queryFn: () => api.receipt(id) });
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
                <p>Tidak dapat memuat nota.</p>
                <Button className="mt-4" onClick={() => navigate(-1)}>
                    Kembali
                </Button>
            </div>
        );
    }

    const orders = invoice.orders ?? [];
    const totals = receiptTotals(invoice);
    const payment = latestPayment(invoice);
    const tendered = tenderedAndChange(invoice);
    const settings = resolveReceiptSettings(invoice.branch?.receipt_settings);
    const deliveryFee = deliveryFeeRow(invoice);
    const deliveryCourier = invoice.delivery_courier?.trim() ?? '';
    const deliveryTrackingNumber = invoice.delivery_tracking_number?.trim() ?? '';
    const cancellationLines = invoice.status === 3 ? cancellationSummary(invoice) : [];

    return (
        <main className="print-backdrop min-h-screen p-4 text-white sm:p-6 print:min-h-0 print:p-0">
            <h1 className="sr-only">Nota</h1>
            <div
                className={`no-print mx-auto mb-4 flex ${headerWidthClasses[settings.paper_width]} justify-end gap-2`}
            >
                <Button variant="secondary" onClick={() => navigate(-1)}>
                    Kembali
                </Button>
                <Button onClick={() => window.print()}>Cetak nota</Button>
            </div>

            <article
                data-columns={RECEIPT_COLUMNS[settings.paper_width]}
                className={`receipt-sheet ${settings.paper_width === '58mm' ? 'receipt-thermal-58mm receipt-58mm' : 'receipt-thermal-80mm'} mx-auto ${articleWidthClasses[settings.paper_width]} break-words bg-white p-2 font-mono leading-snug text-black shadow-2xl print-color-exact print:shadow-none`}
            >
                <style>{`@media print { @page { size: ${settings.paper_width} auto; margin: 2mm; } }`}</style>
                <header className="text-center">
                    <img
                        src="/images/logo-alja-print.png"
                        alt="Alja Digital Printing"
                        className={`mx-auto ${logoWidthClasses[settings.paper_width]}`}
                    />
                    {invoice.branch?.name ? <p className="mt-1">{invoice.branch.name}</p> : null}
                    {invoice.branch?.address ? <p>{invoice.branch.address}</p> : null}
                    {invoice.branch?.phone ? <p>{invoice.branch.phone}</p> : null}
                    {settings.header_note ? <p>{settings.header_note}</p> : null}
                </header>

                <div className="my-2 border-y border-dashed border-black py-1.5">
                    <p>Invoice: {invoice.invoice_number}</p>
                    <p>Tgl. Pesan: {formatDateTime(invoice.created_date)}</p>
                    <p>Pelanggan: {invoice.customer?.name ?? '-'}</p>
                </div>

                {invoice.delivery_method === 'delivery'
                    && (deliveryCourier !== '' || deliveryTrackingNumber !== '') ? (
                    <div className="mb-2 space-y-0.5">
                        {deliveryCourier ? <p>Pengiriman: {deliveryCourier}</p> : null}
                        {deliveryTrackingNumber ? <p>Resi: {deliveryTrackingNumber}</p> : null}
                    </div>
                ) : null}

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
                    <p className="font-semibold">ITEM</p>
                    {orders.length === 0 ? (
                        <p className="py-1 text-center">Belum ada item.</p>
                    ) : (
                        <ul className="space-y-2">
                            {orders.map((order) => {
                                const primary = order.product ?? order.material ?? 'Item';
                                const material = materialLine(order, Boolean(order.product));
                                const attributes = attributeLine(order);
                                const v2Spec = specV2Line(order);
                                const baseRow = basePriceRow(order);
                                const attributeRows = attributePriceRows(order);
                                const designFee = designFeeRow(order);
                                const setupFee = setupFeeRow(order);
                                const billing = billingLine(order);

                                return (
                                    <li key={order.id} className="break-words">
                                        <p className="font-semibold">{primary}</p>
                                        {material ? <p>{material}</p> : null}
                                        {v2Spec ? <p>{v2Spec}</p> : null}
                                        {baseRow ? (
                                            <p className="flex justify-between gap-2 tabular-nums">
                                                <span>{baseRow.label}</span>
                                                <span className="text-right whitespace-nowrap">{baseRow.amount}</span>
                                            </p>
                                        ) : null}
                                        {attributeRows.map((row, index) => (
                                            <p
                                                key={`${row.label}-${index}`}
                                                className="flex justify-between gap-2 tabular-nums"
                                            >
                                                <span>{row.label}</span>
                                                <span className="text-right whitespace-nowrap">{row.amount}</span>
                                            </p>
                                        ))}
                                        {attributeRows.length === 0 && attributes ? <p>{attributes}</p> : null}
                                        {designFee ? (
                                            <p className="flex justify-between gap-2 tabular-nums">
                                                <span>{designFee.label}</span>
                                                <span className="text-right whitespace-nowrap">
                                                    {designFee.amount}
                                                </span>
                                            </p>
                                        ) : null}
                                        {setupFee ? (
                                            <p className="flex justify-between gap-2 tabular-nums">
                                                <span>{setupFee.label}</span>
                                                <span className="text-right whitespace-nowrap">
                                                    {setupFee.amount}
                                                </span>
                                            </p>
                                        ) : null}
                                        {order.notes ? <p>Catatan: {order.notes}</p> : null}
                                        {billing !== null ? (
                                            <p className="flex justify-between gap-2 tabular-nums">
                                                <span>{billing}</span>
                                                <span className="text-right whitespace-nowrap">
                                                    {formatMoney(order.subtotal ?? '0')}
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
                            <span className="text-right whitespace-nowrap tabular-nums">{totals.diskon}</span>
                        </p>
                    ) : null}
                    <p className="flex justify-between gap-2">
                        <span>TOTAL</span>
                        <span className="text-right whitespace-nowrap tabular-nums">{totals.total}</span>
                    </p>
                    {Number(invoice.dp_amount) > 0 ? (
                        <p className="flex justify-between gap-2">
                            <span>{downPaymentLabel(invoice)}</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{totals.dp}</span>
                        </p>
                    ) : null}
                    {Number(invoice.dp_amount) > 0 && Number(invoice.accounts_receivable) === 0 ? (
                        <p className="flex justify-between gap-2">
                            <span>Pelunasan</span>
                            <span className="text-right whitespace-nowrap tabular-nums">
                                {pelunasanAmount(invoice)}
                            </span>
                        </p>
                    ) : null}
                    {Number(invoice.accounts_receivable) > 0 && invoice.status !== 3 ? (
                        <p className="flex justify-between gap-2">
                            <span>Sisa</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{totals.sisa}</span>
                        </p>
                    ) : null}
                    {tendered?.change != null && payment?.change_amount != null && Number(payment.change_amount) > 0 ? (
                        <p className="flex justify-between gap-2">
                            <span>Kembali</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{tendered.change}</span>
                        </p>
                    ) : null}
                </div>

                {settings.payment_info !== null && (invoice.status === 0 || invoice.status === 1) ? (
                    <div
                        data-testid="payment-info"
                        className="mt-2 border border-dashed border-black p-2 whitespace-pre-line"
                    >
                        {settings.payment_info}
                    </div>
                ) : null}

                <div className="mt-2 border-t border-dashed border-black pt-2">
                    {payment ? (
                        <>
                            <p>
                                Pembayaran: {paymentMethodLabel(payment.payment_method)} -{' '}
                                {paymentTypeLabel(payment.type)}
                            </p>
                            <p>Kasir: {payment.cashier_name}</p>
                            {!sameFormattedTime(invoice.created_date, payment.created_at) ? (
                                <p>Waktu Bayar: {formatDateTime(payment.created_at)}</p>
                            ) : null}
                        </>
                    ) : invoice.status !== 3 ? (
                        <p>Belum ada pembayaran.</p>
                    ) : null}
                    {showInputter(invoice, payment) && invoice.designer?.name ? (
                        <p>Diinput oleh: {invoice.designer.name}</p>
                    ) : null}
                </div>

                <footer className="mt-3 border-t border-dashed border-black pt-2 text-center">
                    <p className="font-semibold">Status: {receiptStatusLabel(invoice.status)}</p>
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
                            settings.paper_width === '58mm'
                                ? 'mx-auto h-[10mm] w-full max-w-[48mm]'
                                : 'mx-auto h-[10mm] w-full max-w-[68mm]'
                        }
                    />
                </div>
            </article>
        </main>
    );
}
