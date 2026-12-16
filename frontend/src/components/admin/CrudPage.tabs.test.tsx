import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

type ButtonProps = {
    children?: ReactNode;
    role?: string;
    'aria-selected'?: boolean;
    'aria-controls'?: string;
    'aria-label'?: string;
    onClick?: () => void;
    [key: string]: unknown;
};

type InputProps = {
    label?: string;
    value?: string;
    error?: string;
    onChange?: (event: { target: { value: string } }) => void;
    [key: string]: unknown;
};

const buttonProps: ButtonProps[] = [];
const inputProps: InputProps[] = [];
let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};
let stateWrites: Array<[number, unknown]> = [];
let captureWrites = false;

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const resolved =
                typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in stateOverrides ? stateOverrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    if (captureWrites) {
                        stateWrites.push([index, updated]);
                    }
                },
            ];
        },
    };
});

vi.mock('../ui/Modal', () => ({
    Modal: ({
        title,
        children,
        footer,
    }: {
        title: string;
        children?: ReactNode;
        footer?: ReactNode;
    }) => (
        <div>
            {title}
            {children}
            {footer}
        </div>
    ),
}));

vi.mock('../ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../ui/Button')>();

    return {
        ...actual,
        Button: (props: ButtonProps) => {
            buttonProps.push(props);

            return (actual.Button as unknown as (props: ButtonProps) => ReactNode)(props);
        },
    };
});

vi.mock('../ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../ui/Input')>();

    return {
        ...actual,
        Input: (props: InputProps) => {
            inputProps.push(props);

            return (actual.Input as unknown as (props: InputProps) => ReactNode)(props);
        },
    };
});

import { ApiError } from '../../lib/errors';
import { CrudPage, type CrudField } from './CrudPage';

interface TabRow {
    id: string;
    name: string;
    material: string;
    attribute: string;
    tier: string;
}

const tabFields: Array<CrudField<TabRow>> = [
    { key: 'name', label: 'Nama', defaultValue: 'Produk A', group: 'general' },
    { key: 'material', label: 'Bahan', defaultValue: 'Bahan A', group: 'materials' },
    { key: 'attribute', label: 'Atribut', defaultValue: 'Atribut A', group: 'attributes' },
    { key: 'tier', label: 'Tier', defaultValue: 'Tier A', group: 'tiers' },
];

const tabGroups = [
    { id: 'general', label: 'Umum & Harga' },
    { id: 'materials', label: 'Bahan & BOM' },
    { id: 'attributes', label: 'Atribut & Varian' },
    { id: 'tiers', label: 'Tier Jumlah' },
];

function renderTabs({
    overrides = {},
    create = vi.fn().mockResolvedValue({}),
}: {
    overrides?: Record<number, unknown>;
    create?: (values: Record<string, unknown>) => Promise<unknown>;
} = {}) {
    stateOverrides = overrides;
    stateCall = 0;
    buttonProps.length = 0;
    inputProps.length = 0;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    const html = renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <CrudPage<TabRow>
                eyebrow="Admin"
                title="Daftar item"
                queryKey={['items']}
                queryFn={() =>
                    Promise.resolve({
                        data: [],
                        links: { first: null, last: null, prev: null, next: null },
                        meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 },
                    })
                }
                columns={[{ header: 'Nama', cell: (item: TabRow) => item.name }]}
                fields={tabFields}
                fieldGroups={tabGroups}
                hideBanner
                create={create}
            />
        </QueryClientProvider>
    );

    return { html, create };
}

function textContent(node: ReactNode): string {
    if (typeof node === 'string' || typeof node === 'number') {
        return String(node);
    }

    if (Array.isArray(node)) {
        return node.map(textContent).join('');
    }

    if (node !== null && node !== undefined && typeof node === 'object' && 'props' in node) {
        return textContent((node as { props?: { children?: ReactNode } }).props?.children);
    }

    return '';
}

function findButton(text: string): ButtonProps {
    const button = buttonProps.find((props) => textContent(props.children).trim() === text);
    expect(button).toBeDefined();

    return button!;
}

function findTab(label: string): ButtonProps {
    const button = buttonProps.find(
        (props) =>
            props.role === 'tab'
            && (props['aria-label']?.startsWith(label)
                || textContent(props.children).trim().startsWith(label))
    );
    expect(button).toBeDefined();

    return button!;
}

function capture(trigger: () => void): Record<number, unknown> {
    stateWrites = [];
    captureWrites = true;
    trigger();
    captureWrites = false;
    const next: Record<number, unknown> = {};

    for (const [index, value] of stateWrites) {
        next[index] = value;
    }

    return next;
}

