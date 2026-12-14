import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

type ExpenseMutation = {
    mutationFn: () => Promise<unknown>;
    onSuccess: (response: { expense: unknown }) => void;
};

const { invalidateQueries, mutationState } = vi.hoisted(() => ({
    invalidateQueries: vi.fn(),
    mutationState: { config: null as ExpenseMutation | null },
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries }),
        useMutation: (config: ExpenseMutation) => {
            mutationState.config = config;

            return {
                mutate: () => config.mutationFn(),
                isPending: false,
                isError: false,
                error: null,
            };
        },
    };
});

import {
    EXPENSE_CATEGORIES,
    EXPENSE_PAYMENT_METHODS,
    ExpenseForm,
} from './ExpenseForm';

function renderForm(element: ReactElement): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>{element}</QueryClientProvider>
    );
}

describe('ExpenseForm categories', () => {
    it('offers all nine categories and no Tipe field', () => {
        const html = renderForm(
            <ExpenseForm
                categories={EXPENSE_CATEGORIES}
                paymentMethods={EXPENSE_PAYMENT_METHODS}
            />
        );

        expect(html).not.toContain('Tipe');
        expect(EXPENSE_CATEGORIES).toEqual([
            'Salary',
            'Supplies',
            'Maintenance',
            'Utilities',
            'Office',
            'Rent',
            'Transport',
            'Marketing',
            'Other',
        ]);
        for (const category of EXPENSE_CATEGORIES) {
            expect(html).toContain(`value="${category}"`);
        }
    });

    it('labels categories in Indonesian while sending the canonical value', () => {
        const html = renderForm(
            <ExpenseForm
                categories={EXPENSE_CATEGORIES}
                paymentMethods={EXPENSE_PAYMENT_METHODS}
            />
        );

        expect(html).toContain('>Gaji<');
        expect(html).toContain('>Sewa<');
        expect(html).toContain('>Transport<');
        expect(html).toContain('>Pemasaran<');
        expect(html).toContain('>Listrik &amp; Air<');
        expect(html).toContain('>Operasional Kantor<');
        expect(html).toContain('>Lainnya<');
        expect(html).not.toContain('Kas Kecil<');
    });

    it('fixes the cashier payment method to Cash', () => {
        const html = renderForm(
            <ExpenseForm categories={EXPENSE_CATEGORIES} paymentMethods={['Cash']} />
        );

        expect(html).toContain('Kas Kecil (Tunai)');
        expect(html).not.toContain('Metode');
        expect(html).not.toContain('value="Transfer"');
        expect(html).not.toContain('value="QRIS"');
    });

    it('offers every payment method to the owner and manager', () => {
        const html = renderForm(
            <ExpenseForm
                categories={EXPENSE_CATEGORIES}
                paymentMethods={EXPENSE_PAYMENT_METHODS}
            />
        );

        expect(html).toContain('Metode');
        expect(html).toContain('value="Cash"');
        expect(html).toContain('value="Transfer"');
        expect(html).toContain('value="QRIS"');
        expect(html).toContain('>Tunai<');
        expect(html).toContain('>Transfer<');
        expect(html).toContain('>QRIS<');
    });

    it('renders the branch selector only when branches are supplied', () => {
        const withBranches = renderForm(
            <ExpenseForm
                categories={EXPENSE_CATEGORIES}
                paymentMethods={EXPENSE_PAYMENT_METHODS}
                branches={[
                    { id: 'br-1', name: 'Cabang Utama' },
                    { id: 'br-2', name: 'Cabang Dua' },
                ]}
            />
        );
        const withoutBranches = renderForm(
            <ExpenseForm categories={EXPENSE_CATEGORIES} paymentMethods={['Cash']} />
        );

        expect(withBranches).toContain('Cabang');
        expect(withBranches).toContain('Cabang Utama');
        expect(withBranches).toContain('Cabang Dua');
        expect(withoutBranches).not.toContain('Cabang Utama');
    });

    it('invalidates the net profit report after expense create', () => {
        invalidateQueries.mockClear();
        renderForm(
            <ExpenseForm
                categories={EXPENSE_CATEGORIES}
                paymentMethods={EXPENSE_PAYMENT_METHODS}
            />
        );

        mutationState.config?.onSuccess({ expense: {} });

        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['report', 'net-profit'] });
    });
});
