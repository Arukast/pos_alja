import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';

import { api } from '../../api/queries';
import type { Material, Product } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { CrudPage, type CrudField, type FormValues } from '../../components/admin/CrudPage';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody } from '../../components/ui/Card';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { useBranches } from '../../hooks/useBranches';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';
import { unitLabel, unitOptions } from '../../lib/units';
import { productCompositionLabels } from './productOptions';
import { ProductTiersField, productPayload, type ProductTierValue } from './ProductTiersField';
import { useDeactivationConfirm } from './useDeactivationConfirm';

async function fetchAllMaterials(): Promise<Material[]> {
    const first = await api.materials({ page: 1 });
    const rows = [...first.data];

    for (let nextPage = 2; nextPage <= first.meta.last_page; nextPage++) {
        const pageResponse = await api.materials({ page: nextPage });
        rows.push(...pageResponse.data);
    }

    return rows;
}

export function CopyProductModal({
    product,
    queryKeyPrefix,
    onClose,
    onNotice,
}: {
    product: Product;
    queryKeyPrefix: 'owner' | 'manager';
    onClose: () => void;
    onNotice: (notice: { message: string; tone: 'success' | 'error' }) => void;
}) {
    const branches = useBranches();
    const queryClient = useQueryClient();
    const [branchId, setBranchId] = useState('');
    const copy = useMutation({
        mutationFn: (targetBranchId: string) =>
            api.copyProduct(product.id, { branch_id: targetBranchId }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['products'] });
            void queryClient.invalidateQueries({ queryKey: [queryKeyPrefix, 'products'] });
            onNotice({ message: 'Produk disalin.', tone: 'success' });
            onClose();
        },
        onError: (error) => onNotice({ message: errorMessage(error), tone: 'error' }),
    });
    const branchOptions = (branches.data?.data ?? [])
        .filter((branch) => branch.id !== product.branch_id)
        .map((branch) => ({
            value: branch.id,
            label: branch.name,
        }));

    return (
        <Modal
            open
            onClose={() => {
                if (!copy.isPending) {
                    onClose();
                }
            }}
            title={`Salin ${product.name}`}
            description="Pilih cabang tujuan produk."
            footer={
                <>
                    <Button variant="secondary" disabled={copy.isPending} onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        loading={copy.isPending}
                        disabled={!branchId}
                        onClick={() => copy.mutate(branchId)}
                    >
                        Salin produk
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                <Select
                    label="Cabang"
                    value={branchId}
                    onChange={(event) => setBranchId(event.target.value)}
                >
                    <option value="">Pilih cabang</option>
                    {branchOptions.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
            </div>
        </Modal>
    );
}

export function ProductsPage({
    eyebrow,
    queryKeyPrefix,
    readOnly = false,
}: {
    eyebrow: string;
    queryKeyPrefix: 'owner' | 'manager';
    readOnly?: boolean;
}) {
    const { user } = useAuth();
    const isOwner = user?.role === 'owner';
    const queryClient = useQueryClient();
    const branches = useBranches(isOwner);
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(null);
    const [copyTarget, setCopyTarget] = useState<Product | null>(null);
    const { guard, dialog } = useDeactivationConfirm('produk');
    const categories = useQuery({ queryKey: ['categories'], queryFn: () => api.categories() });
    const materials = useQuery({
        queryKey: ['materials', 'all-options'],
        queryFn: fetchAllMaterials,
    });
    const attributeTypes = useQuery({
        queryKey: ['attribute-types', 'product-options'],
        queryFn: () => api.attributeTypes(),
    });
    const attributes = useQuery({
        queryKey: ['attributes', 'product-options'],
        queryFn: () => api.attributes(),
    });
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [categoryId, setCategoryId] = useState('');
    const [status, setStatus] = useState('');

    useEffect(() => {
        const timer = window.setTimeout(() => setSearch(searchInput.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const categoryOptions = (categories.data?.data ?? []).map((category) => ({
        value: category.id,
        label: category.is_active ? category.name : `${category.name} (nonaktif)`,
    }));
    const materialOptions = (materials.data ?? []).map((material) => ({
        value: material.id,
        label: material.name,
    }));
    const activeTypes = (attributeTypes.data?.data ?? []).filter((type) => type.is_active);
    const attributeTypeOptions = [...activeTypes]
        .sort((a, b) => a.sort_order - b.sort_order || a.name.localeCompare(b.name))
        .map((type) => ({ value: type.id, label: type.name }));
    const activeTypeSlugs = new Set(activeTypes.map((type) => type.slug));
    const attributeOptions = (attributes.data?.data ?? [])
        .filter((attribute) => attribute.is_active && activeTypeSlugs.has(attribute.type))
        .map((attribute) => ({
            value: attribute.id,
            label: `${attribute.name} · ${attribute.type_name}`,
        }));

    const branchOptions = (branches.data?.data ?? []).map((branch) => ({
        value: branch.id,
        label: branch.name,
    }));
    const branchField: CrudField<Product> = {
        key: 'branch_id',
        label: 'Cabang',
        type: 'select',
        required: true,
        options: branchOptions,
        getValue: (product) => product.branch_id,
        hideOnEdit: true,
    };
    const productInput = (values: FormValues) => ({
        ...productPayload(values),
        branch_id: isOwner ? values.branch_id : user?.branch?.id,
    });

    const materialLabel = 'Bahan yang Kompatibel';
    const attributeTypeLabel = 'Tipe Atribut yang Kompatibel';
    const attributeLabel = 'Atribut yang Kompatibel';

    const fields: Array<CrudField<Product>> = [
        { key: 'name', label: 'Nama', required: true },
        ...(isOwner ? [branchField] : []),
        {
            key: 'product_category_id',
            label: 'Kategori',
            type: 'select',
            required: true,
            options: categoryOptions,
            getValue: (product) => product.category?.id ?? '',
        },
        {
            key: 'selling_unit',
            label: 'Satuan Jual',
            type: 'select',
            required: true,
            defaultValue: 'pcs',
            options: unitOptions,
            getValue: (product) => product.selling_unit,
        },
        {
            key: 'price',
            label: 'Harga dasar',
            type: 'number',
            defaultValue: '0.00',
            getValue: (product) => product.price ?? '0.00',
        },
        {
            key: 'cost',
            label: 'Biaya dasar',
            type: 'number',
            defaultValue: '0.00',
            getValue: (product) => product.cost ?? '0.00',
        },
        {
            key: 'base_cost_hint',
            label: '',
            type: 'custom',
            render: (values) => {
                const price = Number(values.price);
                const cost = Number(values.cost);

                return cost > price && cost > 0 ? (
                    <p className="mt-1 text-xs text-amber-700 dark:text-amber-300">
                        Biaya dasar lebih besar dari harga dasar — cek kembali
                    </p>
                ) : null;
            },
        },
        {
            key: 'requires_material',
            label: 'Perlu bahan',
            type: 'checkbox',
            defaultValue: true,
            getValue: (product) => product.requires_material,
        },
        {
            key: 'requires_design',
            label: 'Perlu desain',
            type: 'checkbox',
            defaultValue: true,
            getValue: (product) => product.requires_design,
            labelFor: (values) => (values.requires_design ? 'Perlu desain' : 'Produk jadi (tanpa desain)'),
        },
        {
            key: 'uses_attributes',
            label: 'Gunakan atribut',
            type: 'checkbox',
            defaultValue: true,
            getValue: (product) => product.uses_attributes,
        },
        {
            key: 'material_ids',
            label: materialLabel,
            type: 'multiselect',
            defaultValue: [],
            options: materialOptions,
            getValue: (product) => product.material_ids ?? [],
            disabledWhen: (values) => !values.requires_material,
            hideWhen: (values) => !values.requires_material,
            labelFor: (values) =>
                values.requires_material ? materialLabel : `${materialLabel} (diabaikan)`,
        },
        {
            key: 'attribute_type_ids',
            label: attributeTypeLabel,
            type: 'multiselect',
            defaultValue: [],
            options: attributeTypeOptions,
            getValue: (product) => product.attribute_type_ids ?? [],
            disabledWhen: (values) => !values.uses_attributes,
            hideWhen: (values) => !values.uses_attributes,
            labelFor: (values) =>
                values.uses_attributes ? attributeTypeLabel : `${attributeTypeLabel} (diabaikan)`,
        },
        {
            key: 'attribute_ids',
            label: attributeLabel,
            type: 'multiselect',
            defaultValue: [],
            options: attributeOptions,
            getValue: (product) => product.attribute_ids ?? [],
            disabledWhen: (values) => !values.uses_attributes,
            hideWhen: (values) => !values.uses_attributes,
            labelFor: (values) =>
                values.uses_attributes ? attributeLabel : `${attributeLabel} (diabaikan)`,
        },
        {
            key: 'is_active',
            label: 'Aktif',
            type: 'checkbox',
            defaultValue: true,
            getValue: (product) => product.is_active,
        },
        {
            key: 'tiers',
            label: 'Tier Jumlah',
            type: 'custom',
            getValue: (product) => product.tiers ?? [],
            render: (values, setValues, errors, disabled) => (
                <ProductTiersField
                    value={Array.isArray(values.tiers) ? (values.tiers as ProductTierValue[]) : []}
                    onChange={(tiers) => setValues({ ...values, tiers })}
                    errors={errors}
                    disabled={disabled}
                />
            ),
        },
    ];

    return (
        <CrudPage<Product>
            pageResetKey={`${search}:${categoryId}:${status}`}
            eyebrow={eyebrow}
            title="Manajemen Produk"
            description="Daftar produk, kategori, satuan jual, dan status aktif."
            queryKey={[queryKeyPrefix, 'products', search, categoryId, status]}
            queryFn={({ page, sort, direction }) =>
                api.products({
                    page,
                    search,
                    category_id: categoryId,
                    is_active: status,
                    sort,
                    direction,
                })
            }
            initialSort={{ sort: 'name', direction: 'asc' }}
            summary={
                <Card>
                    <CardBody>
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                            <div className="w-full sm:max-w-xs">
                                <Input
                                    label="Cari produk"
                                    type="search"
                                    placeholder="Nama produk atau kategori"
                                    value={searchInput}
                                    onChange={(event) => setSearchInput(event.target.value)}
                                />
                            </div>
                            <div className="w-full sm:w-52">
                                <Select
                                    label="Kategori"
                                    value={categoryId}
                                    onChange={(event) => setCategoryId(event.target.value)}
                                >
                                    <option value="">Semua kategori</option>
                                    {categoryOptions.map((option) => (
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
                        </div>
                    </CardBody>
                </Card>
            }
            columns={[
                {
                    header: 'Nama',
                    sortKey: 'name',
                    cell: (product) => (
                        <div>
                            <span className="block font-medium">{product.name}</span>
                            <div className="mt-1 flex flex-col items-start gap-1 sm:hidden">
                                <span className="text-light-muted text-xs dark:text-gray-400">
                                    {product.category?.name ?? '-'}
                                </span>
                                {product.category && !product.category.is_active ? (
                                    <Badge tone="warning">Kategori nonaktif</Badge>
                                ) : null}
                            </div>
                        </div>
                    ),
                },
                {
                    header: 'Kategori',
                    className: 'hidden sm:table-cell',
                    cell: (product) => (
                        <div className="flex flex-col items-start gap-1">
                            <span>{product.category?.name ?? '-'}</span>
                            {product.category && !product.category.is_active ? (
                                <Badge tone="warning">Kategori nonaktif</Badge>
                            ) : null}
                        </div>
                    ),
                },
                ...(isOwner
                    ? [{
                          header: 'Cabang',
                          className: 'hidden sm:table-cell',
                          cell: (product: Product) => product.branch_name ?? '-',
                      }]
                    : []),
                {
                    header: 'Satuan Jual',
                    sortKey: 'selling_unit',
                    className: 'hidden md:table-cell',
                    cell: (product) => unitLabel(product.selling_unit),
                },
                {
                    header: 'Harga',
                    className: 'hidden text-right tabular-nums whitespace-nowrap md:table-cell',
                    cell: (product) => formatMoney(product.price),
                },
                {
                    header: 'Biaya',
                    className: 'hidden text-right tabular-nums whitespace-nowrap lg:table-cell',
                    cell: (product) => formatMoney(product.cost ?? 0),
                },
                {
                    header: 'Bahan',
                    className: 'hidden lg:table-cell',
                    cell: (product) => productCompositionLabels(product).materials,
                },
                {
                    header: 'Tipe Atribut',
                    className: 'hidden xl:table-cell',
                    cell: (product) => productCompositionLabels(product).types,
                },
                {
                    header: 'Atribut',
                    className: 'hidden xl:table-cell',
                    cell: (product) => productCompositionLabels(product).attributes,
                },
                {
                    header: 'Status',
                    sortKey: 'is_active',
                    cell: (product) => (
                        <Badge tone={product.is_active ? 'success' : 'neutral'}>
                            {product.is_active ? 'Aktif' : 'Nonaktif'}
                        </Badge>
                    ),
                },
            ]}
            fields={fields}
            rowLabel={(product) => product.name}
            notice={notice}
            onNoticeChange={setNotice}
            rowActions={(product) =>
                isOwner ? (
                    <Button
                        size="sm"
                        variant="secondary"
                        aria-label={`Salin ${product.name}`}
                        onClick={() => {
                            setNotice(null);
                            setCopyTarget(product);
                        }}
                    >
                        Salin
                    </Button>
                ) : null
            }
            create={
                readOnly
                    ? undefined
                    : async (values) => {
                          const result = await api.admin.createProduct(productInput(values));
                          void queryClient.invalidateQueries({ queryKey: ['quote-options'] });

                          return result;
                      }
            }
            update={
                readOnly
                    ? undefined
                    : async (id, values) => {
                          const result = await api.admin.updateProduct(id, productInput(values));
                          void queryClient.invalidateQueries({ queryKey: ['quote-options'] });

                          return result;
                      }
            }
            readOnly={readOnly}
            viewTitle="Lihat produk"
            guardSave={(values, row, save) => guard(row?.is_active === true, values, save)}
            createLabel="Tambah produk"
            footer={
                <>
                    {isOwner && copyTarget ? (
                        <CopyProductModal
                            product={copyTarget}
                            queryKeyPrefix={queryKeyPrefix}
                            onClose={() => setCopyTarget(null)}
                            onNotice={setNotice}
                        />
                    ) : null}
                    {dialog}
                </>
            }
        />
    );
}
