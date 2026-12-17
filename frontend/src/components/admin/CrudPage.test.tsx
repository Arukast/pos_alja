import { QueryClient, QueryClientProvider, onlineManager } from '@tanstack/react-query';
import { Copy } from 'lucide-react';
import { type ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';

const modalProps: Array<{ title: string; footer?: ReactNode }> = [];

vi.mock('../ui/Modal', () => ({
    Modal: (props: { children: ReactNode; title: string; footer?: ReactNode }) => {
        modalProps.push(props);

        return <div>{props.title}{props.children}</div>;
    },
}));

let buttonProps: Array<Record<string, unknown>> = [];
let checkboxProps: Array<Record<string, unknown>> = [];
let stateCall = 0;
let stateOverrides: Record<number, unknown> = {};
const stateWrites: Array<[number, unknown]> = [];
let captureStateWrites = false;

// SSR cannot keep edited state between renders; capture setter writes so the edit form can be re-rendered.
vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = stateCall++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in stateOverrides ? stateOverrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated = typeof next === 'function'
                        ? (next as (current: unknown) => unknown)(value)
                        : next;

                    if (captureStateWrites) {
                        stateWrites.push([index, updated]);
                    }
                },
            ];
        },
    };
});

vi.mock('../ui/Button', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../ui/Button')>();

    return {
        ...actual,
        Button: (props: Record<string, unknown>) => {
            buttonProps.push(props);

            return (actual.Button as unknown as (props: Record<string, unknown>) => ReactNode)(props);
        },
    };
});

vi.mock('../ui/Checkbox', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../ui/Checkbox')>();

    return {
        ...actual,
        Checkbox: (props: Record<string, unknown>) => {
            checkboxProps.push(props);

            return (actual.Checkbox as unknown as (props: Record<string, unknown>) => ReactNode)(props);
        },
    };
});

import { CrudPage, valuesForFields, type CrudField } from './CrudPage';

interface Row { id: string; name: string; flag: boolean; tags: string[]; is_active: boolean }
const row: Row = { id: 'r1', name: 'Spanduk', flag: false, tags: ['m1'], is_active: true };

function renderPage(
    fields: Array<CrudField<Row>>,
    extra: Record<string, unknown> = {},
    overrides: Record<number, unknown> = {}
): string {
    stateOverrides = overrides;
    stateCall = 0;
    checkboxProps = [];
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    client.setQueryData(['items', '', '', 1], {
        data: [row],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
    });

    return renderToStaticMarkup(
        <QueryClientProvider client={client}>
            <CrudPage
                eyebrow="Admin"
                title="Daftar item"
                queryKey={['items']}
                queryFn={({ page }) => Promise.resolve({ data: [row], links: { first: null, last: null, prev: null, next: null }, meta: { current_page: page, last_page: 1, per_page: 15, total: 1 } })}
                columns={[{ header: 'Nama', cell: (item: Row) => item.name }]}
                fields={fields}
                hideBanner
                {...extra}
            />
        </QueryClientProvider>
    );
}

