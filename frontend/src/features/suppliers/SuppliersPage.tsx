import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { api } from '../../api/queries';
import type { Supplier } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { ActiveToggleButton, activeToggleRowAction } from '../../components/admin/ActiveToggleButton';
import { CrudPage, type CrudField, type FormValues } from '../../components/admin/CrudPage';
import { Badge } from '../../components/ui/Badge';
import { Card, CardBody } from '../../components/ui/Card';
import { FilterBar } from '../../components/ui/FilterBar';
import { SearchInput } from '../../components/ui/SearchInput';
import { Select } from '../../components/ui/Select';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';

export interface SupplierFilterState {
    search: string;
    status: string;
}

// oxlint-disable-next-line react/only-export-components
export function supplierFilterParams(
    filters: SupplierFilterState
): Record<string, string | number | undefined> {
    const search = filters.search.trim();

    return {
        ...(search !== '' ? { search } : {}),
        ...(filters.status !== '' ? { is_active: filters.status === '1' ? 1 : 0 } : {}),
    };
}

// oxlint-disable-next-line react/only-export-components
export function supplierPayload(values: FormValues): Record<string, unknown> {
    const optional = (key: string): string | null => {
        const raw = values[key];

        if (typeof raw !== 'string') {
            return raw === undefined || raw === null ? null : String(raw);
        }

        const trimmed = raw.trim();

        return trimmed === '' ? null : trimmed;
    };
    const rawTerms = values.payment_terms_days;
    const terms =
        rawTerms === '' || rawTerms === undefined || rawTerms === null
            ? 0
            : Number(rawTerms);

    return {
        name: String(values.name ?? '').trim(),
        code: optional('code'),
        phone: optional('phone'),
        email: optional('email'),
        address: optional('address'),
        notes: optional('notes'),
        payment_terms_days: Number.isFinite(terms) ? terms : 0,
    };
}

