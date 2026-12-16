const EDITABLE_TAGS = new Set(['input', 'textarea', 'select']);

export function isEditableTarget(target: EventTarget | null): boolean {
    if (!target || typeof target !== 'object') {
        return false;
    }

    const candidate = target as {
        localName?: unknown;
        tagName?: unknown;
        isContentEditable?: unknown;
        getAttribute?: unknown;
    };

    const tagName = typeof candidate.localName === 'string'
        ? candidate.localName.toLowerCase()
        : typeof candidate.tagName === 'string'
            ? candidate.tagName.toLowerCase()
            : '';

    if (EDITABLE_TAGS.has(tagName)) {
        return true;
    }

    if (candidate.isContentEditable === true) {
        return true;
    }

    if (typeof candidate.getAttribute === 'function') {
        const contentEditable = (candidate.getAttribute as (name: string) => string | null).call(
            target,
            'contenteditable'
        );

        if (contentEditable === 'true') {
            return true;
        }
    }

    return false;
}

export function hasOpenDialog(doc: Document): boolean {
    return Array.from(doc.querySelectorAll('dialog')).some(
        (dialog) => (dialog as HTMLDialogElement).open
    );
}

export function findSearchTarget(doc: Document): HTMLElement | null {
    const candidates = Array.from(doc.querySelectorAll<HTMLElement>('[data-shortcut-search]'));

    for (const candidate of candidates) {
        if (candidate.getAttribute('data-shortcut-search') === 'false') {
            continue;
        }

        if ((candidate as HTMLInputElement).disabled) {
            continue;
        }

        if (candidate.getAttribute('hidden') !== null) {
            continue;
        }

        if ((candidate as HTMLInputElement).type === 'hidden') {
            continue;
        }

        const getClientRects = (candidate as HTMLElement).getClientRects;

        if (typeof getClientRects === 'function' && getClientRects.call(candidate).length === 0) {
            continue;
        }

        return candidate;
    }

    return null;
}

export function shouldCloseMobileDrawerOnEscape(doc: Document): boolean {
    return !hasOpenDialog(doc);
}

export interface GlobalShortcutDeps {
    doc: Document;
    role: string | undefined | null;
    pathname: string;
    navigate: (to: string) => void;
}

export function handleGlobalShortcut(event: KeyboardEvent, deps: GlobalShortcutDeps): boolean {
    if (event.defaultPrevented || event.repeat || event.isComposing) {
        return false;
    }

    const { doc, role, pathname, navigate } = deps;

    if (event.key === 'F2') {
        if (
            event.altKey ||
            event.metaKey ||
            event.ctrlKey ||
            isEditableTarget(event.target) ||
            hasOpenDialog(doc) ||
            role !== 'designer' ||
            pathname === '/designer/new-order'
        ) {
            return false;
        }

        event.preventDefault();
        navigate('/designer/new-order');

        return true;
    }

    const isSlash = event.key === '/';
    const isCtrlK = (event.key === 'k' || event.key === 'K') && event.ctrlKey && !event.metaKey && !event.altKey;

    if (!isSlash && !isCtrlK) {
        return false;
    }

    if (isSlash && (event.ctrlKey || event.metaKey || event.altKey)) {
        return false;
    }

    if (isEditableTarget(event.target) || hasOpenDialog(doc)) {
        return false;
    }

    const target = findSearchTarget(doc);

    if (!target) {
        return false;
    }

    event.preventDefault();
    target.focus();

    return true;
}
