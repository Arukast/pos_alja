import { renderToStaticMarkup } from 'react-dom/server';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch, BranchReceiptSettings } from '../../api/types';
import { ApiError } from '../../lib/errors';
import { DEFAULT_RECEIPT_SETTINGS, formatTermsText } from '../../lib/receiptSettings';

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

const receiptSettings = (
    overrides: Partial<BranchReceiptSettings> = {}
): BranchReceiptSettings => ({
    ...DEFAULT_RECEIPT_SETTINGS,
    has_custom_terms: false,
    has_custom_footer: false,
    ...overrides,
});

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
    receipt_settings: receiptSettings(),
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
    receipt_paper_width: '80mm',
    receipt_header_note: '',
    receipt_payment_info: '',
    receipt_terms: '',
    receipt_footer: '',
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
    receipt_paper_width: '80mm',
    receipt_header_note: null,
    receipt_payment_info: null,
    receipt_terms: null,
    receipt_footer: null,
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
        expect(html).toContain('pengaturan nota cabang Anda');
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
            'Lebar Kertas Nota',
            'Catatan Header',
            'Informasi Pembayaran',
            'Syarat &amp; Ketentuan',
            'Footer Nota',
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

    it('renders the Pengaturan Nota section below Biaya Prioritas with default placeholders', () => {
        const html = renderPage();

        expect(html).toContain('Pengaturan Nota');
        expect(html.indexOf('Biaya Prioritas')).toBeLessThan(html.indexOf('Pengaturan Nota'));
        expect(html).toContain('>80mm</option>');
        expect(html).toContain('>58mm</option>');
        expect(html).toContain(
            `placeholder="${formatTermsText(DEFAULT_RECEIPT_SETTINGS.terms).replaceAll('&', '&amp;')}"`
        );
        expect(html).toContain(`placeholder="${DEFAULT_RECEIPT_SETTINGS.footer}"`);
        expect((html.match(/<textarea/g) ?? []).length).toBe(2);
        expect(html).toMatch(/<textarea[^>]*><\/textarea>/);
    });

    it('initializes custom receipt fields and keeps uncustomized terms and footer empty', () => {
        state.branch = branch({
            receipt_settings: receiptSettings({
                paper_width: '58mm',
                header_note: 'WA CS 0812',
                payment_info: 'Transfer BCA 123',
                terms: ['1. Baris satu', '2. Baris dua'],
                footer: 'Sampai jumpa',
                has_custom_terms: true,
                has_custom_footer: true,
            }),
        });
        const customHtml = renderPage();

        expect(customHtml).toContain('value="WA CS 0812"');
        expect(customHtml).toContain('Transfer BCA 123');
        expect(customHtml).toContain('1. Baris satu\n2. Baris dua');
        expect(customHtml).toContain('value="Sampai jumpa"');
        expect(customHtml).toMatch(
            /<select[^>]*>.*?<option[^>]*value="58mm"[^>]*selected=""[^>]*>58mm<\/option>/
        );

        state.branch = branch({ receipt_settings: receiptSettings() });
        const uncustomizedHtml = renderPage();

        expect(uncustomizedHtml).not.toContain('value="WA CS 0812"');
        expect(uncustomizedHtml).not.toContain('value="Sampai jumpa"');
        expect(uncustomizedHtml).toMatch(/<textarea[^>]*><\/textarea>/);
    });

    it('sends flat receipt keys with custom terms split into lines and empty values as null', () => {
        expect(
            branchSettingsPayload({
                ...form,
                receipt_paper_width: '58mm',
                receipt_header_note: ' WA CS 0812 ',
                receipt_payment_info: ' Transfer BCA 123 ',
                receipt_terms: ' 1. Baris pertama \n\n 2. Baris kedua ',
                receipt_footer: ' Sampai jumpa ',
            })
        ).toEqual({
            ...whitelistedPayload,
            receipt_paper_width: '58mm',
            receipt_header_note: 'WA CS 0812',
            receipt_payment_info: 'Transfer BCA 123',
            receipt_terms: ['1. Baris pertama', '2. Baris kedua'],
            receipt_footer: 'Sampai jumpa',
        });

        expect(
            branchSettingsPayload({
                ...form,
                receipt_header_note: '   ',
                receipt_payment_info: '',
                receipt_terms: ' \n ',
                receipt_footer: '  ',
            })
        ).toEqual(whitelistedPayload);
    });
});
