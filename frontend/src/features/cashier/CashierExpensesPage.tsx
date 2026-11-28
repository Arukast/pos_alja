import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Expense } from '../../api/types';
import { ResourceTable, type ResourceColumn } from '../../components/ResourceTable';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { Toast } from '../../components/ui/Toast';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatDate, todayIso } from '../../lib/dates';
import { expenseTypeLabel } from '../../lib/labels';
import { formatMoney } from '../../lib/money';

export function CashierExpensesPage() {
    const queryClient = useQueryClient();
    const [form, setForm] = useState({
        amount: '',
        type: 'laba',
        category: 'Operasional',
        description: '',
        incurred_at: todayIso(),
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const create = useMutation({
        mutationFn: () =>
            api.createExpense({
                ...form,
                amount: Number(form.amount),
            }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['expenses'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setForm({ ...form, amount: '', description: '' });
            setErrors({});
            setNotice('Pengeluaran dicatat.');
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setNotice(errorMessage(error));
        },
    });

    const columns: Array<ResourceColumn<Expense>> = [
        {
            header: 'Tanggal',
            sortKey: 'incurred_at',
            className: 'whitespace-nowrap',
            cell: (expense) => formatDate(expense.incurred_at),
        },
        { header: 'Tipe', sortKey: 'type', cell: (expense) => expenseTypeLabel(expense.type) },
        {
            header: 'Kategori',
            sortKey: 'category',
            className: 'hidden sm:table-cell',
            cell: (expense) => expense.category,
        },
        {
            header: 'Deskripsi',
            sortKey: 'description',
            className: 'hidden sm:table-cell',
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
                cardActions={
                    <div className="w-full space-y-3">
                        <div className="grid gap-3 sm:grid-cols-4">
                            <Input
                                label="Jumlah"
                                type="number"
                                min="0"
                                value={form.amount}
                                error={errors.amount}
                                onChange={(event) => setForm({ ...form, amount: event.target.value })}
                            />
                            <Select
                                label="Tipe"
                                value={form.type}
                                onChange={(event) => setForm({ ...form, type: event.target.value })}
                            >
                                <option value="laba">Laba</option>
                                <option value="modal">Modal</option>
                            </Select>
                            <Input
                                label="Kategori"
                                value={form.category}
                                error={errors.category}
                                onChange={(event) => setForm({ ...form, category: event.target.value })}
                            />
                            <Input
                                label="Tanggal"
                                type="date"
                                value={form.incurred_at}
                                error={errors.incurred_at}
                                onChange={(event) =>
                                    setForm({ ...form, incurred_at: event.target.value })
                                }
                            />
                        </div>
                        <Input
                            label="Deskripsi"
                            value={form.description}
                            error={errors.description}
                            onChange={(event) => setForm({ ...form, description: event.target.value })}
                        />
                        <Button loading={create.isPending} onClick={() => create.mutate()}>
                            Catat Pengeluaran
                        </Button>
                    </div>
                }
                emptyMessage="Belum ada pengeluaran."
            />

            {notice ? <Toast message={notice} onClose={() => setNotice(null)} /> : null}
        </div>
    );
}
