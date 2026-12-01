const focusableSelector =
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

type TabKeyEvent = Pick<KeyboardEvent, 'key' | 'shiftKey' | 'preventDefault'>;

export function trapDialogTab(
    dialog: HTMLDialogElement | null,
    active: Element | null,
    event: TabKeyEvent
): void {
    if (!dialog || event.key !== 'Tab') {
        return;
    }

    const focusables = Array.from(dialog.querySelectorAll<HTMLElement>(focusableSelector));

    if (focusables.length === 0) {
        event.preventDefault();
        dialog.focus();

        return;
    }

    const first = focusables[0];
    const last = focusables[focusables.length - 1];

    if (!dialog.contains(active)) {
        event.preventDefault();
        first.focus();

        return;
    }

    if (event.shiftKey && active === first) {
        event.preventDefault();
        last.focus();

        return;
    }

    if (!event.shiftKey && active === first) {
        event.preventDefault();
        (focusables[1] ?? first).focus();

        return;
    }

    if (!event.shiftKey && active === last) {
        event.preventDefault();
        first.focus();
    }
}
