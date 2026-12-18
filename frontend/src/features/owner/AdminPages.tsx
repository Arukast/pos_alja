import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowRight, Copy, KeyRound, LogOut, Tag } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Link } from 'react-router';

import { api, fetchAllCategories } from '../../api/queries';
import type { Branch, Material, UserRecord } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { ActiveToggleButton, activeToggleRowAction } from '../../components/admin/ActiveToggleButton';
import type { RowAction } from '../../components/ui/RowActions';
import { CrudPage, type CrudField, type FormValues } from '../../components/admin/CrudPage';
import { ResetUserPasswordModal } from '../../components/admin/ResetUserPasswordModal';
import { RoleBadge } from '../../components/RoleBadge';
import { AttributesPage } from '../catalog/AttributesPage';
import { CategoriesPage } from '../catalog/CategoriesPage';
import { ProductsPage } from '../catalog/ProductsPage';
import {
    BulkPriceUpdateModal,
    invalidateBulkPriceQueries,
} from '../catalog/BulkPriceUpdateModal';
import { AdjustMaterialModal, adjustMaterialRowAction } from '../catalog/AdjustMaterialModal';
import {
    MaterialActiveToggle,
    materialActiveToggleListRowAction,
    useMaterialActiveToggleController,
} from '../catalog/MaterialActiveToggle';
import { MinimumStockInline } from '../catalog/MinimumStockInline';
import { RestockMaterialButton, restockMaterialRowAction } from '../catalog/RestockMaterialButton';
import { SimilarMaterialHint } from '../catalog/SimilarMaterialHint';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { FilterBar, FilterCheck, FilterGrid } from '../../components/ui/FilterBar';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { Input } from '../../components/ui/Input';
import { SearchInput } from '../../components/ui/SearchInput';
import { Modal } from '../../components/ui/Modal';
import { Select } from '../../components/ui/Select';
import { useBranches } from '../../hooks/useBranches';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { costNote } from '../../lib/costNote';
import { formatLocalDateTime } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { roleLabel } from '../../lib/labels';
import { formatMoney, formatQuantity } from '../../lib/money';
import { DEFAULT_RECEIPT_SETTINGS, formatTermsText, parseTermsText } from '../../lib/receiptSettings';
import {
    purchaseUnitLabel,
    purchaseUnitOptions,
    quantityWithUnit,
    unitLabel,
    unitOptions,
} from '../../lib/units';

const branchOptions = (branches: Array<{ id: string; name: string; is_active: boolean }>) =>
    branches.map((branch) => ({
        value: branch.id,
        label: branch.is_active ? branch.name : `${branch.name} (nonaktif)`,
    }));

const roleOptions = ['owner', 'manager', 'cashier', 'designer', 'production'].map((role) => ({
    value: role,
    label: roleLabel(role),
}));

const unitLabelFor = (values: Record<string, unknown>) => unitLabel(String(values.unit ?? ''));

export interface MaterialFilterState {
    search: string;
    categoryId: string;
    status: string;
    branch: string;
    lowStock: boolean;
}

// oxlint-disable-next-line react/only-export-components
export function initialMaterialFilterState(search: string): MaterialFilterState {
    const params = new URLSearchParams(search);
    const isActive = params.get('is_active');

    return {
        search: '',
        categoryId: '',
        status: isActive === '1' || isActive === '0' ? isActive : '',
        branch: 'all',
        lowStock: params.get('low_stock') === '1',
    };
}

// oxlint-disable-next-line react/only-export-components
export function initialMaterialFiltersFromWindow(): Pick<MaterialFilterState, 'status' | 'lowStock'> {
    if (typeof window === 'undefined') {
        return { status: '', lowStock: false };
    }

    const defaults = initialMaterialFilterState(window.location.search);

    return { status: defaults.status, lowStock: defaults.lowStock };
}

// oxlint-disable-next-line react/only-export-components
export function materialFilterParams(
    filters: MaterialFilterState,
    isOwner: boolean
): Record<string, string | number | undefined> {
    const search = filters.search.trim();

    return {
        ...(search !== '' ? { search } : {}),
        ...(filters.categoryId !== '' ? { category_id: filters.categoryId } : {}),
        ...(filters.status !== '' ? { is_active: filters.status === '1' ? 1 : 0 } : {}),
        ...(filters.lowStock ? { low_stock: 1 } : {}),
        ...(isOwner ? { branch_id: filters.branch || 'all' } : {}),
    };
}

// oxlint-disable-next-line react/only-export-components
export function materialPayload(values: FormValues): Record<string, unknown> {
    const purchaseUnit = String(values.purchase_unit ?? '').trim();
    const conversionFactor = String(values.conversion_factor ?? '').trim();

    return {
        ...values,
        purchase_unit: purchaseUnit === '' ? null : purchaseUnit,
        conversion_factor: conversionFactor === '' ? null : conversionFactor,
    };
}

function renderConversionPreview(values: FormValues) {
    const purchaseUnit = String(values.purchase_unit ?? '').trim();
    const factor = String(values.conversion_factor ?? '').trim();

    if (purchaseUnit === '' || factor === '') {
        return null;
    }

    const numeric = Number(factor);

    if (!Number.isFinite(numeric) || numeric <= 0) {
        return null;
    }

    return (
        <p className="text-on-surface-variant text-xs">
            1 {purchaseUnitLabel(purchaseUnit)} = {formatQuantity(factor)}{' '}
            {unitLabel(String(values.unit ?? ''))}
        </p>
    );
}

