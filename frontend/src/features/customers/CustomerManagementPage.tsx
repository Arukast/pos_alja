import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Archive, Eye, RotateCcw } from 'lucide-react';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Customer } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { CrudPage } from '../../components/admin/CrudPage';
import { Badge } from '../../components/ui/Badge';
import { Card, CardBody } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { FilterBar, FilterCheck } from '../../components/ui/FilterBar';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { SearchInput } from '../../components/ui/SearchInput';
import { Select } from '../../components/ui/Select';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { errorMessage } from '../../lib/errors';
import { canEditCustomer } from './customerAccess';
import { CustomerDetailModal } from './CustomerDetailModal';
import { CUSTOMER_FIELDS, createCustomerWithDuplicateCheck } from './customerForm';

export interface CustomerFilterState {
    search: string;
    type: string;
    includeArchived: boolean;
}

// oxlint-disable-next-line react/only-export-components
export function customerFilterParams(
    filters: CustomerFilterState,
    isOwner: boolean
): { search?: string; type?: string; include_archived?: number } {
    const search = filters.search.trim();

    return {
        ...(search !== '' ? { search } : {}),
        ...(filters.type !== '' ? { type: filters.type } : {}),
        ...(isOwner && filters.includeArchived ? { include_archived: 1 } : {}),
    };
}

export function CustomerManagementPage() {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const editable = canEditCustomer(user?.role);
    const queryClient = useQueryClient();
    const [searchInput, setSearchInput] = useState('');
    const debouncedSearch = useDebouncedValue(searchInput, 300);
    const [type, setType] = useState('');
    const [includeArchived, setIncludeArchived] = useState(false);
    const [notice, setNotice] = useState<{
        message: string;
        tone: 'success' | 'error';
    } | null>(null);
    const [detailCustomer, setDetailCustomer] = useState<Customer | null>(null);
    const [archiveTarget, setArchiveTarget] = useState<Customer | null>(null);

    const archive = useMutation({
        mutationFn: (id: string) => api.archiveCustomer(id),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['customers'] });
            setNotice({
                message: 'Pelanggan berhasil diarsipkan.',
                tone: 'success',
            });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const restore = useMutation({
        mutationFn: (id: string) => api.restoreCustomer(id),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['customers'] });
            setNotice({
                message: 'Pelanggan berhasil dipulihkan.',
                tone: 'success',
            });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const filterParams = customerFilterParams(
        { search: debouncedSearch, type, includeArchived },
        isOwner
    );
    const filtersSignature = JSON.stringify(filterParams);

    return (
        <div className="space-y-6">
            <CrudPage<Customer>
                eyebrow="Manajemen"
                title="Manajemen Pelanggan"
                description="Daftar pelanggan dan institusinya."
                queryKey={['customers', filtersSignature]}
                pageResetKey={filtersSignature}
                queryFn={({ page, sort, direction }) =>
                    api.customers({
                        ...filterParams,
                        page,
                        sort,
                        direction,
                    })
                }
                toolbar={
                    <Card>
                        <CardBody>
                            <FilterBar>
                                <div className="w-full min-w-0 sm:max-w-xs">
                                    <SearchInput
                                        label="Cari"
                                        type="search"
                                        placeholder="Nama, telepon, email"
                                        value={searchInput}
                                        onChange={(event) => setSearchInput(event.target.value)}
                                    />
                                </div>
                                <div className="w-full sm:w-44">
                                    <Select
                                        label="Tipe"
                                        value={type}
                                        onChange={(event) => setType(event.target.value)}
                                    >
                                        <option value="">Semua</option>
                                        <option value="Reguler">Reguler</option>
                                        <option value="Reseller">Reseller</option>
                                    </Select>
                                </div>
                                {isOwner ? (
                                    <FilterCheck>
                                        <Checkbox
                                            label="Tampilkan arsip"
                                            checked={includeArchived}
                                            onChange={(event) =>
                                                setIncludeArchived(event.target.checked)
                                            }
                                        />
                                    </FilterCheck>
                                ) : null}
                            </FilterBar>
                        </CardBody>
                    </Card>
                }
                columns={[
                    {
                        header: 'Nama',
                        sortKey: 'name',
                        cell: (customer) => (
                            <span className="flex flex-wrap items-center gap-1.5">
                                <span className="block font-medium break-words">
                                    {customer.name}
                                </span>
                                {customer.is_archived ? (
                                    <Badge tone="warning">Diarsipkan</Badge>
                                ) : null}
                            </span>
                        ),
                    },
                    {
                        header: 'Institusi',
                        sortKey: 'institution',
                        cell: (customer) => customer.institutions.join(', '),
                    },
                    { header: 'Tipe', sortKey: 'type', cell: (customer) => customer.type ?? '-' },
                    { header: 'Telepon', sortKey: 'phone', cell: (customer) => customer.phone ?? '-' },
                ]}
                fields={CUSTOMER_FIELDS}
                create={editable ? createCustomerWithDuplicateCheck : undefined}
                update={editable ? (id, values) => api.updateCustomer(id, values) : undefined}
                canEditRow={(customer) => editable && !(customer.is_archived ?? false)}
                rowActions={(customer) => {
                    const archived = customer.is_archived ?? false;

                    return [
                        {
                            key: 'detail',
                            label: 'Detail',
                            ariaLabel: `Detail ${customer.name}`,
                            icon: Eye,
                            onSelect: () => setDetailCustomer(customer),
                        },
                        ...(isOwner && !archived
                            ? [
                                  {
                                      key: 'arsipkan',
                                      label: 'Arsipkan',
                                      ariaLabel: `Arsipkan ${customer.name}`,
                                      icon: Archive,
                                      destructive: true,
                                      loading: archive.isPending,
                                      disabled: archive.isPending,
                                      onSelect: () => setArchiveTarget(customer),
                                  },
                              ]
                            : []),
                        ...(isOwner && archived
                            ? [
                                  {
                                      key: 'pulihkan',
                                      label: 'Pulihkan',
                                      ariaLabel: `Pulihkan ${customer.name}`,
                                      icon: RotateCcw,
                                      loading: restore.isPending,
                                      disabled: restore.isPending,
                                      onSelect: () => restore.mutate(customer.id),
                                  },
                              ]
                            : []),
                    ];
                }}
                createLabel="Tambah Pelanggan"
                notice={notice}
                onNoticeChange={setNotice}
            />

            <ConfirmDialog
                open={archiveTarget !== null}
                onClose={() => {
                    if (!archive.isPending) {
                        setArchiveTarget(null);
                    }
                }}
                onConfirm={() => {
                    const target = archiveTarget;

                    setArchiveTarget(null);

                    if (target) {
                        archive.mutate(target.id);
                    }
                }}
                title={`Arsipkan ${archiveTarget?.name ?? ''}?`}
                description="Pelanggan yang masih memiliki piutang belum lunas tidak dapat diarsipkan. Data historis tetap tersimpan."
                confirmLabel="Arsipkan"
                loading={archive.isPending}
            />

            {detailCustomer ? (
                <CustomerDetailModal
                    customer={detailCustomer}
                    open
                    onClose={() => setDetailCustomer(null)}
                />
            ) : null}
        </div>
    );
}
