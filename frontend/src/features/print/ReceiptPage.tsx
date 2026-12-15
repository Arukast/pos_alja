import { useQuery } from '@tanstack/react-query';
import { useNavigate, useParams } from 'react-router';

import { api } from '../../api/queries';
import { Button } from '../../components/ui/Button';
import { Spinner } from '../../components/ui/Spinner';
import { formatDateTime } from '../../lib/dates';
import { paymentMethodLabel, paymentTypeLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import {
    attributeLine,
    attributePriceRows,
    basePriceRow,
    billingLine,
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

export function ReceiptPage() {
    const { id = '' } = useParams();
    const navigate = useNavigate();
    const query = useQuery({ queryKey: ['invoice', 'receipt', id], queryFn: () => api.receipt(id) });
    const invoice = query.data?.invoice;

    if (query.isLoading) {
        return (
            <div className="flex min-h-screen items-center justify-center">
                <Spinner className="text-brand-primary h-6 w-6" />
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

    return (
        <main className="print-backdrop min-h-screen p-4 text-white sm:p-6 print:min-h-0 print:p-0">
            <h1 className="sr-only">Nota</h1>
            <div className="no-print mx-auto mb-4 flex max-w-[80mm] justify-end gap-2">
                <Button variant="secondary" onClick={() => navigate(-1)}>
                    Kembali
                </Button>
                <Button onClick={() => window.print()}>Cetak nota</Button>
            </div>

            <article className="mx-auto w-[80mm] break-words bg-white p-4 text-[11px] leading-snug text-black shadow-2xl print:shadow-none">
                <style>{`@media print { .no-print { display: none !important; } @page { size: 80mm auto; margin: 0; } }`}</style>
                <header className="text-center">
                    <img
                        src="/images/logo-alja-print.png"
                        alt="Alja Digital Printing"
                        className="mx-auto w-[55mm]"
                    />
                    {invoice.branch?.name ? <p className="mt-1">{invoice.branch.name}</p> : null}
                    {invoice.branch?.address ? <p>{invoice.branch.address}</p> : null}
                    {invoice.branch?.phone ? <p>{invoice.branch.phone}</p> : null}
                </header>

                <div className="my-2 border-y border-dashed border-black py-1.5">
                    <p>Invoice: {invoice.invoice_number}</p>
                    <p>Tgl. Pesan: {formatDateTime(invoice.created_date)}</p>
                    <p>Pelanggan: {invoice.customer?.name ?? '-'}</p>
                </div>

                {invoice.status === 3 ? (
                    <p
                        data-testid="cancelled-banner"
                        className="my-2 border-2 border-black py-2 text-center text-base font-bold tracking-[0.2em]"
                    >
                        DIBATALKAN
                    </p>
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
                    {Number(invoice.discount) > 0 || totals.priorityFee !== null ? (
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
                        <p>1. Pesanan ACC &amp; DP tidak dapat dibatalkan.</p>
                        <p>2. Kesalahan desain/ketik pada file siap cetak di luar tanggung jawab kami.</p>
                        <p>3. Toleransi perbedaan warna layar &amp; cetak.</p>
                        <p>4. Komplain maks. 1x24 jam setelah ambil.</p>
                        <p>5. Batas simpan barang maks. 30 hari.</p>
                        <p>6. Wajib tunjukkan nota saat pengambilan.</p>
                    </div>
                    <p className="mt-1">Terima kasih atas pesanan Anda.</p>
                </footer>
            </article>
        </main>
    );
}