// oxlint-disable-next-line react/only-export-components
export function materialFields(
    categoryOptions: Array<{ value: string; label: string }>
): Array<CrudField<Material>> {
    return [
        { key: 'name', label: 'Nama', required: true },
        { key: 'type', label: 'Tipe/Jenis', getValue: (material) => material.type ?? '' },
        {
            key: 'dimensions',
            label: 'Ukuran/Dimensi',
            getValue: (material) => material.dimensions ?? '',
        },
        {
            key: 'product_category_id',
            label: 'Kategori',
            type: 'select',
            options: categoryOptions,
            getValue: (material) => material.category?.id ?? '',
        },
        { key: 'unit', label: 'Satuan', type: 'select', options: unitOptions, defaultValue: 'pcs' },
        {
            key: 'purchase_unit',
            label: 'Satuan Beli',
            type: 'select',
            options: purchaseUnitOptions,
            emptyOptionLabel: 'Tidak ada',
            getValue: (material) => material.purchase_unit ?? '',
        },
        {
            key: 'conversion_factor',
            label: 'Konversi ke Satuan Pakai',
            type: 'number',
            min: '0.0001',
            step: '0.0001',
            getValue: (material) => material.conversion_factor ?? '',
        },
        {
            key: 'conversion_preview',
            label: '',
            type: 'custom',
            render: (values) => renderConversionPreview(values),
        },
        {
            key: 'cost',
            label: 'Biaya',
            type: 'number',
            labelFor: (values) => `Biaya per ${unitLabelFor(values)}`,
        },
        {
            key: 'price',
            label: 'Harga',
            type: 'number',
            labelFor: (values) => `Harga per ${unitLabelFor(values)}`,
        },
        {
            key: 'base_cost_hint',
            label: '',
            type: 'custom',
            render: (values) => {
                const note = costNote(Number(values.cost), Number(values.price));

                return note ? (
                    <p className="mt-1 text-xs text-warning">{note}</p>
                ) : null;
            },
        },
        {
            key: 'similar_hint',
            label: '',
            type: 'custom',
            hideOnEdit: true,
            render: (values) => <SimilarMaterialHint name={String(values.name ?? '')} />,
        },
        { key: 'initial_stock', label: 'Stok awal', type: 'number', hideOnEdit: true },
        { key: 'min_stock', label: 'Stok minimum', type: 'number', hideOnEdit: true },
    ];
}

const copyTargetBranches = (branches: Branch[], sourceBranchId: string): Branch[] =>
    branches.filter((branch) => branch.id !== sourceBranchId);

const priorityFeeTypeOptions = [
    { value: 'percent', label: 'Persen (%)' },
    { value: 'flat', label: 'Nominal (Rp)' },
];

const receiptPaperWidthOptions = [
    { value: '80mm', label: '80mm' },
    { value: '58mm', label: '58mm' },
];

const priorityFeeText = (type: 'percent' | 'flat', value: string): string =>
    type === 'flat' ? formatMoney(Number(value)) : `${Number(value)}%`;

const branchPayload = (values: FormValues) => {
    const receiptTerms = parseTermsText(String(values.receipt_terms ?? ''));
    const receiptHeaderNote = String(values.receipt_header_note ?? '').trim();
    const receiptPaymentInfo = String(values.receipt_payment_info ?? '').trim();
    const receiptFooter = String(values.receipt_footer ?? '').trim();

    return {
        ...values,
        reseller_discount_percent:
            values.reseller_discount_percent === '' ? 0 : Number(values.reseller_discount_percent),
        min_dp_percent: values.min_dp_percent === '' ? 70 : Number(values.min_dp_percent),
        priority_high_fee_value:
            values.priority_high_fee_value === '' ? 0 : Number(values.priority_high_fee_value),
        priority_urgent_fee_value:
            values.priority_urgent_fee_value === '' ? 0 : Number(values.priority_urgent_fee_value),
        receipt_paper_width: values.receipt_paper_width === '58mm' ? '58mm' : '80mm',
        receipt_header_note: receiptHeaderNote === '' ? null : receiptHeaderNote,
        receipt_payment_info: receiptPaymentInfo === '' ? null : receiptPaymentInfo,
        receipt_terms: receiptTerms.length > 0 ? receiptTerms : null,
        receipt_footer: receiptFooter === '' ? null : receiptFooter,
    };
};

