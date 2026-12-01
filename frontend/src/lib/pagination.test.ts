import { describe, expect, it } from 'vitest';

import { clampPage, pageItems, pageWindow } from './pagination';

describe('pageWindow', () => {
    it('returns the visible range on a middle page', () => {
        expect(pageWindow(2, 10, 23)).toEqual({ from: 11, to: 20 });
    });

    it('clamps the last page', () => {
        expect(pageWindow(3, 10, 23)).toEqual({ from: 21, to: 23 });
    });

    it('returns zeros for an empty result', () => {
        expect(pageWindow(1, 10, 0)).toEqual({ from: 0, to: 0 });
    });

    it('returns zeros when the page is beyond the total', () => {
        expect(pageWindow(4, 10, 23)).toEqual({ from: 0, to: 0 });
    });

    it('handles a single-row result', () => {
        expect(pageWindow(1, 10, 1)).toEqual({ from: 1, to: 1 });
    });
});

describe('pageItems', () => {
    it('pageItems shows all numbers for five or fewer pages', () => {
        expect(pageItems(1, 4)).toEqual([1, 2, 3, 4]);
    });

    it('pageItems windows around the current page', () => {
        expect(pageItems(150, 313)).toEqual([1, 'gap', 149, 150, 151, 'gap', 313]);
    });

    it('pageItems omits gaps when pages are adjacent', () => {
        expect(pageItems(2, 10)).toEqual([1, 2, 3, 'gap', 10]);
    });
});

describe('clampPage', () => {
    it('clampPage bounds values', () => {
        expect(clampPage(0, 313)).toBe(1);
        expect(clampPage(999, 313)).toBe(313);
    });
});
