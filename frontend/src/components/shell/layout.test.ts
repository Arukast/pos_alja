import { describe, expect, it } from 'vitest';

import { resolveSidebarState } from './layout';

const hidden = { visible: false, collapsed: true, canToggle: false };

describe('resolveSidebarState', () => {
    it('hides the sidebar below md for every stored preference and drawer state', () => {
        for (const viewportWidth of [390, 767]) {
            for (const storedCollapsed of [null, true, false] as const) {
                for (const rightDrawerOpen of [false, true]) {
                    expect(resolveSidebarState({ viewportWidth, storedCollapsed, rightDrawerOpen })).toEqual(
                        hidden
                    );
                }
            }
        }
    });

    it('defaults to the rail below 1280 and expanded at/above 1280 when no preference is stored', () => {
        for (const viewportWidth of [768, 1024, 1279]) {
            expect(
                resolveSidebarState({ viewportWidth, storedCollapsed: null, rightDrawerOpen: false })
            ).toEqual({ visible: true, collapsed: true, canToggle: true });
        }

        for (const viewportWidth of [1280, 1366, 1439, 1440, 1600, 1920]) {
            expect(
                resolveSidebarState({ viewportWidth, storedCollapsed: null, rightDrawerOpen: false })
            ).toEqual({ visible: true, collapsed: false, canToggle: true });
        }
    });

    it('honors a stored collapsed preference at every width at or above md', () => {
        for (const viewportWidth of [768, 1024, 1279, 1280, 1366, 1439, 1440, 1600, 1920]) {
            expect(
                resolveSidebarState({ viewportWidth, storedCollapsed: true, rightDrawerOpen: false })
            ).toEqual({ visible: true, collapsed: true, canToggle: true });
            expect(
                resolveSidebarState({ viewportWidth, storedCollapsed: false, rightDrawerOpen: false })
            ).toEqual({ visible: true, collapsed: false, canToggle: true });
        }
    });

    it('forces the rail and disables the toggle while a right drawer is open below 1440', () => {
        for (const viewportWidth of [768, 1024, 1366, 1439]) {
            for (const storedCollapsed of [null, true, false] as const) {
                expect(
                    resolveSidebarState({ viewportWidth, storedCollapsed, rightDrawerOpen: true })
                ).toEqual({ visible: true, collapsed: true, canToggle: false });
            }
        }
    });

    it('never forces the rail at or above 1440 while a right drawer is open', () => {
        for (const viewportWidth of [1440, 1600, 1920]) {
            expect(
                resolveSidebarState({ viewportWidth, storedCollapsed: null, rightDrawerOpen: true })
            ).toEqual({ visible: true, collapsed: false, canToggle: true });
            expect(
                resolveSidebarState({ viewportWidth, storedCollapsed: true, rightDrawerOpen: true })
            ).toEqual({ visible: true, collapsed: true, canToggle: true });
            expect(
                resolveSidebarState({ viewportWidth, storedCollapsed: false, rightDrawerOpen: true })
            ).toEqual({ visible: true, collapsed: false, canToggle: true });
        }
    });

    it('restores the stored-or-default state when the right drawer closes', () => {
        const cases: Array<{ viewportWidth: number; storedCollapsed: boolean | null; collapsed: boolean }> = [
            { viewportWidth: 1366, storedCollapsed: false, collapsed: false },
            { viewportWidth: 1366, storedCollapsed: null, collapsed: false },
            { viewportWidth: 1024, storedCollapsed: null, collapsed: true },
            { viewportWidth: 1024, storedCollapsed: false, collapsed: false },
            { viewportWidth: 1024, storedCollapsed: true, collapsed: true },
        ];

        for (const testCase of cases) {
            expect(
                resolveSidebarState({ ...testCase, rightDrawerOpen: true }).collapsed
            ).toBe(true);
            expect(resolveSidebarState({ ...testCase, rightDrawerOpen: false })).toEqual({
                visible: true,
                collapsed: testCase.collapsed,
                canToggle: true,
            });
        }
    });
});
