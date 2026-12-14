import { describe, expect, it } from 'vitest';

import type { Order } from '../../api/types';
import { isOrderEditable, orderLockReason } from './orderSpecs';

describe('isOrderEditable', () => {
    it('treats legacy orders with null material identity as non-editable', () => {
        const legacy = {
            status: 0,
            product_id: null,
            material_id: null,
        } as Order;

        expect(isOrderEditable(legacy)).toBe(false);
    });

    it('allows pending orders linked to a product', () => {
        const pending = {
            status: 0,
            product_id: 'p-banner',
            material_id: null,
        } as Order;

        expect(isOrderEditable(pending)).toBe(true);
    });
});

describe('orderLockReason', () => {
    const order = (overrides: Partial<Order> = {}): Order => ({
        status: 0,
        requires_design: false,
        design_status: 2,
        design_approved_at: null,
        ...overrides,
    } as Order);

    it('locks a line that already entered production', () => {
        expect(orderLockReason(order({ status: 1 }))).toBe('sudah diproduksi');
        expect(orderLockReason(order({ status: 4 }))).toBe('sudah diproduksi');
    });

    it('locks a line with an approved design timestamp', () => {
        expect(orderLockReason(order({ design_approved_at: '2026-11-28T10:00:00' })))
            .toBe('desain disetujui');
    });

    it('locks a design_service line approved by status without a timestamp', () => {
        expect(orderLockReason(order({ requires_design: true, design_status: 2 })))
            .toBe('desain disetujui');
    });

    it('keeps a pending file_ready line unlocked', () => {
        expect(orderLockReason(order({ requires_design: false, design_status: 2 }))).toBeNull();
    });
});
