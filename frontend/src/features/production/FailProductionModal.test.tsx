import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '../../api/queries';
import type { ProductionQueueItem } from '../../api/types';

type FailMutation = {
    mutationFn: () => Promise<unknown>;
    onSuccess: (data: { order: ProductionQueueItem }) => void;
    onError: (error: unknown) => void;
};

const captured = vi.hoisted(() => ({
    mutation: null as FailMutation | null,
    invalidateQueries: vi.fn(),
}));

vi.mock('@tanstack/react-query', async () => {
    const actual = await vi.importActual<typeof import('@tanstack/react-query')>(
        '@tanstack/react-query'
    );

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: captured.invalidateQueries }),
        useQuery: () => ({
            data: {
                materials: [
                    { id: 'mat-1', name: 'Vinyl Roll', type: 'roll', dimensions: null, unit: 'm2' },
                    { id: 'mat-2', name: 'Sticker Roll', type: 'roll', dimensions: null, unit: 'm2' },
                ],
                designers: [],
            },
            isSuccess: true,
            isPending: false,
            isLoading: false,
            isError: false,
        }),
        useMutation: (config: FailMutation) => {
            captured.mutation = config;

            return { isPending: false, mutate: vi.fn(), variables: undefined };
        },
    };
});

import {
    canSubmitFail,
    failPayload,
    FailProductionModal,
    PartialWasteFields,
    wasteItemsPayload,
} from './FailProductionModal';

const order: ProductionQueueItem = {
    id: 'order-1',
    file_name: 'banner_toko.pdf',
    notes: null,
    area: '2.00',
    quantity: '1',
    material_id: 'mat-1',
    ordered_at: '2026-11-27',
    status: 1,
    pickup_status: 0,
    priority: 3,
    is_actionable: true,
    blocked_reasons: [],
    requires_design: false,
    design_status: 2,
    has_waste: false,
    invoice: {
        id: 'inv-1',
        invoice_number: 'INV-001',
        deadline: null,
        pickup_status: 0,
        customer: null,
        designer: null,
    },
    operator: null,
};

function renderModal(): string {
    return renderToStaticMarkup(
        <FailProductionModal order={order} onClose={() => undefined} onFailed={() => undefined} />
    );
}

beforeEach(() => {
    captured.mutation = null;
    captured.invalidateQueries.mockClear();
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('FailProductionModal', () => {
    it('renders the three waste choices and no money fields', () => {
        const html = renderModal();

        expect(html).toContain('Bahan masih bisa dipakai (kembalikan stok)');
        expect(html).toContain('Semua bahan rusak (catat sebagai waste)');
        expect(html).toContain('Sebagian bahan rusak');
        expect(html).not.toMatch(/harga|biaya|cost|price|profit/i);
    });

    it('hides the partial waste rows until partial is chosen', () => {
        expect(renderModal()).not.toContain('Tambah bahan');
    });

    it('disables Tandai Gagal until the note is long enough', () => {
        expect(renderModal()).toMatch(/disabled=""[^>]*>Tandai Gagal/);
    });

    it('sends the note and waste mode to the API', async () => {
        renderModal();

        const failSpy = vi.spyOn(api, 'failOrder').mockResolvedValue({ order });
        await captured.mutation!.mutationFn();

        expect(failSpy).toHaveBeenCalledWith('order-1', failPayload('', 'none', []));
        expect(captured.mutation).not.toBeNull();
    });

    it('renders material rows with the order material preselected', () => {
        const html = renderToStaticMarkup(
            <PartialWasteFields
                materials={[
                    { id: 'mat-1', name: 'Vinyl Roll', type: 'roll', dimensions: null, unit: 'm2' },
                    { id: 'mat-2', name: 'Sticker Roll', type: 'roll', dimensions: null, unit: 'm2' },
                ]}
                rows={[{ material_id: 'mat-1', quantity: '' }]}
                onChange={() => undefined}
            />
        );

        expect(html).toContain('Tambah bahan');
        expect(html).toContain('Sticker Roll');
        expect(html).toContain('selected=""');
    });
});

describe('partial waste helpers', () => {
    it('keeps only rows with a material and a positive quantity', () => {
        expect(
            wasteItemsPayload([
                { material_id: '', quantity: '2' },
                { material_id: 'mat-1', quantity: '0' },
                { material_id: 'mat-1', quantity: '1.5' },
            ])
        ).toEqual([{ material_id: 'mat-1', quantity: 1.5 }]);
    });

    it('blocks submission until a partial waste row is complete', () => {
        expect(canSubmitFail('ab', 'none', [])).toBe(false);
        expect(canSubmitFail('abc', 'none', [])).toBe(true);
        expect(canSubmitFail('abc', 'full', [])).toBe(true);
        expect(canSubmitFail('abc', 'partial', [{ material_id: '', quantity: '2' }])).toBe(false);
        expect(canSubmitFail('abc', 'partial', [{ material_id: 'mat-1', quantity: '0' }])).toBe(
            false
        );
        expect(canSubmitFail('abc', 'partial', [{ material_id: 'mat-1', quantity: '2' }])).toBe(
            true
        );
    });

    it('includes waste items only for the partial mode and trims the note', () => {
        expect(
            failPayload(' Bahan rusak ', 'partial', [{ material_id: 'mat-1', quantity: '2' }])
        ).toEqual({
            note: 'Bahan rusak',
            waste_mode: 'partial',
            waste_items: [{ material_id: 'mat-1', quantity: 2 }],
        });
        expect(failPayload(' Bahan rusak ', 'none', [{ material_id: 'mat-1', quantity: '2' }])).toEqual(
            {
                note: 'Bahan rusak',
                waste_mode: 'none',
            }
        );
    });
});
