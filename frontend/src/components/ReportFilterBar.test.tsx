import type { ReactNode } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { Branch } from '../api/types';
import { periodRange } from '../lib/dates';
import type { ReportDraft } from './ReportFilterBar';

type CapturedButton = {
    children?: ReactNode;
    onClick?: () => void;
    disabled?: boolean;
    loading?: boolean;
};

const state = vi.hoisted(() => ({
    buttons: [] as CapturedButton[],
}));

vi.mock('./ui/Button', () => ({
    Button: (props: CapturedButton) => {
        state.buttons.push(props);

        return (
            <button
                type="button"
                disabled={Boolean(props.disabled) || Boolean(props.loading)}
                onClick={props.onClick}
            >
                {props.children}
            </button>
        );
    },
}));

import { ReportFilterBar } from './ReportFilterBar';

const branch: Branch = {
    id: 'b1',
    name: 'Cabang Satu',
    code: null,
    address: null,
    phone: null,
    is_active: true,
    reseller_discount_percent: '0.00',
    min_dp_percent: '0.00',
    priority_high_fee_type: 'percent',
    priority_high_fee_value: '0.00',
    priority_urgent_fee_type: 'percent',
    priority_urgent_fee_value: '0.00',
};

const draft: ReportDraft = {
    period: 'daily',
    start: '2026-12-16',
    end: '2026-12-16',
    branch: 'all',
};

function renderBar(
    overrides: Partial<Parameters<typeof ReportFilterBar>[0]> = {}
): string {
    state.buttons = [];

    return renderToStaticMarkup(
        <ReportFilterBar
            draft={draft}
            branches={[branch]}
            onChange={vi.fn()}
            onApply={vi.fn()}
            onExport={vi.fn()}
            {...overrides}
        />
    );
}

beforeEach(() => {
    state.buttons = [];
});

describe('ReportFilterBar', () => {
    it('renders extra filters in the filter row', () => {
        const html = renderBar({
            extraFilters: <span>Filter tambahan</span>,
        });

        expect(html).toContain('Filter tambahan');
        expect(html).toContain('Cabang');
    });

    it('renders fields, extra filters, and actions in one bottom-aligned FilterBar row', () => {
        const html = renderBar({ extraFilters: <span>Filter tambahan</span> });

        expect(html).toContain(
            'class="flex w-full min-w-0 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end"'
        );
        expect(html).toContain('class="flex flex-wrap items-end gap-2 sm:ml-auto"');
        expect(html.indexOf('Tanggal mulai')).toBeLessThan(html.indexOf('Tanggal akhir'));
        expect(html.indexOf('Tanggal akhir')).toBeLessThan(html.indexOf('Cabang'));
        expect(html.indexOf('Cabang')).toBeLessThan(html.indexOf('Filter tambahan'));
        expect(html.indexOf('Filter tambahan')).toBeLessThan(html.indexOf('Terapkan'));
        expect(html.indexOf('Terapkan')).toBeLessThan(html.indexOf('Ekspor Excel'));
        expect(html.indexOf('Ekspor Excel')).toBeLessThan(html.indexOf('Ekspor PDF'));
    });

    it('keeps branch, extra filters, and actions on one aligned row when showPeriod is false', () => {
        const html = renderBar({
            showPeriod: false,
            extraFilters: <span>Filter tambahan</span>,
        });

        expect(html).toContain(
            'class="flex w-full min-w-0 flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end"'
        );
        expect(html).toContain('class="flex flex-wrap items-end gap-2 sm:ml-auto"');
        expect(html.indexOf('Cabang')).toBeLessThan(html.indexOf('Filter tambahan'));
        expect(html.indexOf('Filter tambahan')).toBeLessThan(html.indexOf('Terapkan'));
    });

    it('wraps date and branch controls at phone width with semantic text', () => {
        const html = renderBar({ extraFilters: <span>Filter tambahan</span> });

        expect(html).toContain('w-full sm:w-40');
        expect(html).toContain('w-full sm:w-52');
        expect(html).toContain('text-on-surface');
        expect(html).not.toContain('text-light-text');
        expect(html).not.toContain('dark:text-gray-100');
    });

    it('keeps period and date controls visible by default', () => {
        const html = renderBar();

        expect(html).toContain('aria-label="Preset periode"');
        expect(html).toContain('Harian');
        expect(html).toContain('Tanggal mulai');
        expect(html).toContain('Tanggal akhir');
    });

    it('hides period and date controls when showPeriod is false', () => {
        const html = renderBar({
            showPeriod: false,
            extraFilters: <span>Filter tambahan</span>,
        });

        expect(html).not.toContain('aria-label="Preset periode"');
        expect(html).not.toContain('Harian');
        expect(html).not.toContain('Tanggal mulai');
        expect(html).not.toContain('Tanggal akhir');
        expect(html).toContain('Cabang');
        expect(html).toContain('Terapkan');
        expect(html).toContain('Ekspor Excel');
        expect(html).toContain('Ekspor PDF');
        expect(html).toContain('Filter tambahan');
    });

    it('keeps apply and export callbacks working', () => {
        const onApply = vi.fn();
        const onExport = vi.fn();

        renderBar({ showPeriod: false, onApply, onExport });

        state.buttons.find((button) => button.children === 'Terapkan')?.onClick?.();
        state.buttons.find((button) => button.children === 'Ekspor Excel')?.onClick?.();
        state.buttons.find((button) => button.children === 'Ekspor PDF')?.onClick?.();

        expect(onApply).toHaveBeenCalledTimes(1);
        expect(onExport).toHaveBeenNthCalledWith(1, 'xlsx');
        expect(onExport).toHaveBeenNthCalledWith(2, 'pdf');
    });

    it('applies a period preset with the matching date range', () => {
        const onChange = vi.fn();
        const onApply = vi.fn();

        renderBar({ onChange, onApply });

        state.buttons.find((button) => button.children === 'Bulanan')?.onClick?.();

        const expected = {
            ...draft,
            period: 'monthly',
            ...periodRange('monthly'),
        };

        expect(onChange).toHaveBeenCalledWith(expected);
        expect(onApply).toHaveBeenCalledWith(expected);
    });
});
