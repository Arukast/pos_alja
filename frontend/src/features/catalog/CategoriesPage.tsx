import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';

import { api } from '../../api/queries';
import type { Category } from '../../api/types';
import { PageBanner } from '../../components/PageBanner';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import {
    SortableHeader,
    Table,
    TableBody,
    TableCell,
    TableEmpty,
    TableHead,
    TableHeaderCell,
    TableRow,
} from '../../components/ui/Table';
import { Toast } from '../../components/ui/Toast';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { useDeactivationConfirm } from './useDeactivationConfirm';
import { nextSort, type TableSort } from '../../lib/sorting';

export interface CategoryColumn {
    label: string;
    sortKey?: string;
    className?: string;
}

export function categoryColumns(readOnly: boolean): CategoryColumn[] {
    return [
        { label: 'Nama', sortKey: 'name' },
        { label: 'Deskripsi', sortKey: 'description', className: 'hidden sm:table-cell' },
        { label: 'Produk', className: 'hidden text-right tabular-nums sm:table-cell' },
        { label: 'Status', sortKey: 'is_active' },
        ...(readOnly
            ? []
            : [
                  {
                      label: 'Aksi',
                      className:
                          'bg-light-surface border-light-border sticky right-0 border-l shadow-[-8px_0_12px_-10px_rgb(0_0_0/0.35)] dark:border-surface-300 dark:bg-surface-700',
                  },
              ]),
    ];
}

