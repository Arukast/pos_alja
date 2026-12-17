import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type {
    Branch,
    Material,
    UserRecord,
    WasteReport,
    WasteReportItem,
    WasteReportMaterial,
} from '../../api/types';
import { formatDate, todayIso } from '../../lib/dates';
import { formatMoney, formatQuantity } from '../../lib/money';
import { quantityWithUnit } from '../../lib/units';

type QueryConfig = {
    queryKey: readonly unknown[];
    queryFn: () => Promise<unknown>;
};

type CapturedButtonProps = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
    variant?: string;
    size?: string;
    className?: string;
    'aria-label'?: string;
    'aria-pressed'?: boolean;
};

type CapturedFieldProps = {
    label?: string;
    value?: unknown;
    placeholder?: string;
    onChange?: (event: { target: { value: string } }) => void;
};

const hookState = vi.hoisted(() => ({
    call: 0,
    overrides: {} as Record<number, unknown>,
    writes: [] as Array<[number, unknown]>,
    capture: false,
}));

const state = vi.hoisted(() => ({
    role: 'owner' as 'owner' | 'manager',
    branches: [] as Branch[],
    branchesEnabled: undefined as boolean | undefined,
    report: undefined as WasteReport | undefined,
    loading: false,
    error: false,
    paused: false,
    refetch: vi.fn(),
    materials: undefined as { data: Material[] } | undefined,
    materialsLoading: false,
    materialsError: false,
    designers: undefined as { data: UserRecord[] } | undefined,
    designersLoading: false,
    designersError: false,
    apiWaste: vi.fn(),
    apiMaterials: vi.fn(),
    apiUsers: vi.fn(),
    exportType: undefined as string | undefined,
    exportReport: vi.fn(),
    buttons: [] as CapturedButtonProps[],
    fields: [] as CapturedFieldProps[],
    selects: [] as CapturedFieldProps[],
    queries: [] as QueryConfig[],
}));

vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = hookState.call++;
            const resolved =
                typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in hookState.overrides ? hookState.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated =
                        typeof next === 'function'
                            ? (next as (current: unknown) => unknown)(value)
                            : next;

                    if (hookState.capture) {
                        hookState.writes.push([index, updated]);
                    }
                },
            ];
        },
    };
});

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({
        user: {
            id: 'u1',
            name: 'Pengguna',
            role: state.role,
            branch: state.role === 'manager' ? { id: 'b1', name: 'Cabang Satu', code: null } : null,
        },
    }),
}));

vi.mock('../../hooks/useBranches', () => ({
    useBranches: (enabled?: boolean) => {
        state.branchesEnabled = enabled;

        return { data: { data: state.branches } };
    },
}));

vi.mock('../../hooks/useDebouncedValue', () => ({
    useDebouncedValue: (value: string) => value,
}));

vi.mock('../../hooks/useReportExport', () => ({
    useReportExport: (type: string) => {
        state.exportType = type;

        return {
            exporting: null,
            notice: null,
            clearNotice: vi.fn(),
            exportReport: (...args: unknown[]) => state.exportReport(...args),
        };
    },
}));

vi.mock('../../api/queries', () => ({
    api: {
        report: {
            waste: (...args: unknown[]) => state.apiWaste(...args),
        },
        materials: (...args: unknown[]) => state.apiMaterials(...args),
        users: (...args: unknown[]) => state.apiUsers(...args),
    },
}));

vi.mock('@tanstack/react-query', () => ({
    useQuery: (options: QueryConfig) => {
        state.queries.push(options);
        const scope = options.queryKey[0];

        if (scope === 'materials') {
            return {
                data: state.materials,
                isLoading: state.materialsLoading,
                isError: state.materialsError,
            };
        }

        if (scope === 'users') {
            return {
                data: state.designers,
                isLoading: state.designersLoading,
                isError: state.designersError,
            };
        }

        return {
            data: state.report,
            isLoading: state.loading,
            isError: state.error,
            isPaused: state.paused,
            isFetching: false,
            refetch: state.refetch,
        };
    },
}));

