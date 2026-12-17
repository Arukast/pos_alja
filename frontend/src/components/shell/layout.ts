export function resolveSidebarState(input: {
    viewportWidth: number;
    tabletExpanded: boolean;
    storedCollapsed: boolean;
    rightDrawerOpen: boolean;
}): { visible: boolean; collapsed: boolean; canToggle: boolean; persistence: 'none' | 'tablet' | 'stored' } {
    const { viewportWidth, tabletExpanded, storedCollapsed, rightDrawerOpen } = input;

    if (viewportWidth < 768) {
        return { visible: false, collapsed: true, canToggle: false, persistence: 'none' };
    }

    if (viewportWidth >= 1440) {
        return { visible: true, collapsed: false, canToggle: false, persistence: 'none' };
    }

    const persistence = viewportWidth >= 1280 ? 'stored' : 'tablet';
    let collapsed = persistence === 'stored' ? storedCollapsed : !tabletExpanded;

    if (rightDrawerOpen && viewportWidth < 1440) {
        collapsed = true;
    }

    return { visible: true, collapsed, canToggle: true, persistence };
}
