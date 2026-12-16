import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Fragment, useState } from 'react';
import { useNavigate } from 'react-router';

import { api } from '../../api/queries';
import { CUSTOMER_INSTITUTIONS, type Attribute, type Customer } from '../../api/types';
import { PageBanner } from '../../components/PageBanner';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { Table, TableBody, TableCell, TableEmpty, TableHead, TableHeaderCell, TableRow } from '../../components/ui/Table';
import { Toast, type ToastTone } from '../../components/ui/Toast';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { defaultInstitution, institutionOptions } from '../../lib/institutions';
import { formatMoney, quantityDiscountLabel } from '../../lib/money';
import { CustomerCreateModal } from '../customers/CustomerCreateModal';
import {
    activeQuoteRequest,
    cartLineTotal,
    dimensionDisplay,
    dimensionLimitMessage,
    dimensionToMeters,
    draftValidationError,
    emptyItem,
    geometricArea,
    invoiceItemRequestBody,
    isValidDimension,
    normalizeAttributeCount,
    PRIORITY_OPTIONS,
    priorityFeeEstimate,
    prioritySurchargeHint,
    QUOTE_DEBOUNCE_MS,
    quoteRequestBody,
    sameQuoteRequest,
    type CartLine,
    type DesignMode,
    type DimensionUnit,
    type DraftItemState,
    type QuoteFlags,
    type QuoteRequest,
} from './attributeQuantities';
import {
    missingRequiredAttributeTypes,
    selectableAttributes,
    selectedAttributeId,
    setSelectedAttribute,
    toggleSelectedAttribute,
    typesForSelection,
} from './attributeOptions';
import {
    buildInvoiceDeliveryPayload,
    deliveryFeeEstimate,
    type DeliveryMethod,
} from './delivery';
import { materialForProduct } from './materialOptions';
import { useDebouncedValue } from './quotePreview';

/**
 * State notifikasi toast beserta tingkat nadanya.
 */
interface NoticeState {
    message: string;
    tone: ToastTone;
}

/**
 * Hanya atribut yang terhubung ke bahan yang dihitung jumlah pemakaiannya.
 */
export function AttributeQuantityInput({
    attribute,
    count,
    onChange,
}: {
    attribute: Attribute;
    count: number;
    onChange: (count: number) => void;
}) {
    if (attribute.material_id === null) {
        return null;
    }

    return (
        <Input
            label={`Jumlah ${attribute.name}`}
            type="number"
            min="1"
            max="1000"
            value={count}
            onChange={(event) => onChange(normalizeAttributeCount(event.target.value))}
        />
    );
}

/**
 * Halaman pembuatan pesanan baru untuk peran desainer (FR8 / PB-02).
 *
 * Menyediakan pencarian pelanggan sebagai alur bawaan beserta pembuatan pelanggan baru,
 * alur pemilihan Produk -> Bahan -> atribut, pratinjau penawaran server-side,
 * dan pengiriman invoice dalam satu transaksi.
 */
