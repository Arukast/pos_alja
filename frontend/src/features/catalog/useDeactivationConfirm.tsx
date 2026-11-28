import { useRef, useState, type ReactNode } from 'react';

import { ConfirmDialog } from '../../components/ui/ConfirmDialog';

export function useDeactivationConfirm(entityName: string): {
    guard: (wasActive: boolean, values: { is_active?: boolean }, save: () => void) => void;
    dialog: ReactNode;
} {
    const [open, setOpen] = useState(false);
    const pendingSave = useRef<(() => void) | null>(null);

    const guard = (wasActive: boolean, values: { is_active?: boolean }, save: () => void) => {
        if (wasActive && values.is_active === false) {
            pendingSave.current = save;
            setOpen(true);

            return;
        }

        save();
    };

    const dialog = (
        <ConfirmDialog
            open={open}
            onClose={() => {
                pendingSave.current = null;
                setOpen(false);
            }}
            onConfirm={() => {
                const save = pendingSave.current;
                pendingSave.current = null;
                setOpen(false);
                save?.();
            }}
            title={`Nonaktifkan ${entityName}?`}
            description="Data tetap tersimpan, tetapi tidak akan tersedia untuk pesanan baru sampai diaktifkan kembali."
            confirmLabel="Nonaktifkan"
        />
    );

    return { guard, dialog };
}
