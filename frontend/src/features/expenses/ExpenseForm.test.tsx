import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it } from 'vitest';

import { EXPENSE_CATEGORIES, ExpenseForm, PETTY_CASH_CATEGORIES } from './ExpenseForm';

function renderForm(element: ReactElement): string {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return renderToStaticMarkup(
        <QueryClientProvider client={queryClient}>{element}</QueryClientProvider>
    );
}

describe('ExpenseForm categories', () => {
    it('limits the cashier to Petty Cash', () => {
        const html = renderForm(<ExpenseForm categories={PETTY_CASH_CATEGORIES} />);

        expect(html).toContain('value="Petty Cash"');
        expect(html).not.toContain('value="Salary"');
        expect(html).not.toContain('value="Utilities"');
        expect(PETTY_CASH_CATEGORIES).toEqual(['Petty Cash']);
    });

    it('offers every category to the owner and manager', () => {
        const html = renderForm(<ExpenseForm categories={EXPENSE_CATEGORIES} />);

        for (const category of EXPENSE_CATEGORIES) {
            expect(html).toContain(`value="${category}"`);
        }
        expect(EXPENSE_CATEGORIES).toContain('Salary');
    });

    it('labels categories in Indonesian while sending the canonical value', () => {
        const html = renderForm(<ExpenseForm categories={EXPENSE_CATEGORIES} />);

        expect(html).toContain('>Kas Kecil<');
        expect(html).toContain('>Listrik &amp; Air<');
        expect(html).toContain('>Operasional Kantor<');
        expect(html).toContain('value="Petty Cash"');
        expect(html).toContain('value="Utilities"');
    });

    it('renders the branch selector only when branches are supplied', () => {
        const withBranches = renderForm(
            <ExpenseForm
                categories={EXPENSE_CATEGORIES}
                branches={[
                    { id: 'br-1', name: 'Cabang Utama' },
                    { id: 'br-2', name: 'Cabang Dua' },
                ]}
            />
        );
        const withoutBranches = renderForm(<ExpenseForm categories={PETTY_CASH_CATEGORIES} />);

        expect(withBranches).toContain('Cabang');
        expect(withBranches).toContain('Cabang Utama');
        expect(withBranches).toContain('Cabang Dua');
        expect(withoutBranches).not.toContain('Cabang Utama');
    });
});
