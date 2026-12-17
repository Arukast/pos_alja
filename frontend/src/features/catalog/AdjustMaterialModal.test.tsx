import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'manager', branch: null } }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({ data: { data: [] }, isLoading: false, isError: false, refetch: vi.fn() }),
}));

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: vi.fn() }),
        useMutation: () => ({ mutate: vi.fn(), isPending: false }),
    };
});

vi.mock('../../api/queries', () => ({
    api: { adjustMaterialStock: vi.fn().mockResolvedValue({}) },
}));

import { SlidersHorizontal } from 'lucide-react';

import type { Material } from '../../api/types';
import { AdjustMaterialModal, adjustMaterialRowAction } from './AdjustMaterialModal';

const material: Material = {
    id: 'm1',
    name: 'Kain Katun',
    type: 'roll',
    dimensions: null,
    unit: 'm2',
    cost: '150000',
    price: '100000',
    is_active: true,
    category: null,
    current_stock: null,
    min_stock: null,
    is_low_stock: null,
    stocks: [],
};

describe('AdjustMaterialModal row-action adaptation', () => {
    it('test_default_trigger_keeps_the_existing_aria_label', () => {
        const html = renderToStaticMarkup(<AdjustMaterialModal material={material} />);

        expect(html).toContain('aria-label="Koreksi stok Kain Katun"');
        expect(html).toContain('>Koreksi</button>');
    });

    it('test_adjust_descriptor_keeps_label_aria_and_selects_through', () => {
        const onSelect = vi.fn();
        const action = adjustMaterialRowAction({ materialName: 'Kain Katun', onSelect });

        expect(action.label).toBe('Koreksi');
        expect(action.ariaLabel).toBe('Koreksi stok Kain Katun');
        expect(action.icon).toBe(SlidersHorizontal);
        expect(action.destructive).toBeUndefined();

        action.onSelect?.();
        expect(onSelect).toHaveBeenCalledTimes(1);
    });

    it('test_hideTrigger_controlled_open_omits_the_trigger_button', () => {
        const html = renderToStaticMarkup(
            <AdjustMaterialModal material={material} hideTrigger open onOpenChange={() => undefined} />
        );

        expect(html).not.toContain('aria-label="Koreksi stok Kain Katun"');
        expect(html).not.toContain('>Koreksi</button>');
    });
});