function panelTag(html: string, id: string): string {
    const escaped = id.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const match = html.match(new RegExp(`<div[^>]*id="${escaped}"[^>]*>`));
    expect(match).not.toBeNull();

    return match![0];
}

function openCreate(create: (values: Record<string, unknown>) => Promise<unknown>) {
    renderTabs({ create });
    const opened = capture(() => findButton('Tambah data').onClick?.());

    return opened;
}

beforeEach(() => {
    stateOverrides = {};
    stateCall = 0;
    stateWrites = [];
    captureWrites = false;
    buttonProps.length = 0;
    inputProps.length = 0;
});

describe('CrudPage grouped form tabs', () => {
    it('test_switching_tabs_keeps_values_and_submits_all_fields', async () => {
        const create = vi.fn().mockResolvedValue({});
        let overrides = openCreate(create);
        let rendered = renderTabs({ overrides, create });

        const generalTab = findTab('Umum & Harga');
        const materialsTab = findTab('Bahan & BOM');
        expect(generalTab['aria-selected']).toBe(true);
        expect(materialsTab['aria-selected']).toBe(false);
        expect(panelTag(rendered.html, generalTab['aria-controls']!)).not.toContain('hidden');
        expect(panelTag(rendered.html, materialsTab['aria-controls']!)).toContain('hidden');

        const nameInput = inputProps.find((props) => props.label === 'Nama');
        expect(nameInput?.value).toBe('Produk A');
        const edited = capture(() =>
            nameInput?.onChange?.({ target: { value: 'Produk Baru' } })
        );
        overrides = { ...overrides, ...edited };

        rendered = renderTabs({ overrides, create });
        const switched = capture(() => findTab('Bahan & BOM').onClick?.());
        overrides = { ...overrides, ...switched };

        rendered = renderTabs({ overrides, create });
        const activeMaterials = findTab('Bahan & BOM');
        const inactiveGeneral = findTab('Umum & Harga');
        expect(activeMaterials['aria-selected']).toBe(true);
        expect(inactiveGeneral['aria-selected']).toBe(false);
        expect(panelTag(rendered.html, activeMaterials['aria-controls']!)).not.toContain('hidden');
        expect(panelTag(rendered.html, inactiveGeneral['aria-controls']!)).toContain('hidden');

        findButton('Simpan').onClick?.();
        await vi.waitFor(() => expect(create).toHaveBeenCalledTimes(1));
        expect(create).toHaveBeenCalledWith({
            name: 'Produk Baru',
            material: 'Bahan A',
            attribute: 'Atribut A',
            tier: 'Tier A',
        });
    });

    it('test_save_error_switches_to_the_tab_with_the_error_and_marks_tabs', async () => {
        const create = vi
            .fn()
            .mockRejectedValue(
                new ApiError(422, {
                    message: 'Validasi gagal',
                    errors: { attribute: ['Atribut wajib dipilih.'] },
                })
            );
        let overrides = openCreate(create);
        renderTabs({ overrides, create });
        expect(findTab('Atribut & Varian')['aria-selected']).toBe(false);

        stateWrites = [];
        captureWrites = true;
        findButton('Simpan').onClick?.();
        await vi.waitFor(() =>
            expect(stateWrites.some(([, value]) => value === 'attributes')).toBe(true)
        );
        captureWrites = false;
        const errorOverrides: Record<number, unknown> = {};

        for (const [index, value] of stateWrites) {
            errorOverrides[index] = value;
        }

        overrides = { ...overrides, ...errorOverrides };
        const rendered = renderTabs({ overrides, create });
        const errorTab = findTab('Atribut & Varian');
        const generalTab = findTab('Umum & Harga');
        expect(errorTab['aria-selected']).toBe(true);
        expect(errorTab['aria-label']).toContain('1 kesalahan');
        expect(panelTag(rendered.html, errorTab['aria-controls']!)).not.toContain('hidden');
        expect(panelTag(rendered.html, generalTab['aria-controls']!)).toContain('hidden');
        expect(rendered.html).toContain('Atribut wajib dipilih.');
        expect(rendered.html).toContain('bg-error-container');
        expect(rendered.html).toContain('text-on-error-container');
        expect(rendered.html).not.toContain('bg-red-600');
        expect(rendered.html).toContain('bg-surface border-b border-outline-variant');
        expect(inputProps.find((props) => props.label === 'Atribut')?.error).toBe(
            'Atribut wajib dipilih.'
        );

        const backToGeneral = capture(() => findTab('Umum & Harga').onClick?.());
        renderTabs({ overrides: { ...overrides, ...backToGeneral }, create });
        expect(findTab('Umum & Harga')['aria-selected']).toBe(true);
        expect(findTab('Atribut & Varian')['aria-label']).toContain('1 kesalahan');
    });
});
