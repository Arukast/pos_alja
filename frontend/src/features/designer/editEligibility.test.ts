import { describe, expect, it } from 'vitest';

import { editEligibility } from './editEligibility';

const order = (overrides: Partial<{
    status: number;
    product_id: string | null;
    is_manual_price: boolean;
    requires_design: boolean;
    design_mode: 'file_ready' | 'design_service';
    design_status: number;
    design_approved_at: string | null;
}> = {}) => ({
    status: 0,
    product_id: '00000000-0000-4000-8000-000000000001',
    is_manual_price: false,
    ...overrides,
});

describe('editEligibility', () => {
    it('allows unpaid/DP invoices with pending priced orders', () => {
        expect(editEligibility({ status: 0, orders: [order()] }))
            .toEqual({ editable: true, reason: null });
        expect(editEligibility({ status: 1, orders: [order()] }))
            .toEqual({ editable: true, reason: null });
    });

    it('returns dibatalkan before the order-status lock', () => {
        expect(editEligibility({
            status: 3,
            orders: [order({ status: 4 })],
        })).toEqual({ editable: false, reason: 'dibatalkan' });
    });

    it('returns lunas before other locks', () => {
        expect(editEligibility({
            status: 2,
            orders: [order({ status: 1, is_manual_price: true })],
        })).toEqual({ editable: false, reason: 'lunas' });
    });

    it('stays editable while one line is already in production', () => {
        expect(editEligibility({ status: 1, orders: [order(), order({ status: 1 })] }))
            .toEqual({ editable: true, reason: null });
    });

    it('returns tarif tidak tersedia for a null product_id', () => {
        expect(editEligibility({ status: 1, orders: [order({ product_id: null })] }))
            .toEqual({ editable: false, reason: 'tarif tidak tersedia' });
    });

    it('returns harga manual for a manual-price order', () => {
        expect(editEligibility({ status: 1, orders: [order({ is_manual_price: true })] }))
            .toEqual({ editable: false, reason: 'harga manual' });
    });

    it('stays editable while another line has an approved design', () => {
        expect(editEligibility({
            status: 1,
            orders: [order(), order({
                requires_design: true,
                design_mode: 'design_service',
                design_status: 2,
                design_approved_at: '2026-11-28T10:00:00',
            })],
        })).toEqual({ editable: true, reason: null });
    });

    it('keeps a file_ready order editable even with design_status 2', () => {
        expect(editEligibility({
            status: 1,
            orders: [order({
                requires_design: false,
                design_mode: 'file_ready',
                design_status: 2,
                design_approved_at: null,
            })],
        })).toEqual({ editable: true, reason: null });
    });

    it('stays editable when a design_service order is approved by status without a timestamp', () => {
        expect(editEligibility({
            status: 1,
            orders: [order({
                requires_design: true,
                design_mode: 'design_service',
                design_status: 2,
                design_approved_at: null,
            })],
        })).toEqual({ editable: true, reason: null });
    });

    it('stays editable when product identity is present in the payload', () => {
        expect(editEligibility({ status: 1, orders: [order()] }))
            .toEqual({ editable: true, reason: null });
    });
});
