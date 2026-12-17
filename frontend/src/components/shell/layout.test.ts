import { describe, expect, it } from 'vitest';

import { resolveSidebarState } from './layout';

describe('resolveSidebarState', () => {
    it('hides the sidebar below md regardless of stored or tablet state', () => {
        expect(
            resolveSidebarState({
                viewportWidth: 390,
                tabletExpanded: true,
                storedCollapsed: false,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: false, collapsed: true, canToggle: false, persistence: 'none' });
        expect(
            resolveSidebarState({
                viewportWidth: 767,
                tabletExpanded: true,
                storedCollapsed: true,
                rightDrawerOpen: true,
            })
        ).toEqual({ visible: false, collapsed: true, canToggle: false, persistence: 'none' });
    });

    it('defaults to the rail in the md band and expands only transiently', () => {
        expect(
            resolveSidebarState({
                viewportWidth: 768,
                tabletExpanded: false,
                storedCollapsed: false,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: true, canToggle: true, persistence: 'tablet' });
        expect(
            resolveSidebarState({
                viewportWidth: 768,
                tabletExpanded: false,
                storedCollapsed: true,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: true, canToggle: true, persistence: 'tablet' });
        expect(
            resolveSidebarState({
                viewportWidth: 1024,
                tabletExpanded: true,
                storedCollapsed: true,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: false, canToggle: true, persistence: 'tablet' });
        expect(
            resolveSidebarState({
                viewportWidth: 1279,
                tabletExpanded: true,
                storedCollapsed: false,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: false, canToggle: true, persistence: 'tablet' });
    });

    it('follows the stored preference in the xl band', () => {
        expect(
            resolveSidebarState({
                viewportWidth: 1280,
                tabletExpanded: false,
                storedCollapsed: false,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: false, canToggle: true, persistence: 'stored' });
        expect(
            resolveSidebarState({
                viewportWidth: 1280,
                tabletExpanded: true,
                storedCollapsed: true,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: true, canToggle: true, persistence: 'stored' });
        expect(
            resolveSidebarState({
                viewportWidth: 1439,
                tabletExpanded: false,
                storedCollapsed: true,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: true, canToggle: true, persistence: 'stored' });
    });

    it('forces expanded at 2xl and ignores the stored preference without rewriting it', () => {
        expect(
            resolveSidebarState({
                viewportWidth: 1440,
                tabletExpanded: false,
                storedCollapsed: true,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: false, canToggle: false, persistence: 'none' });
        expect(
            resolveSidebarState({
                viewportWidth: 1920,
                tabletExpanded: false,
                storedCollapsed: true,
                rightDrawerOpen: false,
            })
        ).toEqual({ visible: true, collapsed: false, canToggle: false, persistence: 'none' });
    });

    it('forces the rail while a right drawer is open below 2xl without changing persistence', () => {
        expect(
            resolveSidebarState({
                viewportWidth: 1024,
                tabletExpanded: true,
                storedCollapsed: false,
                rightDrawerOpen: true,
            })
        ).toEqual({ visible: true, collapsed: true, canToggle: true, persistence: 'tablet' });
        expect(
            resolveSidebarState({
                viewportWidth: 1366,
                tabletExpanded: false,
                storedCollapsed: false,
                rightDrawerOpen: true,
            })
        ).toEqual({ visible: true, collapsed: true, canToggle: true, persistence: 'stored' });
        expect(
            resolveSidebarState({
                viewportWidth: 1366,
                tabletExpanded: false,
                storedCollapsed: true,
                rightDrawerOpen: true,
            })
        ).toEqual({ visible: true, collapsed: true, canToggle: true, persistence: 'stored' });
    });

    it('does not force collapse at 2xl while a right drawer is open', () => {
        expect(
            resolveSidebarState({
                viewportWidth: 1440,
                tabletExpanded: false,
                storedCollapsed: true,
                rightDrawerOpen: true,
            })
        ).toEqual({ visible: true, collapsed: false, canToggle: false, persistence: 'none' });
    });

    it('restores the prior state when the right drawer closes', () => {
        const base = {
            viewportWidth: 1366,
            tabletExpanded: false,
            storedCollapsed: false,
        };

        expect(resolveSidebarState({ ...base, rightDrawerOpen: true }).collapsed).toBe(true);
        expect(resolveSidebarState({ ...base, rightDrawerOpen: false })).toEqual({
            visible: true,
            collapsed: false,
            canToggle: true,
            persistence: 'stored',
        });

        const tabletBase = {
            viewportWidth: 1024,
            tabletExpanded: true,
            storedCollapsed: true,
        };

        expect(resolveSidebarState({ ...tabletBase, rightDrawerOpen: true }).collapsed).toBe(
            true
        );
        expect(resolveSidebarState({ ...tabletBase, rightDrawerOpen: false })).toEqual({
            visible: true,
            collapsed: false,
            canToggle: true,
            persistence: 'tablet',
        });
    });
});
