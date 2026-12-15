import { describe, expect, it } from 'vitest';

import { auditPayloadView } from './audit';

describe('auditPayloadView', () => {
    it('renders a create payload (after only) as a comparison with a dash before', () => {
        expect(auditPayloadView({ after: { name: 'Kertas', nested: { gramasi: 80 } } })).toEqual({
            kind: 'comparison',
            rows: [
                { key: 'name', before: '-', after: 'Kertas', changed: true },
                { key: 'nested', before: '-', after: '{"gramasi":80}', changed: true },
            ],
        });
    });

    it('renders a delete payload (after null) as a comparison with a dash after', () => {
        expect(auditPayloadView({ before: { name: 'Kertas', tags: ['a'] }, after: null })).toEqual({
            kind: 'comparison',
            rows: [
                { key: 'name', before: 'Kertas', after: '-', changed: true },
                { key: 'tags', before: '["a"]', after: '-', changed: true },
            ],
        });
    });

    it('unions before and after keys and stringifies scalars and nested values', () => {
        expect(
            auditPayloadView({
                before: { name: 'Lama', quantity: 2, deleted: false },
                after: { name: 'Baru', nested: { unit: 'rim' } },
            })
        ).toEqual({
            kind: 'comparison',
            rows: [
                { key: 'name', before: 'Lama', after: 'Baru', changed: true },
                { key: 'quantity', before: '2', after: '-', changed: true },
                { key: 'deleted', before: 'false', after: '-', changed: true },
                { key: 'nested', before: '-', after: '{"unit":"rim"}', changed: true },
            ],
        });
    });

    it('marks rows changed only when the displayed before and after values differ', () => {
        expect(
            auditPayloadView({
                before: { name: 'Lama', quantity: 2, same: true },
                after: { name: 'Baru', quantity: 2, same: true },
            })
        ).toEqual({
            kind: 'comparison',
            rows: [
                { key: 'name', before: 'Lama', after: 'Baru', changed: true },
                { key: 'quantity', before: '2', after: '2', changed: false },
                { key: 'same', before: 'true', after: 'true', changed: false },
            ],
        });
    });

    it('recognizes before/after objects even when sibling metadata keys exist', () => {
        expect(
            auditPayloadView({
                before: { min_stock: '5.00' },
                after: { min_stock: '10.00' },
                branch_id: 'b1',
                password_changed: true,
            })
        ).toEqual({
            kind: 'comparison',
            rows: [{ key: 'min_stock', before: '5.00', after: '10.00', changed: true }],
        });
    });

    it('ignores metadata keys next to before/after objects', () => {
        expect(auditPayloadView({ before: { a: 1 }, reason: 'koreksi' })).toEqual({
            kind: 'comparison',
            rows: [{ key: 'a', before: '1', after: '-', changed: true }],
        });
    });

    it('renders a flat payload as key/value rows', () => {
        expect(
            auditPayloadView({ quantity: 5, stock_before: 1.5, notes: null, extra: { a: 1 } })
        ).toEqual({
            kind: 'fields',
            rows: [
                { key: 'quantity', value: '5' },
                { key: 'stock_before', value: '1.5' },
                { key: 'notes', value: '-' },
                { key: 'extra', value: '{"a":1}' },
            ],
        });
    });

    it('returns empty for null, undefined, and empty payloads', () => {
        expect(auditPayloadView(null)).toEqual({ kind: 'empty' });
        expect(auditPayloadView(undefined)).toEqual({ kind: 'empty' });
        expect(auditPayloadView({})).toEqual({ kind: 'empty' });
    });
});
