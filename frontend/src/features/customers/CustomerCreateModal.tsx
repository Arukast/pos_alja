import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';

import type { Customer } from '../../api/types';
import type { FormValue, FormValues } from '../../components/admin/CrudPage';
import { Button } from '../../components/ui/Button';
import { Checkbox } from '../../components/ui/Checkbox';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { CUSTOMER_FIELDS, DUPLICATE_CONFIRMATION, createCustomerWithDuplicateCheck, customerCreateDefaults } from './customerForm';

export function CustomerCreateModal({
    open,
    onClose,
    onCreated,
}: {
    open: boolean;
    onClose: () => void;
    onCreated: (customer: Customer) => void;
}) {
    const queryClient = useQueryClient();
    const [values, setValues] = useState<FormValues>(customerCreateDefaults);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        // eslint-disable-next-line react/set-state-in-effect
        setValues(customerCreateDefaults());
        setErrors({});
        setNotice(null);
    }, [open]);

    const save = useMutation({
        mutationFn: () => createCustomerWithDuplicateCheck(values),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['customers'] });
            setValues(customerCreateDefaults());
            setErrors({});
            setNotice(null);
            onClose();
            onCreated((response as { customer: Customer }).customer);
        },
        onError: (error) => {
            // The user already answered the native confirm; declining is not a save failure.
            if (errorMessage(error) === DUPLICATE_CONFIRMATION) {
                return;
            }

            const mapped = mapApiErrors(error);

            setErrors(mapped);
            setNotice(Object.keys(mapped).length > 0 ? null : errorMessage(error));
        },
    });

    const closeModal = () => {
        if (save.isPending) {
            return;
        }

        onClose();
    };

    const setValue = (key: string, value: FormValue) => {
        setValues((current) => ({ ...current, [key]: value }));
    };

    return (
        <Modal
            open={open}
            onClose={closeModal}
            title="Tambah Pelanggan"
            size="md"
            footer={
                <>
                    <Button variant="secondary" disabled={save.isPending} onClick={closeModal}>
                        Batal
                    </Button>
                    <Button loading={save.isPending} onClick={() => save.mutate()}>
                        Simpan pelanggan
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                {notice ? (
                    <p
                        role="alert"
                        className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300"
                    >
                        {notice}
                    </p>
                ) : null}
                {CUSTOMER_FIELDS.map((field) => {
                    const value = values[field.key] ?? '';
                    const error =
                        errors[field.key] ?? (field.key === 'institutions' ? errors['institutions.0'] : undefined);
                    const fieldOptions = typeof field.options === 'function' ? field.options(null, values) : field.options;

                    if (field.type === 'multiselect') {
                        const selected = Array.isArray(value) ? (value as string[]) : [];

                        return (
                            <fieldset key={field.key} className="space-y-2">
                                <legend className="text-light-muted block text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                    {field.label}
                                </legend>
                                <div className="border-light-border dark:border-surface-300 max-h-48 space-y-2 overflow-y-auto rounded-xl border p-3">
                                    {(fieldOptions ?? []).map((option) => (
                                        <Checkbox
                                            key={option.value}
                                            label={option.label}
                                            checked={selected.includes(option.value)}
                                            onChange={(event) =>
                                                setValue(
                                                    field.key,
                                                    event.target.checked
                                                        ? [...selected, option.value]
                                                        : selected.filter((id) => id !== option.value)
                                                )
                                            }
                                        />
                                    ))}
                                </div>
                                {error ? <p className="text-xs text-red-600 dark:text-red-400">{error}</p> : null}
                            </fieldset>
                        );
                    }

                    if (field.type === 'select') {
                        return (
                            <Select
                                key={field.key}
                                label={field.label}
                                value={String(value)}
                                required={field.required}
                                error={error}
                                onChange={(event) => setValue(field.key, event.target.value)}
                            >
                                <option value="">Pilih {field.label.toLowerCase()}</option>
                                {(fieldOptions ?? []).map((option) => (
                                    <option key={option.value} value={option.value}>
                                        {option.label}
                                    </option>
                                ))}
                            </Select>
                        );
                    }

                    return (
                        <Input
                            key={field.key}
                            label={field.label}
                            type={field.type ?? 'text'}
                            value={String(value)}
                            required={field.required}
                            error={error}
                            onChange={(event) => setValue(field.key, event.target.value)}
                        />
                    );
                })}
            </div>
        </Modal>
    );
}
