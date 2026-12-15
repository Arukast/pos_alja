import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';

import { api } from '../../api/queries';
import { useAuth } from '../../auth/useAuth';
import type {
    Attribute,
    AttributeCollectionResponse,
    AttributeType,
    Material,
    Paginated,
} from '../../api/types';
import { CrudPage, type CrudField, type FormValues } from '../../components/admin/CrudPage';
import { PageBanner } from '../../components/PageBanner';
import type { ResourceColumn } from '../../components/ResourceTable';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { useBranches } from '../../hooks/useBranches';
import { costNote } from '../../lib/costNote';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';
import { collectionAsPage } from '../../lib/pagination';
import type { TableQueryParams } from '../../lib/sorting';
import { unitLabel } from '../../lib/units';
import { attributePayload } from './attributePayload';
import {
    BulkPriceUpdateModal,
    invalidateBulkPriceQueries,
} from './BulkPriceUpdateModal';
import {
    PRICING_UNIT_OPTIONS,
    pricingUnitLabel,
} from './ProductAttributeOverridesField';
import { useDeactivationConfirm } from './useDeactivationConfirm';

export interface AttributeListFilters {
    search: string;
    type: string;
    status: string;
    branchId: string;
    isOwner: boolean;
}

export function attributeListQueryKey(
    queryKeyPrefix: 'owner' | 'manager',
    filters: AttributeListFilters
): string[] {
    const values = [
        filters.search,
        filters.type,
        filters.status,
        filters.isOwner ? filters.branchId : '',
    ];

    return values.some((value) => value !== '')
        ? [queryKeyPrefix, 'attributes', ...values]
        : [queryKeyPrefix, 'attributes'];
}

export function attributeListResetKey(filters: AttributeListFilters): string {
    return [
        filters.search,
        filters.type,
        filters.status,
        filters.isOwner ? filters.branchId : '',
    ].join(':');
}

export function attributeListQueryParams(filters: AttributeListFilters, query: TableQueryParams) {
    return {
        page: query.page,
        per_page: 20,
        ...(filters.search !== '' ? { search: filters.search } : {}),
        ...(filters.type !== '' ? { type: filters.type } : {}),
        ...(filters.status !== '' ? { is_active: filters.status } : {}),
        ...(filters.isOwner && filters.branchId !== '' ? { branch_id: filters.branchId } : {}),
        sort: query.sort,
        direction: query.direction,
    };
}

export function attributeCollectionPage(response: AttributeCollectionResponse): Paginated<Attribute> {
    return response.meta ? (response as Paginated<Attribute>) : collectionAsPage(response.data);
}

export function attributeTypePayload(values: FormValues) {
    return {
        name: values.name,
        sort_order:
            values.sort_order === '' || values.sort_order === undefined
                ? undefined
                : Number(values.sort_order),
        is_active: Boolean(values.is_active),
        allow_multiple: Boolean(values.allow_multiple),
    };
}

async function fetchAllMaterials(): Promise<Material[]> {
    const first = await api.materials({ page: 1 });
    const rows = [...first.data];

    for (let nextPage = 2; nextPage <= first.meta.last_page; nextPage++) {
        const pageResponse = await api.materials({ page: nextPage });
        rows.push(...pageResponse.data);
    }

    return rows;
}

