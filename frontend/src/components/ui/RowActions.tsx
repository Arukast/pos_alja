import { MoreHorizontal, type LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useId, useRef, useState, type KeyboardEvent, type MouseEvent } from 'react';
import { createPortal } from 'react-dom';

import { cn } from '../../lib/cn';
import { Button } from './Button';
import { Spinner } from './Spinner';

export interface RowAction {
    key: string;
    label: string;
    ariaLabel?: string;
    icon: LucideIcon;
    onSelect?: () => void;
    href?: string;
    external?: boolean;
    disabled?: boolean;
    loading?: boolean;
    destructive?: boolean;
    tooltip?: string;
    hidden?: boolean;
    /** Toggle state rendered as `aria-pressed` on the visible icon button/link only (never in menus). */
    pressed?: boolean;
    /** `'lg'` opts into 48px coarse-pointer targets (print-floor triggers); default stays 44px. */
    coarseSize?: 'lg';
}

type IconActionButtonProps = { action: RowAction; className?: string };

const VIEWPORT_PADDING = 8;
const MENU_MIN_WIDTH = 160;
const MENU_ITEM_ESTIMATED_HEIGHT = 40;

// Only one overflow menu may be open at a time (module-level registry).
let activeMenuToken: object | null = null;
let activeMenuClose: (() => void) | null = null;

const triggerClasses =
    'inline-flex h-10 w-10 items-center justify-center gap-2 rounded-button border border-control-border bg-surface px-0 text-label-md font-semibold whitespace-nowrap text-on-surface transition duration-100 ease-state hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none disabled:cursor-not-allowed disabled:border-disabled-border disabled:bg-disabled-surface disabled:text-disabled-text coarse:min-h-11 coarse:min-w-11';

const linkClasses =
    'inline-flex h-10 w-10 items-center justify-center gap-2 rounded-button border border-control-border bg-surface px-0 text-label-md font-semibold whitespace-nowrap text-on-surface transition duration-100 ease-state hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none coarse:min-h-11 coarse:min-w-11';

function computePosition(
    rect: DOMRect,
    menuWidth: number,
    menuHeight: number
): { top: number; left: number } {
    const viewportWidth = window.innerWidth || 1024;
    const viewportHeight = window.innerHeight || 768;

    let top = rect.bottom + 4;

    if (top + menuHeight > viewportHeight - VIEWPORT_PADDING) {
        top = rect.top - menuHeight - 4;
    }

    let left = rect.right - menuWidth;

    if (left < VIEWPORT_PADDING) {
        left = rect.left;
    }

    top = Math.max(VIEWPORT_PADDING, Math.min(top, Math.max(VIEWPORT_PADDING, viewportHeight - menuHeight - VIEWPORT_PADDING)));
    left = Math.max(
        VIEWPORT_PADDING,
        Math.min(left, Math.max(VIEWPORT_PADDING, viewportWidth - menuWidth - VIEWPORT_PADDING))
    );

    return { top, left };
}

function resolveIcon(action: RowAction): { Icon: LucideIcon; showSpinner: boolean } {
    return { Icon: action.icon, showSpinner: Boolean(action.loading) };
}

export function IconActionButton({ action, className }: IconActionButtonProps) {
    const { Icon, showSpinner } = resolveIcon(action);
    const busy = Boolean(action.disabled || action.loading);
    const ariaLabel = action.ariaLabel ?? action.label;
    const title = action.tooltip ?? action.label;
    const iconContent = showSpinner ? <Spinner className="h-4 w-4" /> : <Icon className="h-4 w-4" aria-hidden="true" />;

    if (action.href) {
        // A busy (disabled/loading) link never invokes onSelect; the click is blocked.
        const handleClick = busy
            ? (event: MouseEvent<HTMLAnchorElement>) => {
                  event.preventDefault();
              }
            : action.onSelect
              ? (event: MouseEvent<HTMLAnchorElement>) => {
                    event.preventDefault();
                    action.onSelect?.();
                }
              : undefined;

        return (
            <a
                href={busy ? undefined : action.href}
                target={!busy && action.external ? '_blank' : undefined}
                rel={!busy && action.external ? 'noopener noreferrer' : undefined}
                aria-label={ariaLabel}
                aria-pressed={action.pressed}
                aria-busy={action.loading || undefined}
                aria-disabled={busy || undefined}
                title={title}
                tabIndex={busy ? -1 : undefined}
                onClick={handleClick}
                className={cn(linkClasses, action.coarseSize === 'lg' && 'coarse:min-h-12 coarse:min-w-12', busy && 'cursor-not-allowed border-disabled-border bg-disabled-surface text-disabled-text', className)}
            >
                {iconContent}
            </a>
        );
    }

    return (
        <Button
            variant="secondary"
            size="sm"
            loading={action.loading}
            disabled={action.disabled}
            aria-label={ariaLabel}
            aria-pressed={action.pressed}
            title={title}
            onClick={() => action.onSelect?.()}
            className={cn('h-10 w-10 px-0 coarse:min-w-11', action.coarseSize === 'lg' && 'coarse:min-h-12 coarse:min-w-12', className)}
        >
            {showSpinner ? null : <Icon className="h-4 w-4" aria-hidden="true" />}
        </Button>
    );
}

