import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';

import { api } from '../../api/queries';
import type { Attribute, CopyProductMultiPayload, Material, Product } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { CrudPage, type CrudField, type FormValue, type FormValues } from '../../components/admin/CrudPage';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { Input } from '../../components/ui/Input';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { useBranches } from '../../hooks/useBranches';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';
import type { TableQueryParams } from '../../lib/sorting';
import { productSellingUnitOptions, unitLabel } from '../../lib/units';
import { productCompositionLabels } from './productOptions';
import {
    ProductAttributeOverridesField,
    pricingUnitLabel,
} from './ProductAttributeOverridesField';
import {
    BulkPriceUpdateModal,
    invalidateBulkPriceQueries,
} from './BulkPriceUpdateModal';
import { ProductBomField } from './ProductBomField';
import {
    ProductMarginSimulatorModal,
    simulatorDraftFromValues,
} from './ProductMarginSimulatorModal';
import { ProductMaterialYieldField } from './ProductMaterialYieldField';
import { ProductTiersField, productPayload, type ProductTierValue } from './ProductTiersField';
import { ProductVariantsField } from './ProductVariantsField';
import { useDeactivationConfirm } from './useDeactivationConfirm';

const PRODUCT_FORM_GROUPS = [
    { id: 'general', label: 'Umum & Harga' },
    { id: 'materials', label: 'Bahan & BOM' },
    { id: 'attributes', label: 'Atribut & Varian' },
    { id: 'tiers', label: 'Tier Jumlah' },
];

export interface ProductListFilters {
    search: string;
    categoryId: string;
    status: string;
    branchId: string;
    isOwner: boolean;
}

export function productListQueryKey(
    queryKeyPrefix: 'owner' | 'manager',
    filters: ProductListFilters
): string[] {
    const base = [
        queryKeyPrefix,
        'products',
        filters.search,
        filters.categoryId,
        filters.status,
    ];

    return filters.isOwner ? [...base, filters.branchId] : base;
}

export function productListResetKey(filters: ProductListFilters): string {
    return [
        filters.search,
        filters.categoryId,
        filters.status,
        filters.isOwner ? filters.branchId : '',
    ].join(':');
}

