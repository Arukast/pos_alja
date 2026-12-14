import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch } from '../../api/types';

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

beforeEach(() => {
    state.branch = branch();
    state.mutations.length = 0;
    state.invalidateQueries.mockClear();
    state.setQueryData.mockClear();
    state.api.branchSettings.mockReset();
    state.api.branchSettings.mockResolvedValue({ branch: branch() });
    state.api.updateBranchSettings.mockReset();
    state.api.updateBranchSettings.mockResolvedValue({ branch: branch() });
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe('BranchSettingsPage', () => {
    it('shows the branch name and code as read-only with an owner-managed note', () => {
        const html = renderToStaticMarkup(<BranchSettingsPage />);

        expect(html).toContain('Nama Cabang');
        expect(html).toContain('Cabang Satu');
        expect(html).toContain('Kode Cabang');
        expect(html).toContain('CBG-1');
        expect(html).toContain('dikelola oleh Owner');
        expect(html).not.toContain('value="Cabang Satu"');
        expect(html).not.toContain('value="CBG-1"');
    });

    it('renders every editable setting including the down payment percentage', () => {
        const html = renderToStaticMarkup(<BranchSettingsPage />);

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
        renderToStaticMarkup(<BranchSettingsPage />);
        const config = state.mutations.at(-1)!;

        expect(branchSettingsPayload(form)).toEqual(whitelistedPayload);

        return config.mutationFn(form).then(() => {
            expect(state.api.updateBranchSettings).toHaveBeenCalledWith(whitelistedPayload);
        });
    });

    it('invalidates branch settings, quote options, and branches after saving', () => {
        renderToStaticMarkup(<BranchSettingsPage />);
        const config = state.mutations.at(-1)!;

        config.onSuccess({ branch: branch({ min_dp_percent: '55.00' }) });

        expect(state.invalidateQueries).toHaveBeenCalledTimes(3);
        expect(state.invalidateQueries).toHaveBeenCalledWith({
            queryKey: ['manager', 'branch-settings'],
        });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['quote-options'] });
        expect(state.invalidateQueries).toHaveBeenCalledWith({ queryKey: ['branches'] });
    });
});