vi.mock('../../components/ui/Button', () => ({
    Button: (props: CapturedButtonProps) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                aria-label={props['aria-label']}
                aria-pressed={props['aria-pressed']}
                disabled={Boolean(props.disabled || props.loading)}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

vi.mock('../../components/ui/Select', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Select')>();

    return {
        ...actual,
        Select: (props: Parameters<typeof actual.Select>[0]) => {
            state.selects.push(props as unknown as CapturedFieldProps);

            return (actual.Select as unknown as (input: typeof props) => ReactNode)(props);
        },
    };
});

vi.mock('../../components/ui/Input', async (importOriginal) => {
    const actual = await importOriginal<typeof import('../../components/ui/Input')>();

    return {
        ...actual,
        Input: (props: Parameters<typeof actual.Input>[0]) => {
            state.fields.push(props as unknown as CapturedFieldProps);

            return (actual.Input as unknown as (input: typeof props) => ReactNode)(props);
        },
    };
});

import { WasteReportPage, wasteReportFilterParams } from './WasteReportPage';

const branch = (overrides: Partial<Branch> = {}): Branch => ({
    id: 'b1',
    name: 'Cabang Satu',
    code: 'CBG-1',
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
    ...overrides,
});

const material = (overrides: Partial<Material> = {}): Material => ({
    id: 'mat-1',
    name: 'Kain Cotton',
    type: 'bahan',
    dimensions: '150 cm',
    unit: 'm2',
    cost: '25000.00',
    price: '30000.00',
    is_active: true,
    category: null,
    current_stock: '10.00',
    min_stock: '1.00',
    is_low_stock: false,
    stocks: [],
    ...overrides,
});

const designerUser = (overrides: Partial<UserRecord> = {}): UserRecord => ({
    id: 'des-1',
    name: 'Rina Desain',
    username: 'rina',
    email: null,
    email_verified_at: null,
    role: 'designer',
    is_active: true,
    phone: null,
    address: null,
    branch: null,
    must_change_password: false,
    last_login_at: null,
    ...overrides,
});

const reportItem = (overrides: Partial<WasteReportItem> = {}): WasteReportItem => ({
    id: 'w-1',
    logged_at: '2026-12-15T09:30:00+07:00',
    branch_name: 'Cabang Satu',
    material: { id: 'mat-1', name: 'Kain Cotton', unit: 'm2' },
    order_id: 'ord-1',
    invoice_number: 'INV-2026-001',
    quantity: '2.50',
    unit_cost: '25000.00',
    wasted_cost: '62500.00',
    operator_name: 'Andi Produksi',
    designer_name: 'Rina Desain',
    dimensions: '100 x 200 cm',
    notes: 'Salah cetak',
    ...overrides,
});

const reportMaterial = (overrides: Partial<WasteReportMaterial> = {}): WasteReportMaterial => ({
    material_id: 'mat-1',
    material_name: 'Kain Cotton',
    unit: 'm2',
    total_quantity: 12.5,
    total_cost: '312500.00',
    ...overrides,
});

const wasteReport = (overrides: Partial<WasteReport> = {}): WasteReport => ({
    summary: {
        total_waste_cost: '450000.00',
        total_records: 7,
        total_quantity_by_unit: [
            { unit: 'm2', quantity: 12.5 },
            { unit: 'pcs', quantity: 4 },
        ],
    },
    by_material: [
        reportMaterial(),
        reportMaterial({
            material_id: 'mat-2',
            material_name: 'Kertas Sublim',
            unit: 'lembar',
            total_quantity: 20,
            total_cost: '100000.00',
        }),
    ],
    items: {
        data: [
            reportItem(),
            reportItem({
                id: 'w-2',
                logged_at: '2026-12-14T08:00:00+07:00',
                branch_name: 'Cabang Dua',
                material: { id: 'mat-2', name: 'Kertas Sublim', unit: 'lembar' },
                invoice_number: null,
                quantity: '5.00',
                unit_cost: '5000.00',
                wasted_cost: '25000.00',
                operator_name: null,
                designer_name: null,
                dimensions: null,
                notes: null,
            }),
        ],
        links: { first: null, last: null, prev: null, next: null },
        meta: { current_page: 1, last_page: 3, per_page: 20, total: 45 },
    },
    ...overrides,
});

function renderPage(overrides: Record<number, unknown> = {}): string {
    hookState.call = 0;
    hookState.overrides = overrides;
    hookState.writes = [];
    hookState.capture = false;
    state.buttons = [];
    state.fields = [];
    state.selects = [];
    state.queries = [];

    return renderToStaticMarkup(<WasteReportPage />);
}

function captureWrites(action: () => void): Array<[number, unknown]> {
    hookState.writes = [];
    hookState.capture = true;
    action();
    hookState.capture = false;

    return hookState.writes;
}

function nodeText(node: ReactNode): string {
    if (typeof node === 'string' || typeof node === 'number') {
        return String(node);
    }

    if (Array.isArray(node)) {
        return node.map(nodeText).join('');
    }

    if (node && typeof node === 'object' && 'props' in node) {
        return nodeText((node as { props: { children?: ReactNode } }).props.children);
    }

    return '';
}

function findButton(label: string): CapturedButtonProps {
    const button = state.buttons.find((item) => nodeText(item.children) === label);
    expect(button, `button ${label}`).toBeDefined();

    return button!;
}

function findButtonByAriaLabel(label: string): CapturedButtonProps {
    const button = state.buttons.find((item) => item['aria-label'] === label);
    expect(button, `button ${label}`).toBeDefined();

    return button!;
}

function findSelect(label: string): CapturedFieldProps {
    const field = state.selects.find((item) => item.label === label);
    expect(field, `select ${label}`).toBeDefined();

    return field!;
}

function findInput(label: string): CapturedFieldProps {
    const field = state.fields.find((item) => item.label === label);
    expect(field, `input ${label}`).toBeDefined();

    return field!;
}

function reportQuery(): QueryConfig {
    const query = state.queries.find((item) => item.queryKey[0] === 'report');
    expect(query, 'report query').toBeDefined();

    return query!;
}

function optionsQuery(scope: 'materials' | 'users'): QueryConfig {
    const query = state.queries.find((item) => item.queryKey[0] === scope);
    expect(query, `${scope} query`).toBeDefined();

    return query!;
}

const today = todayIso();

beforeEach(() => {
    state.role = 'owner';
    state.branches = [
        branch(),
        branch({ id: 'b2', name: 'Cabang Dua', code: 'CBG-2' }),
    ];
    state.branchesEnabled = undefined;
    state.report = undefined;
    state.loading = false;
    state.error = false;
    state.paused = false;
    state.refetch.mockReset();
    state.materials = {
        data: [
            material(),
            material({ id: 'mat-2', name: 'Kertas Sublim', unit: 'lembar' }),
        ],
    };
    state.materialsLoading = false;
    state.materialsError = false;
    state.designers = { data: [designerUser()] };
    state.designersLoading = false;
    state.designersError = false;
    state.apiWaste.mockReset();
    state.apiWaste.mockResolvedValue(wasteReport());
    state.apiMaterials.mockReset();
    state.apiMaterials.mockResolvedValue({ data: [material()] });
    state.apiUsers.mockReset();
    state.apiUsers.mockResolvedValue({ data: [designerUser()] });
    state.exportType = undefined;
    state.exportReport.mockReset();
    state.buttons = [];
    state.fields = [];
    state.selects = [];
    state.queries = [];
    hookState.call = 0;
    hookState.overrides = {};
    hookState.writes = [];
    hookState.capture = false;
});

describe('WasteReportPage', () => {
    it('renders the owner report with summary, top materials, items, branch column, and filters', async () => {
        state.report = wasteReport();

        const html = renderPage();

        expect(html).toContain('Analitik Pemilik');
        expect(html).toContain('Riwayat Bahan Terbuang');
        expect(html).toContain('Tanggal mulai');
        expect(html).toContain('Tanggal akhir');
        expect(html).toContain('Semua cabang');
        expect(html).toContain('Bahan</label>');
        expect(html).toContain('Desainer</label>');
        expect(html).toContain('Cari<kbd');
        expect(html).toContain('data-shortcut-search="true"');
        expect(html).toContain('Cari bahan, catatan, atau invoice');
        expect(html).toContain('Semua bahan');
        expect(html).toContain('Semua desainer');
        expect(html).toContain('Kain Cotton');
        expect(html).toContain('Kertas Sublim');
        expect(html).toContain('Rina Desain');

        expect(html).toContain('Total Biaya Bahan Terbuang');
        expect(html).toContain('Total Catatan');
        expect(html).toContain(formatMoney('450000.00'));
        expect(html).toContain('>7</p>');
        expect(html).toContain(quantityWithUnit(12.5, 'm2'));
        expect(html).toContain(quantityWithUnit(4, 'pcs'));

        expect(html).toContain('Bahan Terbuang Teratas');
        expect(html).toContain('>Bahan</th>');
        expect(html).toContain('>Satuan</th>');
        expect(html).toContain('>Total Jumlah</th>');
        expect(html).toContain('>Total Biaya</th>');
        expect(html).toContain('>m²</td>');
        expect(html).toContain('>lembar</td>');
        expect(html).toContain(`>${formatQuantity(12.5)}</td>`);
        expect(html).toContain(`>${formatQuantity(20)}</td>`);
        expect(html).toContain(formatMoney('312500.00'));
        expect(html).toContain(formatMoney('100000.00'));

        expect(html).toContain('>Tanggal</th>');
        expect(html).toContain('>Cabang</th>');
        expect(html).toContain('>Invoice</th>');
        expect(html).toContain('>Jumlah</th>');
        expect(html).toContain('>Biaya Satuan</th>');
        expect(html).toContain('>Operator</th>');
        expect(html).toContain('>Desainer</th>');
        expect(html).toContain('>Dimensi</th>');
        expect(html).toContain('>Catatan</th>');

        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Cabang Dua');
        expect(html).toContain(formatDate('2026-12-15T09:30:00+07:00'));
        expect(html).toContain(formatDate('2026-12-14T08:00:00+07:00'));
        expect(html).toContain('INV-2026-001');
        expect(html).toContain(quantityWithUnit('2.50', 'm2'));
        expect(html).toContain(quantityWithUnit('5.00', 'lembar'));
        expect(html).toContain(formatMoney('25000.00'));
        expect(html).toContain(formatMoney('62500.00'));
        expect(html).toContain(formatMoney('5000.00'));
        expect(html).toContain('Andi Produksi');
        expect(html).toContain('Rina Desain');
        expect(html).toContain('100 x 200 cm');
        expect(html).toContain('Salah cetak');

        expect(html).toContain('Menampilkan 1–20 dari 45');
        expect(html).toContain('aria-label="Halaman berikutnya"');

        expect(state.branchesEnabled).toBe(true);
        expect(reportQuery().queryKey).toEqual([
            'report',
            'waste',
            'owner',
            {
                period: 'daily',
                branch_id: 'all',
                start_date: today,
                end_date: today,
            },
            1,
        ]);

        await reportQuery().queryFn();

        expect(state.apiWaste).toHaveBeenCalledWith({
            period: 'daily',
            branch_id: 'all',
            start_date: today,
            end_date: today,
            page: 1,
        });

        await optionsQuery('materials').queryFn();
        expect(state.apiMaterials).toHaveBeenCalledWith({ per_page: 100 });

        await optionsQuery('users').queryFn();
        expect(state.apiUsers).toHaveBeenCalledWith({ role: 'designer', per_page: 100 });

        findButton('Ekspor Excel').onClick?.();

        expect(state.exportType).toBe('waste');
        expect(state.exportReport).toHaveBeenCalledWith('xlsx', {
            period: 'daily',
            branch_id: 'all',
            start_date: today,
            end_date: today,
        });
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('page');
    });

    it('hides the branch filter and Cabang column for managers and omits branch_id', async () => {
        state.role = 'manager';
        state.report = wasteReport();

        const html = renderPage();

        expect(html).toContain('Analitik Cabang');
        expect(html).not.toContain('Semua cabang');
        expect(html).not.toContain('>Cabang</th>');
        expect(html).toContain('Bahan</label>');
        expect(html).toContain('Desainer</label>');
        expect(state.branchesEnabled).toBe(false);

        expect(reportQuery().queryKey).toEqual([
            'report',
            'waste',
            'manager',
            {
                period: 'daily',
                start_date: today,
                end_date: today,
            },
            1,
        ]);

        await reportQuery().queryFn();

        expect(state.apiWaste).toHaveBeenCalledWith({
            period: 'daily',
            start_date: today,
            end_date: today,
            page: 1,
        });
        expect(state.apiWaste.mock.calls[0]?.[0]).not.toHaveProperty('branch_id');

        findButton('Ekspor Excel').onClick?.();

        expect(state.exportReport).toHaveBeenCalledWith('xlsx', {
            period: 'daily',
            start_date: today,
            end_date: today,
        });
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('branch_id');
    });

    it('hides the Cabang column for an owner scoped to one branch and passes the branch filter', async () => {
        state.report = wasteReport();
        const applied = {
            period: 'daily',
            start: '2026-12-16',
            end: '2026-12-16',
            branch: 'b1',
        };

        const html = renderPage({ 0: applied, 1: applied });

        expect(html).not.toContain('>Cabang</th>');
        expect(reportQuery().queryKey).toEqual([
            'report',
            'waste',
            'owner',
            {
                period: 'daily',
                branch_id: 'b1',
                start_date: '2026-12-16',
                end_date: '2026-12-16',
            },
            1,
        ]);

        await reportQuery().queryFn();

        expect(state.apiWaste).toHaveBeenCalledWith({
            period: 'daily',
            branch_id: 'b1',
            start_date: '2026-12-16',
            end_date: '2026-12-16',
            page: 1,
        });

        findButton('Ekspor Excel').onClick?.();

        expect(state.exportReport).toHaveBeenCalledWith('xlsx', {
            period: 'daily',
            branch_id: 'b1',
            start_date: '2026-12-16',
            end_date: '2026-12-16',
        });
    });

    it('updates material, designer, and debounced search filters and resets paging', () => {
        state.report = wasteReport();

        renderPage();

        expect(
            captureWrites(() => findSelect('Bahan').onChange?.({ target: { value: 'mat-2' } }))
        ).toEqual([[2, 'mat-2'], [5, 1]]);
        expect(
            captureWrites(() => findSelect('Bahan').onChange?.({ target: { value: '' } }))
        ).toEqual([[2, null], [5, 1]]);
        expect(
            captureWrites(() => findSelect('Desainer').onChange?.({ target: { value: 'des-1' } }))
        ).toEqual([[3, 'des-1'], [5, 1]]);
        expect(
            captureWrites(() => findSelect('Desainer').onChange?.({ target: { value: '' } }))
        ).toEqual([[3, null], [5, 1]]);
        expect(
            captureWrites(() => findInput('Cari').onChange?.({ target: { value: '  kain  ' } }))
        ).toEqual([[4, '  kain  '], [5, 1]]);
    });

    it('passes active filters to the query and export without paging in export params', async () => {
        state.report = wasteReport();
        const applied = {
            period: 'monthly',
            start: '2026-11-01',
            end: '2026-11-30',
            branch: 'all',
        };

        const html = renderPage({
            0: applied,
            1: applied,
            2: 'mat-1',
            3: 'des-1',
            4: '  kain  ',
            5: 2,
        });

        expect(html).toContain('Rp');

        const expectedParams = {
            period: 'monthly',
            branch_id: 'all',
            start_date: '2026-11-01',
            end_date: '2026-11-30',
            material_id: 'mat-1',
            designer_id: 'des-1',
            search: 'kain',
        };

        expect(reportQuery().queryKey).toEqual([
            'report',
            'waste',
            'owner',
            expectedParams,
            2,
        ]);

        await reportQuery().queryFn();

        expect(state.apiWaste).toHaveBeenCalledWith({
            ...expectedParams,
            page: 2,
        });

        findButton('Ekspor PDF').onClick?.();

        expect(state.exportReport).toHaveBeenCalledWith('pdf', expectedParams);
        expect(state.exportReport.mock.calls[0]?.[1]).not.toHaveProperty('page');
    });

    it('maps filter state to API params including role branch scoping and trimming', () => {
        expect(
            wasteReportFilterParams(
                {
                    period: 'custom',
                    branch: 'b2',
                    start: '2026-11-01',
                    end: '2026-11-30',
                    materialId: 'mat-1',
                    designerId: 'des-1',
                    search: '  Kain  ',
                },
                true
            )
        ).toEqual({
            period: 'custom',
            branch_id: 'b2',
            start_date: '2026-11-01',
            end_date: '2026-11-30',
            material_id: 'mat-1',
            designer_id: 'des-1',
            search: 'Kain',
        });

        expect(
            wasteReportFilterParams(
                {
                    period: 'daily',
                    branch: '',
                    start: '2026-12-16',
                    end: '2026-12-16',
                    materialId: null,
                    designerId: null,
                    search: '   ',
                },
                true
            )
        ).toEqual({
            period: 'daily',
            branch_id: 'all',
            start_date: '2026-12-16',
            end_date: '2026-12-16',
        });

        expect(
            wasteReportFilterParams(
                {
                    period: 'weekly',
                    branch: 'b2',
                    start: '2026-12-14',
                    end: '2026-12-20',
                    materialId: null,
                    designerId: null,
                    search: '  ',
                },
                false
            )
        ).toEqual({
            period: 'weekly',
            start_date: '2026-12-14',
            end_date: '2026-12-20',
        });
    });

    it('applies the draft and resets paging when Terapkan is clicked', () => {
        state.report = wasteReport();
        const draft = {
            period: 'custom',
            start: '2026-12-01',
            end: '2026-12-10',
            branch: 'b2',
        };
        const applied = {
            period: 'daily',
            start: '2026-12-16',
            end: '2026-12-16',
            branch: 'all',
        };

        renderPage({ 0: draft, 1: applied, 5: 2 });

        expect(captureWrites(() => findButton('Terapkan').onClick?.())).toEqual([
            [0, draft],
            [1, draft],
            [5, 1],
        ]);
    });

    it('paginates using meta', () => {
        state.report = wasteReport();

        renderPage();

        const nextButton = findButtonByAriaLabel('Halaman berikutnya');

        expect(captureWrites(() => nextButton.onClick?.())).toEqual([[5, 2]]);
    });

    it('shows the exact empty state when there is no waste', () => {
        state.report = wasteReport({
            summary: {
                total_waste_cost: '0.00',
                total_records: 0,
                total_quantity_by_unit: [],
            },
            by_material: [],
            items: {
                data: [],
                links: { first: null, last: null, prev: null, next: null },
                meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
            },
        });

        const html = renderPage();

        expect(html).toContain('Belum ada bahan terbuang pada periode ini.');
        expect(html).toContain(formatMoney('0.00'));
    });

    it('shows loading and error retry states', () => {
        state.loading = true;
        let html = renderPage();

        expect(html).toContain('role="status"');
        expect(html).toContain('aria-label="Memuat"');

        state.loading = false;
        state.error = true;

        html = renderPage();

        expect(html).toContain('Riwayat bahan terbuang gagal dimuat');
        expect(html).toContain('Periksa koneksi lalu coba lagi.');
        expect(html).toContain('Coba lagi');

        captureWrites(() => findButton('Coba lagi').onClick?.());

        expect(state.refetch).toHaveBeenCalled();
    });

    it('keeps reporting usable while material and designer options load or fail', () => {
        state.report = wasteReport();
        state.materials = undefined;
        state.materialsLoading = true;
        state.materialsError = true;
        state.designers = undefined;
        state.designersLoading = true;
        state.designersError = true;

        const html = renderPage();

        expect(html).toContain('Total Biaya Bahan Terbuang');
        expect(html).toContain('INV-2026-001');
        expect(html).toContain('Semua bahan');
        expect(html).toContain('Semua desainer');
        expect(html).not.toContain('riwayat bahan terbuang gagal dimuat');
    });

    it('renders the error retry state for a paused query without data and keeps cached data', () => {
        state.paused = true;

        const pausedHtml = renderPage();

        expect(pausedHtml).toContain('Riwayat bahan terbuang gagal dimuat');
        expect(pausedHtml).toContain('Coba lagi');
        expect(pausedHtml).not.toContain('Ringkasan Bahan Terbuang');

        state.report = wasteReport();
        const cachedHtml = renderPage();

        expect(cachedHtml).toContain('Ringkasan Bahan Terbuang');
        expect(cachedHtml).not.toContain('Riwayat bahan terbuang gagal dimuat');
    });
});
