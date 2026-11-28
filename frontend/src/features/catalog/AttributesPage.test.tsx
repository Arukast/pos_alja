import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type FormValues = Record<string, string | number | boolean | string[] | Array<Record<string, unknown>>>;
type GuardSave = (values: FormValues, row: Record<string, unknown> | null, save: () => void) => void;
type CapturedConfirmProps = {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: string;
    confirmLabel: string;
};

const description = 'Data tetap tersimpan, tetapi tidak akan tersedia untuk pesanan baru sampai diaktifkan kembali.';
let crudProps: Record<string, unknown>;
const confirmProps: Array<CapturedConfirmProps> = [];

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        branches: vi.fn().mockResolvedValue({ data: [] }),
        attributeTypes: vi.fn().mockResolvedValue({ data: [] }),
        materials: vi.fn().mockResolvedValue({ data: [], meta: { last_page: 1 } }),
        attributes: vi.fn().mockResolvedValue({ data: [] }),
        admin: {
            createAttribute: vi.fn().mockResolvedValue({}),
            updateAttribute: vi.fn().mockResolvedValue({}),
            createAttributeType: vi.fn().mockResolvedValue({}),
            updateAttributeType: vi.fn().mockResolvedValue({}),
        },
    },
}));

vi.mock('../../components/admin/CrudPage', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/admin/CrudPage')>();

    return {
        ...actual,
        CrudPage: (props: Record<string, unknown>) => {
            crudProps = props;

            return (actual.CrudPage as (props: Record<string, unknown>) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: CapturedConfirmProps) => {
        confirmProps.push(props);

        return <div>{props.title}{props.description}</div>;
    },
}));

import { api } from '../../api/queries';
import { attributePayload } from './attributePayload';
import { AttributesPage } from './AttributesPage';

function renderAttributes(prefix: 'owner' | 'manager'): string {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['materials', 'all-options'], [
        { id: 'm-1', name: 'Mata Ayam', unit: 'pcs' },
    ]);
    client.setQueryData(['attribute-types'], { data: [] });
    client.setQueryData([prefix, 'attributes'], {
        data: [],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 0 },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <AttributesPage eyebrow="Administrasi" queryKeyPrefix={prefix} />
        </QueryClientProvider>
    );
}

describe('AttributesPage material link', () => {
    beforeEach(() => {
        confirmProps.length = 0;
        vi.mocked(api.admin.createAttribute).mockClear();
        vi.mocked(api.admin.updateAttribute).mockClear();
    });

    it('renders the Bahan select with Tanpa bahan for owner and manager', () => {
        const owner = renderAttributes('owner');

        expect(owner).toContain('Bahan');
        expect(owner).toContain('Tanpa bahan');
        expect(owner).toMatch(/<option value="m-1"/);

        expect(renderAttributes('manager')).toContain('Tanpa bahan');
    });

    it('emits material_id in the shared create/update payload, explicit null when empty', () => {
        const values = {
            name: 'Laminating',
            type: 'finishing',
            price: 1500,
            cost: 700,
            is_active: true,
            material_id: 'm-1',
        };

        expect(attributePayload(values)).toMatchObject({ material_id: 'm-1' });
        expect(attributePayload({ ...values, material_id: '' })).toMatchObject({ material_id: null });
    });

    it('test_deactivating_saved_attribute_waits_for_confirmation', async () => {
        renderAttributes('owner');

        const guardSave = crudProps.guardSave as GuardSave;
        const update = crudProps.update as (id: string, values: FormValues) => Promise<unknown>;
        const values: FormValues = {
            name: 'Laminating',
            type: 'finishing',
            price: 1500,
            cost: 700,
            is_active: false,
            material_id: 'm-1',
        };
        let pending: Promise<unknown> | undefined;

        expect(guardSave).toBeTypeOf('function');

        guardSave(values, { id: 'a1', is_active: true }, () => {
            pending = update('a1', values);
        });

        expect(api.admin.updateAttribute).not.toHaveBeenCalled();

        const dialog = confirmProps.find((props) => props.title === 'Nonaktifkan atribut?');
        expect(dialog?.description).toBe(description);
        expect(dialog?.confirmLabel).toBe('Nonaktifkan');

        dialog?.onConfirm();
        await pending;

        expect(api.admin.updateAttribute).toHaveBeenCalledWith('a1', attributePayload(values));
    });

    it('test_activation_and_non_deactivating_attribute_saves_are_immediate', async () => {
        renderAttributes('owner');

        const guardSave = crudProps.guardSave as GuardSave;
        const update = crudProps.update as (id: string, values: FormValues) => Promise<unknown>;
        const values: FormValues = { name: 'Laminating', type: 'finishing', is_active: true };
        let pending: Promise<unknown> | undefined;

        guardSave(values, { id: 'a1', is_active: false }, () => {
            pending = update('a1', values);
        });
        await pending;

        expect(api.admin.updateAttribute).toHaveBeenCalledWith('a1', attributePayload(values));

        const withoutStatus: FormValues = { name: 'Laminating', type: 'finishing' };
        guardSave(withoutStatus, { id: 'a1', is_active: true }, () => {
            pending = update('a1', withoutStatus);
        });
        await pending;

        expect(api.admin.updateAttribute).toHaveBeenCalledWith('a1', attributePayload(withoutStatus));
    });
});