export function MaterialBranchPriceModal({
    material,
    fixedBranchId,
    branches,
    queryKeyPrefix,
    onClose,
    onNotice,
}: {
    material: Material;
    fixedBranchId?: string;
    branches?: Branch[];
    queryKeyPrefix: 'owner' | 'manager';
    onClose: () => void;
    onNotice: (notice: { message: string; tone: 'success' | 'error' }) => void;
}) {
    const initialBranchId =
        fixedBranchId ?? material.stocks[0]?.branch_id ?? branches?.[0]?.id ?? '';
    const initialStock = material.stocks.find((row) => row.branch_id === initialBranchId);
    const [branchId, setBranchId] = useState(initialBranchId);
    const [price, setPrice] = useState(initialStock?.price ?? material.price);
    const [cost, setCost] = useState(initialStock?.cost ?? material.cost);
    const queryClient = useQueryClient();
    const selectedStock = material.stocks.find((stock) => stock.branch_id === branchId);
    const canReset =
        selectedStock !== undefined &&
        (selectedStock.price !== null || selectedStock.cost !== null);

    const reset = useMutation({
        mutationFn: (data: { branch_id: string; price: null; cost: null }) =>
            api.setMaterialBranchPrice(material.id, data),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['materials'] });
            void queryClient.invalidateQueries({ queryKey: [queryKeyPrefix, 'materials'] });
            void queryClient.invalidateQueries({ queryKey: ['products'] });
            onNotice({
                message: 'Harga bahan dikembalikan ke harga global.',
                tone: 'success',
            });
            onClose();
        },
        onError: (error) => onNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const save = useMutation({
        mutationFn: (data: { branch_id: string; price: string | null; cost: string | null }) =>
            api.setMaterialBranchPrice(material.id, data),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['materials'] });
            void queryClient.invalidateQueries({ queryKey: [queryKeyPrefix, 'materials'] });
            void queryClient.invalidateQueries({ queryKey: ['products'] });
            onNotice({ message: 'Harga bahan cabang diperbarui.', tone: 'success' });
            onClose();
        },
        onError: (error) => onNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const selectBranch = (nextBranchId: string) => {
        setBranchId(nextBranchId);
        const row = material.stocks.find((stock) => stock.branch_id === nextBranchId);
        setPrice(row?.price ?? material.price);
        setCost(row?.cost ?? material.cost);
    };

    return (
        <Modal
            open
            onClose={() => {
                if (!save.isPending && !reset.isPending) {
                    onClose();
                }
            }}
            title={`Atur harga ${material.name}`}
            description="Harga dan biaya berlaku untuk cabang yang dipilih."
            footer={
                <>
                    {canReset ? (
                        <Button
                            variant="secondary"
                            loading={reset.isPending}
                            disabled={!branchId || save.isPending || reset.isPending}
                            onClick={() =>
                                reset.mutate({ branch_id: branchId, price: null, cost: null })
                            }
                        >
                            Reset ke harga global
                        </Button>
                    ) : null}
                    <Button
                        variant="secondary"
                        disabled={save.isPending || reset.isPending}
                        onClick={onClose}
                    >
                        Batal
                    </Button>
                    <Button
                        loading={save.isPending}
                        disabled={!branchId || price === '' || cost === '' || reset.isPending}
                        onClick={() => save.mutate({ branch_id: branchId, price, cost })}
                    >
                        Simpan
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                {branches ? (
                    <Select
                        label="Cabang"
                        value={branchId}
                        onChange={(event) => selectBranch(event.target.value)}
                    >
                        <option value="">Pilih cabang</option>
                        {branches.map((branch) => (
                            <option key={branch.id} value={branch.id}>
                                {branch.name}
                            </option>
                        ))}
                    </Select>
                ) : null}
                <Input
                    label={`Harga per ${unitLabel(material.unit)}`}
                    type="number"
                    min="0"
                    step="0.01"
                    value={price}
                    onChange={(event) => setPrice(event.target.value)}
                />
                <Input
                    label={`Biaya per ${unitLabel(material.unit)}`}
                    type="number"
                    min="0"
                    step="0.01"
                    value={cost}
                    onChange={(event) => setCost(event.target.value)}
                />
            </div>
        </Modal>
    );
}

