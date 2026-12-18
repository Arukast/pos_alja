import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type {
    Branch,
    BulkPriceUpdatePayload,
    BulkPriceUpdateResponse,
} from '../../api/types';

type InputProps = {
    label?: string;
    value?: string;
    error?: string;
    disabled?: boolean;
    onChange?: (event?: { target?: { value?: string } }) => void;
    [key: string]: unknown;
};

type SelectProps = {
    label?: string;
    value?: string;
    error?: string;
    disabled?: boolean;
    required?: boolean;
    onChange?: (event?: { target?: { value?: string } }) => void;
    children?: ReactNode;
    [key: string]: unknown;
};

type CheckboxProps = {
    label?: string;
    checked?: boolean;
    disabled?: boolean;
    'aria-label'?: string;
    onChange?: (event?: { target?: { checked?: boolean } }) => void;
    [key: string]: unknown;
};

type ButtonProps = {
    children?: ReactNode;
    disabled?: boolean;
    loading?: boolean;
    onClick?: () => unknown;
    [key: string]: unknown;
};

type MutationConfig = {
    mutationFn: (variables: unknown) => Promise<unknown>;
    onSuccess?: (data: unknown, variables: unknown) => void;
    onError?: (error: unknown) => void;
};

type ModalProps = {
    targetType: 'products' | 'attributes' | 'materials';
    ids: string[];
    isOwner: boolean;
    defaultBranchId?: string;
    onClose: () => void;
    onDone: () => void;
};

const harness = vi.hoisted(() => ({
    stateIndex: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
    inputs: [] as InputProps[],
    selects: [] as SelectProps[],
    checkboxes: [] as CheckboxProps[],
    buttons: [] as ButtonProps[],
    mutations: [] as Array<{ config: MutationConfig; mutate: (variables: unknown) => Promise<unknown> }>,
    invalidateQueries: vi.fn(),
    user: { role: 'owner', branch: null as { id: string; name: string; code: string | null } | null },
    branches: [] as Branch[],
    crudProps: null as null | Record<string, unknown>,
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: ((initial: unknown) => {
            const index = harness.stateIndex++;
            const resolved = typeof initial === 'function'
                ? (initial as () => unknown)()
                : initial;
            const value = index in harness.overrides ? harness.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated = typeof next === 'function'
                        ? (next as (current: unknown) => unknown)(value)
                        : next;
                    harness.writes.push([index, updated]);
                },
            ];
        }) as typeof actual.useState,
    };
});

vi.mock('@tanstack/react-query', () => ({
    useQuery: () => ({
        data: undefined,
        isLoading: false,
        isPending: false,
        isError: false,
        isSuccess: false,
        refetch: vi.fn(),
    }),
    useQueryClient: () => ({ invalidateQueries: harness.invalidateQueries }),
    useMutation: (config: MutationConfig) => {
        const mutate = (variables: unknown) => {
            return Promise.resolve()
                .then(() => config.mutationFn(variables))
                .then(
                    (data) => {
                        config.onSuccess?.(data, variables);
                        return data;
                    },
                    (error) => {
                        config.onError?.(error);
                        return undefined;
                    }
                );
        };

        harness.mutations.push({ config, mutate });

        return { mutate, isPending: false, variables: undefined };
    },
}));

vi.mock('react-router', () => ({
    Link: ({
        to,
        children,
        className,
    }: {
        to: string;
        children?: ReactNode;
        className?: string;
    }) => (
        <a href={to} className={className}>
            {children}
        </a>
    ),
}));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: harness.user }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({ data: { data: harness.branches } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        bulkUpdatePrice: vi.fn(),
        categories: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
        materials: vi.fn().mockResolvedValue({ data: [], meta: { last_page: 1 } }),
        attributeTypes: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
        attributes: vi.fn().mockResolvedValue({ data: [] }),
        products: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
        branches: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 100, total: 0 },
        }),
        admin: {
            createProduct: vi.fn().mockResolvedValue({}),
            updateProduct: vi.fn().mockResolvedValue({}),
            createAttribute: vi.fn().mockResolvedValue({}),
            updateAttribute: vi.fn().mockResolvedValue({}),
            createAttributeType: vi.fn().mockResolvedValue({}),
            updateAttributeType: vi.fn().mockResolvedValue({}),
            createMaterial: vi.fn().mockResolvedValue({}),
            updateMaterial: vi.fn().mockResolvedValue({}),
        },
    },
}));

