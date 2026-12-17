import { beforeEach, describe, expect, it, vi } from 'vitest';

import { installMiniDom, type MiniDom, type MiniElement } from '../../test/miniDom';
import {
    findSearchTarget,
    handleGlobalShortcut,
    hasOpenDialog,
    isEditableTarget,
    shouldCloseMobileDrawerOnEscape,
} from './shortcuts';

interface FakeEventOverrides {
    key?: string;
    target?: EventTarget | null;
    ctrlKey?: boolean;
    metaKey?: boolean;
    altKey?: boolean;
    repeat?: boolean;
    isComposing?: boolean;
    defaultPrevented?: boolean;
}

function fakeEvent(overrides: FakeEventOverrides = {}) {
    const event = {
        key: '/',
        target: null as EventTarget | null,
        ctrlKey: false,
        metaKey: false,
        altKey: false,
        repeat: false,
        isComposing: false,
        defaultPrevented: false,
        preventDefault: vi.fn(),
        ...overrides,
    };

    return event;
}

describe('shortcuts pure helpers', () => {
    let dom: MiniDom;
    let doc: Document;

    function element(tag: string): MiniElement {
        return dom.document.createElement(tag);
    }

    function append(child: MiniElement): MiniElement {
        dom.document.body.appendChild(child);

        return child;
    }

    function searchInput(overrides: { disabled?: boolean; hidden?: boolean; type?: string } = {}): MiniElement {
        const input = element('input');
        input.setAttribute('data-shortcut-search', 'true');

        if (overrides.type) {
            input.type = overrides.type;
            input.setAttribute('type', overrides.type);
        }
        if (overrides.disabled) {
            input.disabled = true;
        }
        if (overrides.hidden) {
            input.setAttribute('hidden', '');
        }

        return append(input);
    }

    function deps(overrides: Partial<Parameters<typeof handleGlobalShortcut>[1]> = {}) {
        return {
            doc,
            role: 'designer' as string | undefined | null,
            pathname: '/designer/orders',
            navigate: vi.fn(),
            ...overrides,
        };
    }

    beforeEach(() => {
        dom = installMiniDom();
        doc = dom.document as unknown as Document;
    });

    describe('isEditableTarget', () => {
        it.each(['input', 'textarea', 'select'])('is true for %s', (tag) => {
            expect(isEditableTarget(element(tag) as unknown as EventTarget)).toBe(true);
        });

        it('is true for contenteditable="true" and isContentEditable', () => {
            const byAttribute = element('div');
            byAttribute.setAttribute('contenteditable', 'true');
            const byProperty = element('div') as MiniElement & { isContentEditable?: boolean };
            byProperty.isContentEditable = true;

            expect(isEditableTarget(byAttribute as unknown as EventTarget)).toBe(true);
            expect(isEditableTarget(byProperty as unknown as EventTarget)).toBe(true);
        });

        it('is false for non-editable elements and null', () => {
            expect(isEditableTarget(element('div') as unknown as EventTarget)).toBe(false);
            expect(isEditableTarget(element('button') as unknown as EventTarget)).toBe(false);
            expect(isEditableTarget(null)).toBe(false);
        });
    });

    describe('hasOpenDialog and shouldCloseMobileDrawerOnEscape', () => {
        it('is false without a dialog and mirrors into the drawer guard', () => {
            expect(hasOpenDialog(doc)).toBe(false);
            expect(shouldCloseMobileDrawerOnEscape(doc)).toBe(true);
        });

        it('is false for a closed dialog', () => {
            append(element('dialog'));
            expect(hasOpenDialog(doc)).toBe(false);
            expect(shouldCloseMobileDrawerOnEscape(doc)).toBe(true);
        });

        it('is true for an open dialog and blocks the drawer guard', () => {
            const dialog = append(element('dialog'));
            dialog.open = true;

            expect(hasOpenDialog(doc)).toBe(true);
            expect(shouldCloseMobileDrawerOnEscape(doc)).toBe(false);
        });
    });

    describe('findSearchTarget', () => {
        it('returns the first enabled search target in document order', () => {
            const first = searchInput();
            searchInput();

            expect(findSearchTarget(doc)).toBe(first as unknown as HTMLElement);
        });

        it('skips disabled, hidden-attribute, and hidden-type targets', () => {
            searchInput({ disabled: true });
            searchInput({ hidden: true });
            searchInput({ type: 'hidden' });
            const enabled = searchInput();

            expect(findSearchTarget(doc)).toBe(enabled as unknown as HTMLElement);
        });

        it('returns null when no enabled target exists', () => {
            searchInput({ disabled: true });

            expect(findSearchTarget(doc)).toBeNull();
        });

        it('skips targets with no client rects when getClientRects exists', () => {
            const invisible = searchInput() as MiniElement & { getClientRects?: () => unknown[] };
            invisible.getClientRects = () => [];
            const visible = searchInput() as MiniElement & { getClientRects?: () => unknown[] };
            visible.getClientRects = () => [{}];

            expect(findSearchTarget(doc)).toBe(visible as unknown as HTMLElement);
        });
    });

    describe('handleGlobalShortcut search keys', () => {
        it('handles "/" with no modifiers: focuses target and prevents default', () => {
            const target = searchInput();
            const event = fakeEvent({ key: '/' });
            const navigate = vi.fn();

            expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps({ navigate }))).toBe(true);
            expect(event.preventDefault).toHaveBeenCalledTimes(1);
            expect(doc.activeElement).toBe(target);
            expect(navigate).not.toHaveBeenCalled();
        });

        it('handles Ctrl+K (including uppercase K) with Ctrl only', () => {
            const target = searchInput();
            const lower = fakeEvent({ key: 'k', ctrlKey: true });
            const upper = fakeEvent({ key: 'K', ctrlKey: true });

            expect(handleGlobalShortcut(lower as unknown as KeyboardEvent, deps())).toBe(true);
            expect(handleGlobalShortcut(upper as unknown as KeyboardEvent, deps())).toBe(true);
            expect(lower.preventDefault).toHaveBeenCalledTimes(1);
            expect(doc.activeElement).toBe(target);
        });

        it('does not preventDefault "/" when no search target exists', () => {
            const event = fakeEvent({ key: '/' });

            expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps())).toBe(false);
            expect(event.preventDefault).not.toHaveBeenCalled();
        });

        it('ignores "/" with any modifier held', () => {
            searchInput();

            for (const overrides of [{ ctrlKey: true }, { metaKey: true }, { altKey: true }]) {
                const event = fakeEvent({ key: '/', ...overrides });
                expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps())).toBe(false);
                expect(event.preventDefault).not.toHaveBeenCalled();
            }
        });

        it('ignores Ctrl+K when Meta or Alt is also held, and plain/meta K without Ctrl', () => {
            searchInput();

            for (const overrides of [
                { key: 'k', ctrlKey: true, metaKey: true },
                { key: 'k', ctrlKey: true, altKey: true },
                { key: 'k', metaKey: true },
                { key: 'k' },
            ]) {
                const event = fakeEvent(overrides);
                expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps())).toBe(false);
                expect(event.preventDefault).not.toHaveBeenCalled();
            }
        });

        it('ignores search keys in editable targets', () => {
            const target = searchInput();
            const other = append(element('input'));
            const slash = fakeEvent({ key: '/', target: other as unknown as EventTarget });
            const ctrlK = fakeEvent({ key: 'k', ctrlKey: true, target: other as unknown as EventTarget });

            expect(handleGlobalShortcut(slash as unknown as KeyboardEvent, deps())).toBe(false);
            expect(handleGlobalShortcut(ctrlK as unknown as KeyboardEvent, deps())).toBe(false);
            expect(slash.preventDefault).not.toHaveBeenCalled();
            expect(doc.activeElement).not.toBe(target);
        });

        it('ignores search keys while a dialog is open', () => {
            searchInput();
            const dialog = append(element('dialog'));
            dialog.open = true;
            const event = fakeEvent({ key: '/' });

            expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps())).toBe(false);
            expect(event.preventDefault).not.toHaveBeenCalled();
        });

        it.each([
            ['repeat', { repeat: true }],
            ['composing', { isComposing: true }],
            ['defaultPrevented', { defaultPrevented: true }],
        ])('ignores "/" when %s', (_label, overrides) => {
            searchInput();
            const event = fakeEvent({ key: '/', ...overrides });

            expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps())).toBe(false);
            expect(event.preventDefault).not.toHaveBeenCalled();
        });
    });

    describe('handleGlobalShortcut F2', () => {
        it('navigates a designer off-route and prevents default', () => {
            const event = fakeEvent({ key: 'F2' });
            const navigate = vi.fn();

            expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps({ navigate }))).toBe(true);
            expect(event.preventDefault).toHaveBeenCalledTimes(1);
            expect(navigate).toHaveBeenCalledWith('/designer/new-order');
        });

        it.each([
            ['non-designer role', { role: 'owner' }],
            ['null role', { role: null }],
            ['undefined role', { role: undefined }],
            ['already on route', { pathname: '/designer/new-order' }],
        ])('does not navigate for %s', (_label, overrides) => {
            const event = fakeEvent({ key: 'F2' });
            const navigate = vi.fn();

            expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps({ navigate, ...overrides }))).toBe(false);
            expect(event.preventDefault).not.toHaveBeenCalled();
            expect(navigate).not.toHaveBeenCalled();
        });

        it('does not navigate from an editable target, with a modifier, in a dialog, or on repeat', () => {
            const input = append(element('input'));
            const dialog = append(element('dialog'));

            const cases = [
                fakeEvent({ key: 'F2', target: input as unknown as EventTarget }),
                fakeEvent({ key: 'F2', ctrlKey: true }),
                fakeEvent({ key: 'F2', metaKey: true }),
                fakeEvent({ key: 'F2', altKey: true }),
                fakeEvent({ key: 'F2', repeat: true }),
                fakeEvent({ key: 'F2', isComposing: true }),
            ];

            for (const event of cases) {
                const navigate = vi.fn();
                expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps({ navigate }))).toBe(false);
                expect(event.preventDefault).not.toHaveBeenCalled();
                expect(navigate).not.toHaveBeenCalled();
            }

            dialog.open = true;
            const dialogEvent = fakeEvent({ key: 'F2' });
            const navigate = vi.fn();
            expect(handleGlobalShortcut(dialogEvent as unknown as KeyboardEvent, deps({ navigate }))).toBe(false);
            expect(navigate).not.toHaveBeenCalled();
        });
    });

    describe('handleGlobalShortcut other keys', () => {
        it.each(['F8', 'F9', 'ArrowDown', 'ArrowUp', 'Enter', 'Escape'])(
            'leaves %s untouched',
            (key) => {
                searchInput();
                const event = fakeEvent({ key });
                const navigate = vi.fn();

                expect(handleGlobalShortcut(event as unknown as KeyboardEvent, deps({ navigate }))).toBe(false);
                expect(event.preventDefault).not.toHaveBeenCalled();
                expect(navigate).not.toHaveBeenCalled();
            }
        );
    });
});
