import { describe, expect, it, vi } from 'vitest';

import { trapDialogTab } from './focusTrap';

type Focusable = { focus: () => void };

function fakeScope(elements: Focusable[]) {
    return {
        querySelectorAll: () => elements,
        contains: (node: unknown) => elements.includes(node as Focusable),
        focus: vi.fn(),
    };
}

function tabEvent(shiftKey = false) {
    return { key: 'Tab', shiftKey, preventDefault: vi.fn() };
}

describe('trapDialogTab', () => {
    it('test_tab_from_last_focusable_wraps_to_first', () => {
        const first = { focus: vi.fn() };
        const last = { focus: vi.fn() };
        const scope = fakeScope([first, last]);
        const event = tabEvent();

        trapDialogTab(scope as unknown as HTMLDialogElement, last as unknown as Element, event);

        expect(event.preventDefault).toHaveBeenCalledTimes(1);
        expect(first.focus).toHaveBeenCalledTimes(1);
        expect(last.focus).not.toHaveBeenCalled();
    });

    it('test_shift_tab_from_first_focusable_wraps_to_last', () => {
        const first = { focus: vi.fn() };
        const last = { focus: vi.fn() };
        const scope = fakeScope([first, last]);
        const event = tabEvent(true);

        trapDialogTab(scope as unknown as HTMLDialogElement, first as unknown as Element, event);

        expect(event.preventDefault).toHaveBeenCalledTimes(1);
        expect(last.focus).toHaveBeenCalledTimes(1);
        expect(first.focus).not.toHaveBeenCalled();
    });

    it('test_tab_with_focus_outside_dialog_returns_to_first_focusable', () => {
        const first = { focus: vi.fn() };
        const scope = fakeScope([first]);

        trapDialogTab(scope as unknown as HTMLDialogElement, {} as Element, tabEvent());

        expect(first.focus).toHaveBeenCalledTimes(1);
    });

    it('test_tab_from_first_focusable_moves_to_second_inside_dialog', () => {
        const first = { focus: vi.fn() };
        const second = { focus: vi.fn() };
        const scope = fakeScope([first, second]);
        const event = tabEvent();

        trapDialogTab(scope as unknown as HTMLDialogElement, first as unknown as Element, event);

        expect(event.preventDefault).toHaveBeenCalledTimes(1);
        expect(second.focus).toHaveBeenCalledTimes(1);
    });

    it('test_tab_between_middle_focusables_is_not_intercepted', () => {
        const first = { focus: vi.fn() };
        const middle = { focus: vi.fn() };
        const last = { focus: vi.fn() };
        const scope = fakeScope([first, middle, last]);
        const event = tabEvent();

        trapDialogTab(scope as unknown as HTMLDialogElement, middle as unknown as Element, event);

        expect(event.preventDefault).not.toHaveBeenCalled();
        expect(first.focus).not.toHaveBeenCalled();
        expect(last.focus).not.toHaveBeenCalled();
    });

    it('test_tab_without_focusables_keeps_focus_on_dialog', () => {
        const scope = fakeScope([]);
        const event = tabEvent();

        trapDialogTab(scope as unknown as HTMLDialogElement, null, event);

        expect(event.preventDefault).toHaveBeenCalledTimes(1);
        expect(scope.focus).toHaveBeenCalledTimes(1);
    });
});
