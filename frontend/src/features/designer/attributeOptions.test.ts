import { expect, it } from 'vitest';

import type { Attribute, AttributeType } from '../../api/types';
import {
    activeAttributeTypes,
    missingRequiredAttributeTypes,
    selectableAttributes,
    selectedAttributeId,
    selectedAttributeIdsForType,
    selectedAttributeNames,
    setSelectedAttribute,
    setSelectedAttributesForType,
    toggleSelectedAttribute,
    typesForSelection,
} from './attributeOptions';

const types: AttributeType[] = [
    { id: 't2', name: 'Display', slug: 'display', sort_order: 3, is_active: true },
    { id: 't1', name: 'Finishing', slug: 'finishing', sort_order: 1, is_active: true },
    { id: 't4', name: 'Retired', slug: 'retired', sort_order: 4, is_active: false },
];

const base = { price: '0.00', cost: '0.00', type_name: 'Finishing', pricing_unit: 'per_pcs', branch_id: null, branch: null, material_id: null };
const attributes: Attribute[] = [
    { ...base, id: 'a1', name: 'Glossy', type: 'finishing', is_active: true },
    { ...base, id: 'a2', name: 'Matte', type: 'finishing', is_active: false },
    { ...base, id: 'a3', name: 'X-Banner', type: 'display', is_active: true },
    { ...base, id: 'a4', name: 'Old Display', type: 'display', is_active: false },
    { ...base, id: 'a5', name: 'Potong Lurus', type: 'cut', is_active: true },
    { ...base, id: 'a6', name: 'Retired Option', type: 'retired', is_active: false },
    { ...base, id: 'a7', name: 'Custom Finish', type: 'custom', is_active: true },
];

it('offers active options plus inactive options already selected for this row', () => {
    expect(selectableAttributes(attributes, 'finishing', []).map((a) => a.id)).toEqual(['a1']);
    expect(selectableAttributes(attributes, 'finishing', ['a2']).map((a) => a.id)).toEqual(['a1', 'a2']);
    expect(selectableAttributes(attributes, 'display', ['a1']).map((a) => a.id)).toEqual(['a3']);
});

it('keeps selectableAttributes type-agnostic for cut and custom types', () => {
    expect(selectableAttributes(attributes, 'cut', []).map((a) => a.id)).toEqual(['a5']);
    expect(selectableAttributes(attributes, 'custom', []).map((a) => a.id)).toEqual(['a7']);
    expect(selectableAttributes(attributes, 'retired', ['a6']).map((a) => a.id)).toEqual(['a6']);
});

it('lists active attribute types sorted by order then name', () => {
    expect(activeAttributeTypes(types).map((type) => type.slug)).toEqual(['finishing', 'display']);
    expect(activeAttributeTypes(types).map((type) => type.slug)).not.toContain('retired');
});

it('only lists active types when inactive selected types are excluded', () => {
    expect(typesForSelection(types, attributes, [], false).map((type) => type.slug)).toEqual([
        'finishing',
        'display',
    ]);
    expect(typesForSelection(types, attributes, ['a6'], false).map((type) => type.slug)).toEqual([
        'finishing',
        'display',
    ]);
});

it('adds an inactive type only when one of its attributes is selected', () => {
    expect(typesForSelection(types, attributes, [], true).map((type) => type.slug)).toEqual([
        'finishing',
        'display',
    ]);
    expect(typesForSelection(types, attributes, ['a1'], true).map((type) => type.slug)).toEqual([
        'finishing',
        'display',
    ]);
    expect(typesForSelection(types, attributes, ['a6'], true).map((type) => type.slug)).toEqual([
        'finishing',
        'display',
        'retired',
    ]);
});

it('restricts types to allowed type ids', () => {
    expect(typesForSelection(types, attributes, [], false, ['t1']).map((t) => t.id))
        .toEqual(['t1']);
});

it('keeps a selected type outside the allowed list', () => {
    expect(typesForSelection(types, attributes, ['a3'], true, ['t1']).map((t) => t.id))
        .toContain('t2');
});

