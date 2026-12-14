import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch } from '../../api/types';
import { ApiError } from '../../lib/errors';

type MutationConfig = {
    mutationFn: (form: unknown) => Promise<unknown>;
    onSuccess: (data: unknown) => void;
    onError: (error: unknown) => void;
};

const { state } = vi.hoisted(() => ({
    state: {
        branch: null as Branch | null,
        mutations: [] as MutationConfig[],
        invalidateQueries: vi.fn(),
        setQueryData: vi.fn(),
        api: {
            branchSettings: vi.fn(),
            updateBranchSettings: vi.fn(),
        },
        react: {
            call: 0,
            overrides: {} as Record<number, unknown>,
            writes: [] as Array<[number, unknown]>,
            capture: false,
        },
    },
}));

vi.mock('../../api/queries', () => ({ api: state.api }));

vi.mock('../../auth/useAuth', () => ({
    useAuth: () => ({ user: { role: 'manager', name: 'Manajer Cabang' } }),
}));

vi.mock('@tanstack/react-query', async () => {
    const actual = await vi.importActual<typeof import('@tanstack/react-query')>(
        '@tanstack/react-query'
    );

    return {
        ...actual,
        useQueryClient: () => ({
            invalidateQueries: state.invalidateQueries,
            setQueryData: state.setQueryData,
        }),
        useQuery: () => ({
            data: state.branch ? { branch: state.branch } : undefined,
            isLoading: false,
            isError: false,
            refetch: vi.fn(),
        }),
        useMutation: (config: MutationConfig) => {
            state.mutations.push(config);

            return { isPending: false, mutate: vi.fn() };
        },
    };
});

// SSR cannot keep state between renders; capture setter writes and re-render with overrides.
vi.mock('react', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react')>();

    return {
        ...actual,
        useState: (initial: unknown) => {
            const index = state.react.call++;
            const resolved = typeof initial === 'function' ? (initial as () => unknown)() : initial;
            const value = index in state.react.overrides ? state.react.overrides[index] : resolved;

            return [
                value,
                (next: unknown) => {
                    const updated = typeof next === 'function'
                        ? (next as (current: unknown) => unknown)(value)
                        : next;

                    if (state.react.capture) {
                        state.react.writes.push([index, updated]);
                    }
                },
            ];
        },
    };
});

import {
    BranchSettingsPage,
    branchSettingsPayload,
    type BranchSettingsForm,
} from './BranchSettingsPage';

const branch = (overrides: Partial<Branch> = {}): Branch => ({
    id: 'b1',
    name: 'Cabang Satu',
    code: 'CBG-1',
    address: 'Jl. Mawar 10',
    phone: '08123456789',
    is_active: true,
    reseller_discount_percent: '5.00',
    min_dp_percent: '60.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '10.00',
    priority_urgent_fee_type: 'flat',
    priority_urgent_fee_value: '25000.00',
    settings: null,
    ...overrides,
});

const form: BranchSettingsForm = {
    phone: '08123456789',
    address: 'Jl. Mawar 10',
    reseller_discount_percent: '5',
    min_dp_percent: '60',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '10',
    priority_urgent_fee_type: 'flat',
    priority_urgent_fee_value: '25000',
};

const whitelistedPayload = {
    phone: '08123456789',
    address: 'Jl. Mawar 10',
    reseller_discount_percent: '5',
    min_dp_percent: '60',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '10',
    priority_urgent_fee_type: 'flat',
    priority_urgent_fee_value: '25000',
};

function renderPage(overrides: Record<number, unknown> = {}): string {
    state.react.call = 0;
    state.react.overrides = overrides;
    state.react.writes.length = 0;

    return renderToStaticMarkup(<BranchSettingsPage />);
}

function inputTag(html: string, value: string): string {
    const match = html.match(new RegExp(`<input[^>]*value="${value}"[^>]*>`));

    expect(match).not.toBeNull();

    return match![0];
}

beforeEach(() => {
    state.branch = branch();
    state.mutations.length = 0;
    state.invalidateQueries.mockClear();
    state.setQueryData.mockClear();
    state.api.branchSettings.mockReset();
    state.api.branchSettings.mockResolvedValue({ branch: branch() });
    state.api.updateBranchSettings.mockReset();
    state.api.updateBranchSettings.mockResolvedValue({ branch: branch() });
    state.react.overrides = {};
    state.react.capture = false;
    state.react.writes.length = 0;
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('BranchSettingsPage', () => {
    it('shows the branch name and code as read-only with an owner-managed note', () => {
        const html = renderPage();

        expect(html).toContain('Nama Cabang');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Kode Cabang');
        expect(html).toContain('CBG-1');
        expect(html).toContain('dikelola oleh Pemilik');
        expect(html).not.toContain('value="Cabang Satu"');
        expect(html).not.toContain('value="CBG-1"');
    });

    it('test_copy_uses_pemilik', () => {
        const html = renderPage();

        expect(html).toContain('dikelola oleh Pemilik.');
        expect(html).not.toContain('Owner');
    });

    it('renders every editable setting including the down payment percentage', () => {
        const html = renderPage();

        for (const label of [
            'Telepon',
            'Alamat',
            'Diskon Reseller (%)',
            'Minimal DP (%)',
            'Tipe Biaya Tinggi',
            'Nilai Biaya Tinggi',
            'Tipe Biaya Urgent',
            'Nilai Biaya Urgent',
        ]) {
            expect(html).toContain(label);
        }

        expect(html).toContain('>Persen (%)</option>');
        expect(html).toContain('>Nominal (Rp)</option>');
        expect(html).toContain('value="08123456789"');
        expect(html).toContain('value="25000.00"');
    });

    it('sends only the whitelisted payload on save', () => {
        renderPage();
        const config = state.mutations.at(-1)!;

        expect(branchSettingsPayload(form)).toEqual(whitelistedPayload);

        return config.mutationFn(form).then(() => {
            expect(state.api.updateBranchSettings).toHaveBeenCalledWith(whitelistedPayload);
        });
    });

    it('invalidates branch settings, quote options, and branches after saving', () => {
        renderPage();
        const config = state.mutations.at(-1)!;

        config.onSuccess({ branch: branch({ min_dp_percent: '55.00' }) });

        expect(state.invalidateQueries).toHaveBeenCalledTimes(3);
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['manager', 'branch-settings'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['branches'] });
    });

    it('maps a 422 payload to the offending field error and keeps the toast', () => {
        renderPage();
        const config = state.mutations.at(-1)!;

        state.react.capture = true;
        config.onError(new ApiError(422, {
            message: 'Data tidak valid.',
            errors: { priority_high_fee_value: ['Nilai biaya tinggi maksimal 100.'] },
        }));
        state.react.capture = false;

        const html = renderPage(Object.fromEntries(state.react.writes));

        expect(html).toContain('aria-invalid="true"');
        expect(html.split('Nilai biaya tinggi maksimal 100.').length - 1).toBe(2);
    });

    it('limits a percentage priority fee to 100 but not a flat fee', () => {
        const html = renderPage();

        expect(inputTag(html, '10.00')).toContain('max="100"');
        expect(inputTag(html, '25000.00')).not.toContain('max="100"');
    });

    it('drops the 100 limit when a priority fee is a flat amount', () => {
        state.branch = branch({ priority_high_fee_type: 'flat', priority_urgent_fee_type: 'flat' });
        const html = renderPage();

        expect(inputTag(html, '10.00')).not.toContain('max="100"');
        expect(inputTag(html, '25000.00')).not.toContain('max="100"');
    });
});
