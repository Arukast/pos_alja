import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Attribute, Branch, Product } from '../../api/types';

type SelectProps = {
    label?: string;
    value?: string;
    onChange?: (event?: { target?: { value?: string } }) => void;
    children?: ReactNode;
    [key: string]: unknown;
};

type CheckboxProps = {
    label?: string;
    checked?: boolean;
    disabled?: boolean;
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

const harness = vi.hoisted(() => ({
    stateIndex: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
    selects: [] as SelectProps[],
    checkboxes: [] as CheckboxProps[],
    buttons: [] as ButtonProps[],
    mutations: [] as Array<{
        config: MutationConfig;
        mutate: (variables: unknown) => Promise<unknown>;
    }>,
    invalidateQueries: vi.fn(),
    branches: [] as Branch[],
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

vi.mock('../../hooks/useBranches', () => ({
    useBranches: () => ({ data: { data: harness.branches } }),
}));

vi.mock('../../api/queries', () => ({
    api: {
        copyProductMulti: vi.fn(),
        copyAttributeMulti: vi.fn(),
    },
}));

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

import { api } from '../../api/queries';
import { ApiError } from '../../lib/errors';
import { CopyAttributeModal } from './AttributesPage';
import { CopyProductModal } from './ProductsPage';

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
const branchThree: Branch = { ...branchOne, id: 'b3', name: 'Cabang Tiga' };
const inactiveBranch: Branch = {
    ...branchOne,
    id: 'b4',
    name: 'Cabang Empat',
    is_active: false,
};

const product: Product = {
    id: 'p1',
    name: 'Spanduk',
    selling_unit: 'pcs',
    price: '125000.00',
    cost: '80000.00',
    is_active: true,
    branch_id: 'b1',
    branch_name: 'Cabang Satu',
    category: { id: 'c1', name: 'Banner', is_active: true },
    materials: [],
    material_ids: [],
    requires_material: false,
    requires_design: true,
    uses_attributes: false,
    attribute_types: [],
    attribute_type_ids: [],
    compatible_attributes: [],
    attribute_ids: [],
    tiers: [],
};

const attribute: Attribute = {
    id: 'a1',
    name: 'Glossy',
    type: 'finishing',
    type_name: 'Finishing',
    price: '500.00',
    cost: '250.00',
    is_active: true,
    branch_id: 'b1',
    branch: { id: 'b1', name: 'Cabang Satu' },
    material_id: null,
    pricing_unit: 'per_pcs',
    material_usage_per_unit: null,
};

function resetRender() {
    harness.stateIndex = 0;
    harness.writes = [];
    harness.selects = [];
    harness.checkboxes = [];
    harness.buttons = [];
    harness.mutations = [];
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

function checkboxByLabel(label: string) {
    const checkbox = harness.checkboxes.find((props) => props.label === label);

    if (!checkbox) {
        throw new Error(`Checkbox "${label}" was not rendered.`);
    }

    return checkbox;
}

function selectByLabel(label: string) {
    const select = harness.selects.find((props) => props.label === label);

    if (!select) {
        throw new Error(`Select "${label}" was not rendered.`);
    }

    return select;
}

function buttonByLabel(label: string) {
    const button = harness.buttons.find((props) => props.children === label);

    if (!button) {
        throw new Error(`Button "${label}" was not rendered.`);
    }

    return button;
}

function renderProductModal(
    overrides: Record<number, unknown> = {},
    props: Partial<{
        queryKeyPrefix: 'owner' | 'manager';
        onClose: () => void;
        onNotice: (notice: { message: string; tone: 'success' | 'error' }) => void;
    }> = {}
) {
    return renderNode(
        <CopyProductModal
            product={product}
            queryKeyPrefix={props.queryKeyPrefix ?? 'owner'}
            onClose={props.onClose ?? vi.fn()}
            onNotice={props.onNotice ?? vi.fn()}
        />,
        overrides
    );
}

function renderAttributeModal(
    overrides: Record<number, unknown> = {},
    props: Partial<{
        queryKeyPrefix: 'owner' | 'manager';
        onClose: () => void;
        onNotice: (notice: { message: string; tone: 'success' | 'error' }) => void;
    }> = {}
) {
    return renderNode(
        <CopyAttributeModal
            attribute={attribute}
            queryKeyPrefix={props.queryKeyPrefix ?? 'owner'}
            onClose={props.onClose ?? vi.fn()}
            onNotice={props.onNotice ?? vi.fn()}
        />,
        overrides
    );
}

function checkBranches(labels: string[], overrides: Record<number, unknown>) {
    let next = overrides;

    for (const label of labels) {
        renderProductModal(next);
        checkboxByLabel(label).onChange?.({ target: { checked: true } });
        next = applyWrites(next);
    }

    return next;
}

function checkAttributeBranches(labels: string[], overrides: Record<number, unknown>) {
    let next = overrides;

    for (const label of labels) {
        renderAttributeModal(next);
        checkboxByLabel(label).onChange?.({ target: { checked: true } });
        next = applyWrites(next);
    }

    return next;
}

beforeEach(() => {
    harness.branches = [branchOne, branchTwo, branchThree, inactiveBranch];
    harness.invalidateQueries.mockReset();
    harness.invalidateQueries.mockResolvedValue(undefined);
    vi.mocked(api.copyProductMulti).mockReset();
    vi.mocked(api.copyProductMulti).mockResolvedValue({ products: [], skipped: [] });
    vi.mocked(api.copyAttributeMulti).mockReset();
    vi.mocked(api.copyAttributeMulti).mockResolvedValue({ attributes: [] });
});

describe('CopyProductModal', () => {
    it('test_renders_active_target_branch_checkboxes_without_source_and_disables_submit', () => {
        const html = renderProductModal();

        const labels = harness.checkboxes.map((props) => props.label);
        expect(labels).toContain('Cabang Dua');
        expect(labels).toContain('Cabang Tiga');
        expect(labels).not.toContain('Cabang Satu');
        expect(labels).not.toContain('Cabang Empat');
        expect(html).not.toContain('Cabang Satu');
        expect(html).not.toContain('Cabang Empat');
        expect(buttonByLabel('Salin produk').disabled).toBe(true);
        expect(checkboxByLabel('Otomatis salin atribut yang belum ada').checked).toBe(true);
        expect(selectByLabel('Penanganan duplikat').value).toBe('fail');
        expect(html).toContain('Lewati yang sudah ada');
        expect(html).toContain('Gagal jika sudah ada');
    });

    it('test_multiple_checked_branches_post_defaults_and_submit_enables', async () => {
        let overrides: Record<number, unknown> = {};
        overrides = checkBranches(['Cabang Dua', 'Cabang Tiga'], overrides);
        renderProductModal(overrides);

        expect(buttonByLabel('Salin produk').disabled).toBe(false);

        await buttonByLabel('Salin produk').onClick?.();

        expect(api.copyProductMulti).toHaveBeenCalledWith('p1', {
            branch_ids: ['b2', 'b3'],
            auto_copy_attributes: true,
            on_duplicate: 'fail',
        });

        renderProductModal(overrides);
        checkboxByLabel('Cabang Dua').onChange?.({ target: { checked: false } });
        overrides = applyWrites(overrides);
        renderProductModal(overrides);
        expect(checkboxByLabel('Cabang Dua').checked).toBe(false);
    });

    it('test_toggle_and_duplicate_select_change_payload', async () => {
        let overrides = checkBranches(['Cabang Dua'], {});
        renderProductModal(overrides);
        checkboxByLabel('Otomatis salin atribut yang belum ada').onChange?.({
            target: { checked: false },
        });
        overrides = applyWrites(overrides);
        renderProductModal(overrides);
        selectByLabel('Penanganan duplikat').onChange?.({ target: { value: 'skip' } });
        overrides = applyWrites(overrides);
        renderProductModal(overrides);

        expect(checkboxByLabel('Otomatis salin atribut yang belum ada').checked).toBe(false);
        expect(selectByLabel('Penanganan duplikat').value).toBe('skip');

        await buttonByLabel('Salin produk').onClick?.();

        expect(api.copyProductMulti).toHaveBeenCalledWith('p1', {
            branch_ids: ['b2'],
            auto_copy_attributes: false,
            on_duplicate: 'skip',
        });
    });

    it('test_skipped_branches_render_notice_and_invalidate_keys_then_close', async () => {
        vi.mocked(api.copyProductMulti).mockResolvedValueOnce({
            products: [product],
            skipped: [
                { branch_id: 'b2', branch_name: 'Cabang Dua' },
                { branch_id: 'b3', branch_name: 'Cabang Tiga' },
            ],
        });
        const onClose = vi.fn();
        const onNotice = vi.fn();
        const overrides = checkBranches(['Cabang Dua', 'Cabang Tiga'], {});
        renderProductModal(overrides, { onClose, onNotice });

        await buttonByLabel('Salin produk').onClick?.();

        expect(onNotice).toHaveBeenCalledWith({
            message: expect.stringContaining('Cabang Dua'),
            tone: 'success',
        });
        expect(onNotice.mock.calls[0][0].message).toContain('Cabang Tiga');
        expect(onClose).toHaveBeenCalledTimes(1);
        for (const queryKey of [
            ['products'],
            ['owner', 'products'],
            ['attributes'],
            ['owner', 'attributes'],
            ['manager', 'attributes'],
            ['attributes', 'product-options'],
            ['attribute-types'],
            ['attribute-types', 'product-options'],
            ['categories'],
            ['owner', 'categories'],
            ['manager', 'categories'],
            ['quote-options'],
        ]) {
            expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey });
        }
    });

    it('test_success_without_skipped_shows_success_notice', async () => {
        const onClose = vi.fn();
        const onNotice = vi.fn();
        const overrides = checkBranches(['Cabang Dua'], {});
        renderProductModal(overrides, { onClose, onNotice });

        await buttonByLabel('Salin produk').onClick?.();

        expect(onNotice).toHaveBeenCalledWith({ message: 'Produk disalin.', tone: 'success' });
        expect(onClose).toHaveBeenCalledTimes(1);
    });

    it('test_api_error_is_shown_and_modal_stays_open', async () => {
        vi.mocked(api.copyProductMulti).mockRejectedValueOnce(
            new ApiError(422, {
                message: 'Validasi gagal.',
                errors: { branch_ids: ['Produk dengan nama ini sudah ada di cabang tujuan.'] },
            })
        );
        const onClose = vi.fn();
        const onNotice = vi.fn();
        const overrides = checkBranches(['Cabang Dua'], {});
        renderProductModal(overrides, { onClose, onNotice });

        await buttonByLabel('Salin produk').onClick?.();

        expect(onNotice).toHaveBeenCalledWith({
            message: 'Produk dengan nama ini sudah ada di cabang tujuan.',
            tone: 'error',
        });
        expect(onClose).not.toHaveBeenCalled();
        expect(harness.invalidateQueries).not.toHaveBeenCalled();
    });
});

describe('CopyAttributeModal', () => {
    it('test_renders_active_target_branch_checkboxes_without_source_and_no_option_selectors', () => {
        const html = renderAttributeModal();

        const labels = harness.checkboxes.map((props) => props.label);
        expect(labels).toEqual(['Cabang Dua', 'Cabang Tiga']);
        expect(harness.selects).toHaveLength(0);
        expect(html).not.toContain('Cabang Satu');
        expect(html).not.toContain('Cabang Empat');
        expect(html).not.toContain('Otomatis salin atribut yang belum ada');
        expect(html).not.toContain('Penanganan duplikat');
        expect(buttonByLabel('Salin atribut').disabled).toBe(true);
    });

    it('test_multiple_checked_branches_post_branch_ids_array_only', async () => {
        const overrides = checkAttributeBranches(['Cabang Dua', 'Cabang Tiga'], {});
        renderAttributeModal(overrides);

        expect(buttonByLabel('Salin atribut').disabled).toBe(false);

        await buttonByLabel('Salin atribut').onClick?.();

        expect(api.copyAttributeMulti).toHaveBeenCalledWith('a1', { branch_ids: ['b2', 'b3'] });
    });

    it('test_success_invalidates_keys_and_closes', async () => {
        vi.mocked(api.copyAttributeMulti).mockResolvedValueOnce({ attributes: [attribute] });
        const onClose = vi.fn();
        const onNotice = vi.fn();
        const overrides = checkAttributeBranches(['Cabang Dua'], {});
        renderAttributeModal(overrides, { onClose, onNotice });

        await buttonByLabel('Salin atribut').onClick?.();

        expect(onNotice).toHaveBeenCalledWith({ message: 'Atribut disalin.', tone: 'success' });
        expect(onClose).toHaveBeenCalledTimes(1);
        for (const queryKey of [
            ['attributes'],
            ['owner', 'attributes'],
            ['manager', 'attributes'],
            ['attributes', 'product-options'],
            ['attribute-types'],
            ['attribute-types', 'product-options'],
            ['quote-options'],
        ]) {
            expect(harness.invalidateQueries).toHaveBeenCalledWith({ queryKey });
        }
    });

    it('test_api_error_is_shown_and_modal_stays_open', async () => {
        vi.mocked(api.copyAttributeMulti).mockRejectedValueOnce(
            new ApiError(422, {
                message: 'Validasi gagal.',
                errors: { branch_ids: ['Atribut sudah ada di cabang tujuan: Cabang Dua.'] },
            })
        );
        const onClose = vi.fn();
        const onNotice = vi.fn();
        const overrides = checkAttributeBranches(['Cabang Dua'], {});
        renderAttributeModal(overrides, { onClose, onNotice });

        await buttonByLabel('Salin atribut').onClick?.();

        expect(onNotice).toHaveBeenCalledWith({
            message: 'Atribut sudah ada di cabang tujuan: Cabang Dua.',
            tone: 'error',
        });
        expect(onClose).not.toHaveBeenCalled();
        expect(harness.invalidateQueries).not.toHaveBeenCalled();
    });
});
