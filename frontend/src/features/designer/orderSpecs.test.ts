import { describe, expect, it } from 'vitest';

import type { Order } from '../../api/types';
import { isOrderEditable, lockedItemSubmission, orderLockReason } from './orderSpecs';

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

describe('lockedItemSubmission', () => {
    const baseOrder = {
        id: 'order-1',
        product_id: 'p-1',
        material_id: null,
        file_name: null,
        notes: null,
        quantity: '2.00',
        width: null,
        length: null,
        selected_attributes: [],
        design_mode: 'file_ready',
        design_fee: '0.00',
    } as unknown as Order;

    it('includes stored variant, sides, and page_count values', () => {
        const payload = lockedItemSubmission({
            ...baseOrder,
            variant_id: 'v-1',
            sides: 2,
            page_count: 12,
        });

        expect(payload.variant_id).toBe('v-1');
        expect(payload.sides).toBe(2);
        expect(payload.page_count).toBe(12);
    });

    it('falls back to legacy defaults for stored rows without v2 fields', () => {
        const payload = lockedItemSubmission(baseOrder);

        expect(payload.variant_id).toBeNull();
        expect(payload.sides).toBe(1);
        expect(payload.page_count).toBe(1);
        expect(payload.quantity).toBe('2.00');
        expect(payload.width).toBeNull();
        expect(payload.length).toBeNull();
    });

    it('preserves the stored per-item deadline and keeps null when absent', () => {
        expect(lockedItemSubmission({ ...baseOrder, deadline: '2026-12-20' }).deadline)
            .toBe('2026-12-20');
        expect(lockedItemSubmission({ ...baseOrder, deadline: null }).deadline).toBeNull();
    });
});