export function attributeColumns(
    materials: Material[],
    showUsage = true,
    showBranch = true
): Array<ResourceColumn<Attribute>> {
    const materialFor = (attribute: Attribute) =>
        materials.find((material) => material.id === attribute.material_id);

    return [
        {
            header: 'Nama',
            sortKey: 'name',
            cell: (attribute) => {
                const note = costNote(Number(attribute.cost ?? 0), Number(attribute.price));

                return (
                    <div>
                        <span className="font-medium">{attribute.name}</span>
                        {note ? (
                            <p className="mt-1 text-xs text-amber-700 dark:text-amber-300 md:hidden">
                                {note}
                            </p>
                        ) : null}
                    </div>
                );
            },
        },
        { header: 'Tipe', className: 'hidden sm:table-cell', cell: (attribute) => attribute.type_name },
        ...(showBranch
            ? [{
                  header: 'Cabang',
                  className: 'hidden sm:table-cell',
                  cell: (attribute: Attribute) => attribute.branch?.name ?? '-',
              }]
            : []),
        {
            header: 'Bahan',
            className: 'hidden sm:table-cell',
            cell: (attribute) => materialFor(attribute)?.name ?? 'Tanpa bahan',
        },
        {
            header: 'Satuan',
            className: 'hidden sm:table-cell',
            cell: (attribute) => pricingUnitLabel(attribute.pricing_unit),
        },
        ...(showUsage
            ? [{
                  header: 'Pemakaian',
                  className: 'hidden md:table-cell',
                  cell: (attribute: Attribute) => {
                      if (attribute.material_usage_per_unit === null
                          || attribute.material_usage_per_unit === undefined) {
                          return '-';
                      }

                      const material = materialFor(attribute);

                      return material
                          ? `${attribute.material_usage_per_unit} ${unitLabel(material.unit)}`
                          : attribute.material_usage_per_unit;
                  },
              }]
            : []),
        {
            header: 'Harga',
            sortKey: 'price',
            className: 'text-right tabular-nums whitespace-nowrap',
            cell: (attribute) => formatMoney(attribute.price),
        },
        {
            header: 'Biaya',
            sortKey: 'cost',
            className: 'hidden text-right tabular-nums whitespace-nowrap md:table-cell',
            cell: (attribute) => {
                const note = costNote(Number(attribute.cost ?? 0), Number(attribute.price));

                return (
                    <div>
                        {formatMoney(attribute.cost ?? 0)}
                        {note ? (
                            <p className="mt-1 text-xs text-amber-700 dark:text-amber-300">
                                {note}
                            </p>
                        ) : null}
                    </div>
                );
            },
        },
        {
            header: 'Status',
            sortKey: 'is_active',
            cell: (attribute) => (
                <Badge tone={attribute.is_active ? 'success' : 'neutral'}>
                    {attribute.is_active ? 'Aktif' : 'Nonaktif'}
                </Badge>
            ),
        },
    ];
}

export const attributeTypeColumns: Array<ResourceColumn<AttributeType>> = [
    {
        header: 'Nama',
        sortKey: 'name',
        cell: (type) => <span className="font-medium">{type.name}</span>,
    },
    { header: 'Slug', sortKey: 'slug', className: 'hidden sm:table-cell', cell: (type) => type.slug },
    {
        header: 'Boleh pilih banyak',
        className: 'hidden sm:table-cell',
        cell: (type) => (
            <Badge tone={type.allow_multiple ? 'info' : 'neutral'}>
                {type.allow_multiple ? 'Ya' : 'Tidak'}
            </Badge>
        ),
    },
    {
        header: 'Urutan',
        sortKey: 'sort_order',
        className: 'text-right tabular-nums whitespace-nowrap',
        cell: (type) => type.sort_order,
    },
    {
        header: 'Status',
        sortKey: 'is_active',
        cell: (type) => (
            <Badge tone={type.is_active ? 'success' : 'neutral'}>
                {type.is_active ? 'Aktif' : 'Nonaktif'}
            </Badge>
        ),
    },
];

export const attributeTypeFields: Array<CrudField<AttributeType>> = [
    {
        key: 'name',
        label: 'Nama',
        required: true,
        hint: 'Slug tetap dan tidak berubah saat nama diubah.',
    },
    { key: 'sort_order', label: 'Urutan', type: 'number', defaultValue: '' },
    {
        key: 'allow_multiple',
        label: 'Boleh pilih banyak',
        type: 'checkbox',
        defaultValue: false,
        getValue: (type) => Boolean(type.allow_multiple),
    },
    { key: 'is_active', label: 'Aktif', type: 'checkbox', defaultValue: true },
];

export function fetchAttributeTypes({ page, sort, direction }: TableQueryParams) {
    return api
        .attributeTypes({ page, sort, direction })
        .then((response) => collectionAsPage(response.data));
}

