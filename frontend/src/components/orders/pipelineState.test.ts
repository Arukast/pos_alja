import { describe, expect, it } from 'vitest';

import { buildPipelineStages, type PipelineOrderInput } from './pipelineState';

function baseOrder(overrides: Partial<PipelineOrderInput> = {}): PipelineOrderInput {
    return {
        status: 0,
        requires_design: true,
        design_status: 0,
        design_approved_at: null,
        ordered_at: '2026-12-15T08:30:00',
        pickup_status: 0,
        ...overrides,
    };
}

const labels = ['Antrean', 'Desain / Prepress', 'Cetak & Finishing', 'Siap Diambil', 'Selesai'];

describe('buildPipelineStages', () => {
    it('uses the five truthful stage labels and never bare Cetak/Finishing', () => {
        const result = buildPipelineStages(baseOrder());

        expect(result.stages.map((stage) => stage.label)).toEqual(labels);
        expect(result.stages.map((stage) => stage.label)).not.toContain('Cetak');
        expect(result.stages.map((stage) => stage.label)).not.toContain('Finishing');
        expect(result.stages.map((stage) => stage.key)).toEqual([
            'queue',
            'design',
            'production',
            'pickup',
            'done',
        ]);
    });

    it('cancelled by status 4 carries Dibatalkan/alasan and pending stages except skipped design', () => {
        const result = buildPipelineStages(baseOrder({ status: 4, requires_design: false }), {
            cancelReason: 'Pelanggan membatalkan',
        });

        expect(result.terminal).toEqual({
            state: 'cancelled',
            label: 'Dibatalkan',
            note: 'Alasan: Pelanggan membatalkan',
        });
        expect(result.stages.map((stage) => stage.state)).toEqual([
            'pending',
            'skipped',
            'pending',
            'pending',
            'pending',
        ]);
        expect(result.stages[1].note).toBe('Tidak diperlukan');
        expect(result.stages.every((stage) => stage.timestamp === null)).toBe(true);
        expect(result.blockedNotes).toEqual([]);
    });

    it('cancelled via invoiceStatus 3 without a reason has no reason note', () => {
        const result = buildPipelineStages(baseOrder({ status: 0 }), { invoiceStatus: 3 });

        expect(result.terminal).toEqual({ state: 'cancelled', label: 'Dibatalkan', note: null });
        expect(result.stages[1].state).toBe('pending');
        expect(result.stages[1].note).toBeNull();
        expect(result.stages.every((stage) => stage.timestamp === null)).toBe(true);
    });

    it('failed with approved design completes queue/design and fails production without a reason', () => {
        const result = buildPipelineStages(
            baseOrder({
                status: 3,
                design_status: 2,
                design_approved_at: '2026-12-16T10:00:00',
            })
        );

        expect(result.terminal).toEqual({ state: 'failed', label: 'Gagal', note: null });
        expect(result.stages.map((stage) => stage.state)).toEqual([
            'completed',
            'completed',
            'failed',
            'pending',
            'pending',
        ]);
        expect(result.stages[0].timestamp).toBe('15 Des 2026');
        expect(result.stages[1].timestamp).toBe('16 Des 2026');
        expect(result.stages[2].timestamp).toBeNull();
        expect(result.stages[2].note).toBe('Gagal');
        const serialized = JSON.stringify(result);
        expect(serialized).not.toContain('alasan');
        expect(serialized.toLowerCase()).not.toContain('reason');
    });

    it('failed without design requirement skips design', () => {
        const result = buildPipelineStages(
            baseOrder({ status: 3, requires_design: false, design_status: 0 })
        );

        expect(result.stages[1]).toMatchObject({ state: 'skipped', note: 'Tidak diperlukan', timestamp: null });
        expect(result.stages[2].state).toBe('failed');
    });

    it('failed with design required and not approved leaves design pending', () => {
        const result = buildPipelineStages(baseOrder({ status: 3, design_status: 1 }));

        expect(result.stages[1].state).toBe('pending');
        expect(result.stages[1].timestamp).toBeNull();
    });

    it('status 0 without design requirement: queue active with ordered_at, design skipped', () => {
        const result = buildPipelineStages(baseOrder({ requires_design: false }));

        expect(result.terminal).toBeNull();
        expect(result.stages.map((stage) => stage.state)).toEqual([
            'active',
            'skipped',
            'pending',
            'pending',
            'pending',
        ]);
        expect(result.stages[0].timestamp).toBe('15 Des 2026');
        expect(result.stages[1].note).toBe('Tidak diperlukan');
    });

    it('status 0 with design_status 0 leaves design pending waiting for design', () => {
        const result = buildPipelineStages(baseOrder({ design_status: 0 }));

        expect(result.stages[1]).toMatchObject({ state: 'pending', note: 'Menunggu desain', timestamp: null });
    });

    it('status 0 with design_status 1 marks design active sedang desain', () => {
        const result = buildPipelineStages(baseOrder({ design_status: 1 }));

        expect(result.stages[1]).toMatchObject({ state: 'active', note: 'Sedang Desain', timestamp: null });
        expect(result.stages[2].state).toBe('pending');
    });

    it('status 0 with design_status 2 completes design with approved timestamp only when present', () => {
        const withDate = buildPipelineStages(
            baseOrder({ design_status: 2, design_approved_at: '2026-12-16T09:00:00' })
        );
        const withoutDate = buildPipelineStages(baseOrder({ design_status: 2, design_approved_at: null }));

        expect(withDate.stages[1]).toMatchObject({ state: 'completed', timestamp: '16 Des 2026' });
        expect(withoutDate.stages[1]).toMatchObject({ state: 'completed', timestamp: null });
    });

    it('status 0 blocked reasons become ordered deduped notes', () => {
        const result = buildPipelineStages(
            baseOrder({ blocked_reasons: ['design', 'payment', 'payment', 'design'] })
        );
        const paymentOnly = buildPipelineStages(baseOrder({ blocked_reasons: ['payment'] }));
        const none = buildPipelineStages(baseOrder({ blocked_reasons: [] }));

        expect(result.blockedNotes).toEqual(['Menunggu pembayaran', 'Menunggu desain']);
        expect(paymentOnly.blockedNotes).toEqual(['Menunggu pembayaran']);
        expect(none.blockedNotes).toEqual([]);
    });

    it('status 1 processing: production active with null timestamp, design completed/skipped', () => {
        const result = buildPipelineStages(
            baseOrder({
                status: 1,
                design_status: 2,
                design_approved_at: '2026-12-16T09:00:00',
            })
        );
        const skipped = buildPipelineStages(baseOrder({ status: 1, requires_design: false }));
        const noDesignDate = buildPipelineStages(
            baseOrder({ status: 1, design_status: 2, design_approved_at: null })
        );

        expect(result.stages.map((stage) => stage.state)).toEqual([
            'completed',
            'completed',
            'active',
            'pending',
            'pending',
        ]);
        expect(result.stages[0].timestamp).toBe('15 Des 2026');
        expect(result.stages[1].timestamp).toBe('16 Des 2026');
        expect(result.stages[2]).toMatchObject({ state: 'active', timestamp: null, note: null });
        expect(skipped.stages[1]).toMatchObject({ state: 'skipped', note: 'Tidak diperlukan' });
        expect(noDesignDate.stages[1]).toMatchObject({ state: 'completed', timestamp: null });
    });

    it('status 1 outsourced at vendor notes makloon with sent date only when present', () => {
        const withDate = buildPipelineStages(
            baseOrder({
                status: 1,
                is_outsourced: true,
                outsource_status: 'at_vendor',
                outsource_sent_at: '2026-12-16T11:00:00',
            })
        );
        const withoutDate = buildPipelineStages(
            baseOrder({ status: 1, is_outsourced: true, outsource_status: 'at_vendor', outsource_sent_at: null })
        );
        const notAtVendor = buildPipelineStages(
            baseOrder({
                status: 1,
                is_outsourced: true,
                outsource_status: 'received',
                outsource_sent_at: '2026-12-16T11:00:00',
            })
        );

        expect(withDate.stages[2].note).toBe('Di makloon · 16 Des 2026');
        expect(withoutDate.stages[2].note).toBe('Di makloon');
        expect(notAtVendor.stages[2].note).toBeNull();
    });

    it('status 2 not picked up: production completed with null timestamp, pickup active', () => {
        const result = buildPipelineStages(
            baseOrder({
                status: 2,
                design_status: 2,
                design_approved_at: '2026-12-16T09:00:00',
                pickup_status: 0,
            })
        );

        expect(result.stages.map((stage) => stage.state)).toEqual([
            'completed',
            'completed',
            'completed',
            'active',
            'pending',
        ]);
        expect(result.stages[2].timestamp).toBeNull();
        expect(result.stages[3].timestamp).toBeNull();
    });

    it('status 2 not picked up notes received outsource date only when present', () => {
        const withDate = buildPipelineStages(
            baseOrder({
                status: 2,
                design_status: 2,
                outsource_received_at: '2026-12-17T13:00:00',
            })
        );
        const withoutDate = buildPipelineStages(baseOrder({ status: 2, design_status: 2 }));

        expect(withDate.stages[2].note).toBe('Diterima dari makloon · 17 Des 2026');
        expect(withoutDate.stages[2].note).toBeNull();
    });

    it('status 2 skipped design stays skipped when design is not required', () => {
        const result = buildPipelineStages(
            baseOrder({ status: 2, requires_design: false, pickup_status: 0 })
        );

        expect(result.stages[1]).toMatchObject({ state: 'skipped', note: 'Tidak diperlukan' });
        expect(result.stages[2].state).toBe('completed');
    });

    it('status 2 picked up completes pickup with pickupAt timestamp only when supplied', () => {
        const withPickup = buildPipelineStages(baseOrder({ status: 2, design_status: 2, pickup_status: 1 }), {
            pickupAt: '2026-12-18T15:00:00',
        });
        const withoutPickup = buildPipelineStages(
            baseOrder({ status: 2, design_status: 2, pickup_status: 1 })
        );

        expect(withPickup.stages.map((stage) => stage.state)).toEqual([
            'completed',
            'completed',
            'completed',
            'completed',
            'completed',
        ]);
        expect(withPickup.stages[3].timestamp).toBe('18 Des 2026');
        expect(withPickup.stages[4].timestamp).toBeNull();
        expect(withoutPickup.stages[3]).toMatchObject({ state: 'completed', timestamp: null });
        expect(withoutPickup.stages[4].state).toBe('completed');
    });
});
