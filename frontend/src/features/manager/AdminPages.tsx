import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowRight } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Link } from 'react-router';

import { api } from '../../api/queries';
import type { Material, UserRecord } from '../../api/types';
import { useAuth } from '../../auth/useAuth';
import { ActiveToggleButton } from '../../components/admin/ActiveToggleButton';
import { CrudPage, type CrudField } from '../../components/admin/CrudPage';
import { ResetUserPasswordModal } from '../../components/admin/ResetUserPasswordModal';
import { PageBanner } from '../../components/PageBanner';
import { RoleBadge } from '../../components/RoleBadge';
import { AttributesPage } from '../catalog/AttributesPage';
import { CategoriesPage } from '../catalog/CategoriesPage';
import { ProductsPage } from '../catalog/ProductsPage';
import {
    BulkPriceUpdateModal,
    invalidateBulkPriceQueries,
} from '../catalog/BulkPriceUpdateModal';
import { AdjustMaterialModal } from '../catalog/AdjustMaterialModal';
import { GlobalMaterialAdoptionModal } from '../catalog/GlobalMaterialAdoptionModal';
import { MaterialActiveToggle } from '../catalog/MaterialActiveToggle';
import { MinimumStockInline } from '../catalog/MinimumStockInline';
import { RestockMaterialButton } from '../catalog/RestockMaterialButton';
import {
    MaterialBranchPriceModal,
    initialMaterialFiltersFromWindow,
    materialFields,
    materialFilterParams,
    materialPayload,
    type MaterialFilterState,
} from '../owner/AdminPages';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { ConfirmDialog } from '../../components/ui/ConfirmDialog';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { StatCard } from '../../components/ui/StatCard';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { costNote } from '../../lib/costNote';
import { roleLabel } from '../../lib/labels';
import { formatDate, formatLocalDateTime } from '../../lib/dates';
import { errorMessage } from '../../lib/errors';
import { formatMoney } from '../../lib/money';
import { ledgerQuantity, quantityWithUnit, unitLabel } from '../../lib/units';

const managerRoleOptions = [
    { value: 'cashier', label: roleLabel('cashier') },
    { value: 'designer', label: roleLabel('designer') },
    { value: 'production', label: roleLabel('production') },
];

