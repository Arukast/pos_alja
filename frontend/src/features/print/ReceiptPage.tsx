import { useQuery } from '@tanstack/react-query';
import { useNavigate, useParams } from 'react-router';

import { api } from '../../api/queries';
import { PrintHeader } from '../../components/PrintHeader';
import { Button } from '../../components/ui/Button';
import { Spinner } from '../../components/ui/Spinner';
import { formatDateTime } from '../../lib/dates';
import { paymentMethodLabel, paymentTypeLabel } from '../../lib/labels';
import { formatMoney, formatQuantity } from '../../lib/money';
import {
    itemDimensionLabel,
    latestPayment,
    receiptStatusLabel,
    receiptTotals,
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
                    <PrintHeader className="justify-center" />
                    {invoice.branch?.name ? <p className="mt-1">{invoice.branch.name}</p> : null}
                    {invoice.branch?.address ? <p>{invoice.branch.address}</p> : null}
                    {invoice.branch?.phone ? <p>{invoice.branch.phone}</p> : null}
                </header>

                <div className="my-2 border-y border-dashed border-black py-1.5">
                    <p>Invoice: {invoice.invoice_number}</p>
                    <p>Tanggal: {formatDateTime(invoice.created_date)}</p>
                    <p>Pelanggan: {invoice.customer?.name ?? '-'}</p>
                </div>

                <section>
                    <p className="font-semibold">ITEM</p>
                    {orders.length === 0 ? (
                        <p className="py-1 text-center">Belum ada item.</p>
                    ) : (
                        <ul className="space-y-2">
                            {orders.map((order) => {
                                const primary = order.product ?? order.material ?? 'Item';

                                return (
                                    <li key={order.id} className="break-words">
                                        <p className="font-semibold">{primary}</p>
                                        {order.material && order.material !== primary ? (
                                            <p>{order.material}</p>
                                        ) : null}
                                        <p>{itemDimensionLabel(order)}</p>
                                        {order.attribute_names && order.attribute_names.length > 0 ? (
                                            <p>{order.attribute_names.join(', ')}</p>
                                        ) : null}
                                        {order.notes ? <p>Catatan: {order.notes}</p> : null}
                                        {order.file_name ? (
                                            <p className="text-[9px] text-black/70">{order.file_name}</p>
                                        ) : null}
                                        {order.unit_price != null && order.subtotal != null ? (
                                            <p className="flex justify-between gap-2 tabular-nums">
                                                <span>
                                                    {formatQuantity(order.quantity)} x {formatMoney(order.unit_price)}
                                                </span>
                                                <span className="text-right whitespace-nowrap">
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
                    <p className="flex justify-between gap-2">
                        <span>Harga Jual</span>
                        <span className="text-right whitespace-nowrap tabular-nums">{totals.hargaJual}</span>
                    </p>
                    <p className="flex justify-between gap-2">
                        <span>Diskon</span>
                        <span className="text-right whitespace-nowrap tabular-nums">{totals.diskon}</span>
                    </p>
                    <p className="flex justify-between gap-2">
                        <span>Total</span>
                        <span className="text-right whitespace-nowrap tabular-nums">{totals.total}</span>
                    </p>
                    {Number(invoice.dp_amount) > 0 ? (
                        <p className="flex justify-between gap-2">
                            <span>DP</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{totals.dp}</span>
                        </p>
                    ) : null}
                    {Number(invoice.accounts_receivable) > 0 ? (
                        <p className="flex justify-between gap-2">
                            <span>Sisa</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{totals.sisa}</span>
                        </p>
                    ) : null}
                    {tendered ? (
                        <p className="flex justify-between gap-2">
                            <span>{tendered.label}</span>
                            <span className="text-right whitespace-nowrap tabular-nums">{tendered.amount}</span>
                        </p>
                    ) : null}
                    {tendered?.change != null ? (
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
                                Pembayaran: {paymentMethodLabel(payment.payment_method)} .{' '}
                                {paymentTypeLabel(payment.type)}
                            </p>
                            <p>Kasir: {payment.cashier_name}</p>
                            <p>Waktu: {formatDateTime(payment.created_at)}</p>
                        </>
                    ) : (
                        <p>Belum ada pembayaran.</p>
                    )}
                    {invoice.designer?.name ? <p>Diinput oleh: {invoice.designer.name}</p> : null}
                </div>

                <footer className="mt-3 border-t border-dashed border-black pt-2 text-center">
                    <p className="font-semibold">Status: {receiptStatusLabel(invoice.status)}</p>
                    <p className="mt-1">Terima kasih atas pesanan Anda.</p>
                    <p>Barang yang sudah dibeli tidak dapat dikembalikan.</p>
                    <p>DP tidak dapat dikembalikan.</p>
                    <p>Harap tunjukkan nota ini saat pengambilan.</p>
                </footer>
            </article>
        </main>
    );
}
