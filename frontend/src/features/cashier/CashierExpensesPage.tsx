import { useState } from 'react';

import { api } from '../../api/queries';
import type { Expense } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Badge } from '../../components/ui/Badge';
import { Toast } from '../../components/ui/Toast';
import { formatDate } from '../../lib/dates';
import { expenseCategoryLabel, paymentMethodLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';
import { EXPENSE_CATEGORIES, ExpenseForm } from '../expenses/ExpenseForm';

export function CashierExpensesPage() {
    const [notice, setNotice] = useState<string | null>(null);

    const columns: Array<ResourceColumn<Expense>> = [
        {
            header: 'Tanggal',
            sortKey: 'incurred_at',
            className: 'whitespace-nowrap',
            cell: (expense) => (
                <>
                    <span className="flex flex-wrap items-center gap-2">
                        {formatDate(expense.incurred_at)}
                        {expense.voided_at !== null ? (
                            <Badge tone="danger">Dibatalkan</Badge>
                        ) : null}
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs lg:hidden">
                        {expenseCategoryLabel(expense.category)}
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs lg:hidden">
                        {paymentMethodLabel(expense.payment_method)}
                    </span>
                    <span className="text-on-surface-variant mt-1 block text-xs lg:hidden">
                        {expense.description ?? '-'}
                    </span>
                </>
            ),
        },
        {
            header: 'Metode',
            sortKey: 'payment_method',
            className: 'hidden lg:table-cell',
            cell: (expense) => paymentMethodLabel(expense.payment_method),
        },
        {
            header: 'Kategori',
            sortKey: 'category',
            className: 'hidden lg:table-cell',
            cell: (expense) => expenseCategoryLabel(expense.category),
        },
        {
            header: 'Deskripsi',
            sortKey: 'description',
            className: 'hidden lg:table-cell',
            cell: (expense) => expense.description ?? '-',
        },
        {
            header: 'Jumlah',
            sortKey: 'amount',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (expense) => formatMoney(expense.amount),
        },
    ];

    return (
        <div className="space-y-6">
            <ResourceTable
                eyebrow="Kasir"
                title="Pengeluaran"
                description="Catat pengeluaran cabang dan tinjau daftarnya."
                queryKey={['expenses']}
                queryFn={({ page, sort, direction }) => api.expenses({ page, sort, direction })}
                columns={columns}
                cardBreakpoint="lg"
                cardActions={
                    <ExpenseForm
                        categories={EXPENSE_CATEGORIES}
                        paymentMethods={['Cash']}
                        onSaved={() => setNotice('Pengeluaran dicatat.')}
                    />
                }
                emptyMessage="Belum ada pengeluaran."
            />

            {notice ? <Toast message={notice} onClose={() => setNotice(null)} /> : null}
        </div>
    );
}
