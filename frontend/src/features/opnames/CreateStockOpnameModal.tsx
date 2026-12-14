import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useNavigate } from 'react-router';

import { api } from '../../api/queries';
import { useAuth } from '../../auth/useAuth';
import { Button } from '../../components/ui/Button';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Textarea } from '../../components/ui/Textarea';
import { useBranches } from '../../hooks/useBranches';
import { ApiError, errorMessage, mapApiErrors } from '../../lib/errors';

interface OpnameFormState {
    branch_id: string;
    category_id: string;
    notes: string;
}

const initialForm: OpnameFormState = {
    branch_id: '',
    category_id: '',
    notes: '',
};

export function CreateStockOpnameModal({ onClose }: { onClose: () => void }) {
    const { user } = useAuth();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const isOwner = user?.role === 'owner';
    const rolePath = isOwner ? '/owner' : '/manager';
    const ownBranch = user?.branch ?? null;
    const [form, setForm] = useState<OpnameFormState>(initialForm);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);

    const branchesQuery = useBranches(isOwner);
    const categoriesQuery = useQuery({
        queryKey: ['categories', 'opname-options'],
        queryFn: () => api.categories(),
    });

    const branchId = isOwner ? form.branch_id : ownBranch?.id ?? '';
    const branchOptions = (branchesQuery.data?.data ?? []).filter(
        (branch) => branch.is_active
    );
    const categories = categoriesQuery.data?.data ?? [];

    const create = useMutation({
        mutationFn: () =>
            api.createStockOpname({
                ...(isOwner ? { branch_id: branchId } : {}),
                ...(form.category_id ? { category_id: form.category_id } : {}),
                notes: form.notes.trim() || null,
            }),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['stock-opnames'] });
            onClose();
            navigate(`${rolePath}/stock-opnames/${response.opname.id}`);
        },
        onError: (error) => {
            const fieldErrors = mapApiErrors(error);
            const message = errorMessage(error);

            if (error instanceof ApiError && error.status === 409) {
                setErrors({ ...fieldErrors, branch_id: message });
            } else {
                setErrors(fieldErrors);
            }

            setNotice(message);
        },
    });

    const submit = () => {
        const validationErrors: Record<string, string> = {};

        if (branchId.trim() === '') {
            validationErrors.branch_id = isOwner
                ? 'Cabang wajib dipilih.'
                : 'Cabang pengguna tidak ditemukan.';
        }

        if (form.notes.trim().length > 1000) {
            validationErrors.notes = 'Catatan maksimal 1000 karakter.';
        }

        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            setNotice(null);

            return;
        }

        setErrors({});
        setNotice(null);
        create.mutate();
    };

    const close = () => {
        if (!create.isPending) {
            onClose();
        }
    };

    return (
        <Modal
            open
            onClose={close}
            title="Mulai Stok Opname"
            description="Mulai sesi hitung fisik bahan untuk cabang."
            footer={
                <>
                    <Button variant="secondary" disabled={create.isPending} onClick={close}>
                        Batal
                    </Button>
                    <Button loading={create.isPending} onClick={submit}>
                        Buat Sesi Opname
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

                {isOwner ? (
                    <Select
                        label="Cabang"
                        required
                        value={form.branch_id}
                        error={errors.branch_id}
                        disabled={branchesQuery.isLoading}
                        onChange={(event) =>
                            setForm({ ...form, branch_id: event.target.value })
                        }
                    >
                        <option value="">
                            {branchesQuery.isLoading
                                ? 'Memuat cabang...'
                                : 'Pilih cabang'}
                        </option>
                        {branchOptions.map((branch) => (
                            <option key={branch.id} value={branch.id}>
                                {branch.name}
                            </option>
                        ))}
                    </Select>
                ) : (
                    <Input
                        label="Cabang"
                        value={ownBranch?.name ?? '-'}
                        error={errors.branch_id}
                        disabled
                        readOnly
                    />
                )}

                {isOwner && branchesQuery.isError ? (
                    <p className="text-xs text-red-600 dark:text-red-400">
                        Cabang gagal dimuat.
                    </p>
                ) : null}

                <Select
                    label="Kategori"
                    value={form.category_id}
                    error={errors.category_id}
                    disabled={categoriesQuery.isLoading}
                    onChange={(event) =>
                        setForm({ ...form, category_id: event.target.value })
                    }
                >
                    <option value="">Semua kategori</option>
                    {categories.map((category) => (
                        <option key={category.id} value={category.id}>
                            {category.name}
                        </option>
                    ))}
                </Select>

                {categoriesQuery.isError ? (
                    <p className="text-xs text-red-600 dark:text-red-400">
                        Kategori gagal dimuat.
                    </p>
                ) : null}

                <Textarea
                    label="Catatan"
                    maxLength={1000}
                    value={form.notes}
                    error={errors.notes}
                    onChange={(event) => setForm({ ...form, notes: event.target.value })}
                />
            </div>
        </Modal>
    );
}