it('restricts attributes to allowed ids and keeps selected ones', () => {
    expect(selectableAttributes(attributes, 'finishing', [], ['a1']).map((a) => a.id))
        .toEqual(['a1']);
    // An active attribute outside the allowed list must be excluded, not just the inactive one.
    expect(selectableAttributes(attributes, 'finishing', [], ['a2']).map((a) => a.id))
        .toEqual([]);
    expect(selectableAttributes(attributes, 'finishing', ['a2'], ['a1']).map((a) => a.id))
        .toContain('a2');
});

it('finds the first selected attribute of a type', () => {
    expect(selectedAttributeId(attributes, ['a3', 'a1'], 'finishing')).toBe('a1');
    expect(selectedAttributeId(attributes, ['a3', 'a1'], 'display')).toBe('a3');
    expect(selectedAttributeId(attributes, ['a3'], 'cut')).toBe('');
});

it('replaces, removes, and preserves selections per attribute type', () => {
    expect(setSelectedAttribute(attributes, ['a1', 'a3'], 'finishing', 'a2')).toEqual(['a3', 'a2']);
    expect(setSelectedAttribute(attributes, ['a1', 'a3'], 'finishing', '')).toEqual(['a3']);
    expect(setSelectedAttribute(attributes, ['a3'], 'cut', 'a5')).toEqual(['a3', 'a5']);
});

it('maps selected attribute ids to their names in selection order', () => {
    expect(selectedAttributeNames(attributes, ['a2', 'a1'])).toEqual(['Matte', 'Glossy']);
});

it('drops unknown attribute ids so raw UUIDs are never shown', () => {
    expect(selectedAttributeNames(attributes, ['a1', '00000000-0000-4000-8000-000000000000'])).toEqual(['Glossy']);
    expect(selectedAttributeNames(attributes, [])).toEqual([]);
});

it('lists selected attribute ids for one type in selection order', () => {
    expect(selectedAttributeIdsForType(attributes, ['a3', 'a1', 'a2'], 'finishing')).toEqual(['a1', 'a2']);
    expect(selectedAttributeIdsForType(attributes, ['a3'], 'finishing')).toEqual([]);
});

it('toggles a multi-select attribute id on and off', () => {
    expect(toggleSelectedAttribute(attributes, [], 'a1')).toEqual(['a1']);
    expect(toggleSelectedAttribute(attributes, ['a3', 'a1'], 'a1')).toEqual(['a3']);
    expect(toggleSelectedAttribute(attributes, ['a1'], 'a2')).toEqual(['a1', 'a2']);
});

it('replaces selected attributes for one type while keeping other types', () => {
    expect(setSelectedAttributesForType(attributes, ['a3'], 'finishing', ['a1', 'a2'])).toEqual([
        'a3',
        'a1',
        'a2',
    ]);
    expect(setSelectedAttributesForType(attributes, ['a3', 'a1'], 'finishing', [])).toEqual(['a3']);
    expect(setSelectedAttributesForType(attributes, ['a3'], 'finishing', ['a1', 'a1'])).toEqual([
        'a3',
        'a1',
    ]);
    expect(setSelectedAttributesForType(attributes, ['a3'], 'finishing', ['a3', 'unknown'])).toEqual([
        'a3',
    ]);
});

it('returns required attribute type names without a selection', () => {
    const selectedTypes = [
        { id: 't1', slug: 'finishing', is_required: true, name: 'Finishing' },
        { id: 't2', slug: 'display', is_required: false, name: 'Display' },
        { id: 't4', slug: 'retired', is_required: true, name: 'Retired' },
        { id: 't5', slug: 'custom', is_required: true },
    ];

    expect(missingRequiredAttributeTypes(selectedTypes, attributes, ['a1', 'a6'])).toEqual(['custom']);
    expect(missingRequiredAttributeTypes(selectedTypes, attributes, ['a1'])).toEqual([
        'Retired',
        'custom',
    ]);
    expect(missingRequiredAttributeTypes(selectedTypes, attributes, [])).toEqual([
        'Finishing',
        'Retired',
        'custom',
    ]);
});