export function SuppliersPage({ eyebrow }: { eyebrow?: string } = {}) {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const queryClient = useQueryClient();
    const [searchInput, setSearchInput] = useState('');
    const debouncedSearch = useDebouncedValue(searchInput, 300);
    const [status, setStatus] = useState('');
    const [notice, setNotice] = useState<{
        message: string;
        tone: 'success' | 'error';
    } | null>(null);
    const [toggleTarget, setToggleTarget] = useState<Supplier | null>(null);
    const filters: SupplierFilterState = { search: debouncedSearch, status };
    const filterParams = supplierFilterParams(filters);
    const filtersSignature = JSON.stringify(filterParams);

    const toggleStatus = useMutation({
        mutationFn: (id: string) => api.toggleSupplierStatus(id),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['suppliers'] });
            setNotice({
                message: `Pemasok ${response.supplier.name} ${
                    response.supplier.is_active ? 'diaktifkan' : 'dinonaktifkan'
                }.`,
                tone: 'success',
            });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const fields: Array<CrudField<Supplier>> = [
        { key: 'name', label: 'Nama', required: true },
        { key: 'code', label: 'Kode' },
        { key: 'phone', label: 'Telepon' },
        { key: 'email', label: 'Email', type: 'email' },
        {
            key: 'payment_terms_days',
            label: 'Jatuh Tempo (hari)',
            type: 'number',
            min: 0,
            max: 65535,
            defaultValue: 0,
            getValue: (supplier) => supplier.payment_terms_days,
        },
        { key: 'address', label: 'Alamat' },
        { key: 'notes', label: 'Catatan' },
    ];

    return (
        <>
        <CrudPage
            eyebrow={eyebrow ?? (isOwner ? 'Administrasi' : 'Manajer Cabang')}
            title="Pemasok"
            description="Data pemasok, kontak, termin pembayaran, dan hutang usaha."
            pageResetKey={filtersSignature}
            queryKey={['suppliers', filtersSignature]}
            queryFn={({ page, sort, direction }) =>
                api.suppliers({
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
                                    placeholder="Nama, kode, telepon, email"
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
                                    <option value="">Semua</option>
                                    <option value="1">Aktif</option>
                                    <option value="0">Nonaktif</option>
                                </Select>
                            </div>
                        </FilterBar>
                    </CardBody>
                </Card>
            }
            columns={[
                {
                    header: 'Nama',
                    sortKey: 'name',
                    cell: (supplier) => (
                        <span className="block font-medium break-words">{supplier.name}</span>
                    ),
                },
                {
                    header: 'Kode',
                    sortKey: 'code',
                    className: 'hidden md:table-cell',
                    cell: (supplier) => supplier.code ?? '-',
                },
                {
                    header: 'Telepon',
                    className: 'hidden md:table-cell',
                    cell: (supplier) => supplier.phone ?? '-',
                },
                {
                    header: 'Email',
                    className: 'hidden lg:table-cell',
                    cell: (supplier) => supplier.email ?? '-',
                },
                {
                    header: 'Jatuh Tempo',
                    sortKey: 'payment_terms_days',
                    className: 'hidden whitespace-nowrap sm:table-cell',
                    cell: (supplier) => `${supplier.payment_terms_days} hari`,
                },
                {
                    header: 'Hutang',
                    className: 'text-right tabular-nums whitespace-nowrap',
                    cell: (supplier) => formatMoney(supplier.outstanding_payable),
                },
                {
                    header: 'Pembelian',
                    className: 'hidden text-right tabular-nums whitespace-nowrap sm:table-cell',
                    cell: (supplier) => String(supplier.purchase_count),
                },
                {
                    header: 'Status',
                    sortKey: 'is_active',
                    cell: (supplier) => (
                        <Badge tone={supplier.is_active ? 'success' : 'neutral'}>
                            {supplier.is_active ? 'Aktif' : 'Nonaktif'}
                        </Badge>
                    ),
                },
            ]}
            fields={fields}
            rowLabel={(supplier) => supplier.name}
            create={async (values) => {
                const result = await api.createSupplier(supplierPayload(values));
                await queryClient.invalidateQueries({ queryKey: ['suppliers'] });

                return result;
            }}
            update={async (id, values) => {
                const result = await api.updateSupplier(id, supplierPayload(values));
                await queryClient.invalidateQueries({ queryKey: ['suppliers'] });

                return result;
            }}
            remove={
                isOwner
                    ? async (id) => {
                          await api.deleteSupplier(id);
                          await queryClient.invalidateQueries({ queryKey: ['suppliers'] });
                      }
                    : undefined
            }
            rowActions={(supplier) => [
                activeToggleRowAction({
                    active: supplier.is_active,
                    pending: toggleStatus.isPending && toggleStatus.variables === supplier.id,
                    ariaLabel: `${supplier.is_active ? 'Nonaktifkan' : 'Aktifkan'} ${supplier.name}`,
                    onSelect: () => {
                        if (supplier.is_active) {
                            setToggleTarget(supplier);
                        } else {
                            toggleStatus.mutate(supplier.id);
                        }
                    },
                }),
            ]}
            createLabel="Tambah pemasok"
            notice={notice}
            onNoticeChange={setNotice}
        />
        <ActiveToggleButton
            hideTrigger
            active={toggleTarget?.is_active ?? false}
            pending={
                toggleTarget !== null &&
                toggleStatus.isPending &&
                toggleStatus.variables === toggleTarget.id
            }
            confirmTitle={toggleTarget ? `Nonaktifkan ${toggleTarget.name}?` : 'Nonaktifkan pemasok?'}
            confirmDescription="Pemasok nonaktif tidak dapat dipilih pada pembelian baru sampai diaktifkan kembali."
            ariaLabel={toggleTarget ? `Nonaktifkan ${toggleTarget.name}` : 'Nonaktifkan pemasok'}
            confirmOpen={toggleTarget !== null}
            onConfirmOpenChange={(open) => {
                if (!open) {
                    setToggleTarget(null);
                }
            }}
            onClick={() => {
                if (toggleTarget) {
                    toggleStatus.mutate(toggleTarget.id);
                }
            }}
        />
        </>
    );
}
