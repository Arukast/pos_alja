import { Copy, Eye, MoreHorizontal, Pencil, Share2, Trash2 } from 'lucide-react';
import { act } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { clickElement, fireEvent, installMiniDom, type MiniDom, type MiniElement, type MiniNode } from '../../test/miniDom';
import { ActionMenu, IconActionButton, RowActions, type RowAction } from './RowActions';

// Harness limitations (miniDom, same as sibling UI tests):
// - No layout is modelled: getBoundingClientRect() returns zeros and offsetHeight is
//   undefined, so viewport-edge flipping geometry cannot be asserted by pixels. The
//   contract is asserted by static markup instead: the portal surface carries the
//   `fixed`/`z-30`/surface tokens and an inline top/left position computed from the
//   trigger rect, and the flipping branch is exercised with a zeroed rect (no crash).
// - No default actions are synthesized: firing keydown Enter/Space does not generate a
//   click, so keyboard-open and keyboard-selection paths are fired explicitly.
// - No synthesized focus movement on Tab: Tab-close asserts the menu closes only.

function action(overrides: Partial<RowAction> & { label: string }): RowAction {
    return { key: overrides.label, icon: Eye, ...overrides };
}

function walk(node: MiniNode, predicate: (element: MiniElement) => boolean): MiniElement[] {
    const matches: MiniElement[] = [];
    const queue: MiniNode[] = [node];

    while (queue.length > 0) {
        const current = queue.shift();

        if (!current) {
            continue;
        }

        if (current instanceof Object && 'tagName' in current && (current as MiniElement).localName) {
            const element = current as MiniElement;

            if (predicate(element)) {
                matches.push(element);
            }
        }

        queue.push(...current.childNodes);
    }

    return matches;
}

function classTokens(element: MiniElement): string[] {
    return element.className.split(/\s+/).filter(Boolean);
}