export function ManagerUsersPage() {
    const { user: authUser } = useAuth();
    const queryClient = useQueryClient();
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [role, setRole] = useState('');
    const [status, setStatus] = useState('');
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(
        null
    );
    const [resetTarget, setResetTarget] = useState<UserRecord | null>(null);
    const [revokeTarget, setRevokeTarget] = useState<UserRecord | null>(null);

    useEffect(() => {
        const timer = window.setTimeout(() => setSearch(searchInput.trim()), 300);

        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const toggleStatus = useMutation({
        mutationFn: (id: string) => api.admin.toggleUser(id),
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['manager', 'users'] });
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
            void queryClient.invalidateQueries({ queryKey: ['manager', 'users'] });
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
        { key: 'email', label: 'Email', type: 'email' },
        { key: 'password', label: 'Kata Sandi', type: 'password', hideOnEdit: true },
        { key: 'password_confirmation', label: 'Konfirmasi Kata Sandi', type: 'password', hideOnEdit: true },
        {
            key: 'role',
            label: 'Peran',
            type: 'select',
            options: managerRoleOptions,
        },
        { key: 'phone', label: 'Telepon' },
        { key: 'address', label: 'Alamat' },
    ];

    return (
        <>
            <CrudPage
                pageResetKey={`${search}:${role}:${status}`}
                eyebrow="Administrasi"
                title="Manajemen Pengguna"
                description="Akun staf cabang dan penugasan peran."
                queryKey={['manager', 'users', search, role, status]}
                queryFn={({ page, sort, direction }) =>
                    api.users({
                        page,
                        search,
                        role,
                        is_active: status === '' ? undefined : status,
                        sort,
                        direction,
                    })
                }
                summary={
                    <Card>
                        <CardBody>
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                <Input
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
                                    {managerRoleOptions.map((option) => (
                                        <option key={option.value} value={option.value}>
                                            {option.label}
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
                            </div>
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
                                    <span className="text-light-muted mt-1 block text-xs dark:text-gray-400">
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
                        header: 'Status',
                        sortKey: 'is_active',
                        cell: (user) => (
                            <Badge tone={user.is_active ? 'success' : 'neutral'}>
                                {user.is_active ? 'Aktif' : 'Nonaktif'}
                            </Badge>
                        ),
                    },
                    {
                        header: 'Login Terakhir',
                        sortKey: 'last_login_at',
                        className: 'hidden lg:table-cell',
                        cell: (user) =>
                            user.last_login_at
                                ? formatLocalDateTime(user.last_login_at)
                                : 'Belum pernah',
                    },
                ]}
                fields={fields}
                rowLabel={(user) => user.name}
                canEditRow={(user) => user.id !== authUser?.id}
                create={(values) =>
                    api.admin.createUser({ ...values, branch_id: authUser?.branch?.id })
                }
                update={(id, values) =>
                    api.admin.updateUser(id, { ...values, branch_id: authUser?.branch?.id })
                }
                rowActions={(user) =>
                    user.id === authUser?.id ? null : (
                        <>
                            <ActiveToggleButton
                                active={user.is_active}
                                pending={
                                    toggleStatus.isPending && toggleStatus.variables === user.id
                                }
                                confirmTitle={`Nonaktifkan ${user.name}?`}
                                confirmDescription="Pengguna akan langsung kehilangan akses pada permintaan berikutnya dan tidak dapat masuk sampai diaktifkan kembali."
                                ariaLabel={`${user.is_active ? 'Nonaktifkan' : 'Aktifkan'} ${user.name}`}
                                onClick={() => toggleStatus.mutate(user.id)}
                            />
                            <Button
                                size="sm"
                                variant="secondary"
                                aria-label={`Reset sandi ${user.name}`}
                                onClick={() => {
                                    setNotice(null);
                                    setResetTarget(user);
                                }}
                            >
                                Reset Sandi
                            </Button>
                            <Button
                                size="sm"
                                variant="secondary"
                                aria-label={`Keluar paksa ${user.name}`}
                                onClick={() => {
                                    setNotice(null);
                                    setRevokeTarget(user);
                                }}
                            >
                                Keluar Paksa
                            </Button>
                        </>
                    )
                }
                createLabel="Tambah akun staf"
                notice={notice}
                onNoticeChange={setNotice}
            />
            {resetTarget ? (
                <ResetUserPasswordModal
                    user={resetTarget}
                    open
                    onClose={() => setResetTarget(null)}
                    onSuccess={(message) => {
                        void queryClient.invalidateQueries({ queryKey: ['manager', 'users'] });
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

export function ManagerMaterialsPage() {
    const { user: authUser } = useAuth();
    const queryClient = useQueryClient();
    const categories = useQuery({ queryKey: ['categories'], queryFn: () => api.categories() });
    const filterDefaults = initialMaterialFiltersFromWindow();
    const [searchInput, setSearchInput] = useState('');
    const debouncedSearch = useDebouncedValue(searchInput, 300);
    const [categoryId, setCategoryId] = useState('');
    const [status, setStatus] = useState(filterDefaults.status);
    const [lowStock, setLowStock] = useState(filterDefaults.lowStock);
    const [notice, setNotice] = useState<{ message: string; tone: 'success' | 'error' } | null>(
        null
    );
    const [selectedIds, setSelectedIds] = useState<string[]>([]);
    const [bulkOpen, setBulkOpen] = useState(false);
    const [priceTarget, setPriceTarget] = useState<Material | null>(null);
    const [globalOpen, setGlobalOpen] = useState(false);
    const materialCount = useQuery({
        queryKey: ['manager', 'materials', 'count'],
        queryFn: () => api.materials({ page: 1, per_page: 1 }),
    });
    const ledgers = useQuery({
        queryKey: ['manager', 'materials', 'ledgers'],
        queryFn: () => api.stockLedgers({ page: 1 }),
    });

    const options = (categories.data?.data ?? []).map((category) => ({
        value: category.id,
        label: category.name,
    }));
    const fields = materialFields(options);
    const filterState: MaterialFilterState = {
        search: debouncedSearch,
        categoryId,
        status,
        branch: 'all',
        lowStock,
    };
    const filterParams = materialFilterParams(filterState, false);
    const filtersSignature = JSON.stringify(filterParams);

    const ledgerRows = ledgers.data?.data ?? [];

    return (
        <CrudPage
            eyebrow="Manajer Cabang"
            title="Bahan & Stok"
            description="Tingkat stok cabang, penambahan stok, dan aktivasi."
            pageResetKey={filtersSignature}
            selectable
            selectedIds={selectedIds}
            onSelectionChange={setSelectedIds}
            queryKey={['manager', 'materials', filtersSignature]}
            queryFn={({ page, sort, direction }) =>
                api.materials({
                    page,
                    ...filterParams,
                    sort,
                    direction,
                })
            }
            summary={
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <StatCard
                        label="Bahan Aktif"
                        value={
                            materialCount.isSuccess
                                ? String(materialCount.data.available_total ?? 0)
                                : '—'
                        }
                    />
                    <StatCard
                        label="Kategori"
                        value={categories.isSuccess ? String(categories.data.data.length) : '—'}
                    />
                </div>
            }
            toolbar={
                <Card>
                    <CardBody>
                        <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                            <div className="w-full min-w-0 sm:max-w-xs">
                                <Input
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
                                    {options.map((option) => (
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
                            <div className="flex min-h-10 items-center sm:pb-1">
                                <Checkbox
                                    label="Hanya stok minimum"
                                    checked={lowStock}
                                    onChange={(event) => setLowStock(event.target.checked)}
                                />
                            </div>
                            <div className="flex flex-wrap items-center gap-3 sm:ml-auto">
                                <Link
                                    to="/manager/inventory-valuation"
                                    className="text-brand-fill-hover dark:text-brand-primary-light focus-visible:ring-brand-fill inline-flex items-center gap-1.5 rounded-sm text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:outline-none"
                                >
                                    Valuasi Stok
                                    <ArrowRight className="h-4 w-4" aria-hidden="true" />
                                </Link>
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    onClick={() => {
                                        setNotice(null);
                                        setGlobalOpen(true);
                                    }}
                                >
                                    Aktifkan Bahan Global
                                </Button>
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
                    </CardBody>
                </Card>
            }
            rowClassName={(material) =>
                material.is_low_stock === true
                    ? 'bg-amber-50/60 dark:bg-amber-500/10'
                    : undefined
            }
            columns={[
                {
                    header: 'Bahan',
                    sortKey: 'name',
                    cell: (material) => {
                        const note = costNote(material.cost, material.price);

                        return (
                            <div>
                                <span className="block font-medium">{material.name}</span>
                                {material.is_active === false ? (
                                    <Badge tone="danger" className="mt-1">
                                        Nonaktif
                                    </Badge>
                                ) : null}
                                {material.category && !material.category.is_active ? (
                                    <Badge tone="warning" className="mt-1">
                                        Kategori nonaktif
                                    </Badge>
                                ) : null}
                                <p className="text-light-muted text-xs dark:text-gray-400">
                                    {[material.type, material.dimensions, unitLabel(material.unit)]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                                {note ? (
                                    <p className="mt-1 text-xs text-amber-700 dark:text-amber-300 lg:hidden">
                                        {note}
                                    </p>
                                ) : null}
                                {material.stocks[0]?.is_active === false ? (
                                    <span className="mt-1 block sm:hidden">
                                        <Badge tone="danger">Nonaktif di cabang</Badge>
                                    </span>
                                ) : null}
                                <div className="text-light-muted mt-1 flex flex-wrap items-center gap-1 text-xs dark:text-gray-400 sm:hidden">
                                    <span className="text-light-muted text-xs dark:text-gray-400">
                                        Min
                                    </span>
                                    <MinimumStockInline
                                        materialId={material.id}
                                        label="cabang ini"
                                        value={material.min_stock ?? '0'}
                                        unit={material.unit}
                                    />
                                </div>
                                {material.is_low_stock === true ? (
                                    <span className="mt-1 block sm:hidden">
                                        <Badge tone="warning">Menipis</Badge>
                                    </span>
                                ) : null}
                            </div>
                        );
                    },
                },
                { header: 'Kategori', className: 'hidden sm:table-cell', cell: (material) => material.category?.name ?? '-' },
                {
                    header: 'Stok',
                    className: 'text-right tabular-nums whitespace-nowrap',
                    cell: (material) => quantityWithUnit(material.current_stock, material.unit),
                },
                {
                    header: 'Minimum',
                    className: 'hidden text-right tabular-nums whitespace-nowrap sm:table-cell',
                    cell: (material) => (
                        <MinimumStockInline
                            materialId={material.id}
                            label="cabang ini"
                            value={material.min_stock ?? '0'}
                            unit={material.unit}
                        />
                    ),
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
                                    <p className="mt-1 text-xs text-amber-700 dark:text-amber-300">
                                        {note}
                                    </p>
                                ) : null}
                            </div>
                        );
                    },
                },
                {
                    header: 'Harga',
                    sortKey: 'price',
                    className: 'hidden text-right tabular-nums whitespace-nowrap lg:table-cell',
                    cell: (material) => formatMoney(material.price),
                },
                {
                    header: 'Status',
                    className: 'hidden sm:table-cell',
                    cell: (material) =>
                        material.is_active === false ||
                        (material.stocks.length > 0 &&
                            material.stocks[0].is_active === false) ? (
                            <Badge tone="danger">Nonaktif</Badge>
                        ) : material.is_low_stock === null ? (
                            '-'
                        ) : material.is_low_stock ? (
                            <Badge tone="warning">Menipis</Badge>
                        ) : (
                            <Badge tone="success">Tersedia</Badge>
                        ),
                },
            ]}
            fields={fields}
            rowLabel={(material) => material.name}
            notice={notice}
            onNoticeChange={setNotice}
            create={async (values) => {
                const result = await api.admin.createMaterial(materialPayload(values));
                await queryClient.invalidateQueries({ queryKey: ['materials'] });
                await queryClient.invalidateQueries({ queryKey: ['manager', 'materials'] });
                return result;
            }}
            rowActions={(material) => (
                <>
                    <Button
                        size="sm"
                        variant="secondary"
                        aria-label={`Atur harga ${material.name}`}
                        onClick={() => {
                            setNotice(null);
                            setPriceTarget(material);
                        }}
                    >
                        Atur harga
                    </Button>
                    {material.stocks.length > 0 ? (
                        <MaterialActiveToggle
                            scope="branch"
                            materialId={material.id}
                            isActive={material.stocks[0].is_active}
                            branchId={material.stocks[0].branch_id}
                            branchName={material.stocks[0].branch_name ?? 'cabang ini'}
                            materialName={material.name}
                        />
                    ) : null}
                    <RestockMaterialButton material={material} />
                    <AdjustMaterialModal material={material} />
                </>
            )}
            createLabel="Tambah bahan"
            footer={
                <>
                    <Card>
                        <CardHeader>
                            <h2 className="font-semibold">Pergerakan stok terbaru</h2>
                        </CardHeader>
                        <CardBody>
                            {ledgers.isLoading ? (
                                <div role="status" className="flex items-center justify-center py-6">
                                    <Spinner className="text-brand-primary h-5 w-5" />
                                </div>
                            ) : ledgers.isError ? (
                                <EmptyState
                                    title="Pergerakan stok gagal dimuat"
                                    description="Periksa koneksi lalu coba lagi."
                                    action={
                                        <Button variant="secondary" onClick={() => ledgers.refetch()}>
                                            Coba lagi
                                        </Button>
                                    }
                                />
                            ) : (
                                <Table ariaLabel="Pergerakan stok terbaru">
                                    <TableHead>
                                        <TableRow>
                                            <TableHeaderCell>Tanggal</TableHeaderCell>
                                            <TableHeaderCell>Bahan</TableHeaderCell>
                                            <TableHeaderCell className="hidden sm:table-cell">Ditambahkan</TableHeaderCell>
                                            <TableHeaderCell>Digunakan</TableHeaderCell>
                                            <TableHeaderCell>Tersisa</TableHeaderCell>
                                        </TableRow>
                                    </TableHead>
                                    <TableBody>
                                        {ledgerRows.length === 0 ? (
                                            <TableEmpty colSpan={5}>
                                                Belum ada pergerakan stok.
                                            </TableEmpty>
                                        ) : (
                                            ledgerRows.map((ledger) => (
                                                <TableRow key={ledger.id}>
                                                    <TableCell className="whitespace-nowrap">
                                                        {formatDate(ledger.logged_at)}
                                                    </TableCell>
                                                    <TableCell>{ledger.material?.name ?? '-'}</TableCell>
                                                    <TableCell className="hidden sm:table-cell">{ledgerQuantity(ledger.added_stock, ledger.material?.unit)}</TableCell>
                                                    <TableCell>{ledgerQuantity(ledger.used_stock, ledger.material?.unit)}</TableCell>
                                                    <TableCell>{quantityWithUnit(ledger.remaining_stock, ledger.material?.unit)}</TableCell>
                                                </TableRow>
                                            ))
                                        )}
                                    </TableBody>
                                </Table>
                            )}
                        </CardBody>
                    </Card>
                    {priceTarget ? (
                        <MaterialBranchPriceModal
                            material={priceTarget}
                            fixedBranchId={authUser?.branch?.id ?? ''}
                            queryKeyPrefix="manager"
                            onClose={() => setPriceTarget(null)}
                            onNotice={setNotice}
                        />
                    ) : null}
                    {globalOpen ? (
                        <GlobalMaterialAdoptionModal
                            onClose={() => setGlobalOpen(false)}
                            onNotice={setNotice}
                        />
                    ) : null}
                    {bulkOpen ? (
                        <BulkPriceUpdateModal
                            targetType="materials"
                            ids={selectedIds}
                            isOwner={false}
                            defaultBranchId={authUser?.branch?.id ?? ''}
                            onClose={() => setBulkOpen(false)}
                            onDone={() => {
                                void invalidateBulkPriceQueries(
                                    queryClient,
                                    'materials',
                                    'manager'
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

export function ManagerCategoriesPage() {
    return <CategoriesPage eyebrow="Konfigurasi" queryKeyPrefix="manager" readOnly />;
}

export function ManagerFinishingPage() {
    return <AttributesPage eyebrow="Konfigurasi" queryKeyPrefix="manager" />;
}

export function ManagerProductsPage() {
    return <ProductsPage eyebrow="Konfigurasi" queryKeyPrefix="manager" />;
}

export function ManagerLeaderboardPage() {
    const query = useQuery({
        queryKey: ['manager', 'leaderboard'],
        queryFn: () => api.report.leaderboard(),
    });

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow="Ringkasan"
                title="Papan Peringkat Desainer"
                description="Pendapatan, jumlah pesanan, dan akurasi bahan terbuang bulan ini."
            />
            <Card>
                <CardBody>
                    <h2 className="font-semibold">Papan Peringkat</h2>
                    {query.isLoading ? (
                        <div role="status" className="flex items-center justify-center py-6">
                            <Spinner className="text-brand-primary h-5 w-5" />
                        </div>
                    ) : query.isError ? (
                        <EmptyState
                            title="Papan peringkat gagal dimuat"
                            description="Periksa koneksi lalu coba lagi."
                            action={
                                <Button variant="secondary" onClick={() => query.refetch()}>
                                    Coba lagi
                                </Button>
                            }
                        />
                    ) : query.data ? (
                        <Table>
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Desainer</TableHeaderCell>
                                    <TableHeaderCell>Pesanan</TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">Pendapatan</TableHeaderCell>
                                    <TableHeaderCell className="text-right whitespace-nowrap">Rata-rata pesanan</TableHeaderCell>
                                    <TableHeaderCell>Catatan bahan terbuang</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {query.data.leaders.length === 0 ? (
                                    <TableEmpty colSpan={5}>Belum ada aktivitas desainer bulan ini.</TableEmpty>
                                ) : (
                                    query.data.leaders.map((leader) => (
                                        <TableRow key={leader.id}>
                                            <TableCell>{leader.name}</TableCell>
                                            <TableCell>{leader.order_count}</TableCell>
                                            <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                {formatMoney(leader.revenue)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums whitespace-nowrap">
                                                {formatMoney(leader.average_order_value)}
                                            </TableCell>
                                            <TableCell>{leader.waste_count}</TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    ) : null}
                </CardBody>
            </Card>
        </div>
    );
}