export function DesignerNewOrderPage() {
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const optionsQuery = useQuery({ queryKey: ['quote-options'], queryFn: () => api.quoteOptions() });

    const [customer, setCustomer] = useState<Customer | null>(null);
    const [customerSearch, setCustomerSearch] = useState('');
    const [institution, setInstitution] = useState('');

    const [item, setItem] = useState<DraftItemState>(emptyItem);
    const [itemError, setItemError] = useState<string | null>(null);
    const [cart, setCart] = useState<CartLine[]>([]);
    const [deadline, setDeadline] = useState('');
    const [source, setSource] = useState<'Offline' | 'Online'>('Offline');
    const [priority, setPriority] = useState(1);
    const [notice, setNotice] = useState<NoticeState | null>(null);
    const [submitErrors, setSubmitErrors] = useState<Record<string, string>>({});
    const [productCategoryId, setProductCategoryId] = useState('');
    const [customerModalOpen, setCustomerModalOpen] = useState(false);
    const [dimensionUnit, setDimensionUnit] = useState<DimensionUnit>('m');
    const [manualRequest, setManualRequest] = useState<QuoteRequest | null>(null);
    const [deliveryMethod, setDeliveryMethod] = useState<DeliveryMethod>('pickup');
    const [deliveryFee, setDeliveryFee] = useState('');
    const [deliveryAddress, setDeliveryAddress] = useState('');
    const [deliveryCourier, setDeliveryCourier] = useState('');
    const [deliveryTrackingNumber, setDeliveryTrackingNumber] = useState('');

    const options = optionsQuery.data;
    const filteredProducts = (options?.products ?? []).filter(
        (product) => productCategoryId === '' || product.category?.id === productCategoryId
    );
    const selectedProduct = (options?.products ?? []).find((product) => product.id === item.product_id);
    const isAreaProduct = selectedProduct?.selling_unit === 'm2';
    const isMeterLariProduct = selectedProduct?.selling_unit === 'meter_lari';
    const needsWidth = isAreaProduct;
    const needsLength = isAreaProduct || isMeterLariProduct;
    const requiresMaterial = selectedProduct?.requires_material ?? true;
    const usesAttributes = selectedProduct?.uses_attributes ?? true;
    const allowedTypeIds = selectedProduct?.attribute_type_ids ?? [];
    const allowedAttributeIds = selectedProduct?.attribute_ids ?? [];
    const mappedMaterialIds = selectedProduct?.material_ids ?? [];
    const availableMaterials = (options?.materials ?? []).filter(
        (material) => mappedMaterialIds.length === 0 || mappedMaterialIds.includes(material.id)
    );
    const activeVariants = (selectedProduct?.variants ?? []).filter(
        (variant) => variant.is_active !== false
    );
    const requiresVariant = activeVariants.length > 0;
    const supportsDoubleSided = selectedProduct?.supports_double_sided === true;
    const supportsPages = selectedProduct?.supports_pages === true;
    const productTypeMeta = (selectedProduct?.attribute_types ?? []).map((entry) => {
        const fallback = (options?.attribute_types ?? []).find(
            (type) => type.id === entry.id || (entry.slug !== undefined && type.slug === entry.slug)
        );

        return {
            id: entry.id,
            slug: entry.slug ?? fallback?.slug ?? '',
            is_required: entry.is_required === true,
            name: entry.name || fallback?.name,
            allow_multiple: entry.allow_multiple ?? fallback?.allow_multiple ?? false,
        };
    });
    const missingRequiredNames = usesAttributes && item.product_id
        ? missingRequiredAttributeTypes(
            productTypeMeta,
            options?.attributes ?? [],
            item.selected_attributes
        )
        : [];
    const requiredAttributeError = missingRequiredNames.length > 0
        ? `Tipe atribut ${missingRequiredNames[0]} wajib dipilih untuk produk ini.`
        : null;

    const quoteFlags: QuoteFlags = {
        requiresMaterial,
        needsWidth,
        needsLength,
        sellingUnit: selectedProduct?.selling_unit,
        requiresVariant,
        supportsDoubleSided,
        supportsPages,
    };
    const validationError = draftValidationError(item, quoteFlags, dimensionUnit)
        ?? requiredAttributeError;
    const quoteRequest = validationError === null
        ? quoteRequestBody(item, quoteFlags, customer?.type ?? 'Reguler')
        : null;
    const requestKey = quoteRequest === null ? null : JSON.stringify(quoteRequest);
    const debouncedKey = useDebouncedValue(requestKey, QUOTE_DEBOUNCE_MS);
    const debouncedRequest = debouncedKey !== null && debouncedKey === requestKey ? quoteRequest : null;
    const currentActiveRequest = activeQuoteRequest(manualRequest, debouncedRequest, quoteRequest);

    const quoteQuery = useQuery({
        queryKey: ['quote-preview', currentActiveRequest],
        queryFn: ({ signal }) => api.quote(currentActiveRequest!, { signal }),
        enabled: currentActiveRequest !== null,
        retry: false,
    });

    const customersQuery = useQuery({
        queryKey: ['customers', 'search', customerSearch.trim()],
        queryFn: () => api.customers({ search: customerSearch.trim() }),
        enabled: !customer && customerSearch.trim() !== '',
    });

    const quoteIsCurrent = sameQuoteRequest(currentActiveRequest, quoteRequest)
        && quoteQuery.data !== undefined;
    const currentQuote = quoteIsCurrent ? quoteQuery.data?.quote ?? null : null;
    const liveArea = needsWidth ? geometricArea(item.width, item.length) : null;
    const draftDesignFee = item.design_mode === 'design_service' ? item.design_fee : 0;
    const widthError = needsWidth && !isValidDimension(item.width)
        ? dimensionLimitMessage('Lebar', dimensionUnit)
        : undefined;
    const lengthError = needsLength && !isValidDimension(item.length)
        ? dimensionLimitMessage('Panjang', dimensionUnit)
        : undefined;
    const pageCountError = supportsPages && (!Number.isInteger(item.page_count) || item.page_count < 1)
        ? 'Jumlah halaman harus lebih besar dari nol.'
        : undefined;
    const queryError = quoteQuery.error instanceof Error && quoteQuery.error.name === 'AbortError'
        ? null
        : quoteQuery.isError ? errorMessage(quoteQuery.error) : null;
    const previewError = itemError ?? queryError;
    const subtotalText = currentQuote
        ? formatMoney(Number(currentQuote.subtotal) + draftDesignFee)
        : validationError === null ? 'Menghitung...' : '-';
    const quotePending = validationError === null && previewError === null && !quoteIsCurrent;
    const areaText = currentQuote
        ? `${currentQuote.area} m²`
        : liveArea !== null ? `${liveArea} m²` : '-';

    const attributeTypes = typesForSelection(options?.attribute_types ?? [], [], [], false, allowedTypeIds);

    const customerList = customersQuery.data?.data ?? [];

    /**
     * Memilih pelanggan dari hasil pencarian atau pembuatan baru.
     */
    const handleSelectCustomer = (selected: Customer) => {
        if (cart.length > 0 && selected.type !== customer?.type) {
            setNotice({
                message: 'Pelanggan dipilih. Harga akhir invoice akan dihitung ulang di server sesuai tipe pelanggan.',
                tone: 'info',
            });
        }
        setCustomer(selected);
        setInstitution(defaultInstitution(selected));
        setSubmitErrors({});
    };

    /**
     * Memperbarui state draf item; penawaran lama otomatis tidak lagi dianggap milik draf saat ini.
     */
    const updateDraftItem = (patch: Partial<DraftItemState>) => {
        setItem((current) => ({ ...current, ...patch }));
        setItemError(null);
    };

    /**
     * Tombol manual memakai validasi yang sama dengan pratinjau otomatis.
     */
    const handleManualQuote = () => {
        const error = validationError;

        if (error) {
            setItemError(error);
            return;
        }

        setItemError(null);

        if (quoteRequest !== null && sameQuoteRequest(currentActiveRequest, quoteRequest)) {
            void quoteQuery.refetch();
            return;
        }

        setManualRequest(quoteRequest);
    };

    const submit = useMutation({
        mutationFn: () => {
            if (!customer) {
                throw new Error('Pilih atau buat pelanggan terlebih dahulu.');
            }

            const selectedInstitution = CUSTOMER_INSTITUTIONS.includes(institution)
                ? institution
                : null;

            const delivery = buildInvoiceDeliveryPayload({
                deliveryMethod,
                deliveryFee,
                deliveryAddress,
                deliveryCourier,
                deliveryTrackingNumber,
            });

            return api.createInvoice({
                customer_id: customer.id,
                ...(selectedInstitution ? { institution: selectedInstitution } : {}),
                discount: 0,
                deadline: deadline || null,
                source,
                priority,
                ...delivery,
                items: cart.map(invoiceItemRequestBody),
            });
        },
        onSuccess: (response) => {
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['designer', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['cashier', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            setNotice({
                message: `Invoice ${response.invoice.invoice_number} dibuat.`,
                tone: 'success',
            });
            setCart([]);
            setItem(emptyItem);
            setDeadline('');
            setSource('Offline');
            setPriority(1);
            setDeliveryMethod('pickup');
            setDeliveryFee('');
            setDeliveryAddress('');
            setDeliveryCourier('');
            setDeliveryTrackingNumber('');
            setSubmitErrors({});
            navigate('/designer/orders');
        },
        onError: (error) => {
            setSubmitErrors(mapApiErrors(error));
            setNotice({ message: errorMessage(error), tone: 'error' });
        },
    });

    /**
     * Menambahkan hasil kalkulasi penawaran saat ini ke dalam daftar keranjang pesanan.
     */
    const addLine = () => {
        if (validationError) {
            setNotice({ message: validationError, tone: 'error' });
            return;
        }

        if (!currentQuote) {
            setNotice({ message: 'Tunggu penawaran terbaru sebelum menambah item.', tone: 'error' });
            return;
        }

        const productName = selectedProduct?.name ?? 'Produk';
        const materialName = requiresMaterial
            ? (options?.materials ?? []).find((material) => material.id === item.material_id)?.name ?? 'Bahan'
            : '';
        const selectedAttributes = item.selected_attributes;
        const attributeLabels = selectedAttributes
            .map((id) => (options?.attributes ?? []).find((attribute) => attribute.id === id)?.name)
            .filter((name): name is string => Boolean(name));

        setCart((current) => [
            ...current,
            {
                quote: currentQuote,
                product_id: item.product_id,
                material_id: item.material_id,
                variant_id: requiresVariant ? item.variant_id ?? null : null,
                sides: supportsDoubleSided ? item.sides : 1,
                page_count: supportsPages ? item.page_count : 1,
                product_name: productName,
                material_name: materialName,
                attribute_labels: attributeLabels,
                selected_attributes: selectedAttributes,
                attribute_quantities: item.attribute_quantities,
                file_name: item.file_name,
                notes: item.notes,
                width: needsWidth ? item.width : 0,
                length: needsLength ? item.length : 0,
                quantity: item.quantity,
                design_mode: item.design_mode,
                design_fee: draftDesignFee,
                deadline: item.deadline,
            },
        ]);
        setManualRequest(null);
        setItemError(null);
        setSubmitErrors({});
        setItem({ ...emptyItem, file_name: '', notes: '' });
    };

    /**
     * Menghapus baris item tertentu dari keranjang berdasarkan indeks.
     */
    const removeLine = (index: number) => {
        setCart((current) => current.filter((_, position) => position !== index));
    };

    const cartTotal = cart.reduce((total, line) => total + cartLineTotal(line), 0);
    const priorityFee = priorityFeeEstimate(cartTotal, priority, options?.priority_surcharges);
    const deliveryFeeValue = deliveryFeeEstimate(deliveryMethod, deliveryFee);
    const isPickup = deliveryMethod !== 'delivery';

    return (
        <div className="space-y-6">
            <PageBanner
                eyebrow="Desainer"
                title="Pesanan Baru"
                description="Cari atau buat pelanggan, atur item, pratinjau harga, lalu kirim invoice."
            />

            <div className="grid gap-6 xl:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)]">
                <div className="min-w-0 space-y-6">
                    <Card className="min-w-0">
                        <CardHeader>
                            <h2 className="font-semibold">Pelanggan</h2>
                            {!customer ? (
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    onClick={() => setCustomerModalOpen(true)}
                                >
                                    Tambah Pelanggan
                                </Button>
                            ) : null}
                        </CardHeader>
                        <CardBody className="space-y-4">
                            {customer ? (
                                <>
                                    <div className="border-light-border bg-light-surface-2 dark:border-surface-300 dark:bg-surface-600 flex flex-wrap items-center justify-between gap-3 rounded-xl border px-4 py-3">
                                        <div className="min-w-0 space-y-0.5">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <p className="font-medium">{customer.name}</p>
                                                <Badge tone={customer.type === 'Reseller' ? 'brand' : 'neutral'}>
                                                    {customer.type ?? 'Reguler'}
                                                </Badge>
                                            </div>
                                            <p className="text-light-muted-strong text-sm dark:text-gray-400">
                                                {customer.phone ?? 'Tanpa telepon'}
                                                {customer.address ? ` · ${customer.address}` : ''}
                                            </p>
                                        </div>
                                        <Button
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => {
                                                setCustomer(null);
                                                setInstitution('');
                                            }}
                                        >
                                            Ubah
                                        </Button>
                                    </div>
                                    <Select
                                        label="Institusi pesanan"
                                        value={institution}
                                        onChange={(event) => setInstitution(event.target.value)}
                                    >
                                        {institutionOptions(customer).map((label) => (
                                            <option key={label} value={label}>
                                                {label}
                                            </option>
                                        ))}
                                    </Select>
                                </>
                            ) : (
                                <div className="space-y-3">
                                    <Input
                                        label="Cari pelanggan"
                                        placeholder="Ketik nama atau nomor telepon..."
                                        value={customerSearch}
                                        onChange={(event) => setCustomerSearch(event.target.value)}
                                    />
                                    {customerSearch.trim() === '' ? (
                                        <p className="text-light-muted-strong text-sm dark:text-gray-400">
                                            Cari pelanggan untuk memilih.
                                        </p>
                                    ) : customersQuery.isLoading ? (
                                        <div role="status" className="flex justify-center py-4">
                                            <Spinner className="text-brand-primary h-5 w-5" />
                                        </div>
                                    ) : customersQuery.isError ? (
                                        <EmptyState
                                            title="Daftar pelanggan gagal dimuat"
                                            description="Periksa koneksi lalu coba lagi."
                                            action={
                                                <Button
                                                    variant="secondary"
                                                    size="sm"
                                                    onClick={() => customersQuery.refetch()}
                                                >
                                                    Coba lagi
                                                </Button>
                                            }
                                        />
                                    ) : customerList.length === 0 ? (
                                        <div className="border-light-border dark:border-surface-300 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-dashed px-4 py-3 text-sm">
                                            <span className="text-light-muted-strong dark:text-gray-400">
                                                Pelanggan tidak ditemukan.
                                            </span>
                                            <Button
                                                variant="secondary"
                                                size="sm"
                                                onClick={() => setCustomerModalOpen(true)}
                                            >
                                                Buat pelanggan baru
                                            </Button>
                                        </div>
                                    ) : (
                                        <ul className="divide-light-border border-light-border dark:divide-surface-300 dark:border-surface-300 divide-y rounded-xl border">
                                            {customerList.map((entry) => (
                                                <li
                                                    key={entry.id}
                                                    className="flex flex-wrap items-center justify-between gap-3 px-3.5 py-2.5"
                                                >
                                                    <div className="min-w-0">
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            <span className="font-medium">{entry.name}</span>
                                                            <Badge
                                                                tone={
                                                                    entry.type === 'Reseller' ? 'brand' : 'neutral'
                                                                }
                                                            >
                                                                {entry.type ?? 'Reguler'}
                                                            </Badge>
                                                        </div>
                                                        <p className="text-light-muted-strong truncate text-xs dark:text-gray-400">
                                                            {entry.phone ?? 'Tanpa telepon'}
                                                            {entry.address ? ` · ${entry.address}` : ''}
                                                        </p>
                                                    </div>
                                                    <Button
                                                        variant="secondary"
                                                        size="sm"
                                                        onClick={() => handleSelectCustomer(entry)}
                                                    >
                                                        Pilih
                                                    </Button>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            )}
                        </CardBody>
                    </Card>

                    <Card className="min-w-0">
                        <CardHeader>
                            <h2 className="font-semibold">Item</h2>
                        </CardHeader>
                        <CardBody className="space-y-4">
                            {optionsQuery.isLoading ? (
                                <div role="status" className="flex justify-center py-10">
                                    <Spinner className="text-brand-primary h-6 w-6" />
                                </div>
                            ) : optionsQuery.isError ? (
                                <EmptyState
                                    title="Pilihan produk gagal dimuat"
                                    description="Periksa koneksi lalu coba lagi."
                                    action={
                                        <Button variant="secondary" onClick={() => optionsQuery.refetch()}>
                                            Coba lagi
                                        </Button>
                                    }
                                />
                            ) : (
                                <>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <Select
                                            label="Kategori Produk"
                                            value={productCategoryId}
                                            onChange={(event) => {
                                                const nextCategoryId = event.target.value;
                                                const productStillVisible = (options?.products ?? []).some(
                                                    (product) =>
                                                        product.id === item.product_id &&
                                                        (nextCategoryId === '' || product.category?.id === nextCategoryId)
                                                );

                                                if (item.product_id !== '' && !productStillVisible) {
                                                    updateDraftItem({
                                                        product_id: '',
                                                        material_id: '',
                                                        variant_id: null,
                                                        sides: 1,
                                                        page_count: 1,
                                                        selected_attributes: [],
                                                        attribute_quantities: {},
                                                        design_mode: emptyItem.design_mode,
                                                        design_fee: 0,
                                                    });
                                                }
                                                setProductCategoryId(nextCategoryId);
                                            }}
                                        >
                                            <option value="">Semua kategori</option>
                                            {(options?.categories ?? []).map((category) => (
                                                <option key={category.id} value={category.id}>
                                                    {category.name}
                                                </option>
                                            ))}
                                        </Select>
                                        <Select
                                            label="Produk"
                                            hint={
                                                productCategoryId !== '' && filteredProducts.length === 0
                                                    ? 'Tidak ada produk pada kategori ini.'
                                                    : undefined
                                            }
                                            value={item.product_id}
                                            onChange={(event) => {
                                                const nextProductId = event.target.value;
                                                const nextProduct = (options?.products ?? []).find(
                                                    (product) => product.id === nextProductId
                                                );
                                                const nextDesignMode: DesignMode =
                                                    nextProduct?.requires_design ? 'design_service' : 'file_ready';
                                                updateDraftItem({
                                                    product_id: nextProductId,
                                                    material_id: materialForProduct(nextProduct, item.material_id) ?? '',
                                                    variant_id: null,
                                                    sides: 1,
                                                    page_count: nextProduct?.default_pages ?? 1,
                                                    selected_attributes: [],
                                                    attribute_quantities: {},
                                                    design_mode: nextDesignMode,
                                                    design_fee: 0,
                                                });
                                            }}
                                        >
                                            <option value="">Pilih produk</option>
                                            {filteredProducts.map((product) => (
                                                <option key={product.id} value={product.id}>
                                                    {product.name}
                                                </option>
                                            ))}
                                        </Select>
                                        {requiresMaterial ? (
                                            <Select
                                                label="Bahan"
                                                hint={!item.product_id ? 'Pilih produk terlebih dahulu.' : undefined}
                                                disabled={!item.product_id}
                                                value={item.material_id}
                                                onChange={(event) =>
                                                    updateDraftItem({ material_id: event.target.value })
                                                }
                                            >
                                                <option value="">Pilih bahan</option>
                                                {availableMaterials.map((material) => (
                                                    <option key={material.id} value={material.id}>
                                                        {material.name}
                                                    </option>
                                                ))}
                                            </Select>
                                        ) : null}
                                        {requiresVariant ? (
                                            <Select
                                                label="Varian"
                                                disabled={!item.product_id}
                                                value={item.variant_id ?? ''}
                                                onChange={(event) =>
                                                    updateDraftItem({ variant_id: event.target.value || null })
                                                }
                                            >
                                                <option value="">Pilih varian</option>
                                                {activeVariants.map((variant) => (
                                                    <option
                                                        key={variant.id ?? variant.name}
                                                        value={variant.id ?? ''}
                                                    >
                                                        {variant.name}
                                                    </option>
                                                ))}
                                            </Select>
                                        ) : null}
                                        {usesAttributes ? attributeTypes.map((type) => {
                                            const typeMeta = productTypeMeta.find(
                                                (entry) => entry.id === type.id
                                                    || (entry.slug !== '' && entry.slug === type.slug)
                                            );
                                            const allowMultiple = typeMeta?.allow_multiple
                                                ?? type.allow_multiple
                                                ?? false;
                                            const isRequired = typeMeta?.is_required ?? false;
                                            const label = `${type.name}${isRequired ? ' (Wajib)' : ''}`;
                                            const optionsForType = selectableAttributes(
                                                options?.attributes ?? [],
                                                type.slug,
                                                item.selected_attributes,
                                                allowedAttributeIds
                                            );

                                            if (allowMultiple) {
                                                return (
                                                    <div key={type.slug} className="space-y-2 sm:col-span-2">
                                                        <p className="text-light-muted text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                                            {label}
                                                        </p>
                                                        <div className="grid gap-2 sm:grid-cols-2">
                                                            {optionsForType.map((attribute) => {
                                                                const checked = item.selected_attributes
                                                                    .includes(attribute.id);

                                                                return (
                                                                    <div key={attribute.id} className="space-y-2">
                                                                        <Checkbox
                                                                            label={attribute.name}
                                                                            checked={checked}
                                                                            disabled={!item.product_id}
                                                                            onChange={() => {
                                                                                const nextSelected = toggleSelectedAttribute(
                                                                                    options?.attributes ?? [],
                                                                                    item.selected_attributes,
                                                                                    attribute.id
                                                                                );
                                                                                const nextQuantities = {
                                                                                    ...item.attribute_quantities,
                                                                                };

                                                                                if (checked) {
                                                                                    delete nextQuantities[attribute.id];
                                                                                } else if (attribute.material_id !== null) {
                                                                                    nextQuantities[attribute.id] =
                                                                                        nextQuantities[attribute.id] ?? 1;
                                                                                }

                                                                                updateDraftItem({
                                                                                    selected_attributes: nextSelected,
                                                                                    attribute_quantities: nextQuantities,
                                                                                });
                                                                            }}
                                                                        />
                                                                        {checked ? (
                                                                            <AttributeQuantityInput
                                                                                attribute={attribute}
                                                                                count={item.attribute_quantities[attribute.id] ?? 1}
                                                                                onChange={(count) =>
                                                                                    updateDraftItem({
                                                                                        attribute_quantities: {
                                                                                            ...item.attribute_quantities,
                                                                                            [attribute.id]: count,
                                                                                        },
                                                                                    })
                                                                                }
                                                                            />
                                                                        ) : null}
                                                                    </div>
                                                                );
                                                            })}
                                                        </div>
                                                    </div>
                                                );
                                            }

                                            const selectedId = selectedAttributeId(
                                                options?.attributes ?? [],
                                                item.selected_attributes,
                                                type.slug
                                            );
                                            const selectedAttribute = (options?.attributes ?? []).find(
                                                (attribute) => attribute.id === selectedId
                                            );

                                            return (
                                                <Fragment key={type.slug}>
                                                    <Select
                                                        label={label}
                                                        disabled={!item.product_id}
                                                        value={selectedId}
                                                        onChange={(event) => {
                                                            const nextQuantities = { ...item.attribute_quantities };
                                                            delete nextQuantities[selectedId];
                                                            updateDraftItem({
                                                                selected_attributes: setSelectedAttribute(
                                                                    options?.attributes ?? [],
                                                                    item.selected_attributes,
                                                                    type.slug,
                                                                    event.target.value
                                                                ),
                                                                attribute_quantities: nextQuantities,
                                                            });
                                                        }}
                                                    >
                                                        <option value="">Tanpa {type.name}</option>
                                                        {optionsForType.map((attribute) => (
                                                            <option key={attribute.id} value={attribute.id}>
                                                                {attribute.name}
                                                            </option>
                                                        ))}
                                                    </Select>
                                                    {selectedAttribute ? (
                                                        <AttributeQuantityInput
                                                            attribute={selectedAttribute}
                                                            count={item.attribute_quantities[selectedAttribute.id] ?? 1}
                                                            onChange={(count) =>
                                                                updateDraftItem({
                                                                    attribute_quantities: {
                                                                        ...item.attribute_quantities,
                                                                        [selectedAttribute.id]: count,
                                                                    },
                                                                })
                                                            }
                                                        />
                                                    ) : null}
                                                </Fragment>
                                            );
                                        }) : null}
                                        <Input
                                            label="Jml"
                                            type="number"
                                            min="1"
                                            value={item.quantity}
                                            onChange={(event) =>
                                                updateDraftItem({ quantity: Number(event.target.value) })
                                            }
                                        />
                                        {needsWidth || needsLength ? (
                                            <Select
                                                label="Satuan dimensi"
                                                value={dimensionUnit}
                                                onChange={(event) =>
                                                    setDimensionUnit(event.target.value === 'cm' ? 'cm' : 'm')
                                                }
                                            >
                                                <option value="m">m</option>
                                                <option value="cm">cm</option>
                                            </Select>
                                        ) : null}
                                        {needsWidth ? (
                                            <Input
                                                label={`Lebar (${dimensionUnit})`}
                                                type="number"
                                                min="0"
                                                step={dimensionUnit === 'cm' ? '0.1' : '0.001'}
                                                value={dimensionDisplay(item.width, dimensionUnit)}
                                                error={widthError}
                                                onChange={(event) =>
                                                    updateDraftItem({
                                                        width: dimensionToMeters(Number(event.target.value), dimensionUnit),
                                                    })
                                                }
                                            />
                                        ) : null}
                                        {needsLength ? (
                                            <Input
                                                label={`Panjang (${dimensionUnit})`}
                                                type="number"
                                                min="0"
                                                step={dimensionUnit === 'cm' ? '0.1' : '0.001'}
                                                value={dimensionDisplay(item.length, dimensionUnit)}
                                                error={lengthError}
                                                onChange={(event) =>
                                                    updateDraftItem({
                                                        length: dimensionToMeters(Number(event.target.value), dimensionUnit),
                                                    })
                                                }
                                            />
                                        ) : null}
                                        {isMeterLariProduct && selectedProduct?.fixed_roll_width ? (
                                            <Input
                                                label="Lebar roll"
                                                value={`${Number(selectedProduct.fixed_roll_width)} m`}
                                                readOnly
                                            />
                                        ) : null}
                                        {supportsDoubleSided ? (
                                            <Select
                                                label="Sisi"
                                                disabled={!item.product_id}
                                                value={item.sides}
                                                onChange={(event) =>
                                                    updateDraftItem({
                                                        sides: event.target.value === '2' ? 2 : 1,
                                                    })
                                                }
                                            >
                                                <option value={1}>1 Sisi</option>
                                                <option value={2}>2 Sisi</option>
                                            </Select>
                                        ) : null}
                                        {supportsPages ? (
                                            <Input
                                                label="Jumlah Halaman"
                                                type="number"
                                                min="1"
                                                step="1"
                                                disabled={!item.product_id}
                                                value={item.page_count}
                                                error={pageCountError}
                                                onChange={(event) =>
                                                    updateDraftItem({
                                                        page_count: Number(event.target.value),
                                                    })
                                                }
                                            />
                                        ) : null}
                                        <Select
                                            label="Mode desain"
                                            disabled={!item.product_id}
                                            value={item.design_mode}
                                            onChange={(event) =>
                                                updateDraftItem({
                                                    design_mode: event.target.value as DesignMode,
                                                })
                                            }
                                        >
                                            <option value="design_service">Jasa desain</option>
                                            <option value="file_ready">File siap cetak</option>
                                        </Select>
                                        {item.design_mode === 'design_service' ? (
                                            <Input
                                                label="Biaya desain (flat per baris)"
                                                type="number"
                                                min="0"
                                                step="0.01"
                                                disabled={!item.product_id}
                                                value={item.design_fee}
                                                onChange={(event) =>
                                                    updateDraftItem({
                                                        design_fee: Math.max(0, Number(event.target.value) || 0),
                                                    })
                                                }
                                            />
                                        ) : null}
                                        <Input
                                            label="Nama file"
                                            value={item.file_name}
                                            onChange={(event) =>
                                                setItem({ ...item, file_name: event.target.value })
                                            }
                                        />
                                        <Input
                                            label="Catatan"
                                            value={item.notes}
                                            onChange={(event) =>
                                                setItem({ ...item, notes: event.target.value })
                                            }
                                        />
                                        <Input
                                            label="Tenggat item (opsional)"
                                            type="date"
                                            value={item.deadline}
                                            onChange={(event) =>
                                                updateDraftItem({ deadline: event.target.value })
                                            }
                                        />
                                    </div>

                                    {previewError ? (
                                        <p role="alert" className="text-sm text-red-600 dark:text-red-400">
                                            {previewError}
                                        </p>
                                    ) : null}

                                    <div className="border-light-border bg-light-surface-2/60 dark:border-surface-300 dark:bg-surface-600/40 rounded-xl border px-4 py-3">
                                        <div className="flex flex-wrap items-center justify-between gap-4">
                                            <dl className="flex flex-wrap items-baseline gap-x-6 gap-y-2">
                                                <div>
                                                    <dt className="text-light-muted text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                                        Subtotal
                                                    </dt>
                                                    <dd
                                                        className="text-light-text text-lg font-extrabold tabular-nums dark:text-gray-100"
                                                        aria-live="polite"
                                                    >
                                                        {subtotalText}
                                                    </dd>
                                                </div>
                                                <div>
                                                    <dt className="text-light-muted text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                                        Area
                                                    </dt>
                                                    <dd className="text-light-muted-strong text-sm font-semibold tabular-nums dark:text-gray-300">
                                                        {areaText}
                                                    </dd>
                                                </div>
                                                {draftDesignFee > 0 ? (
                                                    <div>
                                                        <dt className="text-light-muted text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                                            Jasa desain
                                                        </dt>
                                                        <dd className="text-light-muted-strong text-sm font-semibold tabular-nums dark:text-gray-300">
                                                            {formatMoney(draftDesignFee)}
                                                        </dd>
                                                    </div>
                                                ) : null}
                                                {currentQuote && Number(currentQuote.setup_fee ?? 0) > 0 ? (
                                                    <div>
                                                        <dt className="text-light-muted text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                                            Biaya setup
                                                        </dt>
                                                        <dd className="text-light-muted-strong text-sm font-semibold tabular-nums dark:text-gray-300">
                                                            {formatMoney(Number(currentQuote.setup_fee))}
                                                        </dd>
                                                    </div>
                                                ) : null}
                                                {draftDesignFee > 0 ? (
                                                    <div className="text-light-muted-strong w-full text-xs dark:text-gray-400">
                                                        termasuk jasa desain
                                                    </div>
                                                ) : null}
                                                {quantityDiscountLabel(currentQuote?.quantity_discount_percent) ? (
                                                    <div className="text-light-muted-strong w-full text-xs dark:text-gray-400">
                                                        {quantityDiscountLabel(currentQuote?.quantity_discount_percent)}
                                                    </div>
                                                ) : null}
                                            </dl>
                                            <div className="flex flex-wrap items-center gap-2">
                                                {currentQuote?.min_charge_applied === true ? (
                                                    <Badge tone="info">Min. tagihan diterapkan</Badge>
                                                ) : null}
                                                {quotePending ? (
                                                    <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                        Menunggu penawaran
                                                    </p>
                                                ) : null}
                                                <Button
                                                    variant="secondary"
                                                    loading={quoteQuery.isFetching}
                                                    onClick={handleManualQuote}
                                                >
                                                    Hitung penawaran
                                                </Button>
                                                <Button onClick={addLine} disabled={!quoteIsCurrent}>
                                                    Tambah ke keranjang
                                                </Button>
                                            </div>
                                        </div>
                                    </div>
                                </>
                            )}
                        </CardBody>
                    </Card>
                </div>

                <Card className="min-w-0 self-start xl:sticky xl:top-6">
                    <CardHeader>
                        <h2 className="font-semibold">Keranjang</h2>
                    </CardHeader>
                    <CardBody className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Input
                                label="Tenggat selesai"
                                type="date"
                                value={deadline}
                                error={submitErrors.deadline}
                                onChange={(event) => setDeadline(event.target.value)}
                            />
                            <Select
                                label="Sumber pesanan"
                                value={source}
                                error={submitErrors.source}
                                onChange={(event) =>
                                    setSource(event.target.value === 'Online' ? 'Online' : 'Offline')
                                }
                            >
                                <option value="Offline">Offline</option>
                                <option value="Online">Online</option>
                            </Select>
                            <Select
                                label="Prioritas"
                                value={priority}
                                error={submitErrors.priority}
                                onChange={(event) => setPriority(Number(event.target.value))}
                            >
                                {PRIORITY_OPTIONS.map((option) => (
                                    <option key={option} value={option}>
                                        {prioritySurchargeHint(option, options?.priority_surcharges)}
                                    </option>
                                ))}
                            </Select>
                            <Select
                                label="Metode Pengiriman"
                                value={deliveryMethod}
                                error={submitErrors.delivery_method}
                                onChange={(event) => {
                                    const nextMethod = event.target.value === 'delivery'
                                        ? 'delivery'
                                        : 'pickup';

                                    setDeliveryMethod(nextMethod);

                                    if (nextMethod === 'pickup') {
                                        setDeliveryFee('');
                                    }
                                }}
                            >
                                <option value="pickup">Ambil di Toko</option>
                                <option value="delivery">Kirim Kurir/Ekspedisi</option>
                            </Select>
                            <Input
                                label="Biaya Kirim"
                                type="number"
                                min="0"
                                step="0.01"
                                inputMode="decimal"
                                className="text-right tabular-nums disabled:cursor-not-allowed disabled:opacity-60"
                                disabled={isPickup}
                                value={deliveryFee}
                                error={submitErrors.delivery_fee}
                                onChange={(event) => setDeliveryFee(event.target.value)}
                            />
                            <Input
                                label="Alamat Pengiriman"
                                type="text"
                                maxLength={500}
                                className="disabled:cursor-not-allowed disabled:opacity-60"
                                disabled={isPickup}
                                value={deliveryAddress}
                                error={submitErrors.delivery_address}
                                onChange={(event) => setDeliveryAddress(event.target.value)}
                            />
                            <Input
                                label="Kurir"
                                type="text"
                                maxLength={100}
                                className="disabled:cursor-not-allowed disabled:opacity-60"
                                disabled={isPickup}
                                value={deliveryCourier}
                                error={submitErrors.delivery_courier}
                                onChange={(event) => setDeliveryCourier(event.target.value)}
                            />
                            <Input
                                label="No. Resi"
                                type="text"
                                maxLength={100}
                                className="disabled:cursor-not-allowed disabled:opacity-60"
                                disabled={isPickup}
                                value={deliveryTrackingNumber}
                                error={submitErrors.delivery_tracking_number}
                                onChange={(event) => setDeliveryTrackingNumber(event.target.value)}
                            />
                        </div>

                        <Table>
                            <TableHead>
                                <TableRow>
                                    <TableHeaderCell>Item</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Jml</TableHeaderCell>
                                    <TableHeaderCell className="text-right">Subtotal</TableHeaderCell>
                                    <TableHeaderCell>Aksi</TableHeaderCell>
                                </TableRow>
                            </TableHead>
                            <TableBody>
                                {cart.length === 0 ? (
                                    <TableEmpty colSpan={4}>Tambahkan minimal satu item.</TableEmpty>
                                ) : (
                                    cart.map((line, index) => {
                                        const details = [line.material_name, ...line.attribute_labels]
                                            .filter(Boolean)
                                            .join(' · ');

                                        return (
                                            <TableRow key={`${line.product_id}-${index}`}>
                                                <TableCell>
                                                    <p className="font-medium">{line.product_name}</p>
                                                    {details ? (
                                                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                            {details}
                                                        </p>
                                                    ) : null}
                                                    {line.file_name ? (
                                                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                            {line.file_name}
                                                        </p>
                                                    ) : null}
                                                    {quantityDiscountLabel(line.quote.quantity_discount_percent) ? (
                                                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                            {quantityDiscountLabel(line.quote.quantity_discount_percent)}
                                                        </p>
                                                    ) : null}
                                                    {line.design_mode === 'design_service' && line.design_fee > 0 ? (
                                                        <p className="text-light-muted-strong text-xs dark:text-gray-400">
                                                            Jasa desain · {formatMoney(line.design_fee)}
                                                        </p>
                                                    ) : null}
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {line.quantity}
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                    {formatMoney(cartLineTotal(line))}
                                                </TableCell>
                                                <TableCell>
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => removeLine(index)}
                                                    >
                                                        Hapus
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })
                                )}
                            </TableBody>
                            <tfoot className="border-light-border dark:border-surface-300 border-t">
                                <TableRow>
                                    <td
                                        colSpan={2}
                                        className="text-light-muted-strong px-3 py-2 text-right align-middle text-sm dark:text-gray-300"
                                    >
                                        Subtotal
                                    </td>
                                    <td
                                        colSpan={2}
                                        className="text-light-text px-3 py-2 text-right align-middle font-semibold whitespace-nowrap tabular-nums dark:text-gray-100"
                                    >
                                        {formatMoney(cartTotal)}
                                    </td>
                                </TableRow>
                                {priorityFee > 0 ? (
                                    <TableRow>
                                        <td
                                            colSpan={2}
                                            className="text-light-muted-strong px-3 py-2 text-right align-middle text-sm dark:text-gray-300"
                                        >
                                            Biaya prioritas
                                        </td>
                                        <td
                                            colSpan={2}
                                            className="text-light-muted-strong px-3 py-2 text-right align-middle font-semibold whitespace-nowrap tabular-nums dark:text-gray-300"
                                        >
                                            {formatMoney(priorityFee)}
                                        </td>
                                    </TableRow>
                                ) : null}
                                {deliveryFeeValue > 0 ? (
                                    <TableRow>
                                        <td
                                            colSpan={2}
                                            className="text-light-muted-strong px-3 py-2 text-right align-middle text-sm dark:text-gray-300"
                                        >
                                            Biaya kirim
                                        </td>
                                        <td
                                            colSpan={2}
                                            className="text-light-muted-strong px-3 py-2 text-right align-middle font-semibold whitespace-nowrap tabular-nums dark:text-gray-300"
                                        >
                                            {formatMoney(deliveryFeeValue)}
                                        </td>
                                    </TableRow>
                                ) : null}
                                <TableRow>
                                    <td
                                        colSpan={2}
                                        className="text-light-text px-3 py-2 text-right align-middle font-semibold dark:text-gray-100"
                                    >
                                        Total
                                    </td>
                                    <td
                                        colSpan={2}
                                        className="text-brand-fill dark:text-brand-primary-light px-3 py-2 text-right align-middle text-lg font-bold whitespace-nowrap tabular-nums"
                                    >
                                        {formatMoney(cartTotal + priorityFee + deliveryFeeValue)}
                                    </td>
                                </TableRow>
                            </tfoot>
                        </Table>

                        {submitErrors.items ? (
                            <p className="text-sm text-red-600 dark:text-red-400">{submitErrors.items}</p>
                        ) : null}

                        <Button
                            className="w-full"
                            loading={submit.isPending}
                            disabled={!customer || cart.length === 0}
                            onClick={() => submit.mutate()}
                        >
                            Buat invoice
                        </Button>
                    </CardBody>
                </Card>
            </div>

            <CustomerCreateModal
                open={customerModalOpen}
                onClose={() => setCustomerModalOpen(false)}
                onCreated={handleSelectCustomer}
            />

            {notice ? (
                <Toast message={notice.message} tone={notice.tone} onClose={() => setNotice(null)} />
            ) : null}
        </div>
    );
}
