import { QueryClient } from '@tanstack/react-query';
import { describe, expect, it } from 'vitest';

import { ariaSort, invalidateListQueries, nextSort, queryKeySignature } from './sorting';

describe('sorting', () => {
    it('test_query_key_signature_is_stable_for_recreated_arrays', () => {
        expect(queryKeySignature(['designer', 'invoices', '', '', 1])).toBe(
            queryKeySignature(['designer', 'invoices', '', '', 1])
        );
        expect(queryKeySignature(['designer', 'invoices', 'cari', '', 1])).not.toBe(
            queryKeySignature(['designer', 'invoices', '', '', 1])
        );
    });

    it('test_next_sort_starts_ascending_for_a_new_column', () => {
        expect(nextSort(null, 'name')).toEqual({ sort: 'name', direction: 'asc' });
    });

    it('test_next_sort_cycles_to_descending_then_default', () => {
        const ascending = nextSort(null, 'name');
        const descending = nextSort(ascending, 'name');

        expect(descending).toEqual({ sort: 'name', direction: 'desc' });
        expect(nextSort(descending, 'name')).toBeNull();
    });

    it('test_next_sort_resets_when_a_different_column_is_clicked', () => {
        expect(nextSort({ sort: 'name', direction: 'desc' }, 'created_at')).toEqual({
            sort: 'created_at',
            direction: 'asc',
        });
    });

    it('test_aria_sort_maps_state_to_attribute_values', () => {
        expect(ariaSort(null, 'name')).toBe('none');
        expect(ariaSort({ sort: 'name', direction: 'asc' }, 'name')).toBe('ascending');
        expect(ariaSort({ sort: 'name', direction: 'desc' }, 'name')).toBe('descending');
        expect(ariaSort({ sort: 'name', direction: 'asc' }, 'created_at')).toBe('none');
    });

    it('test_base_key_invalidation_covers_all_sort_and_page_variants', () => {
        const client = new QueryClient();
        const variants = [
            ['items', '', '', 1],
            ['items', 'name', 'asc', 1],
            ['items', 'name', 'desc', 2],
            ['dashboard'],
            ['other', '', '', 1],
        ];

        for (const key of variants) {
            client.setQueryData(key, { ok: true });
        }

        invalidateListQueries(client, ['items']);

        for (const key of variants.slice(0, 4)) {
            expect(client.getQueryState(key)?.isInvalidated).toBe(true);
        }
        expect(client.getQueryState(['other', '', '', 1])?.isInvalidated).toBe(false);
    });
});