describe('RowActions / ActionMenu', () => {
    let dom: MiniDom;
    let container: MiniElement;
    let root: import('react-dom/client').Root;
    let createRootFn: typeof import('react-dom/client').createRoot;

    beforeAll(async () => {
        dom = installMiniDom();
        const reactDomClient = await import('react-dom/client');
        createRootFn = reactDomClient.createRoot;
    });

    beforeEach(() => {
        container = dom.createContainer();
        root = createRootFn(container as unknown as Element);
    });

    afterEach(async () => {
        await act(async () => {
            root.unmount();
        });
        container.remove();
        for (const child of [...dom.document.body.childNodes]) {
            dom.document.body.removeChild(child);
        }
    });

    async function renderActions(actions: RowAction[], extra: { maxVisible?: number; rowLabel?: string } = {}): Promise<void> {
        await act(async () => {
            root.render(<RowActions actions={actions} {...extra} />);
        });
    }

    function containerButtons(): MiniElement[] {
        return walk(container, (element) => element.localName === 'button');
    }

    function findTriggerInContainer(): MiniElement | undefined {
        return walk(container, (element) => element.getAttribute('aria-haspopup') === 'menu')[0];
    }

    function findMenu(): MiniElement | undefined {
        return walk(dom.document.body, (element) => element.getAttribute('role') === 'menu')[0];
    }

    function menuItems(): MiniElement[] {
        const menu = findMenu();

        return menu ? walk(menu, (element) => element.getAttribute('role') === 'menuitem') : [];
    }

    function visibleIconButtons(): MiniElement[] {
        return containerButtons().filter((element) => element.getAttribute('aria-haspopup') !== 'menu');
    }

    async function openMenuViaClick(): Promise<MiniElement> {
        const trigger = findTriggerInContainer();
        expect(trigger).toBeDefined();
        await act(async () => {
            clickElement(trigger as MiniElement);
        });

        const menu = findMenu();
        expect(menu).toBeDefined();

        return menu as MiniElement;
    }

    const fiveActions: RowAction[] = [
        action({ label: 'Satu', icon: Eye }),
        action({ label: 'Dua', icon: Copy }),
        action({ label: 'Tiga', icon: Pencil }),
        action({ label: 'Empat', icon: Share2 }),
        action({ label: 'Lima', icon: MoreHorizontal }),
    ];

    it('renders at most 3 visible icon buttons and puts the rest only in the menu', async () => {
        await renderActions(fiveActions);

        const visibleLabels = visibleIconButtons().map((element) => element.getAttribute('aria-label'));
        expect(visibleLabels).toEqual(['Satu', 'Dua', 'Tiga']);

        const menu = await openMenuViaClick();
        expect(menu).toBeDefined();
        expect(menuItems().map((item) => item.textContent)).toEqual(['Empat', 'Lima']);
        // Menu items carry icon + visible text.
        for (const item of menuItems()) {
            expect(walk(item, (element) => element.localName === 'svg').length).toBeGreaterThan(0);
        }
    });

    it('renders a single-line non-wrapping right-aligned container', async () => {
        await renderActions(fiveActions);

        const root = walk(container, (element) => element.localName === 'div' && classTokens(element).includes('gap-1'))[0];
        expect(classTokens(root)).toEqual(expect.arrayContaining(['flex', 'flex-nowrap', 'items-center', 'gap-1', 'justify-end']));
        expect(classTokens(root)).not.toContain('flex-wrap');
    });

    it('hard-caps maxVisible at 3 even when a larger value is passed', async () => {
        await renderActions(fiveActions, { maxVisible: 10 });

        expect(visibleIconButtons().map((element) => element.getAttribute('aria-label'))).toEqual(['Satu', 'Dua', 'Tiga']);
    });

    it('puts every destructive action in the menu with error tokens, never as a bare icon', async () => {
        await renderActions([
            action({ label: 'Ubah', icon: Pencil }),
            action({ label: 'Hapus', icon: Trash2, destructive: true }),
            action({ label: 'Salin', icon: Copy }),
            action({ label: 'Bagikan', icon: Share2 }),
            action({ label: 'Arsipkan', icon: Eye }),
        ]);

        expect(visibleIconButtons().map((element) => element.getAttribute('aria-label'))).toEqual(['Ubah', 'Salin', 'Bagikan']);

        await openMenuViaClick();
        const items = menuItems();
        expect(items.map((item) => item.textContent)).toEqual(['Hapus', 'Arsipkan']);

        const hapus = items[0];
        expect(hapus).toBeDefined();
        expect(classTokens(hapus as MiniElement)).toContain('text-error');
        expect(walk(hapus as MiniElement, (element) => element.localName === 'svg').length).toBeGreaterThan(0);
    });

    it('renders only the overflow trigger for a destructive-only row', async () => {
        await renderActions([action({ label: 'Hapus', icon: Trash2, destructive: true })]);

        const buttons = containerButtons();
        expect(buttons).toHaveLength(1);
        expect(buttons[0]?.getAttribute('aria-haspopup')).toBe('menu');
        expect(findTriggerInContainer()?.getAttribute('aria-label')).toBe('Aksi lainnya');
    });

    it('renders nothing for empty or all-hidden actions', async () => {
        await renderActions([]);
        expect(walk(container, (element) => element.localName === 'button' || element.localName === 'a')).toHaveLength(0);

        await renderActions([action({ label: 'Ubah', hidden: true }), action({ label: 'Hapus', destructive: true, hidden: true })]);
        expect(walk(container, (element) => element.localName === 'button' || element.localName === 'a')).toHaveLength(0);
    });

    it('trigger exposes default and contextual labels, title, haspopup, expanded and controls', async () => {
        await renderActions(fiveActions);
        const trigger = findTriggerInContainer();
        expect(trigger?.getAttribute('aria-label')).toBe('Aksi lainnya');
        expect(trigger?.getAttribute('title')).toBe('Aksi lainnya');
        expect(trigger?.getAttribute('aria-haspopup')).toBe('menu');
        expect(trigger?.getAttribute('aria-expanded')).toBe('false');

        await act(async () => {
            clickElement(trigger as MiniElement);
        });
        const menu = findMenu();
        expect(trigger?.getAttribute('aria-expanded')).toBe('true');
        expect(menu?.getAttribute('id')).toBeTruthy();
        expect(trigger?.getAttribute('aria-controls')).toBe(menu?.getAttribute('id'));
    });

    it('trigger label uses rowLabel context and triggerLabel override wins', async () => {
        await renderActions(fiveActions, { rowLabel: 'Produk A' });
        expect(findTriggerInContainer()?.getAttribute('aria-label')).toBe('Aksi lainnya untuk Produk A');
        expect(findTriggerInContainer()?.getAttribute('title')).toBe('Aksi lainnya untuk Produk A');

        await act(async () => {
            root.render(<ActionMenu actions={[action({ label: 'Hapus', destructive: true })]} triggerLabel="Opsi Produk A" rowLabel="Produk A" />);
        });
        expect(findTriggerInContainer()?.getAttribute('aria-label')).toBe('Opsi Produk A');
        expect(findTriggerInContainer()?.getAttribute('title')).toBe('Opsi Produk A');
    });

    it('visible buttons expose ariaLabel override, tooltip title, sizing and hidden icon', async () => {
        await renderActions([
            action({ label: 'Ubah', icon: Pencil, ariaLabel: 'Ubah Produk A', tooltip: 'Ubah cepat' }),
            action({ label: 'Salin', icon: Copy }),
        ]);

        const [ubah, salin] = visibleIconButtons();
        expect(ubah?.getAttribute('aria-label')).toBe('Ubah Produk A');
        expect(ubah?.getAttribute('title')).toBe('Ubah cepat');
        expect(salin?.getAttribute('aria-label')).toBe('Salin');
        expect(salin?.getAttribute('title')).toBe('Salin');

        for (const button of [ubah, salin]) {
            expect(classTokens(button as MiniElement)).toEqual(
                expect.arrayContaining(['h-10', 'w-10', 'px-0', 'coarse:min-h-11', 'coarse:min-w-11'])
            );
            const icon = walk(button as MiniElement, (element) => element.localName === 'svg')[0];
            expect(icon?.getAttribute('aria-hidden')).toBe('true');
            expect(classTokens(icon as MiniElement)).toEqual(expect.arrayContaining(['h-4', 'w-4']));
        }
    });

    it('menu surface is portal-rendered to body with fixed z-30 surface tokens and position', async () => {
        await renderActions(fiveActions);
        const menu = await openMenuViaClick();

        expect(menu.parentNode).toBe(dom.document.body as unknown as MiniNode);
        expect(classTokens(menu)).toEqual(
            expect.arrayContaining(['fixed', 'z-30', 'min-w-[10rem]', 'border-outline', 'bg-surface', 'shadow-overlay', 'rounded-panel', 'border', 'p-1.5'])
        );
        expect(String((menu.style as unknown as Record<string, unknown>).top ?? '')).not.toBe('');
        expect(String((menu.style as unknown as Record<string, unknown>).left ?? '')).not.toBe('');
    });

    it('Enter and Space open the menu and focus the first item; arrows open to first/last', async () => {
        await renderActions(fiveActions);

        for (const [key, expectedIndex] of [
            ['Enter', 0],
            [' ', 0],
            ['ArrowDown', 0],
            ['ArrowUp', 1],
        ] as const) {
            const trigger = findTriggerInContainer();
            trigger?.focus();
            await act(async () => {
                fireEvent(trigger as MiniElement, 'keydown', { key });
            });

            expect(findMenu()).toBeDefined();
            expect(dom.document.activeElement).toBe(menuItems()[expectedIndex]);

            await act(async () => {
                fireEvent(menuItems()[expectedIndex] as MiniElement, 'keydown', { key: 'Escape' });
            });
            expect(findMenu()).toBeUndefined();
        }
    });

    it('Arrow keys cycle, Home/End jump between menu items', async () => {
        await renderActions(fiveActions);
        const trigger = findTriggerInContainer();
        await act(async () => {
            fireEvent(trigger as MiniElement, 'keydown', { key: 'ArrowDown' });
        });
        expect(dom.document.activeElement).toBe(menuItems()[0]);

        await act(async () => {
            fireEvent(menuItems()[0] as MiniElement, 'keydown', { key: 'ArrowDown' });
        });
        expect(dom.document.activeElement).toBe(menuItems()[1]);

        await act(async () => {
            fireEvent(menuItems()[1] as MiniElement, 'keydown', { key: 'ArrowDown' });
        });
        expect(dom.document.activeElement).toBe(menuItems()[0]);

        await act(async () => {
            fireEvent(menuItems()[0] as MiniElement, 'keydown', { key: 'ArrowUp' });
        });
        expect(dom.document.activeElement).toBe(menuItems()[1]);

        await act(async () => {
            fireEvent(menuItems()[1] as MiniElement, 'keydown', { key: 'End' });
        });
        expect(dom.document.activeElement).toBe(menuItems()[1]);

        await act(async () => {
            fireEvent(menuItems()[1] as MiniElement, 'keydown', { key: 'Home' });
        });
        expect(dom.document.activeElement).toBe(menuItems()[0]);
    });

    it('Escape closes and returns focus to the trigger; Tab closes without focus return', async () => {
        await renderActions(fiveActions);
        const trigger = findTriggerInContainer();

        await openMenuViaClick();
        await act(async () => {
            fireEvent(menuItems()[0] as MiniElement, 'keydown', { key: 'Escape' });
        });
        expect(findMenu()).toBeUndefined();
        expect(dom.document.activeElement).toBe(trigger);
        expect(trigger?.getAttribute('aria-expanded')).toBe('false');

        await openMenuViaClick();
        await act(async () => {
            fireEvent(menuItems()[0] as MiniElement, 'keydown', { key: 'Tab' });
        });
        expect(findMenu()).toBeUndefined();
    });

    it('outside pointerdown closes; pointerdown inside the menu does not', async () => {
        await renderActions(fiveActions);
        await openMenuViaClick();

        await act(async () => {
            fireEvent(menuItems()[0] as MiniElement, 'pointerdown', { button: 0 });
        });
        expect(findMenu()).toBeDefined();

        await act(async () => {
            fireEvent(dom.document.body as unknown as MiniElement, 'pointerdown', { button: 0 });
        });
        expect(findMenu()).toBeUndefined();
    });

    it('item selection closes, invokes onSelect exactly once and returns focus to the trigger', async () => {
        const onSelect = vi.fn<() => void>();
        await renderActions([
            action({ label: 'Satu', icon: Eye }),
            action({ label: 'Dua', icon: Copy }),
            action({ label: 'Tiga', icon: Pencil }),
            action({ label: 'Empat', icon: Share2, onSelect }),
        ]);
        const trigger = findTriggerInContainer();
        await openMenuViaClick();

        await act(async () => {
            clickElement(menuItems()[0] as MiniElement);
        });

        expect(onSelect).toHaveBeenCalledTimes(1);
        expect(findMenu()).toBeUndefined();
        expect(dom.document.activeElement).toBe(trigger);
    });

    it('keyboard selection with Enter invokes onSelect exactly once', async () => {
        const onSelect = vi.fn<() => void>();
        await renderActions([
            action({ label: 'Satu', icon: Eye }),
            action({ label: 'Dua', icon: Copy }),
            action({ label: 'Tiga', icon: Pencil }),
            action({ label: 'Empat', icon: Share2, onSelect }),
        ]);
        await openMenuViaClick();

        await act(async () => {
            fireEvent(menuItems()[0] as MiniElement, 'keydown', { key: 'Enter' });
        });

        expect(onSelect).toHaveBeenCalledTimes(1);
        expect(findMenu()).toBeUndefined();
    });

    it('only one menu is open at a time', async () => {
        await act(async () => {
            root.render(
                <>
                    <ActionMenu actions={[action({ label: 'Hapus A', destructive: true })]} />
                    <ActionMenu actions={[action({ label: 'Hapus B', destructive: true })]} />
                </>
            );
        });

        const triggers = walk(container, (element) => element.getAttribute('aria-haspopup') === 'menu');
        expect(triggers).toHaveLength(2);

        await act(async () => {
            clickElement(triggers[0] as MiniElement);
        });
        expect(walk(dom.document.body, (element) => element.getAttribute('role') === 'menu')).toHaveLength(1);

        await act(async () => {
            clickElement(triggers[1] as MiniElement);
        });
        const openMenus = walk(dom.document.body, (element) => element.getAttribute('role') === 'menu');
        expect(openMenus).toHaveLength(1);
        expect(openMenus[0]?.textContent).toContain('Hapus B');
    });

    it('external link actions render anchors with target/rel in icon and menu forms', async () => {
        await renderActions([
            action({ label: 'Satu', icon: Eye }),
            action({ label: 'Dua', icon: Copy }),
            action({ label: 'Tiga', icon: Pencil }),
            action({ label: 'Kunjungi', icon: Share2, href: 'https://example.com', external: true }),
            action({ label: 'Internal', icon: Eye, href: '/internal' }),
        ]);

        const anchors = walk(container, (element) => element.localName === 'a');
        // Internal link beyond the cap lives only in the menu; no visible anchor yet.
        expect(anchors).toHaveLength(0);

        await openMenuViaClick();
        const items = menuItems();
        const external = items[0];
        expect(external?.localName).toBe('a');
        expect(external?.getAttribute('href')).toBe('https://example.com');
        expect(external?.getAttribute('target')).toBe('_blank');
        expect(external?.getAttribute('rel')).toBe('noopener noreferrer');
        expect(external?.textContent).toContain('Kunjungi');

        const internal = items[1];
        expect(internal?.localName).toBe('a');
        expect(internal?.getAttribute('href')).toBe('/internal');
        expect(internal?.getAttribute('target')).toBeNull();
    });

    it('visible external link renders an anchor with icon sizing and external attrs', async () => {
        await renderActions([action({ label: 'Kunjungi', icon: Share2, href: 'https://example.com', external: true })]);

        const anchor = walk(container, (element) => element.localName === 'a')[0];
        expect(anchor?.getAttribute('href')).toBe('https://example.com');
        expect(anchor?.getAttribute('target')).toBe('_blank');
        expect(anchor?.getAttribute('rel')).toBe('noopener noreferrer');
        expect(anchor?.getAttribute('aria-label')).toBe('Kunjungi');
        expect(anchor?.getAttribute('title')).toBe('Kunjungi');
        expect(classTokens(anchor as MiniElement)).toEqual(expect.arrayContaining(['h-10', 'w-10', 'px-0', 'coarse:min-w-11']));
    });

    it('disabled and loading states are honoured on visible buttons', async () => {
        await renderActions([
            action({ label: 'Nonaktif', icon: Eye, disabled: true }),
            action({ label: 'Memuat', icon: Copy, loading: true }),
        ]);

        const [disabled, loading] = visibleIconButtons();
        expect((disabled as unknown as HTMLButtonElement).disabled).toBe(true);
        expect((loading as unknown as HTMLButtonElement).disabled).toBe(true);
        expect(loading?.getAttribute('aria-busy')).toBe('true');
        expect(walk(loading as MiniElement, (element) => element.getAttribute('role') === 'status').length).toBe(1);
    });

    it('disabled and loading states are honoured on menu items', async () => {
        await renderActions([
            action({ label: 'Satu', icon: Eye }),
            action({ label: 'Dua', icon: Copy }),
            action({ label: 'Tiga', icon: Pencil }),
            action({ label: 'Nonaktif', icon: Share2, disabled: true }),
            action({ label: 'Memuat', icon: Eye, loading: true }),
        ]);
        await openMenuViaClick();

        const [disabled, loading] = menuItems();
        expect((disabled as unknown as HTMLButtonElement).disabled).toBe(true);
        expect((loading as unknown as HTMLButtonElement).disabled).toBe(true);
        expect(loading?.getAttribute('aria-busy')).toBe('true');
    });

    it('IconActionButton invokes onSelect and honours ariaLabel override directly', async () => {
        const onSelect = vi.fn<() => void>();
        await act(async () => {
            root.render(<IconActionButton action={action({ label: 'Ubah', icon: Pencil, ariaLabel: 'Ubah Produk A', onSelect })} />);
        });

        const button = visibleIconButtons()[0];
        expect(button?.getAttribute('aria-label')).toBe('Ubah Produk A');
        await act(async () => {
            clickElement(button as MiniElement);
        });
        expect(onSelect).toHaveBeenCalledTimes(1);
    });

    it('busy link IconActionButton does not invoke onSelect on click', async () => {
        const onSelect = vi.fn<() => void>();
        await act(async () => {
            root.render(
                <IconActionButton
                    action={action({ label: 'Kunjungi', icon: Share2, href: 'https://example.com', external: true, disabled: true, onSelect })}
                />
            );
        });

        const anchor = walk(container, (element) => element.localName === 'a')[0];
        expect(anchor?.getAttribute('href')).toBeNull();

        let proceeded: boolean | undefined;
        await act(async () => {
            proceeded = clickElement(anchor as MiniElement);
        });
        expect(onSelect).not.toHaveBeenCalled();
        // miniDom fireEvent returns !defaultPrevented, so false means the click was blocked.
        expect(proceeded).toBe(false);

        await act(async () => {
            root.render(<IconActionButton action={action({ label: 'Kunjungi', icon: Share2, href: 'https://example.com', loading: true, onSelect })} />);
        });

        const loadingAnchor = walk(container, (element) => element.localName === 'a')[0];
        await act(async () => {
            clickElement(loadingAnchor as MiniElement);
        });
        expect(onSelect).not.toHaveBeenCalled();
    });

    it('mouse reopen after keyboard focus does not apply stale pending focus', async () => {
        await renderActions(fiveActions);
        const trigger = findTriggerInContainer();

        await openMenuViaClick();
        trigger?.focus();
        await act(async () => {
            fireEvent(trigger as MiniElement, 'keydown', { key: 'ArrowUp' });
        });
        expect(dom.document.activeElement).toBe(menuItems()[1]);

        await act(async () => {
            fireEvent(menuItems()[1] as MiniElement, 'keydown', { key: 'Escape' });
        });
        expect(findMenu()).toBeUndefined();

        await openMenuViaClick();
        expect(findMenu()).toBeDefined();
        expect(dom.document.activeElement).not.toBe(menuItems()[1]);
        expect(dom.document.activeElement).toBe(trigger);
    });

    it('Enter and Space on an open trigger toggle the menu closed', async () => {
        await renderActions(fiveActions);
        const trigger = findTriggerInContainer();

        for (const key of ['Enter', ' '] as const) {
            await openMenuViaClick();
            expect(findMenu()).toBeDefined();

            trigger?.focus();
            await act(async () => {
                fireEvent(trigger as MiniElement, 'keydown', { key });
            });

            expect(findMenu()).toBeUndefined();
            expect(trigger?.getAttribute('aria-expanded')).toBe('false');
        }
    });

    it('coarseSize lg renders 48px coarse targets on visible icons and menu items, default stays 44px', async () => {
        await renderActions([
            action({ label: 'Besar', icon: Eye, coarseSize: 'lg' }),
            action({ label: 'Normal', icon: Copy }),
            action({ label: 'Tiga', icon: Pencil }),
            action({ label: 'MenuBesar', icon: Share2, coarseSize: 'lg' }),
        ]);

        const [besar, normal] = visibleIconButtons();
        expect(classTokens(besar as MiniElement)).toEqual(
            expect.arrayContaining(['h-10', 'w-10', 'coarse:min-h-12', 'coarse:min-w-12'])
        );
        expect(classTokens(normal as MiniElement)).not.toContain('coarse:min-h-12');
        expect(classTokens(normal as MiniElement)).toEqual(
            expect.arrayContaining(['coarse:min-w-11'])
        );

        await openMenuViaClick();
        const menuBesar = menuItems()[0];
        expect(menuBesar?.textContent).toContain('MenuBesar');
        expect(classTokens(menuBesar as MiniElement)).toContain('coarse:min-h-12');
    });

    it('pressed renders aria-pressed on visible icon button and link only when defined', async () => {
        await renderActions([
            action({ label: 'Sematkan', icon: Eye, pressed: true }),
            action({ label: 'Lainnya', icon: Copy, pressed: false }),
            action({ label: 'Biasa', icon: Pencil }),
            action({ label: 'Tautan', icon: Share2, href: '/x', pressed: true }),
        ]);

        const [pressedButton, unpressedButton, plainButton] = visibleIconButtons();
        expect(pressedButton?.getAttribute('aria-pressed')).toBe('true');
        expect(unpressedButton?.getAttribute('aria-pressed')).toBe('false');
        expect(plainButton?.getAttribute('aria-pressed')).toBeNull();

        await openMenuViaClick();
        const linkItem = menuItems()[0];
        expect(linkItem?.localName).toBe('a');
        expect(linkItem?.getAttribute('href')).toBe('/x');
        // Menu items never carry toggle pressed semantics.
        expect(linkItem?.getAttribute('aria-pressed')).toBeNull();
    });

    it('coarseSize lg renders 48px coarse targets on visible link icons', async () => {
        await renderActions([
            action({ label: 'TautanBesar', icon: Share2, href: 'https://example.com', external: true, coarseSize: 'lg' }),
        ]);

        const anchor = walk(container, (element) => element.localName === 'a')[0];
        expect(classTokens(anchor as MiniElement)).toEqual(
            expect.arrayContaining(['h-10', 'w-10', 'coarse:min-h-12', 'coarse:min-w-12'])
        );
    });
});