describe('CrudPage', () => {
    it('test_action_column_is_not_sticky_so_it_never_covers_preceding_values', () => {
        const html = renderPage(
            [{ key: 'name', label: 'Nama' }],
            { update: () => Promise.resolve({}), remove: () => Promise.resolve({}) }
        );

        expect(html).not.toContain('sticky right-0');
        expect(html).toContain('border-l border-outline-variant bg-surface');
        expect(html).not.toContain('shadow-[');
        expect(html).not.toContain('text-brand-primary');
        expect(html).not.toContain('bg-light-surface');
    });

    it('test_default_density_is_comfortable', () => {
        const html = renderPage([{ key: 'name', label: 'Nama' }]);

        expect(html).toContain('h-[52px] px-4 py-3');
        expect(html).toMatch(/<th[^>]*class="[^"]*px-4 py-3/);
        expect(html).not.toContain('h-10 px-3 py-2');
    });

    it('test_compact_density_reaches_the_rendered_cells', () => {
        const html = renderPage([{ key: 'name', label: 'Nama' }], { density: 'compact' });

        expect(html).toContain('h-10 px-3 py-2');
        expect(html).toMatch(/<th[^>]*class="[^"]*px-3 py-2/);
        expect(html).not.toContain('h-[52px]');
    });

    it('test_paused_query_without_data_renders_the_error_state_with_retry', () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        onlineManager.setOnline(false);

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <CrudPage
                    eyebrow="Admin"
                    title="Daftar item"
                    queryKey={['items']}
                    queryFn={({ page }) => Promise.resolve({ data: [row], links: { first: null, last: null, prev: null, next: null }, meta: { current_page: page, last_page: 1, per_page: 15, total: 1 } })}
                    columns={[{ header: 'Nama', cell: (item: Row) => item.name }]}
                    fields={[{ key: 'name', label: 'Nama' }]}
                    hideBanner
                />
            </QueryClientProvider>
        );
        onlineManager.setOnline(true);

        expect(html).toContain('Data gagal dimuat');
        expect(html).toContain('Coba lagi');
        expect(html).not.toContain('Belum ada data.');
    });

    it('test_paused_query_with_data_keeps_rendering_the_cached_rows', () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(['items', '', '', 1], {
            data: [row],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
        });
        onlineManager.setOnline(false);

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <CrudPage
                    eyebrow="Admin"
                    title="Daftar item"
                    queryKey={['items']}
                    queryFn={({ page }) => Promise.resolve({ data: [row], links: { first: null, last: null, prev: null, next: null }, meta: { current_page: page, last_page: 1, per_page: 15, total: 1 } })}
                    columns={[{ header: 'Nama', cell: (item: Row) => item.name }]}
                    fields={[{ key: 'name', label: 'Nama' }]}
                    hideBanner
                />
            </QueryClientProvider>
        );
        onlineManager.setOnline(true);

        expect(html).toContain('Spanduk');
        expect(html).not.toContain('Data gagal dimuat');
    });

    it('test_cancelling_the_form_clears_an_error_notice', () => {
        const onNoticeChange = vi.fn();
        buttonProps = [];
        modalProps.length = 0;

        renderPage(
            [{ key: 'name', label: 'Nama' }],
            {
                notice: { message: 'Nama wajib diisi.', tone: 'error' },
                onNoticeChange,
            }
        );

        const pageModal = modalProps.findLast((props) => props.title === 'Tambah data');
        renderToStaticMarkup(<div>{pageModal?.footer}</div>);
        const batal = buttonProps.findLast((props) => props.children === 'Batal');
        expect(batal).toBeDefined();

        (batal?.onClick as () => void)?.();

        expect(onNoticeChange).toHaveBeenCalledWith(null);
    });

    it('test_hideWhen_removes_fields_from_the_modal', () => {
        const html = renderPage([
            { key: 'name', label: 'Nama' },
            { key: 'secret', label: 'Hidden field', hideWhen: () => true },
        ]);

        expect(html).toContain('Nama');
        expect(html).not.toContain('Hidden field');
    });

    it('test_valuesForFields_keeps_hidden_field_keys', () => {
        const fields: Array<CrudField<Row>> = [
            { key: 'name', label: 'Nama', getValue: (item) => item.name },
            { key: 'secret', label: 'Hidden field', hideWhen: () => true, getValue: () => 'kept' },
        ];

        const values = valuesForFields(row, fields);
        expect(values).toMatchObject({ name: 'Spanduk', secret: 'kept' });
        expect(Object.keys(values)).toEqual(['name', 'secret']);
    });

    it('test_read_only_mode_offers_Lihat_and_disables_all_fields', () => {
        const html = renderPage(
            [
                { key: 'name', label: 'Nama' },
                { key: 'flag', label: 'Aktif', type: 'checkbox' },
                { key: 'category', label: 'Kategori', type: 'select', options: [{ value: 'a', label: 'A' }] },
            ],
            {
                readOnly: true,
                viewTitle: 'Lihat data',
                create: () => Promise.resolve(),
                update: () => Promise.resolve(),
                remove: () => Promise.resolve(),
            }
        );

        expect(html).toContain('aria-label="Lihat Spanduk"');
        expect(html).toContain('title="Lihat"');
        expect(html).not.toContain('>Lihat</button>');
        expect(html).toContain('Lihat data');
        expect(html).not.toContain('>Simpan</button>');
        expect(html).not.toContain('>Tambah data</button>');
        expect(html).not.toContain('>Ubah</button>');
        expect(html).not.toContain('>Hapus</button>');

        const modalMarkup = html.slice(html.indexOf('Lihat data'));
        expect(modalMarkup.match(/<input[^>]*disabled/g)).toHaveLength(2);
        expect(modalMarkup).toMatch(/<select[^>]*disabled/);
    });

    it('test_custom_fields_receive_read_only_as_disabled', () => {
        const html = renderPage(
            [
                { key: 'name', label: 'Nama' },
                {
                    key: 'custom',
                    label: 'Aksi khusus',
                    type: 'custom',
                    render: (_values, _setValues, _errors, disabled) => (
                        <button type="button" disabled={disabled}>
                            Aksi khusus
                        </button>
                    ),
                },
            ],
            { readOnly: true, viewTitle: 'Lihat data' }
        );

        expect(html).toMatch(/<button[^>]*disabled[^>]*>Aksi khusus<\/button>/);
    });

    it('test_field_options_receive_the_row_and_the_current_values', () => {
        const seen: Array<[unknown, unknown]> = [];
        const html = renderPage([
            { key: 'name', label: 'Nama' },
            {
                key: 'category',
                label: 'Kategori',
                type: 'select',
                options: (editRow, values) => {
                    seen.push([editRow, values]);

                    return [{ value: 'a', label: `A-${String(values.name)}` }];
                },
            },
        ]);

        expect(html).toContain('A-');
        expect(seen[0][0]).toBeNull();
        expect(seen[0][1]).toEqual({});
    });

    it('test_sortable_header_marks_the_active_column_ascending', () => {
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        client.setQueryData(['items', 'name', 'asc', 1], {
            data: [row],
            links: { first: null, last: null, prev: null, next: null },
            meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
        });

        const html = renderToStaticMarkup(
            <QueryClientProvider client={client}>
                <CrudPage
                    eyebrow="Admin"
                    title="Daftar item"
                    queryKey={['items']}
                    queryFn={({ page }) => Promise.resolve({ data: [row], links: { first: null, last: null, prev: null, next: null }, meta: { current_page: page, last_page: 1, per_page: 15, total: 1 } })}
                    columns={[
                        { header: 'Nama', sortKey: 'name', cell: (item: Row) => item.name },
                        { header: 'Flag', cell: (item: Row) => String(item.flag) },
                    ]}
                    fields={[{ key: 'name', label: 'Nama' }]}
                    initialSort={{ sort: 'name', direction: 'asc' }}
                    hideBanner
                />
            </QueryClientProvider>
        );

        expect(html).toContain('aria-sort="ascending"');
        expect(html).toMatch(/<button[^>]*aria-label="Urutkan Nama"[^>]*>/);
        expect(html).toContain('>Flag</th>');
        expect(html).not.toContain('Urutkan Flag');
        expect(html.match(/aria-sort=/g)).toHaveLength(1);
    });

    it('test_guardSave_intercepts_simpan_before_the_save_mutation', async () => {
        const create = vi.fn().mockResolvedValue({});
        let intercepted: { row: unknown; save: () => void } | undefined;
        buttonProps = [];

        renderPage([{ key: 'name', label: 'Nama' }], {
            create,
            guardSave: (_values: unknown, row: unknown, save: () => void) => {
                intercepted = { row, save };
            },
        });

        const pageModal = modalProps.findLast((props) => props.title === 'Tambah data');
        renderToStaticMarkup(<div>{pageModal?.footer}</div>);
        const simpan = buttonProps.findLast((props) => props.children === 'Simpan');
        expect(simpan).toBeDefined();

        (simpan?.onClick as () => void)?.();

        expect(create).not.toHaveBeenCalled();
        expect(intercepted?.row).toBeNull();

        intercepted?.save();

        await vi.waitFor(() => expect(create).toHaveBeenCalledTimes(1));
    });

    it('test_selectable_pages_render_header_and_row_checkboxes_and_report_selection', () => {
        const onSelectionChange = vi.fn();
        const html = renderPage(
            [{ key: 'name', label: 'Nama' }],
            {
                selectable: true,
                selectedIds: ['r1'],
                onSelectionChange,
            }
        );

        expect(html).toContain('aria-label="Pilih semua item di halaman ini"');
        expect(html).toContain('aria-label="Pilih Spanduk"');

        const header = checkboxProps.find(
            (props) => props['aria-label'] === 'Pilih semua item di halaman ini'
        );
        const rowCheckbox = checkboxProps.find((props) => props['aria-label'] === 'Pilih Spanduk');
        expect(header?.checked).toBe(true);
        expect(rowCheckbox?.checked).toBe(true);

        (rowCheckbox?.onChange as ((event: { target: { checked: boolean } }) => void) | undefined)?.({
            target: { checked: false },
        });
        expect(onSelectionChange).toHaveBeenLastCalledWith([]);

        (header?.onChange as ((event: { target: { checked: boolean } }) => void) | undefined)?.({
            target: { checked: false },
        });
        expect(onSelectionChange).toHaveBeenLastCalledWith([]);
    });

    it('test_select_all_adds_current_page_rows_and_preserves_rows_from_other_pages', () => {
        const onSelectionChange = vi.fn();
        renderPage(
            [{ key: 'name', label: 'Nama' }],
            {
                selectable: true,
                selectedIds: ['other-page-id'],
                onSelectionChange,
            }
        );

        const header = checkboxProps.find(
            (props) => props['aria-label'] === 'Pilih semua item di halaman ini'
        );
        const rowCheckbox = checkboxProps.find((props) => props['aria-label'] === 'Pilih Spanduk');
        expect(header?.checked).toBe(false);
        expect(rowCheckbox?.checked).toBe(false);

        (header?.onChange as ((event: { target: { checked: boolean } }) => void) | undefined)?.({
            target: { checked: true },
        });
        expect(onSelectionChange).toHaveBeenLastCalledWith(['other-page-id', 'r1']);

        (rowCheckbox?.onChange as ((event: { target: { checked: boolean } }) => void) | undefined)?.({
            target: { checked: true },
        });
        expect(onSelectionChange).toHaveBeenLastCalledWith(['other-page-id', 'r1']);
    });

    it('test_non_selectable_pages_render_no_selection_column', () => {
        const html = renderPage([{ key: 'name', label: 'Nama' }]);

        expect(checkboxProps).toHaveLength(0);
        expect(html).not.toContain('Pilih semua item di halaman ini');
        expect(html).not.toContain('aria-label="Pilih Spanduk"');
    });

    it('test_guardSave_intercepts_the_edit_row_before_update', async () => {
        const update = vi.fn().mockResolvedValue({});
        let intercepted: { row: unknown; save: () => void } | undefined;
        const fields: Array<CrudField<Row>> = [
            { key: 'name', label: 'Nama' },
            { key: 'is_active', label: 'Aktif', type: 'checkbox' },
        ];
        const extra = {
            update,
            guardSave: (_values: unknown, editRow: unknown, save: () => void) => {
                intercepted = { row: editRow, save };
            },
        };
        buttonProps = [];
        modalProps.length = 0;

        renderPage(fields, extra);

        const ubah = buttonProps.find((props) => props['aria-label'] === 'Ubah Spanduk');
        expect(ubah).toBeDefined();

        stateWrites.length = 0;
        captureStateWrites = true;
        (ubah?.onClick as () => void)?.();
        captureStateWrites = false;
        expect(stateWrites.length).toBeGreaterThan(0);

        const overrides: Record<number, unknown> = {};
        for (const [index, value] of stateWrites) {
            overrides[index] = value;
        }

        buttonProps = [];
        modalProps.length = 0;
        renderPage(fields, extra, overrides);

        const editModal = modalProps.findLast((props) => props.title === 'Ubah data');
        renderToStaticMarkup(<div>{editModal?.footer}</div>);
        const simpan = buttonProps.findLast((props) => props.children === 'Simpan');
        expect(simpan).toBeDefined();

        (simpan?.onClick as () => void)?.();

        expect(intercepted?.row).toBe(row);
        expect(intercepted?.row).toMatchObject({ id: 'r1', is_active: true });
        expect(update).not.toHaveBeenCalled();

        intercepted?.save();

        await vi.waitFor(() => expect(update).toHaveBeenCalledTimes(1));
    });

    it('test_descriptor_row_actions_compose_Ubah_then_caller_with_Hapus_in_overflow', () => {
        const html = renderPage([{ key: 'name', label: 'Nama' }], {
            update: () => Promise.resolve({}),
            remove: () => Promise.resolve({}),
            rowActions: () => [{ key: 'salin', label: 'Salin', icon: Copy }],
        });

        const ubahIndex = html.indexOf('aria-label="Ubah Spanduk"');
        const salinIndex = html.indexOf('aria-label="Salin"');

        expect(ubahIndex).toBeGreaterThan(-1);
        expect(salinIndex).toBeGreaterThan(ubahIndex);
        expect(html).toContain('aria-haspopup="menu"');
        expect(html).toContain('aria-label="Aksi lainnya untuk Spanduk"');
        expect(html).toContain('title="Ubah"');
        expect(html).not.toContain('>Ubah</button>');
        expect(html).not.toContain('>Hapus</button>');
        expect(html).toContain('>Aksi</th>');
    });

    it('test_read_only_descriptor_row_actions_compose_Lihat_then_caller_without_overflow', () => {
        const html = renderPage([{ key: 'name', label: 'Nama' }], {
            readOnly: true,
            update: () => Promise.resolve({}),
            remove: () => Promise.resolve({}),
            rowActions: () => [{ key: 'salin', label: 'Salin', icon: Copy }],
        });

        const lihatIndex = html.indexOf('aria-label="Lihat Spanduk"');
        const salinIndex = html.indexOf('aria-label="Salin"');

        expect(lihatIndex).toBeGreaterThan(-1);
        expect(salinIndex).toBeGreaterThan(lihatIndex);
        expect(html).not.toContain('aria-haspopup="menu"');
        expect(html).not.toContain('aria-label="Ubah Spanduk"');
    });

    it('test_canEditRow_false_hides_Ubah_and_leaves_only_the_overflow_trigger_for_delete', () => {
        const html = renderPage([{ key: 'name', label: 'Nama' }], {
            update: () => Promise.resolve({}),
            remove: () => Promise.resolve({}),
            canEditRow: () => false,
        });

        expect(html).not.toContain('aria-label="Ubah Spanduk"');
        expect(html).toContain('aria-haspopup="menu"');
        expect(html).toContain('aria-label="Aksi lainnya untuk Spanduk"');
        expect(html).not.toContain('>Hapus</button>');
    });

    it('test_legacy_ReactNode_rowActions_still_render_with_text_buttons_transitionally', () => {
        const html = renderPage([{ key: 'name', label: 'Nama' }], {
            update: () => Promise.resolve({}),
            remove: () => Promise.resolve({}),
            rowActions: () => <span>LegacyAksi</span>,
        });

        expect(html).toContain('LegacyAksi');
        expect(html).toContain('>Ubah</button>');
        expect(html).toContain('>Hapus</button>');
    });
});
