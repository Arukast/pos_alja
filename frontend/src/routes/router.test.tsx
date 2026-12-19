import { describe, expect, it, vi } from 'vitest';

const state = vi.hoisted(() => ({
    routes: [] as unknown[],
}));

vi.mock('react-router', async (importOriginal) => {
    const actual = await importOriginal<typeof import('react-router')>();

    return {
        ...actual,
        createBrowserRouter: (routes: unknown[]) => {
            state.routes = routes;

            return {};
        },
    };
});

import './router';

type RouteNode = {
    path?: string;
    element?: { props?: { roles?: string[] } };
    children?: RouteNode[];
};

function findRoute(path: string): RouteNode {
    const queue = [...(state.routes as RouteNode[])];
    const matches: RouteNode[] = [];

    while (queue.length > 0) {
        const node = queue.shift();

        if (!node) {
            continue;
        }

        if (node.path === path) {
            matches.push(node);
        }

        if (node.children) {
            queue.push(...node.children);
        }
    }

    expect(matches, `route ${path}`).toHaveLength(1);

    return matches[0]!;
}

describe('router audit routes', () => {
    it('registers /manager/audit for managers', () => {
        const manager = findRoute('manager');
        const audit = manager.children?.find((child) => child.path === 'audit');

        expect(manager.element?.props?.roles).toEqual(['manager']);
        expect(audit).toBeDefined();
    });

    it('keeps /owner/audit under the owner route', () => {
        const owner = findRoute('owner');
        const audit = owner.children?.find((child) => child.path === 'audit');

        expect(owner.element?.props?.roles).toEqual(['owner']);
        expect(audit).toBeDefined();
    });

    it('registers /owner/outsource and /manager/outsource under their role routes', () => {
        const owner = findRoute('owner');
        const manager = findRoute('manager');

        expect(owner.element?.props?.roles).toEqual(['owner']);
        expect(manager.element?.props?.roles).toEqual(['manager']);
        expect(owner.children?.find((child) => child.path === 'outsource')).toBeDefined();
        expect(manager.children?.find((child) => child.path === 'outsource')).toBeDefined();
    });

    it('registers /cashier/shift, /owner/shifts, and /manager/shifts under their role routes', () => {
        const cashier = findRoute('cashier');
        const owner = findRoute('owner');
        const manager = findRoute('manager');

        expect(cashier.element?.props?.roles).toEqual(['cashier']);
        expect(owner.element?.props?.roles).toEqual(['owner']);
        expect(manager.element?.props?.roles).toEqual(['manager']);
        expect(cashier.children?.find((child) => child.path === 'shift')).toBeDefined();
        expect(owner.children?.find((child) => child.path === 'shifts')).toBeDefined();
        expect(manager.children?.find((child) => child.path === 'shifts')).toBeDefined();
    });

    it('registers /owner/cashflow and /manager/cashflow under their role routes', () => {
        const owner = findRoute('owner');
        const manager = findRoute('manager');

        expect(owner.element?.props?.roles).toEqual(['owner']);
        expect(manager.element?.props?.roles).toEqual(['manager']);
        expect(owner.children?.find((child) => child.path === 'cashflow')).toBeDefined();
        expect(manager.children?.find((child) => child.path === 'cashflow')).toBeDefined();
    });

    it('registers /owner/receivables and /manager/receivables under their role routes', () => {
        const owner = findRoute('owner');
        const manager = findRoute('manager');

        expect(owner.element?.props?.roles).toEqual(['owner']);
        expect(manager.element?.props?.roles).toEqual(['manager']);
        expect(owner.children?.find((child) => child.path === 'receivables')).toBeDefined();
        expect(manager.children?.find((child) => child.path === 'receivables')).toBeDefined();
    });

    it('registers /owner/waste and /manager/waste under their role routes', () => {
        const owner = findRoute('owner');
        const manager = findRoute('manager');

        expect(owner.element?.props?.roles).toEqual(['owner']);
        expect(manager.element?.props?.roles).toEqual(['manager']);
        expect(owner.children?.find((child) => child.path === 'waste')).toBeDefined();
        expect(manager.children?.find((child) => child.path === 'waste')).toBeDefined();
    });
});
