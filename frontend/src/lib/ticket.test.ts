import { describe, expect, it } from 'vitest';

import type { Order } from '../api/types';
import { ticketDimensions, ticketFinishingLabels } from './ticket';

type DimensionInput = {
    width?: string | number | null;
    length?: string | number | null;
    area?: string | number | null;
};
type FinishingInput = Partial<Pick<Order, 'attribute_names' | 'selected_attributes' | 'attribute_quantities'>>;

describe('ticketDimensions', () => {
    it.each([
        {
            label: 'converts whole metres to cm when both dimensions are present',
            input: { width: '3', length: '1', area: '3.00' },
            expected: '300 × 100 cm',
        },
        {
            label: 'converts decimal metres to cm and ignores area',
            input: { width: '2.5', length: '1.5', area: '3.75' },
            expected: '250 × 150 cm',
        },
        {
            label: 'formats fractional centimetres without floating artifacts',
            input: { width: '1.234', length: '0.015', area: '0' },
            expected: '123,4 × 1,5 cm',
        },
        {
            label: 'formats tiny metres that multiply with floating error',
            input: { width: '0.07', length: '0.07', area: '0' },
            expected: '7 × 7 cm',
        },
        {
            label: 'falls back to area in m² when both dimensions are missing',
            input: { width: null, length: null, area: '1.5' },
            expected: '1,5 m²',
        },
        {
            label: 'ignores zero width and zero area',
            input: { width: '0', length: '1', area: '0' },
            expected: '',
        },
        {
            label: 'returns empty when dimensions and area are missing',
            input: { width: null, length: null, area: '' },
            expected: '',
        },
        {
            label: 'falls through to area when a dimension is invalid',
            input: { width: 'abc', length: '1', area: '2' },
            expected: '2 m²',
        },
        {
            label: 'never converts metres when only one dimension is present',
            input: { width: '3', length: null, area: '2.5' },
            expected: '2,5 m²',
        },
        {
            label: 'falls through to area when a dimension is empty',
            input: { width: '', length: '1', area: '3' },
            expected: '3 m²',
        },
        {
            label: 'falls through to area when a dimension is negative',
            input: { width: '-2', length: '1', area: '4' },
            expected: '4 m²',
        },
        {
            label: 'falls through to area when a dimension is not finite',
            input: { width: '1e999', length: '1', area: '5' },
            expected: '5 m²',
        },
        {
            label: 'returns empty when area is negative',
            input: { width: null, length: null, area: '-1.5' },
            expected: '',
        },
        {
            label: 'returns empty when area is not finite',
            input: { width: null, length: null, area: 'Infinity' },
            expected: '',
        },
        {
            label: 'accepts numeric area from the API when width and length are null',
            input: { width: null, length: null, area: 184.7 },
            expected: '184,7 m²',
        },
        {
            label: 'accepts numeric width and length from the API',
            input: { width: 3, length: 1, area: '3.00' },
            expected: '300 × 100 cm',
        },
        {
            label: 'accepts mixed numeric and string dimensions',
            input: { width: 2.5, length: '1.5', area: 999 },
            expected: '250 × 150 cm',
        },
        {
            label: 'falls through to numeric area when only one dimension is present',
            input: { width: '3', length: null, area: 2.5 },
            expected: '2,5 m²',
        },
        {
            label: 'accepts undefined dimensions and numeric area',
            input: { width: undefined, length: undefined, area: 1.5 },
            expected: '1,5 m²',
        },
        {
            label: 'returns empty when dimensions and numeric area are missing',
            input: { width: undefined, length: undefined, area: undefined },
            expected: '',
        },
        {
            label: 'ignores zero numeric width and numeric area',
            input: { width: 0, length: 1, area: 0 },
            expected: '',
        },
        {
            label: 'returns empty when numeric area is negative',
            input: { width: null, length: null, area: -1.5 },
            expected: '',
        },
        {
            label: 'returns empty when numeric area is not finite',
            input: { width: null, length: null, area: Number.POSITIVE_INFINITY },
            expected: '',
        },
        {
            label: 'returns empty when numeric area is NaN',
            input: { width: null, length: null, area: Number.NaN },
            expected: '',
        },
    ] satisfies Array<{ label: string; input: DimensionInput; expected: string }>)(
        '$label',
        ({ input, expected }) => {
            expect(ticketDimensions(input)).toBe(expected);
        },
    );
});

describe('ticketFinishingLabels', () => {
    const cases: Array<{ label: string; input: FinishingInput; expected: string[] }> = [
        {
            label: 'shows server names with counts above one and never UUIDs',
            input: {
                attribute_names: ['Mata Ayam', 'Laminasi Doff'],
                selected_attributes: [
                    '11111111-1111-4111-8111-111111111111',
                    '22222222-2222-4222-8222-222222222222',
                ],
                attribute_quantities: { '22222222-2222-4222-8222-222222222222': 4 },
            },
            expected: ['Mata Ayam', 'Laminasi Doff x 4'],
        },
        {
            label: 'returns an empty list for empty finishing fields',
            input: { attribute_names: [], selected_attributes: [], attribute_quantities: {} },
            expected: [],
        },
        {
            label: 'returns an empty list when all fields are missing',
            input: {},
            expected: [],
        },
        {
            label: 'shows bare names when quantities are missing',
            input: { attribute_names: ['Mata Ayam'], selected_attributes: ['a1'] },
            expected: ['Mata Ayam'],
        },
        {
            label: 'adds no suffix for counts of one, zero, negative, NaN, or Infinity',
            input: {
                attribute_names: ['Satu', 'Nol', 'Negatif', 'Tak Hingga', 'Infiniti'],
                selected_attributes: ['a1', 'a2', 'a3', 'a4', 'a5'],
                attribute_quantities: {
                    a1: 1,
                    a2: 0,
                    a3: -2,
                    a4: Number.NaN,
                    a5: Number.POSITIVE_INFINITY,
                },
            },
            expected: ['Satu', 'Nol', 'Negatif', 'Tak Hingga', 'Infiniti'],
        },
        {
            label: 'formats a fractional count above one',
            input: {
                attribute_names: ['Mata Ayam'],
                selected_attributes: ['a1'],
                attribute_quantities: { a1: 2.5 },
            },
            expected: ['Mata Ayam x 2,5'],
        },
        {
            label: 'drops counts and keeps bare names when ids are out of sync',
            input: {
                attribute_names: ['Mata Ayam'],
                selected_attributes: ['a1', 'a2'],
                attribute_quantities: { a2: 4 },
            },
            expected: ['Mata Ayam'],
        },
        {
            label: 'keeps bare names when selected ids are missing',
            input: { attribute_names: ['Mata Ayam', 'Laminasi Doff'] },
            expected: ['Mata Ayam', 'Laminasi Doff'],
        },
        {
            label: 'returns an empty list when names are missing but ids are present',
            input: { selected_attributes: ['a1'], attribute_quantities: { a1: 4 } },
            expected: [],
        },
    ];

    it.each(cases)('$label', ({ input, expected }) => {
        expect(ticketFinishingLabels(input)).toEqual(expected);
    });

    it('never includes selected attribute ids in the output', () => {
        const ids = ['aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'];

        const labels = ticketFinishingLabels({
            attribute_names: ['Mata Ayam'],
            selected_attributes: ids,
            attribute_quantities: { [ids[0]]: 3 },
        });

        expect(labels).toEqual(['Mata Ayam x 3']);
        expect(labels.join(' ')).not.toContain(ids[0]);
    });
});