export function productListQueryParams(filters: ProductListFilters, query: TableQueryParams) {
    return {
        page: query.page,
        search: filters.search,
        category_id: filters.categoryId,
        is_active: filters.status,
        ...(filters.isOwner ? { branch_id: filters.branchId } : {}),
        sort: query.sort,
        direction: query.direction,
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
    const [selectedBranchIds, setSelectedBranchIds] = useState<string[]>([]);
    const [autoCopyAttributes, setAutoCopyAttributes] = useState(true);
    const [onDuplicate, setOnDuplicate] = useState<'fail' | 'skip'>('fail');
    const copy = useMutation({
        mutationFn: (payload: CopyProductMultiPayload) =>
            api.copyProductMulti(product.id, payload),
        onSuccess: (result) => {
            const invalidationKeys: Array<readonly unknown[]> = [
                ['products'],
                [queryKeyPrefix, 'products'],
                ['attributes'],
                ['owner', 'attributes'],
                ['manager', 'attributes'],
                ['attributes', 'product-options'],
                ['attribute-types'],
                ['attribute-types', 'product-options'],
                ['categories'],
                ['owner', 'categories'],
                ['manager', 'categories'],
                ['quote-options'],
            ];

            for (const queryKey of invalidationKeys) {
                void queryClient.invalidateQueries({ queryKey });
            }

            const skippedNames = (result.skipped ?? [])
                .map((item) => item.branch_name?.trim() || item.branch_id)
                .filter((name) => name !== '');
            const message =
                skippedNames.length > 0
                    ? `Produk disalin. Cabang dilewati karena sudah ada: ${skippedNames.join(', ')}.`
                    : 'Produk disalin.';

            onNotice({ message, tone: 'success' });
            onClose();
        },
        onError: (error) => onNotice({ message: errorMessage(error), tone: 'error' }),
    });
    const branchOptions = (branches.data?.data ?? [])
        .filter((branch) => branch.is_active !== false && branch.id !== product.branch_id)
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
            title={`Salin ${product.name}`}
            description="Pilih satu atau beberapa cabang tujuan produk."
            footer={
                <>
                    <Button variant="secondary" disabled={copy.isPending} onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        loading={copy.isPending}
                        disabled={selectedPayloadBranchIds.length === 0}
                        onClick={() =>
                            copy.mutate({
                                branch_ids: selectedPayloadBranchIds,
                                auto_copy_attributes: autoCopyAttributes,
                                on_duplicate: onDuplicate,
                            })
                        }
                    >
                        Salin produk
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
                <Checkbox
                    label="Otomatis salin atribut yang belum ada"
                    checked={autoCopyAttributes}
                    onChange={(event) => setAutoCopyAttributes(event.target.checked)}
                />
                <Select
                    label="Penanganan duplikat"
                    hint="Berlaku jika nama produk sudah ada di cabang tujuan."
                    value={onDuplicate}
                    onChange={(event) => setOnDuplicate(event.target.value as 'fail' | 'skip')}
                >
                    <option value="fail">Gagal jika sudah ada</option>
                    <option value="skip">Lewati yang sudah ada</option>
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
    const canSimulateMargin = user?.role === 'owner' || user?.role === 'manager';
    const queryClient = useQueryClient();
    const branches = useBranches(isOwner);
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(null);
    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [bulkOpen, setBulkOpen] = useState(false);
    const [copyTarget, setCopyTarget] = useState<Product | null>(null);
    const [simulatorTarget, setSimulatorTarget] = useState<{
        productId: string;
        productName: string;
        draft: Record<string, unknown> | null;
        sellingUnit: string;
        fixedRollWidth: string | number | null;
    } | null>(null);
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
    const [branchId, setBranchId] = useState('');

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
    const typeSlugById = new Map(
        (attributeTypes.data?.data ?? []).map((type) => [type.id, type.slug])
    );
    const attributeRows = attributes.data?.data ?? [];
    const effectiveBranchId = (values: FormValues) =>
        isOwner ? String(values.branch_id ?? '') : (user?.branch?.id ?? '');
    const attributeOptionLabel = (attribute: Attribute, row: Product | null) => {
        const unit =
            row?.compatible_attributes?.find((item) => item.id === attribute.id)?.pricing_unit
            ?? attribute.pricing_unit;

        return `${attribute.name} · ${attribute.type_name} · ${pricingUnitLabel(unit)}`;
    };
    const attributeOptionsFor = (row: Product | null, values: FormValues) => {
        const branchId = effectiveBranchId(values);

        if (branchId === '') {
            return [];
        }

        const selectedTypeIds = Array.isArray(values.attribute_type_ids)
            ? (values.attribute_type_ids as string[])
            : [];
        const allowedTypeSlugs = new Set(
            selectedTypeIds
                .map((id) => typeSlugById.get(id))
                .filter((slug): slug is string => Boolean(slug))
        );
        const selectedIds = Array.isArray(values.attribute_ids)
            ? (values.attribute_ids as string[])
            : [];
        const visible = attributeRows.filter(
            (attribute) =>
                attribute.is_active
                && activeTypeSlugs.has(attribute.type)
                && (branchId === '' || attribute.branch_id === branchId)
                && (allowedTypeSlugs.size === 0 || allowedTypeSlugs.has(attribute.type))
        );
        const shown = new Set(visible.map((attribute) => attribute.id));

        for (const id of selectedIds) {
            if (shown.has(id)) {
                continue;
            }

            const stored = attributeRows.find((attribute) => attribute.id === id);

            if (stored) {
                visible.push(stored);
                shown.add(id);
            }
        }

        return visible.map((attribute) => ({
            value: attribute.id,
            label: attributeOptionLabel(attribute, row),
        }));
    };
    const requiredAttributeTypeOptionsFor = (_row: Product | null, values: FormValues) => {
        const selectedTypeIds = Array.isArray(values.attribute_type_ids)
            ? (values.attribute_type_ids as string[])
            : [];
        const selected = new Set(selectedTypeIds);

        return attributeTypeOptions.filter((option) => selected.has(option.value));
    };
    const changeBranch = (value: FormValue, values: FormValues): FormValues => {
        const branchId = String(value ?? '');

        if (branchId === String(values.branch_id ?? '')) {
            return { ...values, branch_id: branchId };
        }

        return {
            ...values,
            branch_id: branchId,
            attribute_ids: [],
            attribute_overrides: [],
        };
    };
    const changeAttributeTypes = (value: FormValue, values: FormValues): FormValues => {
        const typeIds = Array.isArray(value) ? (value as string[]) : [];
        const allowedTypeSlugs = new Set(
            typeIds
                .map((id) => typeSlugById.get(id))
                .filter((slug): slug is string => Boolean(slug))
        );
        const selectedIds = Array.isArray(values.attribute_ids)
            ? (values.attribute_ids as string[])
            : [];
        const attributeIds =
            allowedTypeSlugs.size === 0
                ? selectedIds
                : selectedIds.filter((id) => {
                      const attribute = attributeRows.find((item) => item.id === id);

                      return attribute ? allowedTypeSlugs.has(attribute.type) : false;
                  });
        const remaining = new Set(attributeIds);
        const overrides = Array.isArray(values.attribute_overrides)
            ? (values.attribute_overrides as Array<Record<string, unknown>>)
            : [];
        const requiredIds = Array.isArray(values.required_attribute_type_ids)
            ? (values.required_attribute_type_ids as string[])
            : null;
        const allowedTypeIds = new Set(typeIds);

        return {
            ...values,
            attribute_type_ids: typeIds,
            attribute_ids: attributeIds,
            attribute_overrides: overrides.filter((row) =>
                remaining.has(String(row.attribute_id))
            ),
            ...(requiredIds !== null
                ? {
                      required_attribute_type_ids: requiredIds.filter((id) =>
                          allowedTypeIds.has(id)
                      ),
                  }
                : {}),
        };
    };
    const changeRequiredAttributeTypes = (value: FormValue, values: FormValues): FormValues => {
        const requiredIds = Array.isArray(value) ? (value as string[]) : [];
        const allowedTypeIds = new Set(
            Array.isArray(values.attribute_type_ids)
                ? (values.attribute_type_ids as string[])
                : []
        );

        return {
            ...values,
            required_attribute_type_ids: requiredIds.filter((id) => allowedTypeIds.has(id)),
        };
    };
    const changeAttributeIds = (value: FormValue, values: FormValues): FormValues => {
        const attributeIds = Array.isArray(value) ? (value as string[]) : [];
        const selected = new Set(attributeIds);
        const overrides = Array.isArray(values.attribute_overrides)
            ? (values.attribute_overrides as Array<Record<string, unknown>>)
            : [];

        return {
            ...values,
            attribute_ids: attributeIds,
            attribute_overrides: overrides.filter((row) =>
                selected.has(String(row.attribute_id))
            ),
        };
    };
    const changeMaterialIds = (value: FormValue, values: FormValues): FormValues => {
        const materialIds = Array.isArray(value) ? (value as string[]) : [];
        const selected = new Set(materialIds);
        const yields = Array.isArray(values.material_yields)
            ? (values.material_yields as Array<Record<string, unknown>>)
            : [];

        return {
            ...values,
            material_ids: materialIds,
            material_yields: yields.filter((row) => selected.has(String(row.material_id))),
        };
    };

    const branchOptions = (branches.data?.data ?? []).map((branch) => ({
        value: branch.id,
        label: branch.is_active ? branch.name : `${branch.name} (nonaktif)`,
    }));
    const filters: ProductListFilters = {
        search,
        categoryId,
        status,
        branchId,
        isOwner,
    };
    const branchField: CrudField<Product> = {
        key: 'branch_id',
        label: 'Cabang',
        type: 'select',
        required: true,
        hint: 'Mengganti cabang mengosongkan pilihan atribut.',
        options: branchOptions,
        getValue: (product) => product.branch_id,
        onChange: changeBranch,
        group: 'general',
    };
    const productInput = (values: FormValues) => ({
        ...productPayload(values),
        branch_id: isOwner ? values.branch_id : user?.branch?.id,
    });

    const tierDefaultBasis = (values: FormValues) => {
        const tiers = Array.isArray(values.tiers) ? (values.tiers as ProductTierValue[]) : [];

        return (
            tiers.find(
                (row) => typeof row.tier_basis === 'string' && row.tier_basis !== ''
            )?.tier_basis ?? 'quantity'
        );
    };

    const materialLabel = 'Bahan yang Kompatibel';
    const attributeTypeLabel = 'Tipe Atribut yang Kompatibel';
    const attributeLabel = 'Atribut yang Kompatibel';
    const requiredAttributeTypeLabel = 'Tipe atribut wajib';

    const fields: Array<CrudField<Product>> = [
        { key: 'name', label: 'Nama', required: true, group: 'general' },
        ...(isOwner ? [branchField] : []),
        {
            key: 'product_category_id',
            label: 'Kategori',
            type: 'select',
            required: true,
            options: categoryOptions,
            getValue: (product) => product.category?.id ?? '',
            group: 'general',
        },
        {
            key: 'selling_unit',
            label: 'Satuan Jual',
            type: 'select',
            required: true,
            defaultValue: 'pcs',
            options: productSellingUnitOptions,
            getValue: (product) => product.selling_unit,
            group: 'general',
        },
        {
            key: 'price',
            label: 'Harga dasar',
            type: 'number',
            defaultValue: '0.00',
            getValue: (product) => product.price ?? '0.00',
            group: 'general',
        },
        {
            key: 'cost',
            label: 'Biaya dasar',
            type: 'number',
            defaultValue: '0.00',
            getValue: (product) => product.cost ?? '0.00',
            group: 'general',
        },
        {
            key: 'base_cost_hint',
            label: '',
            type: 'custom',
            group: 'general',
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
            key: 'sku',
            label: 'SKU',
            defaultValue: '',
            getValue: (product) => product.sku ?? '',
            hint: 'Opsional, unik per cabang.',
            group: 'general',
        },
        {
            key: 'estimated_lead_hours',
            label: 'Estimasi waktu pengerjaan (jam)',
            type: 'number',
            min: 0,
            max: 65535,
            defaultValue: '',
            getValue: (product) => product.estimated_lead_hours ?? '',
            group: 'general',
        },
        {
            key: 'fixed_roll_width',
            label: 'Lebar roll tetap (m)',
            type: 'number',
            min: 0.0001,
            max: 20,
            step: '0.0001',
            defaultValue: '',
            getValue: (product) => product.fixed_roll_width ?? '',
            hint: 'Wajib untuk satuan meter lari dengan bahan m².',
            group: 'general',
        },
        {
            key: 'min_charge_unit',
            label: 'Minimum satuan muatan',
            type: 'number',
            min: 0,
            max: 999999.9999,
            step: '0.0001',
            defaultValue: '',
            getValue: (product) => product.min_charge_unit ?? '',
            hint: 'Kosongkan untuk bawaan: 1 m² untuk satuan m², 0 untuk satuan lain.',
            group: 'general',
        },
        {
            key: 'min_charge_mode',
            label: 'Mode minimum satuan',
            type: 'select',
            defaultValue: 'total',
            options: [
                { value: 'total', label: 'Total per baris' },
                { value: 'per_piece', label: 'Per potong' },
            ],
            getValue: (product) => product.min_charge_mode ?? 'total',
            group: 'general',
        },
        {
            key: 'min_charge_amount',
            label: 'Minimum tagihan (Rp)',
            type: 'number',
            min: 0,
            step: '0.01',
            defaultValue: '0.00',
            getValue: (product) => product.min_charge_amount ?? '0.00',
            group: 'general',
        },
        {
            key: 'setup_fee',
            label: 'Biaya setup (Rp)',
            type: 'number',
            min: 0,
            step: '0.01',
            defaultValue: '0.00',
            getValue: (product) => product.setup_fee ?? '0.00',
            hint: 'Biaya tetap sekali per baris pesanan, tidak terkena diskon tier.',
            group: 'general',
        },
        {
            key: 'setup_cost',
            label: 'Biaya modal setup (Rp)',
            type: 'number',
            min: 0,
            step: '0.01',
            defaultValue: '0.00',
            getValue: (product) => product.setup_cost ?? '0.00',
            group: 'general',
        },
        {
            key: 'supports_double_sided',
            label: 'Dukung 2 sisi',
            type: 'checkbox',
            defaultValue: false,
            getValue: (product) => Boolean(product.supports_double_sided),
            group: 'general',
        },
        {
            key: 'double_sided_price_multiplier',
            label: 'Pengali harga 2 sisi',
            type: 'number',
            min: 0,
            max: 99.9999,
            step: '0.0001',
            defaultValue: '1.0000',
            getValue: (product) => product.double_sided_price_multiplier ?? '1.0000',
            hint: 'Faktor harga cetak saat 2 sisi, mis. 1.8.',
            group: 'general',
        },
        {
            key: 'supports_pages',
            label: 'Dukung jumlah halaman',
            type: 'checkbox',
            defaultValue: false,
            getValue: (product) => Boolean(product.supports_pages),
            group: 'general',
        },
        {
            key: 'default_pages',
            label: 'Jumlah halaman bawaan',
            type: 'number',
            min: 1,
            step: '1',
            defaultValue: 1,
            getValue: (product) => product.default_pages ?? 1,
            group: 'general',
        },
        {
            key: 'pages_per_sheet',
            label: 'Halaman per lembar',
            type: 'number',
            min: 1,
            step: '1',
            defaultValue: 1,
            getValue: (product) => product.pages_per_sheet ?? 1,
            hint: 'Banyak halaman per satu sisi lembar fisik.',
            group: 'general',
        },
        {
            key: 'requires_material',
            label: 'Perlu bahan',
            type: 'checkbox',
            defaultValue: true,
            getValue: (product) => product.requires_material,
            group: 'materials',
        },
        {
            key: 'requires_design',
            label: 'Perlu desain',
            type: 'checkbox',
            defaultValue: true,
            getValue: (product) => product.requires_design,
            labelFor: (values) => (values.requires_design ? 'Perlu desain' : 'Produk jadi (tanpa desain)'),
            group: 'general',
        },
        {
            key: 'uses_attributes',
            label: 'Gunakan atribut',
            type: 'checkbox',
            defaultValue: true,
            getValue: (product) => product.uses_attributes,
            group: 'attributes',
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
            onChange: changeMaterialIds,
            group: 'materials',
        },
        {
            key: 'material_yields',
            label: '',
            type: 'custom',
            hideWhen: (values) => !values.requires_material,
            getValue: (product) => product.material_yields ?? [],
            group: 'materials',
            render: (values, setValues, errors, disabled) => (
                <ProductMaterialYieldField
                    materialIds={
                        Array.isArray(values.material_ids)
                            ? (values.material_ids as string[])
                            : []
                    }
                    yields={
                        Array.isArray(values.material_yields)
                            ? (values.material_yields as Array<Record<string, unknown>>)
                            : []
                    }
                    materials={materials.data ?? []}
                    errors={errors}
                    disabled={disabled}
                    onChange={(materialYields) =>
                        setValues({ ...values, material_yields: materialYields })
                    }
                />
            ),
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
            onChange: changeAttributeTypes,
            group: 'attributes',
        },
        {
            key: 'required_attribute_type_ids',
            label: requiredAttributeTypeLabel,
            type: 'multiselect',
            defaultValue: [],
            options: requiredAttributeTypeOptionsFor,
            getValue: (product) => product.required_attribute_type_ids ?? [],
            disabledWhen: (values) => !values.uses_attributes,
            hideWhen: (values) => !values.uses_attributes,
            labelFor: (values) =>
                values.uses_attributes
                    ? requiredAttributeTypeLabel
                    : `${requiredAttributeTypeLabel} (diabaikan)`,
            onChange: changeRequiredAttributeTypes,
            group: 'attributes',
        },
        {
            key: 'attribute_ids',
            label: attributeLabel,
            type: 'multiselect',
            defaultValue: [],
            options: attributeOptionsFor,
            getValue: (product) => product.attribute_ids ?? [],
            disabledWhen: (values) => !values.uses_attributes,
            hideWhen: (values) => !values.uses_attributes,
            labelFor: (values) =>
                values.uses_attributes ? attributeLabel : `${attributeLabel} (diabaikan)`,
            onChange: changeAttributeIds,
            group: 'attributes',
        },
        {
            key: 'attribute_overrides',
            label: '',
            type: 'custom',
            hideWhen: (values) => !values.uses_attributes,
            getValue: (product) => product.attribute_overrides ?? [],
            group: 'attributes',
            render: (values, setValues, errors, disabled) => (
                <ProductAttributeOverridesField
                    attributeIds={
                        Array.isArray(values.attribute_ids)
                            ? (values.attribute_ids as string[])
                            : []
                    }
                    overrides={
                        Array.isArray(values.attribute_overrides)
                            ? (values.attribute_overrides as Array<Record<string, unknown>>)
                            : []
                    }
                    attributes={attributeRows}
                    materials={materials.data ?? []}
                    sellingUnit={String(values.selling_unit ?? '')}
                    fixedRollWidth={String(values.fixed_roll_width ?? '')}
                    errors={errors}
                    disabled={disabled}
                    onChange={(overrides) =>
                        setValues({ ...values, attribute_overrides: overrides })
                    }
                />
            ),
        },
        {
            key: 'bom_items',
            label: 'Bahan BOM',
            type: 'custom',
            getValue: (product) => product.bom_items ?? [],
            group: 'materials',
            render: (values, setValues, errors, disabled) => (
                <ProductBomField
                    items={
                        Array.isArray(values.bom_items)
                            ? (values.bom_items as Array<Record<string, unknown>>)
                            : []
                    }
                    materials={materials.data ?? []}
                    errors={errors}
                    disabled={disabled}
                    onChange={(bomItems) => setValues({ ...values, bom_items: bomItems })}
                />
            ),
        },
        {
            key: 'variants',
            label: 'Varian',
            type: 'custom',
            getValue: (product) => product.variants ?? [],
            group: 'attributes',
            render: (values, setValues, errors, disabled) => (
                <ProductVariantsField
                    variants={
                        Array.isArray(values.variants)
                            ? (values.variants as Array<Record<string, unknown>>)
                            : []
                    }
                    materials={materials.data ?? []}
                    errors={errors}
                    disabled={disabled}
                    onChange={(variants) => setValues({ ...values, variants })}
                />
            ),
        },
        {
            key: 'is_active',
            label: 'Aktif',
            type: 'checkbox',
            defaultValue: true,
            getValue: (product) => product.is_active,
            group: 'general',
        },
        {
            key: 'tiers',
            label: 'Tier Jumlah',
            type: 'custom',
            getValue: (product) => product.tiers ?? [],
            group: 'tiers',
            render: (values, setValues, errors, disabled) => (
                <ProductTiersField
                    value={Array.isArray(values.tiers) ? (values.tiers as ProductTierValue[]) : []}
                    defaultTierBasis={tierDefaultBasis(values)}
                    onChange={(tiers) => setValues({ ...values, tiers })}
                    errors={errors}
                    disabled={disabled}
                />
            ),
        },
    ];

    return (
        <CrudPage<Product>
            pageResetKey={productListResetKey(filters)}
            eyebrow={eyebrow}
            title="Manajemen Produk"
            description="Daftar produk, kategori, satuan jual, dan status aktif."
            queryKey={productListQueryKey(queryKeyPrefix, filters)}
            queryFn={(query) => api.products(productListQueryParams(filters, query))}
            initialSort={{ sort: 'name', direction: 'asc' }}
            selectable={!readOnly}
            selectedIds={selectedIds}
            onSelectionChange={setSelectedIds}
            toolbar={
                <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between">
                    <p className="text-light-muted text-xs dark:text-gray-400">
                        {selectedIds.length} dipilih
                    </p>
                    <Button
                        size="sm"
                        variant="secondary"
                        disabled={readOnly || selectedIds.length === 0}
                        onClick={() => {
                            setNotice(null);
                            setBulkOpen(true);
                        }}
                    >
                        Ubah Harga Massal
                    </Button>
                </div>
            }
            summary={
                <Card>
                    <CardBody>
                        <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                            <div className="w-full sm:max-w-xs">
                                <Input
                                    label="Cari produk"
                                    type="search"
                                    placeholder="Nama produk, SKU, atau kategori"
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
                    sortKey: 'price',
                    className: 'hidden text-right tabular-nums whitespace-nowrap md:table-cell',
                    cell: (product) => formatMoney(product.price),
                },
                {
                    header: 'Biaya',
                    sortKey: 'cost',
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
            fieldGroups={PRODUCT_FORM_GROUPS}
            rowLabel={(product) => product.name}
            notice={notice}
            onNoticeChange={setNotice}
            rowActions={(product) => {
                const showSimulator = canSimulateMargin && Boolean(product.id);

                if (!isOwner && !showSimulator) {
                    return null;
                }

                return (
                    <>
                        {isOwner ? (
                            <Button
                                size="xs"
                                variant="secondary"
                                aria-label={`Salin ${product.name}`}
                                onClick={() => {
                                    setNotice(null);
                                    setCopyTarget(product);
                                }}
                            >
                                Salin
                            </Button>
                        ) : null}
                        {showSimulator ? (
                            <Button
                                size="xs"
                                variant="secondary"
                                aria-label={`Simulasi Margin ${product.name}`}
                                onClick={() => {
                                    setNotice(null);
                                    setSimulatorTarget({
                                        productId: product.id,
                                        productName: product.name,
                                        draft: null,
                                        sellingUnit: product.selling_unit,
                                        fixedRollWidth: product.fixed_roll_width ?? null,
                                    });
                                }}
                            >
                                Simulasi Margin
                            </Button>
                        ) : null}
                    </>
                );
            }}
            formFooter={({ values, editing, disabled }) => {
                if (!canSimulateMargin) {
                    return null;
                }

                if (editing === null) {
                    return (
                        <p className="text-light-muted max-w-xs text-xs dark:text-gray-400">
                            Simpan produk terlebih dahulu untuk simulasi margin
                        </p>
                    );
                }

                return (
                    <Button
                        size="sm"
                        variant="secondary"
                        disabled={disabled}
                        onClick={() => {
                            const rawRollWidth =
                                values.fixed_roll_width ?? editing.fixed_roll_width ?? null;
                            const fixedRollWidth =
                                typeof rawRollWidth === 'string' || typeof rawRollWidth === 'number'
                                    ? rawRollWidth
                                    : null;

                            setNotice(null);
                            setSimulatorTarget({
                                productId: editing.id,
                                productName: editing.name,
                                draft: simulatorDraftFromValues(values),
                                sellingUnit: String(
                                    values.selling_unit ?? editing.selling_unit ?? 'pcs'
                                ),
                                fixedRollWidth,
                            });
                        }}
                    >
                        Simulasi Margin
                    </Button>
                );
            }}
            create={
                readOnly
                    ? undefined
                    : async (values) => {
                          const result = await api.admin.createProduct(productInput(values));
                          void queryClient.invalidateQueries({ queryKey: ['categories'] });
                          void queryClient.invalidateQueries({ queryKey: ['owner', 'categories'] });
                          void queryClient.invalidateQueries({ queryKey: ['manager', 'categories'] });
                          void queryClient.invalidateQueries({ queryKey: ['quote-options'] });

                          return result;
                      }
            }
            update={
                readOnly
                    ? undefined
                    : async (id, values) => {
                          const result = await api.admin.updateProduct(id, productInput(values));
                          void queryClient.invalidateQueries({ queryKey: ['categories'] });
                          void queryClient.invalidateQueries({ queryKey: ['owner', 'categories'] });
                          void queryClient.invalidateQueries({ queryKey: ['manager', 'categories'] });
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
                    {simulatorTarget ? (
                        <ProductMarginSimulatorModal
                            productId={simulatorTarget.productId}
                            productName={simulatorTarget.productName}
                            draft={simulatorTarget.draft}
                            sellingUnit={simulatorTarget.sellingUnit}
                            fixedRollWidth={simulatorTarget.fixedRollWidth}
                            onClose={() => setSimulatorTarget(null)}
                        />
                    ) : null}
                    {bulkOpen ? (
                        <BulkPriceUpdateModal
                            targetType="products"
                            ids={selectedIds}
                            isOwner={isOwner}
                            defaultBranchId={
                                isOwner ? (branchId || undefined) : user?.branch?.id
                            }
                            onClose={() => setBulkOpen(false)}
                            onDone={() => {
                                void invalidateBulkPriceQueries(
                                    queryClient,
                                    'products',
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
                    {dialog}
                </>
            }
        />
    );
}
