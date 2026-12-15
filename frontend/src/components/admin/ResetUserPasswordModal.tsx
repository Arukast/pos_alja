import { useMutation } from '@tanstack/react-query';
import { useEffect, useState } from 'react';

import { api } from '../../api/queries';
import type { UserRecord } from '../../api/types';
import { ApiError, errorMessage, mapApiErrors } from '../../lib/errors';
import { Button } from '../ui/Button';
import { Input } from '../ui/Input';
import { Modal } from '../ui/Modal';

export function ResetUserPasswordModal({
    user,
    open,
    onClose,
    onSuccess,
}: {
    user: UserRecord | null;
    open: boolean;
    onClose: () => void;
    onSuccess: (message: string) => void;
}) {
    const [password, setPassword] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState('');

    useEffect(() => {
        if (open) {
            // oxlint-disable-next-line react/set-state-in-effect
            setPassword('');
            setConfirmation('');
            setErrors({});
            setFormError('');
        }
    }, [open, user?.id]);

    const reset = useMutation({
        mutationFn: (data: { password: string; password_confirmation: string }) =>
            api.admin.resetUserPassword(user?.id ?? '', data),
        onSuccess: (response) => {
            onSuccess(response.message);
        },
        onError: (error) => {
            const mapped = mapApiErrors(error instanceof ApiError ? error.payload : error);

            setErrors(mapped);
            setFormError(
                Object.keys(mapped).length === 0 ? errorMessage(error) : ''
            );
        },
    });

    const close = () => {
        if (!reset.isPending) {
            onClose();
        }
    };

    const submit = () => {
        if (!user || reset.isPending) {
            return;
        }

        setErrors({});
        setFormError('');

        if (password !== confirmation) {
            setErrors({ password_confirmation: 'Konfirmasi kata sandi tidak cocok.' });

            return;
        }

        reset.mutate({ password, password_confirmation: confirmation });
    };

    return (
        <Modal
            open={open && Boolean(user)}
            onClose={close}
            title="Reset kata sandi"
            description={user ? `Atur kata sandi baru untuk ${user.name}.` : undefined}
            footer={
                <>
                    <Button variant="secondary" disabled={reset.isPending} onClick={close}>
                        Batal
                    </Button>
                    <Button
                        loading={reset.isPending}
                        disabled={!user}
                        onClick={submit}
                    >
                        Reset kata sandi
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                <p className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">
                    Pengguna akan dikeluarkan dari semua perangkat dan wajib mengganti kata
                    sandi saat masuk berikutnya.
                </p>
                <Input
                    label="Kata sandi baru"
                    type="password"
                    autoComplete="new-password"
                    value={password}
                    disabled={reset.isPending}
                    error={errors.password}
                    onChange={(event) => setPassword(event.target.value)}
                />
                <Input
                    label="Konfirmasi kata sandi baru"
                    type="password"
                    autoComplete="new-password"
                    value={confirmation}
                    disabled={reset.isPending}
                    error={errors.password_confirmation}
                    onChange={(event) => setConfirmation(event.target.value)}
                />
                {formError ? (
                    <p role="alert" className="text-xs text-red-600 dark:text-red-400">
                        {formError}
                    </p>
                ) : null}
            </div>
        </Modal>
    );
}