export function CopyAttributeModal({
    attribute,
    queryKeyPrefix,
    onClose,
    onNotice,
}: {
    attribute: Attribute;
    queryKeyPrefix: 'owner' | 'manager';
    onClose: () => void;
    onNotice: (notice: { message: string; tone: 'success' | 'error' }) => void;
}) {
    const branches = useBranches();
    const queryClient = useQueryClient();
    const [selectedBranchIds, setSelectedBranchIds] = useState<string[]>([]);
    const copy = useMutation({
        mutationFn: (payload: { branch_ids: string[] }) =>
            api.copyAttributeMulti(attribute.id, payload),
        onSuccess: () => {
            const otherQueryKeyPrefix = queryKeyPrefix === 'owner' ? 'manager' : 'owner';
            const invalidationKeys: Array<readonly unknown[]> = [
                ['attributes'],
                [queryKeyPrefix, 'attributes'],
                [otherQueryKeyPrefix, 'attributes'],
                ['attributes', 'product-options'],
                ['attribute-types'],
                ['attribute-types', 'product-options'],
                ['products'],
                ['quote-options'],
            ];

            for (const queryKey of invalidationKeys) {
                void queryClient.invalidateQueries({ queryKey });
            }

            onNotice({ message: 'Atribut disalin.', tone: 'success' });
            onClose();
        },
        onError: (error) => onNotice({ message: errorMessage(error), tone: 'error' }),
    });
    const branchOptions = (branches.data?.data ?? [])
        .filter((branch) => branch.is_active !== false && branch.id !== attribute.branch_id)
        .map((branch) => ({ id: branch.id, name: branch.name }));
    const selectedPayloadBranchIds = branchOptions
        .map((branch) => branch.id)
        .filter((branchId) => selectedBranchIds.includes(branchId));
    const toggleBranch = (branchId: string, checked: boolean) => {
        setSelectedBranchIds((current) =>
            checked
                ? current.includes(branchId)
                    ? current
                    : [...current, branchId]
                : current.filter((id) => id !== branchId)
        );
    };

    return (
        <Modal
            open
            onClose={() => {
                if (!copy.isPending) {
                    onClose();
                }
            }}
            title={`Salin ${attribute.name}`}
            description="Pilih satu atau beberapa cabang tujuan atribut."
            footer={
                <>
                    <Button variant="secondary" disabled={copy.isPending} onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        loading={copy.isPending}
                        disabled={selectedPayloadBranchIds.length === 0}
                        onClick={() =>
                            copy.mutate({ branch_ids: selectedPayloadBranchIds })
                        }
                    >
                        Salin atribut
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                <fieldset className="space-y-2">
                    <legend className="text-light-muted block text-[10px] font-semibold uppercase tracking-wider dark:text-gray-400">
                        Cabang tujuan
                    </legend>
                    {branchOptions.length === 0 ? (
                        <p className="text-light-muted text-sm dark:text-gray-400">
                            Tidak ada cabang aktif lain.
                        </p>
                    ) : (
                        <div className="grid gap-1 sm:grid-cols-2">
                            {branchOptions.map((branch) => (
                                <Checkbox
                                    key={branch.id}
                                    label={branch.name}
                                    checked={selectedPayloadBranchIds.includes(branch.id)}
                                    onChange={(event) =>
                                        toggleBranch(branch.id, event.target.checked)
                                    }
                                />
                            ))}
                        </div>
                    )}
                </fieldset>
            </div>
        </Modal>
    );
}

export function AttributesPage({
    eyebrow,
    queryKeyPrefix,
}: {
    eyebrow: string;
    queryKeyPrefix: 'owner' | 'manager';
}) {
    const { user } = useAuth();
    const isManager = queryKeyPrefix === 'manager';
    const isOwner = !isManager;
    const queryClient = useQueryClient();
    const [tab, setTab] = useState<'attributes' | 'types'>('attributes');
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(null);
    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [bulkOpen, setBulkOpen] = useState(false);
    const [copyTarget, setCopyTarget] = useState<Attribute | null>(null);
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [typeFilter, setTypeFilter] = useState('');
    const [status, setStatus] = useState('');
    const [branchId, setBranchId] = useState('');
    const { guard, dialog } = useDeactivationConfirm(tab === 'types' ? 'jenis atribut' : 'atribut');

    useEffect(() => {
        const timer = window.setTimeout(() => setSearch(searchInput.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const branches = useBranches(isOwner);

    const attributeTypes = useQuery({
        queryKey: ['attribute-types'],
        queryFn: () => api.attributeTypes(),
    });

    const materials = useQuery({
        queryKey: ['materials', 'all-options'],
        queryFn: fetchAllMaterials,
    });

    const typeOptions = (currentType?: string) =>
        (attributeTypes.data?.data ?? [])
            .filter((type) => type.is_active || type.slug === currentType)
            .map((type) => ({
                value: type.slug,
                label: type.is_active ? type.name : `${type.name} (nonaktif)`,
            }));

    const typeFilterOptions = (attributeTypes.data?.data ?? []).map((type) => ({
        value: type.slug,
        label: type.is_active ? type.name : `${type.name} (nonaktif)`,
    }));
    const branchOptions = (branches.data?.data ?? []).map((branch) => ({
        value: branch.id,
        label: branch.is_active ? branch.name : `${branch.name} (nonaktif)`,
    }));
    const filters: AttributeListFilters = {
        search,
        type: typeFilter,
        status,
        branchId,
        isOwner,
    };

    const branchField: CrudField<Attribute> = {
        key: 'branch_id',
        label: 'Cabang',
        type: 'select',
        required: true,
        options: branchOptions,
        getValue: (attribute) => attribute.branch?.id ?? '',
        hideOnEdit: true,
    };

    const attributeFields: Array<CrudField<Attribute>> = [
        { key: 'name', label: 'Nama', required: true },
        {
            key: 'type',
            label: 'Tipe',
            type: 'select',
            required: true,
            defaultValue: (attributeTypes.data?.data ?? []).find((type) => type.is_active)?.slug ?? '',
            options: (row) => typeOptions(row?.type),
            getValue: (attribute) => attribute.type,
            emptyOptionLabel: 'Pilih tipe',
        },
        ...(isManager ? [] : [branchField]),
        {
            key: 'material_id',
            label: 'Bahan',
            type: 'select',
            options: (materials.data ?? []).map((material) => ({
                value: material.id,
                label: material.name,
            })),
            emptyOptionLabel: 'Tanpa bahan',
            getValue: (attribute) => attribute.material_id ?? '',
            onChange: (value, values) => ({
                ...values,
                material_id: String(value),
                ...(value
                    ? {
                          material_usage_per_unit:
                              values.material_usage_per_unit === ''
                              || values.material_usage_per_unit === undefined
                                  ? '1'
                                  : values.material_usage_per_unit,
                      }
                    : { material_usage_per_unit: '' }),
            }),
        },
        {
            key: 'pricing_unit',
            label: 'Satuan harga',
            type: 'select',
            defaultValue: 'per_pcs',
            options: PRICING_UNIT_OPTIONS,
            emptyOptionLabel: 'Pilih satuan',
            getValue: (attribute) => attribute.pricing_unit,
        },
        {
            key: 'material_usage_per_unit',
            label: 'Pemakaian bahan per satuan',
            type: 'number',
            defaultValue: '',
            required: true,
            min: '0.0001',
            step: '0.0001',
            hideWhen: (values) => !values.material_id,
            getValue: (attribute) => attribute.material_usage_per_unit ?? '',
            labelFor: (values) => {
                const material = (materials.data ?? []).find(
                    (item) => item.id === values.material_id
                );

                return material
                    ? `Pemakaian bahan per satuan (${unitLabel(material.unit)})`
                    : 'Pemakaian bahan per satuan';
            },
        },
        {
            key: 'price',
            label: 'Harga Dasar',
            type: 'number',
            defaultValue: 0,
            getValue: (attribute) => attribute.price,
        },
        {
            key: 'cost',
            label: 'Biaya Dasar',
            type: 'number',
            defaultValue: 0,
            getValue: (attribute) => attribute.cost ?? 0,
        },
        {
            key: 'base_cost_hint',
            label: '',
            type: 'custom',
            render: (values) => {
                const note = costNote(Number(values.cost), Number(values.price));

                return note ? (
                    <p className="mt-1 text-xs text-amber-700 dark:text-amber-300">{note}</p>
                ) : null;
            },
        },
        {
            key: 'is_active',
            label: 'Aktif',
            type: 'checkbox',
            defaultValue: true,
            getValue: (attribute) => attribute.is_active,
        },
    ];

    const invalidateAttributeData = async () => {
        await Promise.all([
            queryClient.invalidateQueries({ queryKey: ['attributes'] }),
            queryClient.invalidateQueries({ queryKey: ['attribute-types'] }),
            queryClient.invalidateQueries({ queryKey: ['quote-options'] }),
            queryClient.invalidateQueries({ queryKey: ['owner', 'attributes'] }),
            queryClient.invalidateQueries({ queryKey: ['manager', 'attributes'] }),
        ]);
    };

    // The type route binds by slug, while CrudPage hands the update callback the row id.
    const resolveTypeSlug = async (id: string) => {
        const type =
            (attributeTypes.data?.data ?? []).find((item) => item.id === id) ??
            (await api.attributeTypes()).data.find((item) => item.id === id);

        if (!type) {
            throw new Error('Tipe atribut tidak ditemukan.');
        }

        return type.slug;
    };

    const tabs = (
        <div className="flex flex-wrap gap-2">
            <Button
                size="sm"
                variant={tab === 'attributes' ? 'primary' : 'secondary'}
                onClick={() => setTab('attributes')}
            >
                Atribut
            </Button>
            <Button
                size="sm"
                variant={tab === 'types' ? 'primary' : 'secondary'}
                onClick={() => setTab('types')}
            >
                Tipe Atribut
            </Button>
        </div>
    );

    const attributeToolbar = (
        <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
            {tabs}
            <div className="flex flex-wrap items-center gap-2">
                <span className="text-light-muted text-xs dark:text-gray-400">
                    {selectedIds.length} dipilih
                </span>
                <Button
                    size="sm"
                    variant="secondary"
                    disabled={selectedIds.length === 0}
                    onClick={() => {
                        setNotice(null);
                        setBulkOpen(true);
                    }}
                >
                    Ubah Harga Massal
                </Button>
            </div>
        </div>
    );

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow={eyebrow}
                title="Atribut"
                description="Kelola atribut dan tipe atribut."
            />

            {tab === 'attributes' ? (
                <CrudPage<Attribute>
                    eyebrow={eyebrow}
                    hideBanner
                    toolbar={attributeToolbar}
                    title="Daftar atribut"
                    pageResetKey={attributeListResetKey(filters)}
                    selectable
                    selectedIds={selectedIds}
                    onSelectionChange={setSelectedIds}
                    queryKey={attributeListQueryKey(queryKeyPrefix, filters)}
                    queryFn={(query: TableQueryParams) =>
                        api.attributes(attributeListQueryParams(filters, query)).then(attributeCollectionPage)
                    }
                    summary={
                        <Card>
                            <CardBody>
                                <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                                    <div className="w-full sm:max-w-xs">
                                        <Input
                                            label="Cari atribut"
                                            type="search"
                                            placeholder="Nama atribut"
                                            value={searchInput}
                                            onChange={(event) => setSearchInput(event.target.value)}
                                        />
                                    </div>
                                    <div className="w-full sm:w-48">
                                        <Select
                                            label="Tipe"
                                            value={typeFilter}
                                            onChange={(event) => setTypeFilter(event.target.value)}
                                        >
                                            <option value="">Semua tipe</option>
                                            {typeFilterOptions.map((option) => (
                                                <option key={option.value} value={option.value}>
                                                    {option.label}
                                                </option>
                                            ))}
                                        </Select>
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
                                    {isOwner ? (
                                        <div className="w-full sm:w-52">
                                            <Select
                                                label="Cabang"
                                                value={branchId}
                                                onChange={(event) => setBranchId(event.target.value)}
                                            >
                                                <option value="">Semua cabang</option>
                                                {branchOptions.map((option) => (
                                                    <option key={option.value} value={option.value}>
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </Select>
                                        </div>
                                    ) : null}
                                </div>
                            </CardBody>
                        </Card>
                    }
                    columns={attributeColumns(materials.data ?? [], true, !isManager)}
                    fields={attributeFields}
                    rowLabel={(attribute) => attribute.name}
                    notice={notice}
                    onNoticeChange={setNotice}
                    rowActions={(attribute) =>
                        isManager ? null : (
                            <Button
                                size="sm"
                                variant="secondary"
                                aria-label={`Salin ${attribute.name}`}
                                onClick={() => {
                                    setNotice(null);
                                    setCopyTarget(attribute);
                                }}
                            >
                                Salin
                            </Button>
                        )
                    }
                    footer={
                        <>
                            {!isManager && copyTarget ? (
                                <CopyAttributeModal
                                    attribute={copyTarget}
                                    queryKeyPrefix={queryKeyPrefix}
                                    onClose={() => setCopyTarget(null)}
                                    onNotice={setNotice}
                                />
                            ) : null}
                            {bulkOpen ? (
                                <BulkPriceUpdateModal
                                    targetType="attributes"
                                    ids={selectedIds}
                                    isOwner={isOwner}
                                    defaultBranchId={
                                        isOwner ? (branchId || undefined) : user?.branch?.id
                                    }
                                    onClose={() => setBulkOpen(false)}
                                    onDone={() => {
                                        void invalidateBulkPriceQueries(
                                            queryClient,
                                            'attributes',
                                            queryKeyPrefix
                                        );
                                        setSelectedIds([]);
                                        setBulkOpen(false);
                                        setNotice({
                                            message: 'Harga massal berhasil diperbarui.',
                                            tone: 'success',
                                        });
                                    }}
                                />
                            ) : null}
                        </>
                    }
                    create={async (values) => {
                        const result = await api.admin.createAttribute({
                            ...attributePayload(values),
                            ...(isManager ? {} : { branch_id: String(values.branch_id ?? '') }),
                        });
                        await invalidateAttributeData();
                        return result;
                    }}
                    update={async (id, values) => {
                        const result = await api.admin.updateAttribute(id, attributePayload(values));
                        await invalidateAttributeData();
                        return result;
                    }}
                    guardSave={(values, row, save) => guard(row?.is_active === true, values, save)}
                    createLabel="Tambah atribut"
                />
            ) : (
                <CrudPage<AttributeType>
                    eyebrow={eyebrow}
                    hideBanner
                    toolbar={tabs}
                    title="Daftar tipe atribut"
                    queryKey={['attribute-types']}
                    queryFn={fetchAttributeTypes}
                    columns={attributeTypeColumns}
                    fields={isManager ? [] : attributeTypeFields}
                    rowLabel={(type) => type.name}
                    create={
                        isManager
                            ? undefined
                            : async (values) => {
                                  const result = await api.admin.createAttributeType(
                                      attributeTypePayload(values)
                                  );
                                  await invalidateAttributeData();
                                  return result;
                              }
                    }
                    update={
                        isManager
                            ? undefined
                            : async (id, values) => {
                                  const result = await api.admin.updateAttributeType(
                                      await resolveTypeSlug(id),
                                      attributeTypePayload(values)
                                  );
                                  await invalidateAttributeData();
                                  return result;
                              }
                    }
                    guardSave={(values, row, save) => guard(row?.is_active === true, values, save)}
                    createLabel="Tambah tipe atribut"
                    paginated={false}
                />
            )}

            {dialog}
        </div>
    );
}