export function CategoriesPage({
    eyebrow,
    queryKeyPrefix,
    readOnly = false,
}: {
    eyebrow: string;
    queryKeyPrefix: 'owner' | 'manager';
    readOnly?: boolean;
}) {
    const queryClient = useQueryClient();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Category | null>(null);
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [isActive, setIsActive] = useState(true);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<{
        message: string;
        tone: 'success' | 'error';
    } | null>(null);
    const { guard, dialog } = useDeactivationConfirm('kategori');
    const [sort, setSort] = useState<TableSort | null>(null);
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');

    useEffect(() => {
        const timer = window.setTimeout(() => setSearch(searchInput.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const queryKey = [queryKeyPrefix, 'categories'] as const;
    const filterSignature =
        search !== '' || status !== ''
            ? JSON.stringify({ search, is_active: status })
            : null;
    const query = useQuery({
        queryKey: [
            ...queryKey,
            ...(filterSignature ? [filterSignature] : []),
            sort?.sort ?? '',
            sort?.direction ?? '',
            1,
        ],
        queryFn: () =>
            api.categories({
                ...(search !== '' ? { search } : {}),
                ...(status !== '' ? { is_active: status } : {}),
                sort: sort?.sort,
                direction: sort?.direction,
            }),
    });

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey });
        void queryClient.invalidateQueries({ queryKey: ['categories'] });
        void queryClient.invalidateQueries({ queryKey: ['quote-options'] });
        void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    };

    const save = useMutation({
        mutationFn: () => {
            const payload = {
                name,
                description: description.trim() === '' ? null : description.trim(),
                is_active: isActive,
            };

            if (editing) {
                return api.admin.updateCategory(editing.id, payload);
            }

            return api.admin.createCategory(payload);
        },
        onSuccess: () => {
            invalidate();
            setOpen(false);
            setEditing(null);
            setNotice({
                message: editing ? 'Kategori diperbarui.' : 'Kategori ditambahkan.',
                tone: 'success',
            });
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    const openCreate = () => {
        setEditing(null);
        setName('');
        setDescription('');
        setIsActive(true);
        setErrors({});
        setOpen(true);
    };

    const openEdit = (category: Category) => {
        setEditing(category);
        setName(category.name);
        setDescription(category.description ?? '');
        setIsActive(category.is_active);
        setErrors({});
        setOpen(true);
    };

    const rows = query.data?.data ?? [];

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={eyebrow}
                title="Kategori Produk"
                description="Kelola kategori produk, deskripsi, dan status aktif."
            />

            <Card>
                <CardBody>
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                        <div className="w-full sm:max-w-xs">
                            <Input
                                label="Cari kategori"
                                type="search"
                                placeholder="Nama atau deskripsi"
                                value={searchInput}
                                onChange={(event) => setSearchInput(event.target.value)}
                            />
                        </div>
                        <div className="w-full sm:w-44">
                            <Select
                                label="Status"
                                value={status}
                                onChange={(event) => setStatus(event.target.value)}
                            >
                                <option value="">Semua status</option>
                                <option value="1">Aktif</option>
                                <option value="0">Nonaktif</option>
                            </Select>
                        </div>
                    </div>
                </CardBody>
            </Card>

            <Card>
                {readOnly ? null : (
                    <CardHeader>
                        <h2 className="font-semibold">Daftar Kategori</h2>
                        <Button size="sm" className="ml-auto" onClick={openCreate}>
                            Tambah kategori
                        </Button>
                    </CardHeader>
                )}
                <CardBody>
                    {query.isLoading ? (
                        <div className="flex justify-center py-10">
                            <Spinner className="text-brand-primary h-6 w-6" />
                        </div>
                    ) : query.isError ? (
                        <EmptyState
                            title="Data gagal dimuat"
                            description="Periksa koneksi lalu coba lagi."
                            action={
                                <Button variant="secondary" onClick={() => query.refetch()}>
                                    Coba lagi
                                </Button>
                            }
                        />
                    ) : (
                        <Table ariaLabel="Kategori Produk">
                            <TableHead>
                                <TableRow>
                                    {categoryColumns(readOnly).map((column) =>
                                        column.sortKey ? (
                                            <SortableHeader
                                                key={column.label}
                                                label={column.label}
                                                sortKey={column.sortKey}
                                                current={sort}
                                                onSort={(key) => setSort((current) => nextSort(current, key))}
                                                className={column.className}
                                            />
                                        ) : (
                                            <TableHeaderCell key={column.label} className={column.className}>
                                                {column.label}
                                            </TableHeaderCell>
                                        )
                                    )}
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {rows.length === 0 ? (
                                    <TableEmpty colSpan={readOnly ? 4 : 5}>
                                        Belum ada data.
                                    </TableEmpty>
                                ) : (
                                    rows.map((category) => (
                                        <TableRow key={category.id}>
                                            <TableCell>
                                                <span className="font-medium">{category.name}</span>
                                            </TableCell>
                                            <TableCell className="hidden sm:table-cell">
                                                {category.description ?? '-'}
                                            </TableCell>
                                            <TableCell className="hidden text-right tabular-nums sm:table-cell">
                                                {category.products_count ?? 0}
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    tone={
                                                        category.is_active ? 'success' : 'neutral'
                                                    }
                                                >
                                                    {category.is_active ? 'Aktif' : 'Nonaktif'}
                                                </Badge>
                                            </TableCell>
                                            {readOnly ? null : (
                                                <TableCell className="border-light-border bg-light-surface sticky right-0 border-l shadow-[-8px_0_12px_-10px_rgb(0_0_0/0.35)] dark:border-surface-300 dark:bg-surface-700">
                                                    <Button
                                                        size="sm"
                                                        variant="secondary"
                                                        aria-label={`Ubah ${category.name}`}
                                                        onClick={() => openEdit(category)}
                                                    >
                                                        Ubah
                                                    </Button>
                                                </TableCell>
                                            )}
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    )}
                </CardBody>
            </Card>

            {readOnly ? null : (
                <Modal
                    open={open}
                    onClose={() => {
                        setOpen(false);
                        setEditing(null);
                    }}
                    title={editing ? 'Ubah kategori' : 'Tambah kategori'}
                >
                    <div className="space-y-4">
                        <Input
                            label="Nama"
                            required
                            value={name}
                            error={errors.name}
                            onChange={(event) => setName(event.target.value)}
                        />

                        <Input
                            label="Deskripsi"
                            maxLength={255}
                            value={description}
                            error={errors.description}
                            onChange={(event) => setDescription(event.target.value)}
                        />

                        <Checkbox
                            label="Aktif"
                            checked={isActive}
                            error={errors.is_active}
                            onChange={(event) => setIsActive(event.target.checked)}
                        />

                        <div className="flex justify-end gap-2">
                            <Button
                                variant="secondary"
                                onClick={() => {
                                    setOpen(false);
                                    setEditing(null);
                                }}
                            >
                                Batal
                            </Button>
                            <Button
                                loading={save.isPending}
                                onClick={() =>
                                    guard(editing?.is_active === true, { is_active: isActive }, () =>
                                        save.mutate()
                                    )
                                }
                            >
                                Simpan
                            </Button>
                        </div>
                    </div>
                </Modal>
            )}

            {dialog}

            {notice ? (
                <Toast
                    message={notice.message}
                    tone={notice.tone}
                    onClose={() => setNotice(null)}
                />
            ) : null}
        </div>
    );
}