vi.mock('../../components/ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Input')>();

    return {
        ...actual,
        Input: (props: InputProps) => {
            harness.inputs.push(props);

            return (actual.Input as unknown as (props: InputProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: SelectProps) => {
            harness.selects.push(props);

            return (actual.Select as unknown as (props: SelectProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Checkbox', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Checkbox')>();

    return {
        ...actual,
        Checkbox: (props: CheckboxProps) => {
            harness.checkboxes.push(props);

            return (actual.Checkbox as unknown as (props: CheckboxProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            harness.buttons.push(props);

            return (actual.Button as unknown as (props: ButtonProps) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/admin/CrudPage', () => ({
    CrudPage: (props: Record<string, unknown>) => {
        harness.crudProps = props;

        return (
            <div>
                {props.toolbar as ReactNode}
                {props.footer as ReactNode}
            </div>
        );
    },
}));

import { api } from '../../api/queries';
import { ApiError } from '../../lib/errors';
import { AttributesPage } from './AttributesPage';
import { BulkPriceUpdateModal } from './BulkPriceUpdateModal';
import { ProductsPage } from './ProductsPage';
import { ManagerMaterialsPage } from '../manager/AdminPages';
import { OwnerMaterialsPage } from '../owner/AdminPages';

const branchOne: Branch = {
    id: 'b1',
    name: 'Cabang Satu',
    code: null,
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '0.00',
    min_dp_percent: '70.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
    settings: null,
};
const branchTwo: Branch = { ...branchOne, id: 'b2', name: 'Cabang Dua' };
const inactiveBranch: Branch = {
    ...branchOne,
    id: 'b3',
    name: 'Cabang Tiga',
    is_active: false,
};

const previewResponse: BulkPriceUpdateResponse = {
    affected_count: 2,
    items: [
        {
            id: 'p1',
            name: 'Spanduk',
            price_before: '100000.00',
            price_after: '110000.00',
            cost_before: '120000.00',
            cost_after: '120000.00',
            cost_exceeds_price: true,
        },
        {
            id: 'p2',
            name: 'Brosur',
            price_before: '5000.00',
            price_after: '5500.00',
            cost_before: '2000.00',
            cost_after: '2000.00',
            cost_exceeds_price: false,
        },
    ],
};

function resetRender() {
    harness.stateIndex = 0;
    harness.writes = [];
    harness.inputs = [];
    harness.selects = [];
    harness.checkboxes = [];
    harness.buttons = [];
    harness.mutations = [];
    harness.crudProps = null;
}

function renderNode(element: ReactNode, overrides: Record<number, unknown> = {}) {
    resetRender();
    harness.overrides = { ...overrides };

    return renderToStaticMarkup(<>{element}</>);
}

function applyWrites(overrides: Record<number, unknown>): Record<number, unknown> {
    const next = { ...overrides };

    for (const [index, value] of harness.writes) {
        next[index] = value;
    }

    harness.writes = [];

    return next;
}

function selectByLabel(label: string) {
    const select = [...harness.selects].reverse().find((props) => props.label === label);

    if (!select) {
        throw new Error(`Select "${label}" was not rendered.`);
    }

    return select;
}

function inputByLabel(label: string) {
    const input = harness.inputs.find((props) => props.label === label);

    if (!input) {
        throw new Error(`Input "${label}" was not rendered.`);
    }

    return input;
}

function buttonByLabel(label: string) {
    const button = harness.buttons.find((props) => props.children === label);

    if (!button) {
        throw new Error(`Button "${label}" was not rendered.`);
    }

    return button;
}

function modalProps(overrides: Partial<ModalProps> = {}): ModalProps {
    return {
        targetType: 'products',
        ids: ['p1', 'p2'],
        isOwner: true,
        defaultBranchId: 'b1',
        onClose: vi.fn(),
        onDone: vi.fn(),
        ...overrides,
    };
}

function renderModal(props: ModalProps, overrides: Record<number, unknown> = {}) {
    return renderNode(<BulkPriceUpdateModal {...props} />, overrides);
}

async function enterValue(
    props: ModalProps,
    overrides: Record<number, unknown>,
    value: string
): Promise<{ html: string; overrides: Record<number, unknown> }> {
    let html = renderModal(props, overrides);
    const input = inputByLabel('Perubahan (%)');
    input.onChange?.({ target: { value } });
    overrides = applyWrites(overrides);
    html = renderModal(props, overrides);

    return { html, overrides };
}

beforeEach(() => {
    harness.branches = [branchOne, branchTwo, inactiveBranch];
    harness.user = { role: 'owner', branch: null };
    harness.invalidateQueries.mockReset();
    harness.invalidateQueries.mockResolvedValue(undefined);
    vi.mocked(api.bulkUpdatePrice).mockReset();
    vi.mocked(api.bulkUpdatePrice).mockResolvedValue(previewResponse);
});

describe('BulkPriceUpdateModal', () => {
    it('test_preview_calls_dry_run_true_and_renders_before_after_with_cost_warning', async () => {
        const props = modalProps();
        let overrides: Record<number, unknown> = {};
        let html = renderModal(props, overrides);

        expect(html).toContain('Ubah Harga Massal');
        expect(html).toContain('2 item dipilih');
        expect(selectByLabel('Cabang').value).toBe('b1');

        const entered = await enterValue(props, overrides, '10');
        html = entered.html;
        overrides = entered.overrides;

        selectByLabel('Pembulatan').onChange?.({ target: { value: '100' } });
        overrides = applyWrites(overrides);
        html = renderModal(props, overrides);

        expect(buttonByLabel('Pratinjau').disabled).toBe(false);
        await buttonByLabel('Pratinjau').onClick?.();

        const expectedPreviewPayload: BulkPriceUpdatePayload = {
            target_type: 'products',
            branch_id: 'b1',
            ids: ['p1', 'p2'],
            field: 'price',
            mode: 'percent',
            value: 10,
            round_to: 100,
            dry_run: true,
        };
        expect(api.bulkUpdatePrice).toHaveBeenCalledTimes(1);
        expect(api.bulkUpdatePrice).toHaveBeenCalledWith(expectedPreviewPayload);

        overrides = applyWrites(overrides);
        html = renderModal(props, overrides);

        expect(html).toContain('Harga Sebelum');
        expect(html).toContain('Harga Sesudah');
        expect(html).toContain('Biaya Sebelum');
        expect(html).toContain('Biaya Sesudah');
        expect(html).toContain('Spanduk');
        expect(html).toContain('Brosur');
        expect(html).toContain('Rp 100.000');
        expect(html).toContain('Rp 110.000');
        expect(html).toContain('Rp 120.000');
        expect(html).toContain('Rp 5.000');
        expect(html).toContain('Rp 5.500');
        expect(html).toContain('Rp 2.000');
        expect(html).toContain('Biaya melebihi harga');
        expect(html).toContain('Terdapat biaya yang melebihi harga setelah perubahan.');
        expect(html).toContain('bg-warning-container');
        expect(html).toContain('Konfirmasi Perubahan');
        expect(html).toContain('Kembali');
        expect(api.bulkUpdatePrice).not.toHaveBeenCalledWith(
            expect.objectContaining({ dry_run: false })
        );
    });

    it('test_confirm_calls_dry_run_false_and_calls_onDone_only_after_confirm', async () => {
        const onDone = vi.fn();
        const props = modalProps({ onDone, ids: ['p1'] });
        let overrides: Record<number, unknown> = {};
        const entered = await enterValue(props, overrides, '10');
        overrides = entered.overrides;
        renderModal(props, overrides);

        await buttonByLabel('Pratinjau').onClick?.();
        expect(onDone).not.toHaveBeenCalled();
        overrides = applyWrites(overrides);
        renderModal(props, overrides);

        expect(
            vi.mocked(api.bulkUpdatePrice).mock.calls.map(
                ([payload]) => (payload as BulkPriceUpdatePayload).dry_run
            )
        ).not.toContain(false);

        await buttonByLabel('Konfirmasi Perubahan').onClick?.();

        expect(api.bulkUpdatePrice).toHaveBeenCalledTimes(2);
        expect(api.bulkUpdatePrice).toHaveBeenLastCalledWith(
            expect.objectContaining({
                target_type: 'products',
                branch_id: 'b1',
                ids: ['p1'],
                field: 'price',
                mode: 'percent',
                value: 10,
                round_to: null,
                dry_run: false,
            })
        );
        expect(onDone).toHaveBeenCalledTimes(1);
    });

    it('test_field_mode_flat_and_rounding_empty_payload', async () => {
        const props = modalProps({ ids: ['p1'], defaultBranchId: 'b1' });
        let overrides: Record<number, unknown> = {};
        let html = renderModal(props, overrides);

        expect(html).toContain('Perubahan (%)');
        selectByLabel('Kolom').onChange?.({ target: { value: 'both' } });
        overrides = applyWrites(overrides);
        html = renderModal(props, overrides);
        selectByLabel('Mode').onChange?.({ target: { value: 'flat' } });
        overrides = applyWrites(overrides);
        html = renderModal(props, overrides);

        expect(html).toContain('Perubahan (Rp)');
        inputByLabel('Perubahan (Rp)').onChange?.({ target: { value: '1000' } });
        overrides = applyWrites(overrides);
        renderModal(props, overrides);

        await buttonByLabel('Pratinjau').onClick?.();

        expect(api.bulkUpdatePrice).toHaveBeenCalledWith({
            target_type: 'products',
            branch_id: 'b1',
            ids: ['p1'],
            field: 'both',
            mode: 'flat',
            value: 1000,
            round_to: null,
            dry_run: true,
        });
    });

    it('test_owner_material_branch_selector_allows_global_master_null_branch', async () => {
        const props = modalProps({
            targetType: 'materials',
            ids: ['m1'],
            isOwner: true,
            defaultBranchId: undefined,
        });
        let overrides: Record<number, unknown> = {};
        let html = renderModal(props, overrides);

        expect(html).toContain('Semua cabang (master)');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Cabang Dua');
        expect(html).not.toContain('Cabang Tiga');
        expect(selectByLabel('Cabang').value).toBe('global');

        const entered = await enterValue(props, overrides, '10');
        overrides = entered.overrides;
        renderModal(props, overrides);

        await buttonByLabel('Pratinjau').onClick?.();

        expect(api.bulkUpdatePrice).toHaveBeenCalledWith(
            expect.objectContaining({
                target_type: 'materials',
                branch_id: null,
                ids: ['m1'],
                dry_run: true,
            })
        );

        vi.mocked(api.bulkUpdatePrice).mockClear();
        let branchOverrides: Record<number, unknown> = {};
        renderModal(props, branchOverrides);
        selectByLabel('Cabang').onChange?.({ target: { value: 'b2' } });
        branchOverrides = applyWrites(branchOverrides);
        renderModal(props, branchOverrides);
        const withBranch = await enterValue(props, branchOverrides, '10');
        renderModal(props, withBranch.overrides);

        await buttonByLabel('Pratinjau').onClick?.();

        expect(api.bulkUpdatePrice).toHaveBeenCalledWith(
            expect.objectContaining({
                target_type: 'materials',
                branch_id: 'b2',
                ids: ['m1'],
                dry_run: true,
            })
        );
    });

    it('test_owner_products_require_branch_and_do_not_offer_global_option', async () => {
        const props = modalProps({
            targetType: 'products',
            ids: ['p1'],
            isOwner: true,
            defaultBranchId: undefined,
        });
        let overrides: Record<number, unknown> = {};
        let html = renderModal(props, overrides);

        expect(html).toContain('Pilih cabang');
        expect(html).not.toContain('Semua cabang (master)');
        expect(selectByLabel('Cabang').value).toBe('');

        inputByLabel('Perubahan (%)').onChange?.({ target: { value: '10' } });
        overrides = applyWrites(overrides);
        renderModal(props, overrides);
        expect(buttonByLabel('Pratinjau').disabled).toBe(true);

        selectByLabel('Cabang').onChange?.({ target: { value: 'b1' } });
        overrides = applyWrites(overrides);
        renderModal(props, overrides);
        expect(buttonByLabel('Pratinjau').disabled).toBe(false);

        await buttonByLabel('Pratinjau').onClick?.();

        expect(api.bulkUpdatePrice).toHaveBeenCalledWith(
            expect.objectContaining({
                target_type: 'products',
                branch_id: 'b1',
                dry_run: true,
            })
        );
    });

    it('test_manager_branch_is_forced_own_branch_with_no_global_option', async () => {
        const props = modalProps({
            targetType: 'materials',
            ids: ['m1'],
            isOwner: false,
            defaultBranchId: 'b1',
        });
        let overrides: Record<number, unknown> = {};
        let html = renderModal(props, overrides);

        const branchSelect = selectByLabel('Cabang');
        expect(branchSelect.disabled).toBe(true);
        expect(branchSelect.value).toBe('b1');
        expect(html).toContain('Cabang Anda');
        expect(html).toContain('Perubahan hanya berlaku untuk cabang Anda.');
        expect(html).not.toContain('Semua cabang (master)');
        expect(selectByLabel('Cabang').children).toBeDefined();

        const entered = await enterValue(props, overrides, '10');
        overrides = entered.overrides;
        renderModal(props, overrides);
        await buttonByLabel('Pratinjau').onClick?.();

        expect(api.bulkUpdatePrice).toHaveBeenCalledWith(
            expect.objectContaining({
                target_type: 'materials',
                branch_id: 'b1',
                ids: ['m1'],
                dry_run: true,
            })
        );
    });

    it('test_validation_disables_actions_and_prevents_api_calls', async () => {
        const props = modalProps({ ids: ['p1'], defaultBranchId: 'b1' });
        let overrides: Record<number, unknown> = {};
        renderModal(props, overrides);

        expect(buttonByLabel('Pratinjau').disabled).toBe(true);
        expect(api.bulkUpdatePrice).not.toHaveBeenCalled();

        inputByLabel('Perubahan (%)').onChange?.({ target: { value: '1001' } });
        overrides = applyWrites(overrides);
        const html = renderModal(props, overrides);

        expect(inputByLabel('Perubahan (%)').error).toBe(
            'Persentase harus di antara -100 dan 1000.'
        );
        expect(html).toContain('Persentase harus di antara -100 dan 1000.');
        expect(buttonByLabel('Pratinjau').disabled).toBe(true);
        expect(api.bulkUpdatePrice).not.toHaveBeenCalled();

        const emptyProps = modalProps({ ids: [] });
        renderModal(emptyProps);
        expect(buttonByLabel('Pratinjau').disabled).toBe(true);
    });

    it('test_backend_validation_error_is_shown_and_confirmation_never_runs', async () => {
        vi.mocked(api.bulkUpdatePrice).mockRejectedValueOnce(
            new ApiError(422, {
                message: 'Validasi gagal.',
                errors: { ids: ['Daftar item wajib diisi.'] },
            })
        );
        const props = modalProps({ ids: ['p1'] });
        let overrides: Record<number, unknown> = {};
        const entered = await enterValue(props, overrides, '10');
        overrides = entered.overrides;
        renderModal(props, overrides);

        await buttonByLabel('Pratinjau').onClick?.();
        overrides = applyWrites(overrides);
        const html = renderModal(props, overrides);

        expect(api.bulkUpdatePrice).toHaveBeenCalledTimes(1);
        expect(api.bulkUpdatePrice).toHaveBeenCalledWith(
            expect.objectContaining({ dry_run: true })
        );
        expect(html).toContain('role="alert"');
        expect(html).toContain('Daftar item wajib diisi.');
        expect(html).not.toContain('Harga Sebelum');
        expect(harness.buttons.some((button) => button.children === 'Konfirmasi Perubahan')).toBe(
            false
        );
    });
});

describe('bulk price page integrations', () => {
    it('test_products_selection_enables_toolbar_opens_modal_and_success_invalidates_and_clears', async () => {
        harness.user = { role: 'owner', branch: null };
        let overrides: Record<number, unknown> = {};
        let html = renderNode(
            <ProductsPage eyebrow="Administrasi" queryKeyPrefix="owner" />,
            overrides
        );

        expect(harness.crudProps?.selectable).toBe(true);
        expect(harness.crudProps?.selectedIds).toEqual([]);
        expect(buttonByLabel('Ubah Harga Massal').disabled).toBe(true);

        (harness.crudProps!.onSelectionChange as (ids: string[]) => void)(['p1', 'p2']);
        overrides = applyWrites(overrides);
        html = renderNode(
            <ProductsPage eyebrow="Administrasi" queryKeyPrefix="owner" />,
            overrides
        );

        expect(harness.crudProps?.selectedIds).toEqual(['p1', 'p2']);
        expect(buttonByLabel('Ubah Harga Massal').disabled).toBe(false);
        await buttonByLabel('Ubah Harga Massal').onClick?.();
        overrides = applyWrites(overrides);
        html = renderNode(
            <ProductsPage eyebrow="Administrasi" queryKeyPrefix="owner" />,
            overrides
        );

        expect(html).toContain('Pratinjau');
        expect(api.bulkUpdatePrice).not.toHaveBeenCalled();
        selectByLabel('Cabang').onChange?.({ target: { value: 'b1' } });
        overrides = applyWrites(overrides);
        renderNode(<ProductsPage eyebrow="Administrasi" queryKeyPrefix="owner" />, overrides);
        inputByLabel('Perubahan (%)').onChange?.({ target: { value: '10' } });
        overrides = applyWrites(overrides);
        renderNode(<ProductsPage eyebrow="Administrasi" queryKeyPrefix="owner" />, overrides);

        await buttonByLabel('Pratinjau').onClick?.();
        expect(api.bulkUpdatePrice).toHaveBeenLastCalledWith(
            expect.objectContaining({
                target_type: 'products',
                ids: ['p1', 'p2'],
                branch_id: 'b1',
                dry_run: true,
            })
        );
        overrides = applyWrites(overrides);
        renderNode(<ProductsPage eyebrow="Administrasi" queryKeyPrefix="owner" />, overrides);

        await buttonByLabel('Konfirmasi Perubahan').onClick?.();
        expect(api.bulkUpdatePrice).toHaveBeenLastCalledWith(
            expect.objectContaining({ dry_run: false })
        );
        overrides = applyWrites(overrides);
        html = renderNode(
            <ProductsPage eyebrow="Administrasi" queryKeyPrefix="owner" />,
            overrides
        );

        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['products'] });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['owner', 'products'],
        });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(harness.crudProps?.selectedIds).toEqual([]);
        expect(harness.crudProps?.notice).toMatchObject({
            message: 'Harga massal berhasil diperbarui.',
            tone: 'success',
        });
        expect(html).not.toContain('Pratinjau');
    });

    it('test_attributes_selection_toolbar_modal_and_invalidations', async () => {
        harness.user = { role: 'owner', branch: null };
        let overrides: Record<number, unknown> = {};
        let html = renderNode(
            <AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />,
            overrides
        );

        expect(harness.crudProps?.selectable).toBe(true);
        expect(harness.crudProps?.selectedIds).toEqual([]);
        expect(buttonByLabel('Ubah Harga Massal').disabled).toBe(true);

        (harness.crudProps!.onSelectionChange as (ids: string[]) => void)(['a1', 'a2']);
        overrides = applyWrites(overrides);
        renderNode(<AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />, overrides);
        expect(buttonByLabel('Ubah Harga Massal').disabled).toBe(false);
        await buttonByLabel('Ubah Harga Massal').onClick?.();
        overrides = applyWrites(overrides);
        html = renderNode(
            <AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />,
            overrides
        );

        expect(html).toContain('Pratinjau');
        selectByLabel('Cabang').onChange?.({ target: { value: 'b1' } });
        overrides = applyWrites(overrides);
        renderNode(<AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />, overrides);
        inputByLabel('Perubahan (%)').onChange?.({ target: { value: '10' } });
        overrides = applyWrites(overrides);
        renderNode(<AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />, overrides);

        await buttonByLabel('Pratinjau').onClick?.();
        expect(api.bulkUpdatePrice).toHaveBeenLastCalledWith(
            expect.objectContaining({
                target_type: 'attributes',
                ids: ['a1', 'a2'],
                branch_id: 'b1',
                dry_run: true,
            })
        );
        overrides = applyWrites(overrides);
        renderNode(<AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />, overrides);

        await buttonByLabel('Konfirmasi Perubahan').onClick?.();
        overrides = applyWrites(overrides);
        html = renderNode(
            <AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />,
            overrides
        );

        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['attributes'] });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['owner', 'attributes'],
        });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['manager', 'attributes'],
        });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['attribute-types'] });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(harness.crudProps?.selectedIds).toEqual([]);
        expect(harness.crudProps?.notice).toMatchObject({ tone: 'success' });
        expect(html).not.toContain('Pratinjau');
    });

    it('test_owner_materials_selection_modal_global_branch_and_invalidations', async () => {
        harness.user = { role: 'owner', branch: null };
        let overrides: Record<number, unknown> = {};
        let html = renderNode(<OwnerMaterialsPage />, overrides);

        expect(harness.crudProps?.selectable).toBe(true);
        expect(harness.crudProps?.selectedIds).toEqual([]);
        expect(buttonByLabel('Ubah Harga Massal').disabled).toBe(true);

        (harness.crudProps!.onSelectionChange as (ids: string[]) => void)(['m1', 'm2']);
        overrides = applyWrites(overrides);
        renderNode(<OwnerMaterialsPage />, overrides);
        expect(buttonByLabel('Ubah Harga Massal').disabled).toBe(false);
        await buttonByLabel('Ubah Harga Massal').onClick?.();
        overrides = applyWrites(overrides);
        html = renderNode(<OwnerMaterialsPage />, overrides);

        expect(html).toContain('Semua cabang (master)');
        expect(selectByLabel('Cabang').value).toBe('global');
        inputByLabel('Perubahan (%)').onChange?.({ target: { value: '10' } });
        overrides = applyWrites(overrides);
        renderNode(<OwnerMaterialsPage />, overrides);

        await buttonByLabel('Pratinjau').onClick?.();
        expect(api.bulkUpdatePrice).toHaveBeenLastCalledWith(
            expect.objectContaining({
                target_type: 'materials',
                ids: ['m1', 'm2'],
                branch_id: null,
                dry_run: true,
            })
        );
        overrides = applyWrites(overrides);
        renderNode(<OwnerMaterialsPage />, overrides);

        await buttonByLabel('Konfirmasi Perubahan').onClick?.();
        overrides = applyWrites(overrides);
        html = renderNode(<OwnerMaterialsPage />, overrides);

        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['materials', 'all-options'],
        });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['owner', 'materials'],
        });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['manager', 'materials'],
        });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(harness.crudProps?.selectedIds).toEqual([]);
        expect(harness.crudProps?.notice).toMatchObject({ tone: 'success' });
        expect(html).not.toContain('Pratinjau');
    });

    it('test_manager_materials_selection_modal_forced_branch_and_invalidations', async () => {
        harness.user = {
            role: 'manager',
            branch: { id: 'b1', name: 'Cabang Satu', code: null },
        };
        let overrides: Record<number, unknown> = {};
        let html = renderNode(<ManagerMaterialsPage />, overrides);

        expect(harness.crudProps?.selectable).toBe(true);
        (harness.crudProps!.onSelectionChange as (ids: string[]) => void)(['m1']);
        overrides = applyWrites(overrides);
        renderNode(<ManagerMaterialsPage />, overrides);
        await buttonByLabel('Ubah Harga Massal').onClick?.();
        overrides = applyWrites(overrides);
        html = renderNode(<ManagerMaterialsPage />, overrides);

        const branchSelect = selectByLabel('Cabang');
        expect(branchSelect.disabled).toBe(true);
        expect(branchSelect.value).toBe('b1');
        expect(html).not.toContain('Semua cabang (master)');
        expect(html).toContain('Perubahan hanya berlaku untuk cabang Anda.');
        inputByLabel('Perubahan (%)').onChange?.({ target: { value: '10' } });
        overrides = applyWrites(overrides);
        renderNode(<ManagerMaterialsPage />, overrides);

        await buttonByLabel('Pratinjau').onClick?.();
        expect(api.bulkUpdatePrice).toHaveBeenLastCalledWith(
            expect.objectContaining({
                target_type: 'materials',
                ids: ['m1'],
                branch_id: 'b1',
                dry_run: true,
            })
        );
        overrides = applyWrites(overrides);
        renderNode(<ManagerMaterialsPage />, overrides);
        await buttonByLabel('Konfirmasi Perubahan').onClick?.();
        overrides = applyWrites(overrides);
        html = renderNode(<ManagerMaterialsPage />, overrides);

        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['materials'] });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['manager', 'materials'],
        });
        expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(harness.crudProps?.selectedIds).toEqual([]);
        expect(harness.crudProps?.notice).toMatchObject({ tone: 'success' });
        expect(html).not.toContain('Pratinjau');
    });
});
