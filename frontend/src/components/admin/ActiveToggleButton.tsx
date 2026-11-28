import { useState } from 'react';

import { ConfirmDialog } from '../ui/ConfirmDialog';
import { Button } from '../ui/Button';

export function ActiveToggleButton({
    active,
    pending,
    confirmTitle,
    confirmDescription,
    ariaLabel,
    onClick,
}: {
    active: boolean;
    pending: boolean;
    confirmTitle: string;
    confirmDescription: string;
    ariaLabel: string;
    onClick: () => void;
}) {
    const [confirmOpen, setConfirmOpen] = useState(false);

    return (
        <>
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
