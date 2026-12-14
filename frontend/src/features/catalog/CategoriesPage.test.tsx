import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type CapturedButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    'aria-label'?: string;
    loading?: boolean;
};

type CapturedFieldProps = {
    label?: string;
    value?: unknown;
    checked?: boolean;
    onChange?: (event: { target: { value: string; checked: boolean } }) => void;
};

type CapturedConfirmProps = {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: string;
    confirmLabel: string;
};

type MutationConfig = {
    mutationFn: () => Promise<unknown>;
    onSuccess: () => void;
    onError: (error: unknown) => void;
};

const invalidateQueries = vi.hoisted(() => vi.fn());
const queryKeys = vi.hoisted(() => [] as unknown[][]);

const description = 'Data tetap tersimpan, tetapi tidak akan tersedia untuk pesanan baru sampai diaktifkan kembali.';
const activeCategory = { id: 'c1', name: 'Kategori A', description: null, is_active: true };

let stateOverrides: Record<number, unknown> = {};
let stateCall = 0;
let queryRows: Array<Record<string, unknown>> = [];
let mutationConfig: MutationConfig;
let mutate: ReturnType<typeof vi.fn>;
let confirmProps: CapturedConfirmProps;
const buttonProps: Array<CapturedButtonProps> = [];
const fieldProps: Record<string, CapturedFieldProps> = {};
const stateWrites: Array<[number, unknown]> = [];

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const [value, setValue] = actual.useState(initial);

            return [
                index in stateOverrides ? stateOverrides[index] : value,
                (next: unknown) => {
                    stateWrites.push([index, next]);
                    setValue(next);
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'owner' } }),
}));

vi.mock('@tanstack/react-query', () => ({
    useQueryClient: () => ({ invalidateQueries }),
    useQuery: ({ queryKey }: { queryKey: unknown[] }) => {
        queryKeys.push(queryKey);

        return {
            data: { data: queryRows },
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        };
    },
    useMutation: (config: MutationConfig) => {
        mutationConfig = config;

        return { mutate, isPending: false };
    },
}));

vi.mock('../../api/queries', () => ({
    api: {
        categories: vi.fn().mockResolvedValue({ data: [] }),
        admin: {
            createCategory: vi.fn().mockResolvedValue({}),
            updateCategory: vi.fn().mockResolvedValue({}),
        },
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: CapturedButtonProps) => {
        buttonProps.push(props);

        return <button type="button" aria-label={props['aria-label']} onClick={props.onClick}>{props.children}</button>;
    },
}));

vi.mock('../../components/ui/Input', () => ({
    Input: (props: CapturedFieldProps) => {
        if (props.label) fieldProps[props.label] = props;

        return <input value={String(props.value ?? '')} readOnly />;
    },
}));

vi.mock('../../components/ui/Checkbox', () => ({
    Checkbox: (props: CapturedFieldProps) => {
        if (props.label) fieldProps[props.label] = props;

        return <input type="checkbox" checked={Boolean(props.checked)} readOnly />;
    },
}));

vi.mock('../../components/ui/ConfirmDialog', () => ({
    ConfirmDialog: (props: CapturedConfirmProps) => {
        confirmProps = props;

        return <div>{props.title}{props.description}</div>;
    },
}));

import { api } from '../../api/queries';
import { CategoriesPage } from './CategoriesPage';

function renderPage(overrides: Record<number, unknown> = {}) {
    stateOverrides = overrides;
    stateCall = 0;
    stateWrites.length = 0;
    buttonProps.length = 0;
    Object.keys(fieldProps).forEach((key) => delete fieldProps[key]);
    confirmProps = undefined as unknown as CapturedConfirmProps;

    renderToStaticMarkup(<CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />);

    const simpan = buttonProps.find((props) => props.children === 'Simpan');
    expect(simpan).toBeDefined();

    return simpan as CapturedButtonProps;
}

