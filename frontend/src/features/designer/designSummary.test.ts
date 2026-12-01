import { describe, expect, it } from 'vitest';

import { designSummary } from './designSummary';

function line(requiresDesign: boolean, designStatus: number) {
    return { requires_design: requiresDesign, design_status: designStatus };
}

describe('designSummary', () => {
    it('returns Tanpa Desain when no line requires design', () => {
        expect(designSummary([])).toBe('Tanpa Desain');
        expect(designSummary([line(false, 2), line(false, 0)])).toBe('Tanpa Desain');
    });

    it('returns Disetujui when every required line is approved', () => {
        expect(designSummary([line(true, 2), line(false, 0), line(true, 2)])).toBe('Disetujui');
    });

    it('returns Menunggu Desain when any required line is still waiting', () => {
        expect(designSummary([line(true, 0), line(true, 2)])).toBe('Menunggu Desain');
    });

    it('returns Sedang Desain when required lines are in progress but none is waiting', () => {
        expect(designSummary([line(true, 1), line(true, 2)])).toBe('Sedang Desain');
    });
});
