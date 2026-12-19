export function resolveSidebarState(input: {
    viewportWidth: number;
    storedCollapsed: boolean | null;
    rightDrawerOpen: boolean;
}): { visible: boolean; collapsed: boolean; canToggle: boolean } {
    const { viewportWidth, storedCollapsed, rightDrawerOpen } = input;

    if (viewportWidth < 768) {
        return { visible: false, collapsed: true, canToggle: false };
    }

    if (rightDrawerOpen && viewportWidth < 1440) {
        return { visible: true, collapsed: true, canToggle: false };
    }

    return {
        visible: true,
        collapsed: storedCollapsed ?? viewportWidth < 1280,
        canToggle: true,
    };
}
