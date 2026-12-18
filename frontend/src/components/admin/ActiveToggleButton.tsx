import { Power, PowerOff } from 'lucide-react';
import { useState } from 'react';

import { ConfirmDialog } from '../ui/ConfirmDialog';
import { Button } from '../ui/Button';
import type { RowAction } from '../ui/RowActions';

export function activeToggleRowAction({
    active,
    pending,
    ariaLabel,
    onSelect,
    key,
}: {
    active: boolean;
    pending?: boolean;
    ariaLabel: string;
    onSelect: () => void;
    key?: string;
}): RowAction {
    return {
        key: key ?? (active ? 'nonaktifkan' : 'aktifkan'),
        label: active ? 'Nonaktifkan' : 'Aktifkan',
        ariaLabel,
        icon: active ? PowerOff : Power,
        destructive: active || undefined,
        loading: pending,
        onSelect,
    };
}

export function ActiveToggleButton({
    active,
    pending,
    confirmTitle,
    confirmDescription,
    ariaLabel,
    onClick,
    hideTrigger = false,
    confirmOpen: controlledOpen,
    onConfirmOpenChange,
}: {
    active: boolean;
    pending: boolean;
    confirmTitle: string;
    confirmDescription: string;
    ariaLabel: string;
    onClick: () => void;
    /** Render only the ConfirmDialog; the row trigger comes from RowActions via activeToggleRowAction. */
    hideTrigger?: boolean;
    confirmOpen?: boolean;
    onConfirmOpenChange?: (open: boolean) => void;
}) {
    const [internalOpen, setInternalOpen] = useState(false);
    const confirmOpen = controlledOpen ?? internalOpen;
    const setConfirmOpen = (open: boolean) => {
        if (onConfirmOpenChange) {
            onConfirmOpenChange(open);
        } else {
            setInternalOpen(open);
        }
    };

    return (
        <>
            {hideTrigger ? null : (
                <Button
                    size="sm"
                    variant="secondary"
                    loading={pending}
                    aria-label={ariaLabel}
                    onClick={() => {
                        if (active) {
                            setConfirmOpen(true);
                        } else {
                            onClick();
                        }
                    }}
                >
                    {active ? 'Nonaktifkan' : 'Aktifkan'}
                </Button>
            )}
            <ConfirmDialog
                open={confirmOpen}
                onClose={() => setConfirmOpen(false)}
                onConfirm={() => {
                    setConfirmOpen(false);
                    onClick();
                }}
                title={confirmTitle}
                description={confirmDescription}
                confirmLabel="Nonaktifkan"
                loading={pending}
            />
        </>
    );
}
