import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

import type { ProductionQueueItem } from '../../api/types';

type ButtonProps = { children?: string; onClick?: () => void; disabled?: boolean };

const buttonProps: ButtonProps[] = [];

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            buttonProps.push(props);

            return (actual.Button as unknown as (props: ButtonProps) => string)(props);
        },
    };
});

vi.mock('@tanstack/react-query', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@tanstack/react-query')>();

    return {
        ...actual,
        useQueryClient: () => ({ invalidateQueries: vi.fn() }),
        useQuery: () => ({
            data: {
                materials: [
                    { id: 'mat-1', name: 'Vinyl Roll', type: 'roll', dimensions: null, unit: 'm2' },
                ],
                designers: [],
            },
            isSuccess: true,
            isPending: false,
            isLoading: false,
            isError: false,
        }),
        useMutation: () => ({ isPending: false, mutate: vi.fn(), variables: undefined }),
    };
});

import { ProductionWasteModal } from './ProductionWasteModal';

const failedOrder: ProductionQueueItem = {
    id: 'order-1',
    file_name: 'banner_toko.pdf',
    notes: null,
    area: '2.00',
    quantity: '1',
    material_id: 'mat-1',
    ordered_at: '2026-11-27',
    status: 3,
    pickup_status: 0,
    priority: 3,
    is_actionable: false,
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
    buttonProps.length = 0;

    return renderToStaticMarkup(
        <ProductionWasteModal order={failedOrder} onClose={() => undefined} />
    );
}

describe('ProductionWasteModal', () => {
    it('closes a failed order without waste directly, with no leftover reminder prompt', () => {
        const onClose = vi.fn();

        buttonProps.length = 0;

        const html = renderToStaticMarkup(
            <ProductionWasteModal order={failedOrder} onClose={onClose} />
        );

        expect(html).not.toContain('Belum ada bahan terbuang');
        expect(html).not.toContain('Tetap Tutup');

        const cancel = buttonProps.find((props) => props.children === 'Batal');

        expect(cancel).toBeDefined();
        (cancel?.onClick ?? (() => undefined))();

        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('still renders the waste form and its save action', () => {
        const html = renderModal();

        expect(html).toContain('Bahan');
        expect(html).toContain('Simpan');
    });
});
