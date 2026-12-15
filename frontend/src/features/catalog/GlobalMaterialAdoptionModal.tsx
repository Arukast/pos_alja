import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Material } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { EmptyState } from '../../components/ui/EmptyState';
import { Modal } from '../../components/ui/Modal';
import { Spinner } from '../../components/ui/Spinner';
import { errorMessage } from '../../lib/errors';
import { unitLabel } from '../../lib/units';

async function fetchUnassignedMaterials(): Promise<Material[]> {
    const first = await api.materials({ unassigned: 1, page: 1, per_page: 100 });
    const rest = await Promise.all(
        Array.from({ length: Math.max(first.meta.last_page - 1, 0) }, (_, index) =>
            api.materials({ unassigned: 1, page: index + 2, per_page: 100 })
        )
    );

    return [...first.data, ...rest.flatMap((page) => page.data)];
}

export function GlobalMaterialAdoptionModal({
    onClose,
    onNotice,
}: {
    onClose: () => void;
    onNotice: (notice: { message: string; tone: 'success' | 'error' }) => void;
}) {
    const queryClient = useQueryClient();
    const [activatedIds, setActivatedIds] = useState<string[]>([]);
    const query = useQuery({
        queryKey: ['materials', 'unassigned'],
        queryFn: fetchUnassignedMaterials,
    });
    const activate = useMutation({
        mutationFn: (material: Material) => api.admin.activateMaterial(material.id, {}),
        onSuccess: (_response, material) => {
            setActivatedIds((current) =>
                current.includes(material.id) ? current : [...current, material.id]
            );
            void queryClient.invalidateQueries({ queryKey: ['materials'] });
            void queryClient.invalidateQueries({ queryKey: ['manager', 'materials'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            onNotice({
                message: `Bahan ${material.name} diaktifkan di cabang ini.`,
                tone: 'success',
            });
        },
        onError: (error) => onNotice({ message: errorMessage(error), tone: 'error' }),
    });
    const materials = (query.data ?? []).filter(
        (material) => !activatedIds.includes(material.id)
    );
    const pendingId = activate.isPending ? activate.variables?.id : undefined;

    return (
        <Modal
            open
            onClose={() => {
                if (!activate.isPending) {
                    onClose();
                }
            }}
            title="Aktifkan Bahan Global"
            description="Pilih bahan global yang belum tersedia di cabang ini."
            size="lg"
            footer={
                <Button variant="secondary" disabled={activate.isPending} onClick={onClose}>
                    Tutup
                </Button>
            }
        >
            {query.isLoading ? (
                <div role="status" className="flex items-center justify-center py-6">
                    <Spinner className="text-brand-primary h-5 w-5" />
                </div>
            ) : query.isError ? (
                <EmptyState
                    title="Bahan global gagal dimuat"
                    description="Periksa koneksi lalu coba lagi."
                    action={
                        <Button variant="secondary" onClick={() => void query.refetch()}>
                            Coba lagi
                        </Button>
                    }
                />
            ) : materials.length === 0 ? (
                <EmptyState title="Semua bahan global sudah tersedia di cabang ini." />
            ) : (
                <ul className="divide-light-border dark:divide-surface-300 divide-y">
                    {materials.map((material) => (
                        <li
                            key={material.id}
                            className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between"
                        >
                            <div className="min-w-0">
                                <span className="block font-medium break-words">
                                    {material.name}
                                </span>
                                <span className="text-light-muted block text-xs dark:text-gray-400">
                                    {[material.category?.name, unitLabel(material.unit)]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </div>
                            <Button
                                size="sm"
                                variant="secondary"
                                aria-label={`Aktifkan ${material.name}`}
                                loading={pendingId === material.id}
                                disabled={activate.isPending}
                                onClick={() => activate.mutate(material)}
                            >
                                Aktifkan
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
        </Modal>
    );
}