export function CopyMaterialModal({
    material,
    queryKeyPrefix,
    onClose,
    onNotice,
}: {
    material: Material;
    queryKeyPrefix: 'owner' | 'manager';
    onClose: () => void;
    onNotice: (notice: { message: string; tone: 'success' | 'error' }) => void;
}) {
    const branches = useBranches();
    const queryClient = useQueryClient();
    const [sourceBranchId, setSourceBranchId] = useState(material.stocks[0]?.branch_id ?? '');
    const [branchId, setBranchId] = useState('');

    const copy = useMutation({
        mutationFn: (data: { source_branch_id: string; branch_id: string }) =>
            api.copyMaterial(material.id, data),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['materials'] });
            void queryClient.invalidateQueries({ queryKey: [queryKeyPrefix, 'materials'] });
            void queryClient.invalidateQueries({ queryKey: ['products'] });
            onNotice({ message: 'Bahan disalin.', tone: 'success' });
            onClose();
        },
        onError: (error) => onNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const branchList = branches.data?.data ?? [];
    const sourceOptions = branchList.map((branch) => ({
        value: branch.id,
        label: branch.name,
    }));
    const targetOptions = copyTargetBranches(branchList, sourceBranchId).map((branch) => ({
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
            title={`Salin ${material.name}`}
            description="Pilih cabang sumber dan cabang tujuan bahan."
            footer={
                <>
                    <Button variant="secondary" disabled={copy.isPending} onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        loading={copy.isPending}
                        disabled={!sourceBranchId || !branchId}
                        onClick={() =>
                            copy.mutate({ source_branch_id: sourceBranchId, branch_id: branchId })
                        }
                    >
                        Salin bahan
                    </Button>
                </>
            }
        >
            <div className="space-y-4">
                <Select
                    label="Cabang sumber"
                    value={sourceBranchId}
                    onChange={(event) => {
                        const next = event.target.value;
                        setSourceBranchId(next);
                        if (branchId === next) {
                            setBranchId('');
                        }
                    }}
                >
                    <option value="">Pilih cabang sumber</option>
                    {sourceOptions.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
                <Select
                    label="Cabang tujuan"
                    value={branchId}
                    onChange={(event) => setBranchId(event.target.value)}
                >
                    <option value="">Pilih cabang tujuan</option>
                    {targetOptions.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </Select>
            </div>
        </Modal>
    );
}

export function OwnerUsersPage() {
    const { user: authUser } = useAuth();
    const queryClient = useQueryClient();
    const branches = useBranches();
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [role, setRole] = useState('');
    const [branch, setBranch] = useState('all');
    const [status, setStatus] = useState('');
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(
        null
    );
    const [resetTarget, setResetTarget] = useState<UserRecord | null>(null);
    const [revokeTarget, setRevokeTarget] = useState<UserRecord | null>(null);
    const [toggleTarget, setToggleTarget] = useState<UserRecord | null>(null);

    useEffect(() => {
        const timer = window.setTimeout(() => setSearch(searchInput.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const toggleStatus = useMutation({
        mutationFn: (id: string) => api.admin.toggleUser(id),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['owner', 'users'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setNotice({
                message: `Akun ${response.user.name} ${response.user.is_active ? 'diaktifkan' : 'dinonaktifkan'}.`,
                tone: 'success',
            });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const revokeSessions = useMutation({
        mutationFn: (id: string) => api.admin.revokeUserSessions(id),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['owner', 'users'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setRevokeTarget(null);
            setNotice({ message: response.message, tone: 'success' });
        },
        onError: (error) => {
            setRevokeTarget(null);
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    const fields: Array<CrudField<UserRecord>> = [
        { key: 'name', label: 'Nama', required: true },
        { key: 'username', label: 'Nama Pengguna', required: true },
        { key: 'email', label: 'Email', type: 'email', required: true },
        { key: 'password', label: 'Kata Sandi', type: 'password', required: true, hideOnEdit: true },
        {
            key: 'password_confirmation',
            label: 'Konfirmasi Kata Sandi',
            type: 'password',
            required: true,
            hideOnEdit: true,
        },
        { key: 'role', label: 'Peran', type: 'select', required: true, options: roleOptions },
        {
            key: 'branch_id',
            label: 'Cabang',
            type: 'select',
            options: (user) =>
                branchOptions(
                    (branches.data?.data ?? []).filter(
                        (branch) => branch.is_active || branch.id === user?.branch?.id
                    )
                ),
            getValue: (user) => user.branch?.id ?? '',
        },
        { key: 'phone', label: 'Telepon' },
        { key: 'address', label: 'Alamat' },
    ];

    return (
        <>
            <CrudPage
                pageResetKey={`${search}:${role}:${branch}:${status}`}
                eyebrow="Pemilik"
                title="Manajemen Pengguna"
                description="Akun staf, peran, dan penugasan cabang untuk semua cabang."
                queryKey={['owner', 'users', search, role, branch, status]}
                queryFn={({ page, sort, direction }) =>
                    api.users({
                        page,
                        search,
                        role,
                        branch_id: branch,
                        is_active: status === '' ? undefined : status,
                        sort,
                        direction,
                    })
                }
                summary={
                    <Card>
                        <CardBody>
                            <FilterGrid className="sm:grid-cols-2 lg:grid-cols-4">
                                <SearchInput
                                    label="Cari pengguna"
                                    type="search"
                                    placeholder="Nama, username, email, telepon"
                                    value={searchInput}
                                    onChange={(event) => setSearchInput(event.target.value)}
                                />
                                <Select
                                    label="Peran"
                                    value={role}
                                    onChange={(event) => setRole(event.target.value)}
                                >
                                    <option value="">Semua peran</option>
                                    {roleOptions.map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.label}
                                        </option>
                                    ))}
                                </Select>
                                <Select
                                    label="Cabang"
                                    value={branch}
                                    onChange={(event) => setBranch(event.target.value)}
                                >
                                    <option value="all">Semua cabang</option>
                                    {(branches.data?.data ?? []).map((item) => (
                                        <option key={item.id} value={item.id}>
                                            {item.name}
                                        </option>
                                    ))}
                                </Select>
                                <Select
                                    label="Status"
                                    value={status}
                                    onChange={(event) => setStatus(event.target.value)}
                                >
                                    <option value="">Semua</option>
                                    <option value="1">Aktif</option>
                                    <option value="0">Nonaktif</option>
                                </Select>
                            </FilterGrid>
                        </CardBody>
                    </Card>
                }
                columns={[
                    {
                        header: 'Nama',
                        sortKey: 'name',
                        cell: (user) => (
                            <div>
                                <span className="block font-medium break-words">{user.name}</span>
                                <span className="mt-1 block md:hidden">
                                    <span className="sr-only">Peran: </span>
                                    <RoleBadge role={user.role} />
                                </span>
                                {user.id === authUser?.id ? (
                                    <span className="text-on-surface-variant mt-1 block text-xs">
                                        Akun Anda — kelola dari Profil.
                                    </span>
                                ) : null}
                            </div>
                        ),
                    },
                    {
                        header: 'Nama Pengguna',
                        sortKey: 'username',
                        className: 'hidden md:table-cell',
                        cell: (user) => (
                            <span className="block max-w-[12rem] truncate" title={user.username}>
                                {user.username}
                            </span>
                        ),
                    },
                    {
                        header: 'Peran',
                        sortKey: 'role',
                        className: 'hidden md:table-cell',
                        cell: (user) => <RoleBadge role={user.role} />,
                    },
                    {
                        header: 'Telepon',
                        className: 'hidden lg:table-cell',
                        cell: (user) => user.phone ?? '-',
                    },
                    {
                        header: 'Status',
                        sortKey: 'is_active',
                        cell: (user) => (
                            <Badge tone={user.is_active ? 'success' : 'neutral'}>
                                {user.is_active ? 'Aktif' : 'Nonaktif'}
                            </Badge>
                        ),
                    },
                    {
                        header: 'Cabang',
                        sortKey: 'branch_id',
                        className: 'hidden md:table-cell min-w-44',
                        cell: (user) => (
                            <span
                                className="block max-w-[12rem] truncate"
                                title={user.branch?.name ?? 'Global'}
                            >
                                {user.branch?.name ?? 'Global'}
                            </span>
                        ),
                    },
                    {
                        header: 'Login Terakhir',
                        sortKey: 'last_login_at',
                        className: 'hidden xl:table-cell',
                        cell: (user) =>
                            user.last_login_at
                                ? formatLocalDateTime(user.last_login_at)
                                : 'Belum pernah',
                    },
                ]}
                fields={fields}
                rowLabel={(user) => user.name}
                create={(values) => api.admin.createUser(values)}
                update={(id, values) => api.admin.updateUser(id, values)}
                canEditRow={(user) => user.id !== authUser?.id}
                rowActions={(user): RowAction[] =>
                    user.id === authUser?.id
                        ? []
                        : [
                              activeToggleRowAction({
                                  active: user.is_active,
                                  pending:
                                      toggleStatus.isPending && toggleStatus.variables === user.id,
                                  ariaLabel: `${user.is_active ? 'Nonaktifkan' : 'Aktifkan'} ${user.name}`,
                                  onSelect: () => {
                                      if (user.is_active) {
                                          setToggleTarget(user);
                                      } else {
                                          toggleStatus.mutate(user.id);
                                      }
                                  },
                              }),
                              {
                                  key: 'reset-sandi',
                                  label: 'Reset Sandi',
                                  ariaLabel: `Reset sandi ${user.name}`,
                                  icon: KeyRound,
                                  onSelect: () => {
                                      setNotice(null);
                                      setResetTarget(user);
                                  },
                              },
                              {
                                  key: 'keluar-paksa',
                                  label: 'Keluar Paksa',
                                  ariaLabel: `Keluar paksa ${user.name}`,
                                  icon: LogOut,
                                  destructive: true,
                                  onSelect: () => {
                                      setNotice(null);
                                      setRevokeTarget(user);
                                  },
                              },
                          ]
                }
                createLabel="Tambah pengguna"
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
                confirmTitle={toggleTarget ? `Nonaktifkan ${toggleTarget.name}?` : 'Nonaktifkan pengguna?'}
                confirmDescription="Pengguna akan langsung kehilangan akses pada permintaan berikutnya dan tidak dapat masuk sampai diaktifkan kembali."
                ariaLabel={toggleTarget ? `Nonaktifkan ${toggleTarget.name}` : 'Nonaktifkan pengguna'}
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
            {resetTarget ? (
                <ResetUserPasswordModal
                    user={resetTarget}
                    open
                    onClose={() => setResetTarget(null)}
                    onSuccess={(message) => {
                        void queryClient.invalidateQueries({ queryKey: ['owner', 'users'] });
                        void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
                        setResetTarget(null);
                        setNotice({ message, tone: 'success' });
                    }}
                />
            ) : null}
            {revokeTarget ? (
                <ConfirmDialog
                    open
                    onClose={() => setRevokeTarget(null)}
                    onConfirm={() => revokeSessions.mutate(revokeTarget.id)}
                    title={`Keluarkan paksa ${revokeTarget.name}?`}
                    description="Pengguna akan dikeluarkan dari semua perangkat dan harus masuk kembali."
                    confirmLabel="Keluar Paksa"
                    loading={revokeSessions.isPending}
                />
            ) : null}
        </>
    );
}

export function BranchesPage() {
    const queryClient = useQueryClient();
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(
        null
    );
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [toggleTarget, setToggleTarget] = useState<Branch | null>(null);

    useEffect(() => {
        const timer = window.setTimeout(() => setSearch(searchInput.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const toggleBranch = useMutation({
        mutationFn: (id: string) => api.admin.toggleBranch(id),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['owner', 'branches'] });
            void queryClient.invalidateQueries({ queryKey: ['branches', 'selector'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setNotice({
                message: `${response.branch.name} ${response.branch.is_active ? 'diaktifkan' : 'dinonaktifkan'}.`,
                tone: 'success',
            });
        },
        onError: (error) => setNotice({ message: errorMessage(error), tone: 'error' }),
    });

    const invalidateBranchData = async () => {
        await Promise.all([
            queryClient.invalidateQueries({ queryKey: ['branches', 'selector'] }),
            queryClient.invalidateQueries({ queryKey: ['dashboard'] }),
        ]);
    };

    const fields: Array<CrudField<Branch>> = [
        { key: 'name', label: 'Nama', required: true },
        { key: 'code', label: 'Kode' },
        { key: 'phone', label: 'Telepon' },
        { key: 'address', label: 'Alamat' },
        {
            key: 'reseller_discount_percent',
            label: 'Diskon Reseller (%)',
            type: 'number',
            defaultValue: 0,
            min: 0,
            max: 100,
            step: '0.01',
            getValue: (branch) => branch.reseller_discount_percent,
        },
        {
            key: 'min_dp_percent',
            label: 'Minimal DP (%)',
            type: 'number',
            defaultValue: 70,
            min: 0,
            max: 100,
            step: '0.01',
            getValue: (branch) => branch.min_dp_percent,
        },
        {
            key: 'priority_high_fee_type',
            label: 'Tipe Biaya Tinggi',
            type: 'select',
            options: priorityFeeTypeOptions,
            defaultValue: 'percent',
            getValue: (branch) => branch.priority_high_fee_type,
        },
        {
            key: 'priority_high_fee_value',
            label: 'Nilai Biaya Tinggi',
            type: 'number',
            defaultValue: 0,
            min: 0,
            step: '0.01',
            getValue: (branch) => branch.priority_high_fee_value,
        },
        {
            key: 'priority_urgent_fee_type',
            label: 'Tipe Biaya Urgent',
            type: 'select',
            options: priorityFeeTypeOptions,
            defaultValue: 'percent',
            getValue: (branch) => branch.priority_urgent_fee_type,
        },
        {
            key: 'priority_urgent_fee_value',
            label: 'Nilai Biaya Urgent',
            type: 'number',
            defaultValue: 0,
            min: 0,
            step: '0.01',
            getValue: (branch) => branch.priority_urgent_fee_value,
        },
        {
            key: 'receipt_paper_width',
            label: 'Lebar Kertas Nota',
            type: 'select',
            options: receiptPaperWidthOptions,
            defaultValue: '80mm',
            section: 'Pengaturan Nota',
            getValue: (branch) => branch.receipt_settings?.paper_width ?? '80mm',
        },
        {
            key: 'receipt_header_note',
            label: 'Catatan Header',
            type: 'text',
            section: 'Pengaturan Nota',
            placeholder: 'Contoh: WA CS 0812-3456-7890 / jam operasional',
            getValue: (branch) => branch.receipt_settings?.header_note ?? '',
        },
        {
            key: 'receipt_payment_info',
            label: 'Informasi Pembayaran',
            type: 'textarea',
            section: 'Pengaturan Nota',
            placeholder: 'Contoh: Transfer BCA 123456789 a.n. Alja Digital Printing',
            getValue: (branch) => branch.receipt_settings?.payment_info ?? '',
        },
        {
            key: 'receipt_terms',
            label: 'Syarat & Ketentuan',
            type: 'textarea',
            section: 'Pengaturan Nota',
            placeholder: formatTermsText(DEFAULT_RECEIPT_SETTINGS.terms),
            hint: 'Satu baris per syarat. Kosongkan untuk memakai teks bawaan.',
            getValue: (branch) =>
                branch.receipt_settings?.has_custom_terms
                    ? formatTermsText(branch.receipt_settings.terms)
                    : '',
        },
        {
            key: 'receipt_footer',
            label: 'Footer Nota',
            type: 'text',
            section: 'Pengaturan Nota',
            placeholder: DEFAULT_RECEIPT_SETTINGS.footer,
            getValue: (branch) =>
                branch.receipt_settings?.has_custom_footer
                    ? branch.receipt_settings.footer
                    : '',
        },
    ];

    return (
        <>
            <CrudPage
                eyebrow="Administrasi"
                title="Manajemen Cabang"
                description="Data cabang, detail kontak, diskon reseller, dan status aktif."
                pageResetKey={search}
                queryKey={['owner', 'branches', search]}
                queryFn={({ page, sort, direction }) =>
                    api.branches({ search, page, sort, direction })
                }
                summary={
                    <Card>
                        <CardBody>
                            <FilterBar>
                                <SearchInput
                                    label="Cari cabang"
                                    type="search"
                                    placeholder="Nama atau kode cabang"
                                    value={searchInput}
                                    onChange={(event) => setSearchInput(event.target.value)}
                                />
                            </FilterBar>
                        </CardBody>
                    </Card>
                }
                columns={[
                    {
                        header: 'Nama',
                        sortKey: 'name',
                        cell: (branch) => (
                            <span className="block font-medium break-words">{branch.name}</span>
                        ),
                    },
                    { header: 'Kode', sortKey: 'code', className: 'hidden md:table-cell', cell: (branch) => branch.code ?? '-' },
                    { header: 'Telepon', sortKey: 'phone', className: 'hidden md:table-cell', cell: (branch) => branch.phone ?? '-' },
                    {
                        header: 'Alamat',
                        className: 'hidden xl:table-cell',
                        cell: (branch) => branch.address ?? '-',
                    },
                    {
                        header: 'Diskon Reseller',
                        sortKey: 'reseller_discount_percent',
                        className: 'hidden text-right tabular-nums whitespace-nowrap md:table-cell',
                        cell: (branch) => `${Number(branch.reseller_discount_percent)}%`,
                    },
                    {
                        header: 'Minimal DP',
                        className: 'hidden md:table-cell',
                        cell: (branch) => `${Number(branch.min_dp_percent)}%`,
                    },
                    {
                        header: 'Biaya Prioritas',
                        className: 'hidden whitespace-nowrap lg:table-cell',
                        cell: (branch) => (
                            <span className="text-sm">
                                Tinggi{' '}
                                {priorityFeeText(
                                    branch.priority_high_fee_type,
                                    branch.priority_high_fee_value
                                )}{' '}
                                · Urgent{' '}
                                {priorityFeeText(
                                    branch.priority_urgent_fee_type,
                                    branch.priority_urgent_fee_value
                                )}
                            </span>
                        ),
                    },
                    {
                        header: 'Status',
                        sortKey: 'is_active',
                        cell: (branch) => (
                            <Badge tone={branch.is_active ? 'success' : 'neutral'}>
                                {branch.is_active ? 'Aktif' : 'Nonaktif'}
                            </Badge>
                        ),
                    },
                ]}
                fields={fields}
                rowLabel={(branch) => branch.name}
                create={async (values) => {
                    const result = await api.admin.createBranch(branchPayload(values));
                    await invalidateBranchData();
                    return result;
                }}
                update={async (id, values) => {
                    const result = await api.admin.updateBranch(id, branchPayload(values));
                    await invalidateBranchData();
                    return result;
                }}
                rowActions={(branch) => [
                    activeToggleRowAction({
                        active: branch.is_active,
                        pending: toggleBranch.isPending && toggleBranch.variables === branch.id,
                        ariaLabel: `${branch.is_active ? 'Nonaktifkan' : 'Aktifkan'} ${branch.name}`,
                        onSelect: () => {
                            if (branch.is_active) {
                                setToggleTarget(branch);
                            } else {
                                toggleBranch.mutate(branch.id);
                            }
                        },
                    }),
                ]}
                createLabel="Tambah cabang"
                notice={notice}
                onNoticeChange={setNotice}
            />
            <ActiveToggleButton
                hideTrigger
                active={toggleTarget?.is_active ?? false}
                pending={
                    toggleTarget !== null &&
                    toggleBranch.isPending &&
                    toggleBranch.variables === toggleTarget.id
                }
                confirmTitle={
                    toggleTarget ? `Nonaktifkan cabang ${toggleTarget.name}?` : 'Nonaktifkan cabang?'
                }
                confirmDescription="Semua staf cabang ini akan langsung kehilangan akses pada permintaan berikutnya sampai cabang diaktifkan kembali."
                ariaLabel={toggleTarget ? `Nonaktifkan ${toggleTarget.name}` : 'Nonaktifkan cabang'}
                confirmOpen={toggleTarget !== null}
                onConfirmOpenChange={(open) => {
                    if (!open) {
                        setToggleTarget(null);
                    }
                }}
                onClick={() => {
                    if (toggleTarget) {
                        toggleBranch.mutate(toggleTarget.id);
                    }
                }}
            />
        </>
    );
}

export function OwnerMaterialsPage() {
    const queryClient = useQueryClient();
    const categories = useQuery({
        queryKey: ['categories'],
        queryFn: () => fetchAllCategories(),
    });
    const branches = useBranches();
    const filterDefaults = initialMaterialFiltersFromWindow();
    const [searchInput, setSearchInput] = useState('');
    const debouncedSearch = useDebouncedValue(searchInput, 300);
    const [categoryId, setCategoryId] = useState('');
    const [status, setStatus] = useState(filterDefaults.status);
    const [branch, setBranch] = useState('all');
    const [lowStock, setLowStock] = useState(filterDefaults.lowStock);
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(
        null
    );
    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [bulkOpen, setBulkOpen] = useState(false);
    const [priceTarget, setPriceTarget] = useState<Material | null>(null);
    const [copyTarget, setCopyTarget] = useState<Material | null>(null);
    const [restockTarget, setRestockTarget] = useState<Material | null>(null);
    const [adjustTarget, setAdjustTarget] = useState<Material | null>(null);
    const materialToggle = useMaterialActiveToggleController();
    const categoryOptions = (categories.data ?? []).map((category) => ({
        value: category.id,
        label: category.name,
    }));
    const fields = materialFields(categoryOptions);
    const filterState: MaterialFilterState = {
        search: debouncedSearch,
        categoryId,
        status,
        branch,
        lowStock,
    };
    const filterParams = materialFilterParams(filterState, true);
    const filtersSignature = JSON.stringify(filterParams);

    const renderStocks = (material: Material) =>
        material.stocks.length === 0 ? (
            '-'
        ) : (
            <ul className="min-w-[9rem] space-y-2">
                {material.stocks.map((stock) => (
                    <li key={stock.branch_id}>
                        <span className="block font-medium">
                            {stock.branch_name ?? '-'}
                        </span>
                        <span className="block tabular-nums">
                            {quantityWithUnit(stock.current_stock, material.unit)}
                        </span>
                        {stock.price !== null || stock.cost !== null ? (
                            <div className="mt-1 space-y-0.5 text-xs tabular-nums">
                                {stock.price !== null ? (
                                    <span className="block">Harga: {formatMoney(stock.price)}</span>
                                ) : null}
                                {stock.cost !== null ? (
                                    <span className="block">Biaya: {formatMoney(stock.cost)}</span>
                                ) : null}
                                <Badge tone="neutral" className="mt-1">
                                    Override
                                </Badge>
                            </div>
                        ) : null}
                        <div className="mt-1 flex flex-wrap items-center gap-2">
                            <Badge tone={stock.is_active ? 'success' : 'danger'}>
                                {stock.is_active ? 'Aktif' : 'Nonaktif'}
                            </Badge>
                            <MaterialActiveToggle
                                scope="branch"
                                materialId={material.id}
                                isActive={stock.is_active}
                                branchId={stock.branch_id}
                                branchName={stock.branch_name ?? 'cabang'}
                                materialName={material.name}
                            />
                        </div>
                        <div className="text-on-surface-variant flex flex-wrap items-center gap-1 text-xs">
                            <span>min</span>
                            <MinimumStockInline
                                materialId={material.id}
                                branchId={stock.branch_id}
                                label={stock.branch_name ?? 'cabang'}
                                value={stock.min_stock}
                                unit={material.unit}
                            />
                        </div>
                        {stock.is_low_stock ? (
                            <span className="block font-semibold text-warning">
                                menipis
                            </span>
                        ) : null}
                    </li>
                ))}
            </ul>
        );

    return (
        <CrudPage
            eyebrow="Administrasi"
            title="Bahan & Stok"
            description="Bahan global, stok per cabang, dan harga."
            pageResetKey={filtersSignature}
            selectable
            selectedIds={selectedIds}
            onSelectionChange={setSelectedIds}
            queryKey={['owner', 'materials', filtersSignature]}
            queryFn={({ page, sort, direction }) =>
                api.materials({
                    page,
                    ...filterParams,
                    sort,
                    direction,
                })
            }
            toolbar={
                <Card>
                    <CardBody>
                        <FilterBar
                            actions={
                                <>
                                    <Link
                                        to="/owner/inventory-valuation"
                                        className="text-primary focus-visible:ring-focus-ring focus-visible:ring-offset-surface inline-flex items-center gap-1.5 rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                                    >
                                        Valuasi Stok
                                        <ArrowRight className="h-4 w-4" aria-hidden="true" />
                                    </Link>
                                    <span className="text-on-surface-variant text-xs">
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
                                </>
                            }
                        >
                            <div className="w-full min-w-0 sm:max-w-xs">
                                <SearchInput
                                    label="Cari"
                                    type="search"
                                    placeholder="Cari bahan"
                                    value={searchInput}
                                    onChange={(event) => setSearchInput(event.target.value)}
                                />
                            </div>
                            <div className="w-full sm:w-48">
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
                            <div className="w-full sm:w-40">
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
                            <div className="w-full sm:w-48">
                                <Select
                                    label="Cabang"
                                    value={branch}
                                    onChange={(event) => setBranch(event.target.value)}
                                >
                                    <option value="all">Semua cabang</option>
                                    {(branches.data?.data ?? []).map((item) => (
                                        <option key={item.id} value={item.id}>
                                            {item.name}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                            <FilterCheck>
                                <Checkbox
                                    label="Hanya stok minimum"
                                    checked={lowStock}
                                    onChange={(event) => setLowStock(event.target.checked)}
                                />
                            </FilterCheck>
                        </FilterBar>
                    </CardBody>
                </Card>
            }
            columns={[
                { header: 'Bahan', sortKey: 'name', cell: (material) => {
                    const note = costNote(material.cost, material.price);

                    return (
                        <div>
                            <span
                                className="block font-medium break-words"
                                title={material.name}
                            >
                                {material.name}
                            </span>
                            <Badge
                                tone={material.is_active ? 'success' : 'danger'}
                                className="mt-1"
                            >
                                {material.is_active ? 'Aktif' : 'Nonaktif'}
                            </Badge>
                            {material.category && !material.category.is_active ? (
                                <Badge tone="warning" className="mt-1">
                                    Kategori nonaktif
                                </Badge>
                            ) : null}
                            <p className="text-on-surface-variant text-xs">
                                {[material.type, material.dimensions, unitLabel(material.unit)]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                            {note ? (
                                <p className="mt-1 text-xs text-warning lg:hidden">
                                    {note}
                                </p>
                            ) : null}
                            <div className="mt-2 sm:hidden">{renderStocks(material)}</div>
                        </div>
                    );
                } },
                { header: 'Kategori', className: 'hidden sm:table-cell', cell: (material) => material.category?.name ?? '-' },
                {
                    header: 'Stok per cabang',
                    className: 'hidden sm:table-cell',
                    cell: (material) => renderStocks(material),
                },
                {
                    header: 'Biaya',
                    sortKey: 'cost',
                    className: 'hidden text-right tabular-nums lg:table-cell',
                    cell: (material) => {
                        const note = costNote(material.cost, material.price);

                        return (
                            <div>
                                {formatMoney(material.cost)}
                                {note ? (
                                    <p className="mt-1 text-xs text-warning">
                                        {note}
                                    </p>
                                ) : null}
                            </div>
                        );
                    },
                },
                { header: 'Harga', sortKey: 'price', className: 'hidden text-right tabular-nums whitespace-nowrap lg:table-cell', cell: (material) => formatMoney(material.price) },
            ]}
            fields={fields}
            rowLabel={(material) => material.name}
            notice={notice}
            onNoticeChange={setNotice}
            create={async (values) => {
                const result = await api.admin.createMaterial(materialPayload(values));
                await queryClient.invalidateQueries({ queryKey: ['materials'] });
                await queryClient.invalidateQueries({ queryKey: ['owner', 'materials'] });
                return result;
            }}
            update={async (id, values) => {
                const result = await api.admin.updateMaterial(id, materialPayload(values));
                await queryClient.invalidateQueries({ queryKey: ['materials'] });
                await queryClient.invalidateQueries({ queryKey: ['owner', 'materials'] });
                return result;
            }}
            rowActions={(material) => [
                {
                    key: 'atur-harga',
                    label: 'Atur harga',
                    ariaLabel: `Atur harga ${material.name}`,
                    icon: Tag,
                    onSelect: () => {
                        setNotice(null);
                        setPriceTarget(material);
                    },
                },
                {
                    key: 'salin',
                    label: 'Salin',
                    ariaLabel: `Salin ${material.name}`,
                    icon: Copy,
                    onSelect: () => {
                        setNotice(null);
                        setCopyTarget(material);
                    },
                },
                materialActiveToggleListRowAction(materialToggle, {
                    materialId: material.id,
                    materialName: material.name,
                    isActive: material.is_active,
                    scope: 'global',
                }),
                restockMaterialRowAction({
                    materialName: material.name,
                    onSelect: () => setRestockTarget(material),
                }),
                adjustMaterialRowAction({
                    materialName: material.name,
                    onSelect: () => setAdjustTarget(material),
                }),
            ]}
            createLabel="Tambah bahan"
            footer={
                <>
                    {materialToggle.dialog}
                    {restockTarget ? (
                        <RestockMaterialButton
                            material={restockTarget}
                            hideTrigger
                            open
                            onOpenChange={(open) => {
                                if (!open) {
                                    setRestockTarget(null);
                                }
                            }}
                        />
                    ) : null}
                    {adjustTarget ? (
                        <AdjustMaterialModal
                            material={adjustTarget}
                            hideTrigger
                            open
                            onOpenChange={(open) => {
                                if (!open) {
                                    setAdjustTarget(null);
                                }
                            }}
                        />
                    ) : null}
                    {priceTarget ? (
                        <MaterialBranchPriceModal
                            material={priceTarget}
                            branches={branches.data?.data ?? []}
                            queryKeyPrefix="owner"
                            onClose={() => setPriceTarget(null)}
                            onNotice={setNotice}
                        />
                    ) : null}
                    {copyTarget ? (
                        <CopyMaterialModal
                            material={copyTarget}
                            queryKeyPrefix="owner"
                            onClose={() => setCopyTarget(null)}
                            onNotice={setNotice}
                        />
                    ) : null}
                    {bulkOpen ? (
                        <BulkPriceUpdateModal
                            targetType="materials"
                            ids={selectedIds}
                            isOwner
                            onClose={() => setBulkOpen(false)}
                            onDone={() => {
                                void invalidateBulkPriceQueries(
                                    queryClient,
                                    'materials',
                                    'owner'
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
        />
    );
}

export function OwnerCategoriesPage() {
    return <CategoriesPage eyebrow="Administrasi" queryKeyPrefix="owner" />;
}

export function OwnerProductsPage() {
    return <ProductsPage eyebrow="Administrasi" queryKeyPrefix="owner" />;
}

export function OwnerAttributesPage() {
    return <AttributesPage eyebrow="Administrasi" queryKeyPrefix="owner" />;
}