export function ActionMenu({
    actions,
    triggerLabel,
    rowLabel,
    className,
}: {
    actions: RowAction[];
    triggerLabel?: string;
    rowLabel?: string;
    className?: string;
}) {
    const [open, setOpen] = useState(false);
    const [position, setPosition] = useState<{ top: number; left: number }>({ top: VIEWPORT_PADDING, left: VIEWPORT_PADDING });
    const triggerRef = useRef<HTMLButtonElement | null>(null);
    const menuRef = useRef<HTMLDivElement | null>(null);
    const pendingFocusRef = useRef<'first' | 'last' | null>(null);
    const selectionHandledRef = useRef(false);
    const keyboardClickGuardRef = useRef(false);
    const tokenRef = useRef<object>({});
    const actionsRef = useRef(actions);

    useEffect(() => {
        actionsRef.current = actions;
    }, [actions]);

    const menuId = `row-actions-menu-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`;
    const triggerText = triggerLabel ?? (rowLabel ? `Aksi lainnya untuk ${rowLabel}` : 'Aksi lainnya');
    const visibleActions = actions.filter((item) => !item.hidden);

    const closeMenu = useCallback(() => {
        pendingFocusRef.current = null;
        setOpen(false);

        if (activeMenuToken === tokenRef.current) {
            activeMenuToken = null;
            activeMenuClose = null;
        }
    }, []);

    const reposition = useCallback(() => {
        const trigger = triggerRef.current;

        if (!trigger) {
            return;
        }

        const menu = menuRef.current;
        const menuWidth = menu?.offsetWidth || MENU_MIN_WIDTH;
        const menuHeight = menu?.offsetHeight || actionsRef.current.length * MENU_ITEM_ESTIMATED_HEIGHT + 12;
        setPosition(computePosition(trigger.getBoundingClientRect(), menuWidth, menuHeight));
    }, []);

    const getMenuItemElements = useCallback((): HTMLElement[] => {
        const menu = menuRef.current;

        if (!menu) {
            return [];
        }

        return Array.from(menu.querySelectorAll<HTMLElement>('[role="menuitem"]')).filter(
            (element) => !(element as HTMLButtonElement).disabled && element.getAttribute('aria-disabled') !== 'true'
        );
    }, []);

    const focusItem = useCallback(
        (mode: 'first' | 'last') => {
            const items = getMenuItemElements();
            const target = mode === 'last' ? items[items.length - 1] : items[0];
            target?.focus();
        },
        [getMenuItemElements]
    );

    const openMenu = useCallback(
        (focusMode?: 'first' | 'last') => {
            if (activeMenuToken !== null && activeMenuToken !== tokenRef.current) {
                activeMenuClose?.();
            }

            activeMenuToken = tokenRef.current;
            activeMenuClose = closeMenu;
            selectionHandledRef.current = false;
            // Always reset first so a stale request from an earlier open cannot leak
            // into this one (e.g. a later mouse reopen must not move focus).
            pendingFocusRef.current = focusMode ?? null;

            reposition();
            setOpen(true);

            if (focusMode && menuRef.current) {
                // Menu was already rendered (already open): focus now and consume the
                // pending request, since the [open] effect will not run again.
                focusItem(focusMode);
                pendingFocusRef.current = null;
            }
        },
        [closeMenu, focusItem, reposition]
    );

    useEffect(() => {
        return () => {
            if (activeMenuToken === tokenRef.current) {
                activeMenuToken = null;
                activeMenuClose = null;
            }
        };
    }, []);

    // Apply pending keyboard focus and final measured position once the portal menu renders.
    useEffect(() => {
        if (!open) {
            return;
        }

        reposition();

        if (pendingFocusRef.current) {
            const mode = pendingFocusRef.current;
            pendingFocusRef.current = null;
            focusItem(mode);
        }
    }, [open, focusItem, reposition]);

    // Recalculate on resize/scroll (capture) so the fixed menu is never left clipped.
    useEffect(() => {
        if (!open) {
            return;
        }

        const onScroll = () => reposition();
        window.addEventListener('resize', onScroll);
        window.addEventListener('scroll', onScroll, true);
        document.addEventListener('scroll', onScroll, true);

        return () => {
            window.removeEventListener('resize', onScroll);
            window.removeEventListener('scroll', onScroll, true);
            document.removeEventListener('scroll', onScroll, true);
        };
    }, [open, reposition]);

    // Outside pointerdown closes; presses inside the trigger/menu do not.
    useEffect(() => {
        if (!open) {
            return;
        }

        const onPointerDown = (event: PointerEvent) => {
            const target = event.target as Node | null;

            if (triggerRef.current?.contains(target) || menuRef.current?.contains(target)) {
                return;
            }

            closeMenu();
        };

        document.addEventListener('pointerdown', onPointerDown, true);

        return () => {
            document.removeEventListener('pointerdown', onPointerDown, true);
        };
    }, [open, closeMenu]);

    // Menu keyboard + selection are handled by native listeners on the portal surface so
    // behaviour is identical in browsers and in the miniDom test harness.
    useEffect(() => {
        if (!open) {
            return;
        }

        const menu = menuRef.current;

        if (!menu) {
            return;
        }

        const findItemElement = (target: EventTarget | null): HTMLElement | null => {
            let node = target as Node | null;

            while (node && node !== (menu as unknown as Node)) {
                if (node instanceof HTMLElement && node.getAttribute('role') === 'menuitem') {
                    return node;
                }

                node = node.parentNode;
            }

            return null;
        };

        const findAction = (element: HTMLElement): RowAction | undefined => {
            const key = element.getAttribute('data-key');
            return actionsRef.current.find((item) => item.key === key);
        };

        const selectItem = (element: HTMLElement, event: { preventDefault: () => void }) => {
            const selected = findAction(element);

            if (!selected || selected.disabled || selected.loading || selected.hidden) {
                return;
            }

            if (selectionHandledRef.current) {
                return;
            }

            selectionHandledRef.current = true;

            const isLinkWithoutSelect = Boolean(selected.href) && !selected.onSelect;

            if (!isLinkWithoutSelect) {
                event.preventDefault();
            }

            closeMenu();
            triggerRef.current?.focus();
            selected.onSelect?.();
        };

        const onKeyDown = (domEvent: Event) => {
            const event = domEvent as unknown as globalThis.KeyboardEvent;
            const items = getMenuItemElements();
            const currentElement = findItemElement(event.target);
            const activeElement = document.activeElement as HTMLElement | null;
            const currentIndex = currentElement
                ? items.indexOf(currentElement)
                : activeElement
                  ? items.indexOf(activeElement)
                  : -1;

            switch (event.key) {
                case 'ArrowDown': {
                    event.preventDefault();
                    const next = items[currentIndex < 0 ? 0 : (currentIndex + 1) % items.length];
                    next?.focus();
                    break;
                }
                case 'ArrowUp': {
                    event.preventDefault();
                    const next = items[currentIndex <= 0 ? items.length - 1 : currentIndex - 1];
                    next?.focus();
                    break;
                }
                case 'Home': {
                    event.preventDefault();
                    items[0]?.focus();
                    break;
                }
                case 'End': {
                    event.preventDefault();
                    items[items.length - 1]?.focus();
                    break;
                }
                case 'Escape': {
                    event.preventDefault();
                    closeMenu();
                    triggerRef.current?.focus();
                    break;
                }
                case 'Tab': {
                    closeMenu();
                    break;
                }
                case 'Enter':
                case ' ': {
                    if (currentElement) {
                        const selected = findAction(currentElement);

                        // Link items without onSelect keep their default activation (click).
                        if (selected && selected.href && !selected.onSelect) {
                            break;
                        }

                        event.preventDefault();
                        selectItem(currentElement, event);
                    }
                    break;
                }
                default: {
                    break;
                }
            }
        };

        const onClick = (event: Event) => {
            const item = findItemElement(event.target);

            if (item) {
                selectItem(item, event);
            }
        };

        menu.addEventListener('keydown', onKeyDown);
        menu.addEventListener('click', onClick);

        return () => {
            menu.removeEventListener('keydown', onKeyDown);
            menu.removeEventListener('click', onClick);
        };
    }, [open, closeMenu, getMenuItemElements]);

    if (visibleActions.length === 0) {
        return null;
    }

    const onTriggerClick = (event: MouseEvent<HTMLButtonElement>) => {
        // Keyboard activation (Enter/Space on the trigger) is handled in onKeyDown and
        // must not toggle the menu closed again when the browser synthesizes a click.
        if (event.detail === 0 && keyboardClickGuardRef.current) {
            keyboardClickGuardRef.current = false;
            return;
        }

        if (open) {
            closeMenu();
        } else {
            openMenu();
        }
    };

    const onTriggerKeyDown = (event: KeyboardEvent<HTMLButtonElement>) => {
        switch (event.key) {
            case 'Enter':
            case ' ':
                event.preventDefault();
                keyboardClickGuardRef.current = true;
                if (open) {
                    closeMenu();
                } else {
                    openMenu('first');
                }
                break;
            case 'ArrowDown':
                event.preventDefault();
                keyboardClickGuardRef.current = true;
                openMenu('first');
                break;
            case 'ArrowUp':
                event.preventDefault();
                keyboardClickGuardRef.current = true;
                openMenu('last');
                break;
            case 'Escape':
                if (open) {
                    event.preventDefault();
                    closeMenu();
                }
                break;
            case 'Tab':
                if (open) {
                    closeMenu();
                }
                break;
            default:
                break;
        }
    };

    const renderMenuItem = (item: RowAction) => {
        const ItemIcon = item.icon;
        const busy = Boolean(item.disabled || item.loading);
        const content = (
            <>
                {item.loading ? <Spinner className="h-4 w-4" /> : <ItemIcon className="h-4 w-4" aria-hidden="true" />}
                <span>{item.label}</span>
            </>
        );
        const itemClassName = cn(
            'flex min-h-10 w-full items-center gap-2 rounded-control px-2.5 py-2 text-left text-label-md transition duration-100 ease-state coarse:min-h-11 focus-visible:ring-2 focus-visible:ring-focus-ring focus-visible:ring-offset-2 focus-visible:ring-offset-surface focus-visible:outline-none',
            item.destructive ? 'text-error hover:bg-error-container' : 'text-on-surface hover:bg-surface-container',
            item.coarseSize === 'lg' && 'coarse:min-h-12',
            busy && 'cursor-not-allowed text-disabled-text'
        );

        if (item.href) {
            return (
                <a
                    key={item.key}
                    role="menuitem"
                    data-key={item.key}
                    href={busy ? undefined : item.href}
                    target={!busy && item.external ? '_blank' : undefined}
                    rel={!busy && item.external ? 'noopener noreferrer' : undefined}
                    aria-disabled={busy || undefined}
                    aria-busy={item.loading || undefined}
                    tabIndex={busy ? -1 : undefined}
                    className={itemClassName}
                >
                    {content}
                </a>
            );
        }

        return (
            <button
                key={item.key}
                type="button"
                role="menuitem"
                data-key={item.key}
                disabled={busy}
                aria-busy={item.loading || undefined}
                className={itemClassName}
            >
                {content}
            </button>
        );
    };

    return (
        <>
            <button
                type="button"
                ref={triggerRef}
                aria-label={triggerText}
                title={triggerText}
                aria-haspopup="menu"
                aria-expanded={open}
                aria-controls={menuId}
                onClick={onTriggerClick}
                onKeyDown={onTriggerKeyDown}
                className={cn(triggerClasses, className)}
            >
                <MoreHorizontal className="h-4 w-4" aria-hidden="true" />
            </button>
            {open && typeof document !== 'undefined'
                ? createPortal(
                      <div
                          id={menuId}
                          ref={menuRef}
                          role="menu"
                          aria-label={triggerText}
                          className="fixed z-30 min-w-[10rem] rounded-panel border border-outline bg-surface p-1.5 shadow-overlay"
                          style={{ position: 'fixed', top: position.top, left: position.left }}
                      >
                          {visibleActions.map(renderMenuItem)}
                      </div>,
                      document.body
                  )
                : null}
        </>
    );
}

export function RowActions({
    actions,
    maxVisible = 3,
    rowLabel,
    className,
}: {
    actions: RowAction[];
    maxVisible?: number;
    rowLabel?: string;
    className?: string;
}) {
    const listed = actions.filter((item) => !item.hidden);

    if (listed.length === 0) {
        return null;
    }

    const cap = Math.max(0, Math.min(3, maxVisible));
    const nonDestructive = listed.filter((item) => !item.destructive);
    const visible = nonDestructive.slice(0, cap);
    const visibleSet = new Set(visible);
    const overflow = listed.filter((item) => !visibleSet.has(item));

    return (
        <div className={cn('flex flex-nowrap items-center gap-1 justify-end', className)}>
            {visible.map((item) => (
                <IconActionButton key={item.key} action={item} />
            ))}
            {overflow.length > 0 ? <ActionMenu actions={overflow} rowLabel={rowLabel} /> : null}
        </div>
    );
}
