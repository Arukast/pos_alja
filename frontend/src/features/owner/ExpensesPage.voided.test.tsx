import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

const { report } = vi.hoisted(() => ({
    report: {
        expenses_total: '25000.00',
        by_category: { Rent: '25000.00' },
        by_payment_method: { Transfer: '25000.00' },
        expenses: {
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 2 },
            data: [
            {
                id: 'e-active',
                branch_id: 'b1',
                branch: { id: 'b1', name: 'Cabang Satu' },
                incurred_at: '2026-12-01',
                amount: '25000.00',
                description: 'Sewa toko',
                cashier_name: 'Cashier Account',
                category: 'Rent',
                payment_method: 'Transfer',
                voided_at: null,
                void_reason: null,
                voided_by: null,
            },
            {
                id: 'e-voided',
                branch_id: 'b1',
                branch: { id: 'b1', name: 'Cabang Satu' },
                incurred_at: '2026-12-01',
                amount: '10000.00',
                description: 'Salah input',
                cashier_name: 'Cashier Account',
                category: 'Supplies',
                payment_method: 'Cash',
                voided_at: '2026-12-02T03:04:05+00:00',
                void_reason: 'Salah input',
                voided_by: { id: 'u1', name: 'Owner Account' },
            },
            ],
        },
    },
}));

vi.mock('@tanstack/react-query', async () => {
    const actual = await vi.importActual<typeof import('@tanstack/react-query')>(
        '@tanstack/react-query'
    );

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: vi.fn() }),
        useQuery: ({ queryKey }: { queryKey: unknown[] }) => ({
            data:
                queryKey[0] === 'branches'
                    ? { data: [{ id: 'b1', name: 'Cabang Satu' }] }
                    : report,
            isFetching: false,
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        }),
        useMutation: () => ({ mutate: vi.fn(), isPending: false, isError: false, error: null }),
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner', branch: null } }),
}));

import { ExpensesPage } from './ExpensesPage';

describe('Owner ExpensesPage void visibility', () => {
    it('marks the voided row and offers Batalkan only for the active row', () => {
        const html = renderToStaticMarkup(<ExpensesPage />);

        expect(html).toContain('Dibatalkan');
        expect(html).toContain('Alasan: Salah input');
        expect(html).toContain('Dibatalkan oleh Owner Account');

        // Batalkan is destructive: overflow-only (trigger), never a visible button.
        const batalkanButtons = html.match(/>Batalkan<\/button>/g) ?? [];
        expect(batalkanButtons).toHaveLength(0);
        expect(html).toContain('aria-haspopup="menu"');
        expect(html).toMatch(/<th[^>]*class="(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>Aksi<\/th>/);
        expect(html).toMatch(/<td[^>]*class="(?=[^"]*w-px)(?=[^"]*whitespace-nowrap)(?=[^"]*text-right)[^"]*"[^>]*>\s*<div class="flex flex-nowrap/);
    });
});