describe('CategoriesPage deactivation', () => {
    beforeEach(() => {
        mutationConfig = undefined as unknown as MutationConfig;
        mutate = vi.fn(() => mutationConfig.mutationFn());
        invalidateQueries.mockClear();
        vi.mocked(api.admin.createCategory).mockClear();
        vi.mocked(api.admin.updateCategory).mockClear();
    });

    it('test_deactivating_saved_category_waits_for_confirmation', () => {
        const simpan = renderPage({ 1: activeCategory, 2: 'Kategori A', 4: false });

        simpan.onClick?.();

        expect(mutate).not.toHaveBeenCalled();
        expect(api.admin.updateCategory).not.toHaveBeenCalled();
        // Index 7 is useDeactivationConfirm's open flag; SSR props stay stale until a re-render.
        expect(stateWrites).toContainEqual([7, true]);
        expect(confirmProps.description).toBe(description);
        expect(confirmProps.title).toBe('Nonaktifkan kategori?');
        expect(confirmProps.confirmLabel).toBe('Nonaktifkan');

        confirmProps.onConfirm();

        expect(api.admin.updateCategory).toHaveBeenCalledWith('c1', {
            name: 'Kategori A',
            description: null,
            is_active: false,
        });
    });

    it('test_cancelling_the_dialog_does_not_save', () => {
        const simpan = renderPage({ 1: activeCategory, 4: false });

        simpan.onClick?.();
        confirmProps.onClose();

        expect(mutate).not.toHaveBeenCalled();
        expect(api.admin.updateCategory).not.toHaveBeenCalled();
    });

    it('test_activation_saves_immediately', () => {
        const simpan = renderPage({ 1: { ...activeCategory, is_active: false }, 4: true });

        simpan.onClick?.();

        expect(api.admin.updateCategory).toHaveBeenCalledWith('c1', {
            name: '',
            description: null,
            is_active: true,
        });
        expect(confirmProps.open).toBe(false);
    });

    it('test_creating_an_inactive_category_saves_immediately', () => {
        const simpan = renderPage({ 4: false });

        simpan.onClick?.();

        expect(api.admin.createCategory).toHaveBeenCalledWith({
            name: '',
            description: null,
            is_active: false,
        });
        expect(api.admin.updateCategory).not.toHaveBeenCalled();
    });

    it('shows the category description and prefills it for editing', () => {
        queryRows = [
            {
                ...activeCategory,
                description: 'Produk jadi siap dijual.',
            },
        ];
        stateOverrides = {};
        stateCall = 0;
        stateWrites.length = 0;
        buttonProps.length = 0;

        const html = renderToStaticMarkup(
            <CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
        );
        expect(html).toContain('Produk jadi siap dijual.');

        const ubah = buttonProps.find(
            (props) => props['aria-label'] === 'Ubah Kategori A'
        );
        expect(ubah).toBeDefined();
        ubah?.onClick?.();

        expect(stateWrites).toContainEqual([1, queryRows[0]]);
        expect(stateWrites).toContainEqual([2, 'Kategori A']);
        expect(stateWrites).toContainEqual([3, 'Produk jadi siap dijual.']);

        queryRows = [];
    });

    it('saves an edited description', () => {
        queryRows = [];
        const simpan = renderPage({
            1: { ...activeCategory, description: 'Deskripsi lama' },
            2: 'Kategori A',
            3: 'Deskripsi baru',
            4: true,
        });

        simpan.onClick?.();

        expect(api.admin.updateCategory).toHaveBeenCalledWith('c1', {
            name: 'Kategori A',
            description: 'Deskripsi baru',
            is_active: true,
        });
    });

    it('test_saving_a_category_invalidates_quote_options', () => {
        const simpan = renderPage({ 1: activeCategory, 2: 'Kategori A', 4: true });

        simpan.onClick?.();
        mutationConfig.onSuccess();

        expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
    });

    it('caches the category list under the prefixed categories key so product invalidations match', () => {
        queryKeys.length = 0;
        renderPage();

        expect(
            queryKeys.some((key) => key[0] === 'owner' && key[1] === 'categories')
        ).toBe(true);
    });
});
