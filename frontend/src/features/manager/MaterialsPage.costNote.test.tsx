import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import type { Material } from '../../api/types';

const NOTE = 'Biaya dasar lebih besar dari harga dasar — cek kembali';

const { captured } = vi.hoisted(() => ({
    captured: {
        fields: [] as Array<{
            key: string;
            label: string;
            type?: string;
            render?: (values: Record<string, unknown>) => ReactNode;
        }>,
        columns: [] as Array<{
            header: string;
            sortKey?: string;
            cell: (row: Material) => ReactNode;
        }>,
    },
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'manager' } }),
}));

vi.mock('@tanstack/react-query', async () => {
    const actual = await vi.importActual<typeof import('@tanstack/react-query')>(
        '@tanstack/react-query'
    );

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: vi.fn() }),
        useQuery: () => ({ data: undefined, isPending: false, isError: false }),
        useMutation: () => ({ isPending: false, mutate: vi.fn() }),
    };
});

vi.mock('../../components/admin/CrudPage', () => ({
    CrudPage: ({
        fields,
        columns,
    }: {
        fields: Array<{
            key: string;
            label: string;
            type?: string;
            render?: (values: Record<string, unknown>) => ReactNode;
        }>;
        columns: Array<{ header: string; cell: (row: Material) => ReactNode }>;
    }) => {
        captured.fields = fields;
        captured.columns = columns;

        return (
            <div>
                {fields
                    .filter((field) => field.type === 'custom')
                    .map((field) => (
                        <div key={field.key}>{field.render?.({})}</div>
                    ))}
            </div>
        );
    },
}));

import { ManagerMaterialsPage } from './AdminPages';

const material = (overrides: Partial<Material> = {}): Material => ({
    id: 'm1',
    name: 'Kain Katun',
    type: 'roll',
    dimensions: null,
    unit: 'roll',
    cost: '150000',
    price: '100000',
    is_active: true,
    category: null,
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
    ...overrides,
});

describe('ManagerMaterialsPage cost note and price column', () => {
    it('exposes an advisory base cost hint that appears only when cost exceeds price', () => {
        renderToStaticMarkup(<ManagerMaterialsPage />);

        const hint = captured.fields.find((field) => field.key === 'base_cost_hint');
        expect(hint?.render).toBeTypeOf('function');

        const renderHint = hint!.render!;
        expect(renderToStaticMarkup(renderHint({ cost: '150000', price: '100000' }))).toContain(NOTE);
        expect(renderToStaticMarkup(renderHint({ cost: '100000', price: '100000' }))).toBe('');
        expect(renderToStaticMarkup(renderHint({ cost: '0.00', price: '0.00' }))).toBe('');
    });

    it('shows the note in the mobile Bahan cell only when cost exceeds price', () => {
        renderToStaticMarkup(<ManagerMaterialsPage />);

        const bahan = captured.columns.find((column) => column.header === 'Bahan');
        expect(bahan?.cell).toBeTypeOf('function');

        const excess = renderToStaticMarkup(bahan!.cell(material()));
        expect(excess).toContain(NOTE);
        expect(excess).toContain(
            'mt-1 text-xs text-amber-700 dark:text-amber-300 lg:hidden'
        );

        for (const price of ['150000', '200000']) {
            expect(
                renderToStaticMarkup(bahan!.cell(material({ price })))
            ).not.toContain(NOTE);
        }
    });

    it('shows the note in the Biaya column only when cost exceeds price', () => {
        renderToStaticMarkup(<ManagerMaterialsPage />);

        const biaya = captured.columns.find((column) => column.header === 'Biaya');
        expect(biaya?.cell).toBeTypeOf('function');

        const excess = renderToStaticMarkup(biaya!.cell(material()));
        expect(excess).toContain(NOTE);

        const noExcess = renderToStaticMarkup(
            biaya!.cell(material({ cost: '100000', price: '100000' }))
        );
        expect(noExcess).not.toContain(NOTE);
    });

    it('renders the Harga column from the material price', () => {
        renderToStaticMarkup(<ManagerMaterialsPage />);

        const harga = captured.columns.find((column) => column.header === 'Harga');
        expect(harga?.cell).toBeTypeOf('function');

        const html = renderToStaticMarkup(
            harga!.cell(material({ cost: '1500.00', price: '2000.00' }))
        );
        expect(html).toContain('Rp 2.000');
        expect(html).not.toContain('Rp 1.500');
    });
});
