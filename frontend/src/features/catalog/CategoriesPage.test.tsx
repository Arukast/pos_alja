import { type ChangeEventHandler, type ReactNode } from 'react';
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
    placeholder?: string;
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

type QueryConfig = {
    queryKey: unknown[];
    queryFn?: () => Promise<unknown>;
};

const invalidateQueries = vi.hoisted(() => vi.fn());
const queryKeys = vi.hoisted(() => [] as unknown[][]);

const description = 'Data tetap tersimpan, tetapi tidak akan tersedia untuk pesanan baru sampai diaktifkan kembali.';
const activeCategory = { id: 'c1', name: 'Kategori A', description: null, is_active: true };

let stateOverrides: Record<number, unknown> = {};
let stateCall = 0;
let queryRows: Array<Record<string, unknown>> = [];
let queryMeta: { current_page: number; last_page: number; per_page: number; total: number } | null =
    null;
let queryConfig: QueryConfig;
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
    useQuery: (config: QueryConfig) => {
        queryConfig = config;
        queryKeys.push(config.queryKey);

        return {
            data: {
                data: queryRows,
                links: { first: null, last: null, prev: null, next: null },
                meta: queryMeta ?? {
                    current_page: 1,
                    last_page: 1,
                    per_page: 20,
                    total: queryRows.length,
                },
            },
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
        categories: vi.fn().mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        }),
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

        return <input value={String(props.value ?? '')} placeholder={props.placeholder} readOnly />;
    },
}));

vi.mock('../../components/ui/Checkbox', () => ({
    Checkbox: (props: CapturedFieldProps) => {
        if (props.label) fieldProps[props.label] = props;

        return <input type="checkbox" checked={Boolean(props.checked)} readOnly />;
    },
}));

const sortHeaders = vi.hoisted(
    () => [] as Array<{ label: string; onSort: (key: string) => void }>
);

vi.mock('../../components/ui/Table', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Table')>();

    return {
        ...actual,
        SortableHeader: (props: Parameters<typeof actual.SortableHeader>[0]) => {
            sortHeaders.push({
                label: props.label,
                onSort: props.onSort,
            });

            return (actual.SortableHeader as (p: typeof props) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Select', () => ({
    Select: (props: CapturedFieldProps & { children?: ReactNode }) => {
        if (props.label) fieldProps[props.label] = props;

        return (
            <div>
                <label>{props.label}</label>
                <select
                    value={String(props.value ?? '')}
                    onChange={
                        props.onChange as unknown as ChangeEventHandler<HTMLSelectElement>
                    }
                >
                    {props.children}
                </select>
            </div>
        );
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
        expect(html).not.toContain('>Ubah</button>');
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

describe('CategoriesPage filters', () => {
    beforeEach(() => {
        queryKeys.length = 0;
        queryRows = [];
        queryMeta = null;
        stateWrites.length = 0;
    });

    it('passes search and status filters through params, query key, and reset key', async () => {
        queryRows = [activeCategory];
        const categoriesSpy = vi.spyOn(api, 'categories').mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
        });

        try {
            stateOverrides = {};
            stateCall = 0;
            renderToStaticMarkup(<CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />);
            const defaultKey = queryConfig.queryKey;

            stateOverrides = { 10: 'banner', 11: '1' };
            stateCall = 0;
            queryKeys.length = 0;
            renderToStaticMarkup(<CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />);
            const filteredKey = queryConfig.queryKey;
            const filteredSignature = JSON.stringify(queryConfig.queryKey);

            expect(filteredKey).not.toEqual(defaultKey);
            expect(filteredSignature).toContain('banner');
            expect(filteredSignature).toContain('is_active');
            expect(filteredKey).toContain(JSON.stringify({ search: 'banner', is_active: '1' }));

            await queryConfig.queryFn?.();
            expect(categoriesSpy).toHaveBeenCalledWith(
                expect.objectContaining({ search: 'banner', is_active: '1', page: 1 })
            );

            stateOverrides = { 10: 'banner', 11: '0' };
            stateCall = 0;
            renderToStaticMarkup(<CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />);
            expect(queryConfig.queryKey).not.toEqual(filteredKey);
            expect(queryConfig.queryKey).toContain(
                JSON.stringify({ search: 'banner', is_active: '0' })
            );
        } finally {
            categoriesSpy.mockRestore();
            stateOverrides = {};
        }
    });

    it('renders search and status filter inputs', () => {
        queryRows = [];
        stateOverrides = {};
        stateCall = 0;
        Object.keys(fieldProps).forEach((key) => delete fieldProps[key]);
        const html = renderToStaticMarkup(
            <CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
        );

        expect(fieldProps['Cari kategori']).toBeDefined();
        expect(fieldProps['Cari kategori']?.placeholder).toBe('Nama atau deskripsi');
        expect(html).toContain('placeholder="Nama atau deskripsi"');
        expect(html).toContain('Semua status');
        expect(html).toContain('>Status</label>');
    });
});

describe('CategoriesPage server pagination', () => {
    beforeEach(() => {
        queryRows = [activeCategory];
        queryMeta = { current_page: 1, last_page: 3, per_page: 20, total: 45 };
        stateOverrides = {};
        stateCall = 0;
        stateWrites.length = 0;
        buttonProps.length = 0;
        Object.keys(fieldProps).forEach((key) => delete fieldProps[key]);
    });

    it('renders Pagination from meta and moves to page 2 after clicking next', () => {
        const html = renderToStaticMarkup(
            <CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
        );

        expect(html).toContain('Menampilkan 1–20 dari 45');

        const next = buttonProps.find(
            (props) => props['aria-label'] === 'Halaman berikutnya'
        );
        expect(next).toBeDefined();

        next?.onClick?.();

        // Index 12 is the page state declared after status.
        expect(stateWrites).toContainEqual([12, 2]);
    });

    it('sends the current page in the query key and request params', async () => {
        const categoriesSpy = vi.spyOn(api, 'categories').mockResolvedValue({
            data: [],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 2, last_page: 3, per_page: 20, total: 45 },
        });

        try {
            stateOverrides = { 12: 2 };
            stateCall = 0;
            queryMeta = { current_page: 2, last_page: 3, per_page: 20, total: 45 };
            renderToStaticMarkup(
                <CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />
            );

            expect(queryConfig.queryKey[queryConfig.queryKey.length - 1]).toBe(2);

            await queryConfig.queryFn?.();
            expect(categoriesSpy).toHaveBeenCalledWith(
                expect.objectContaining({ page: 2 })
            );
        } finally {
            categoriesSpy.mockRestore();
        }
    });

    it('resets page to 1 when search, status, or sort changes', () => {
        stateOverrides = { 12: 2 };
        stateCall = 0;
        renderToStaticMarkup(<CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />);

        fieldProps['Cari kategori']?.onChange?.({
            target: { value: 'banner', checked: false },
        });
        expect(stateWrites).toContainEqual([12, 1]);

        stateWrites.length = 0;
        fieldProps['Status']?.onChange?.({ target: { value: '1', checked: false } });
        expect(stateWrites).toContainEqual([12, 1]);

        stateWrites.length = 0;
        const sortHeader = sortHeaders.find((header) => header.label === 'Nama');
        expect(sortHeader).toBeDefined();
        sortHeader?.onSort('name');
        expect(stateWrites).toContainEqual([12, 1]);
    });
});
