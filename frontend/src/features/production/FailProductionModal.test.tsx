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

const materials = [
    { id: 'mat-1', name: 'Vinyl Roll', type: 'roll', dimensions: null, unit: 'm2' },
    { id: 'mat-2', name: 'Sticker Roll', type: 'roll', dimensions: null, unit: 'm2' },
];

vi.mock('@tanstack/react-query', async () => {
    const actual = await vi.importActual<typeof import('@tanstack/react-query')>(
        '@tanstack/react-query'
    );

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: captured.invalidateQueries }),
        useQuery: () => ({
            data: {
                materials,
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

// FailProductionModal owns the first five useState calls: note, wasteMode, wasteItems, errors, notice.
const NOTE = 0;
const MODE = 1;
const ROWS = 2;

let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;

            return [index in stateOverrides ? stateOverrides[index] : resolved, vi.fn()];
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

function renderModal(overrides: Record<number, unknown> = {}): string {
    stateOverrides = overrides;
    stateCall = 0;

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
        expect(renderModal()).toMatch(/<button[^>]*disabled=""[^>]*>(?:(?!<[/]button>)[\s\S])*?Tandai Gagal<[/]button>/);
    });

    it('keeps Tandai Gagal disabled until a waste mode is chosen explicitly', () => {
        const ready = { [NOTE]: 'Bahan rusak' };

        expect(renderModal(ready)).toMatch(/<button[^>]*disabled=""[^>]*>(?:(?!<[/]button>)[\s\S])*?Tandai Gagal<[/]button>/);
        expect(renderModal({ ...ready, [MODE]: 'none' })).not.toMatch(/<button[^>]*disabled=""[^>]*>(?:(?!<[/]button>)[\s\S])*?Tandai Gagal<[/]button>/);
        expect(renderModal({ ...ready, [MODE]: 'full' })).not.toMatch(/<button[^>]*disabled=""[^>]*>(?:(?!<[/]button>)[\s\S])*?Tandai Gagal<[/]button>/);
        expect(
            renderModal({ ...ready, [MODE]: 'partial', [ROWS]: [{ material_id: 'mat-1', quantity: '2' }] })
        ).not.toMatch(/<button[^>]*disabled=""[^>]*>(?:(?!<[/]button>)[\s\S])*?Tandai Gagal<[/]button>/);
        expect(
            renderModal({ ...ready, [MODE]: 'partial', [ROWS]: [{ material_id: 'mat-1', quantity: '' }] })
        ).toMatch(/<button[^>]*disabled=""[^>]*>(?:(?!<[/]button>)[\s\S])*?Tandai Gagal<[/]button>/);
    });

    it('sends the note and waste mode to the API', async () => {
        renderModal({ [NOTE]: ' Bahan rusak ', [MODE]: 'none' });

        const failSpy = vi.spyOn(api, 'failOrder').mockResolvedValue({ order });
        await captured.mutation!.mutationFn();

        expect(failSpy).toHaveBeenCalledWith('order-1', failPayload('Bahan rusak', 'none', []));
        expect(captured.mutation).not.toBeNull();
    });

    it('renders a filtered partial payload without shifting the submitted rows', () => {
        expect(
            failPayload('Bahan rusak', 'partial', [
                { material_id: 'mat-1', quantity: '2' },
                { material_id: 'mat-2', quantity: '1.5' },
            ])
        ).toEqual({
            note: 'Bahan rusak',
            waste_mode: 'partial',
            waste_items: [
                { material_id: 'mat-1', quantity: 2 },
                { material_id: 'mat-2', quantity: 1.5 },
            ],
        });
        expect(
            canSubmitFail('Bahan rusak', 'partial', [
                { material_id: 'mat-1', quantity: '2' },
                { material_id: '', quantity: '' },
            ])
        ).toBe(false);
    });

    it('renders a partial server error on the visible row it belongs to', () => {
        const html = renderToStaticMarkup(
            <PartialWasteFields
                materials={materials}
                rows={[
                    { material_id: 'mat-1', quantity: '1' },
                    { material_id: 'mat-2', quantity: '99' },
                ]}
                errors={{ 'waste_items.1.quantity': 'Jumlah melebihi sisa bahan' }}
                onChange={() => undefined}
            />
        );

        expect(html.match(/Jumlah melebihi sisa bahan/g)).toHaveLength(1);
        expect(html.indexOf('Jumlah melebihi sisa bahan')).toBeGreaterThan(
            html.indexOf('Bahan 2')
        );
    });

    it('renders material rows with the order material preselected', () => {
        const html = renderToStaticMarkup(
            <PartialWasteFields
                materials={materials}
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
        expect(canSubmitFail('abc', null, [])).toBe(false);
        expect(canSubmitFail('abc', 'none', [])).toBe(true);
        expect(canSubmitFail('abc', 'full', [])).toBe(true);
        expect(canSubmitFail('abc', 'partial', [{ material_id: '', quantity: '2' }])).toBe(false);
        expect(canSubmitFail('abc', 'partial', [{ material_id: 'mat-1', quantity: '0' }])).toBe(
            false
        );
        expect(canSubmitFail('abc', 'partial', [{ material_id: 'mat-1', quantity: '2' }])).toBe(
            true
        );
        // A blank row would be filtered from the payload and shift the submitted indices.
        expect(
            canSubmitFail('abc', 'partial', [
                { material_id: 'mat-1', quantity: '2' },
                { material_id: '', quantity: '' },
            ])
        ).toBe(false);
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
