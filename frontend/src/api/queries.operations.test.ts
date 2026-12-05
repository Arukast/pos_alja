import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../lib/api', () => ({
    API_BASE: '/api/v1',
    apiFetch: vi.fn(),
}));

import { api } from './queries';
import { apiFetch } from '../lib/api';

describe('api design and invoice operations', () => {
    const mockedApiFetch = vi.mocked(apiFetch);

    beforeEach(() => {
        mockedApiFetch.mockReset();
        mockedApiFetch.mockResolvedValue({});
    });

    it('gets the design queue with filters', async () => {
        await api.designQueue({
            status: 0,
            search: 'banner',
            branch_id: 'br-1',
            sort: 'priority',
            direction: 'asc',
            page: 2,
        });

        expect(mockedApiFetch).toHaveBeenCalledWith(
            '/design/queue?status=0&search=banner&branch_id=br-1&sort=priority&direction=asc&page=2'
        );
    });

    it('gets the design queue without filters', async () => {
        await api.designQueue();

        expect(mockedApiFetch).toHaveBeenCalledWith('/design/queue');
    });

    it('patches the design status', async () => {
        await api.updateDesignStatus('order-1', { status: 1, note: 'Revisi logo' });

        expect(mockedApiFetch).toHaveBeenCalledWith('/orders/order-1/design-status', {
            method: 'PATCH',
            body: JSON.stringify({ status: 1, note: 'Revisi logo' }),
        });
    });

    it('posts a design claim', async () => {
        await api.claimDesign('order-1');

        expect(mockedApiFetch).toHaveBeenCalledWith('/orders/order-1/design-claim', {
            method: 'POST',
            body: undefined,
        });
    });

    it('deletes a design claim', async () => {
        await api.releaseDesign('order-1');

        expect(mockedApiFetch).toHaveBeenCalledWith('/orders/order-1/design-claim', {
            method: 'DELETE',
            body: undefined,
        });
    });

    it('patches the order priority', async () => {
        await api.updateOrderPriority('order-1', { priority: 1 });

        expect(mockedApiFetch).toHaveBeenCalledWith('/orders/order-1/priority', {
            method: 'PATCH',
            body: JSON.stringify({ priority: 1 }),
        });
    });

    it('posts an invoice cancellation with a reason', async () => {
        await api.cancelInvoice('invoice-1', { reason: 'Pelanggan membatalkan' });

        expect(mockedApiFetch).toHaveBeenCalledWith('/invoices/invoice-1/cancel', {
            method: 'POST',
            body: JSON.stringify({ reason: 'Pelanggan membatalkan' }),
        });
    });

    it('posts an expense void with a reason', async () => {
        await api.voidExpense('exp-1', { reason: 'Salah input' });

        expect(mockedApiFetch).toHaveBeenCalledWith('/expenses/exp-1/void', {
            method: 'POST',
            body: JSON.stringify({ reason: 'Salah input' }),
        });
    });

    it('patches the invoice follow-up flag', async () => {
        await api.followUpInvoice('invoice-1', { follow_up: true, follow_up_note: 'Hubungi besok' });

        expect(mockedApiFetch).toHaveBeenCalledWith('/invoices/invoice-1/follow-up', {
            method: 'PATCH',
            body: JSON.stringify({ follow_up: true, follow_up_note: 'Hubungi besok' }),
        });
    });

    it('posts pickup without a body', async () => {
        await api.pickup('invoice-1');

        expect(mockedApiFetch).toHaveBeenCalledWith('/invoices/invoice-1/pickup', {
            method: 'POST',
            body: undefined,
        });
    });

    it('posts pickup with a pickup date', async () => {
        await api.pickup('invoice-1', { pickup_date: '2026-11-30' });

        expect(mockedApiFetch).toHaveBeenCalledWith('/invoices/invoice-1/pickup', {
            method: 'POST',
            body: JSON.stringify({ pickup_date: '2026-11-30' }),
        });
    });
});
