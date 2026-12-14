import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';

import { api } from '../../api/queries';
import type { Expense } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { todayIso } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { expenseCategoryLabel, paymentMethodLabel } from '../../lib/labels';

/** Mirrors App\Support\ExpenseCategory::VALUES so the server never rejects an offered option. */
export const EXPENSE_CATEGORIES = [
    'Salary',
    'Supplies',
    'Maintenance',
    'Utilities',
    'Office',
    'Rent',
    'Transport',
    'Marketing',
    'Other',
] as const;

export const EXPENSE_PAYMENT_METHODS = ['Cash', 'Transfer', 'QRIS'] as const;

export interface ExpenseFormProps {
    categories: readonly string[];
    paymentMethods?: readonly string[];
    branches?: ReadonlyArray<{ id: string; name: string }>;
    defaultBranchId?: string;
    onSaved?: (expense: Expense) => void;
}

export function ExpenseForm({
    categories,
    paymentMethods,
    branches,
    defaultBranchId,
    onSaved,
}: ExpenseFormProps) {
    const queryClient = useQueryClient();
    const [form, setForm] = useState({
        amount: '',
        category: categories[0] ?? 'Salary',
        payment_method: paymentMethods?.[0] ?? 'Cash',
        description: '',
        incurred_at: todayIso(),
        branch_id: defaultBranchId ?? '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});

    const create = useMutation({
        mutationFn: () =>
            api.createExpense({
                amount: Number(form.amount),
                category: form.category,
                payment_method:
                    paymentMethods && paymentMethods.length > 1 ? form.payment_method : 'Cash',
                description: form.description,
                incurred_at: form.incurred_at,
                ...(branches ? { branch_id: form.branch_id } : {}),
            }),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['expenses'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            void queryClient.invalidateQueries({ queryKey: ['report', 'expenses'] });
            void queryClient.invalidateQueries({ queryKey: ['report', 'net-profit'] });
            setForm((current) => ({ ...current, amount: '', description: '' }));
            setErrors({});
            onSaved?.(response.expense);
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
        },
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        create.mutate();
    };

    return (
        <form className="w-full space-y-3" onSubmit={submit}>
            <div className="grid gap-3 sm:grid-cols-2">
                <Input
                    label="Jumlah"
                    type="number"
                    min="0"
                    step="0.01"
                    required
                    value={form.amount}
                    error={errors.amount}
                    onChange={(event) => setForm({ ...form, amount: event.target.value })}
                />
                <Select
                    label="Kategori"
                    required
                    value={form.category}
                    error={errors.category}
                    onChange={(event) => setForm({ ...form, category: event.target.value })}
                >
                    {categories.map((category) => (
                        <option key={category} value={category}>
                            {expenseCategoryLabel(category)}
                        </option>
                    ))}
                </Select>
                {paymentMethods && paymentMethods.length > 1 ? (
                    <Select
                        label="Metode"
                        value={form.payment_method}
                        error={errors.payment_method}
                        onChange={(event) =>
                            setForm({ ...form, payment_method: event.target.value })
                        }
                    >
                        {paymentMethods.map((method) => (
                            <option key={method} value={method}>
                                {paymentMethodLabel(method)}
                            </option>
                        ))}
                    </Select>
                ) : (
                    <p className="text-light-muted self-center text-sm dark:text-gray-400">
                        Kas Kecil (Tunai)
                    </p>
                )}
                <Input
                    label="Tanggal"
                    type="date"
                    required
                    value={form.incurred_at}
                    error={errors.incurred_at}
                    onChange={(event) => setForm({ ...form, incurred_at: event.target.value })}
                />
                {branches ? (
                    <Select
                        label="Cabang pengeluaran"
                        required
                        value={form.branch_id}
                        error={errors.branch_id}
                        onChange={(event) => setForm({ ...form, branch_id: event.target.value })}
                    >
                        <option value="">Pilih cabang</option>
                        {branches.map((branch) => (
                            <option key={branch.id} value={branch.id}>
                                {branch.name}
                            </option>
                        ))}
                    </Select>
                ) : null}
                <div className="sm:col-span-2">
                    <Input
                        label="Deskripsi"
                        value={form.description}
                        error={errors.description}
                        onChange={(event) => setForm({ ...form, description: event.target.value })}
                    />
                </div>
            </div>
            {create.isError ? (
                <p role="alert" className="text-xs text-red-600 dark:text-red-400">
                    {errorMessage(create.error)}
                </p>
            ) : null}
            <Button type="submit" loading={create.isPending}>
                Catat Pengeluaran
            </Button>
        </form>
    );
}
