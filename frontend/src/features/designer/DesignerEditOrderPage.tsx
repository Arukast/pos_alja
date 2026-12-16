import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';

import { api } from '../../api/queries';
import type { Invoice, Order } from '../../api/types';
import { PageBanner } from '../../components/PageBanner';
import { Badge } from '../../components/ui/Badge';
import { Button } from '../../components/ui/Button';
import { Card, CardBody, CardHeader } from '../../components/ui/Card';
import { Checkbox } from '../../components/ui/Checkbox';
import { EmptyState } from '../../components/ui/EmptyState';
import { Input } from '../../components/ui/Input';
import { Select } from '../../components/ui/Select';
import { Spinner } from '../../components/ui/Spinner';
import { formatDate, toInputDate } from '../../lib/dates';
import { errorMessage, mapApiErrors } from '../../lib/errors';
import { formatMoney, formatQuantity } from '../../lib/money';
import {
    selectableAttributes,
    selectedAttributeId,
    setSelectedAttribute,
    toggleSelectedAttribute,
    typesForSelection,
} from './attributeOptions';
import { PRIORITY_OPTIONS, editPriorityFeeEstimate, prioritySurchargeHint, QUOTE_DEBOUNCE_MS } from './attributeQuantities';
import {
    buildInvoiceDeliveryPayload,
    deliveryFeeEstimate,
    type DeliveryMethod,
} from './delivery';
import { editEligibility } from './editEligibility';
import { materialForProduct, materialOptionsForEdit } from './materialOptions';
import { lockedItemSubmission, orderLockReason } from './orderSpecs';
import { invoiceItemPreviewRequest, useDebouncedValue } from './quotePreview';

interface EditableOrderItem {
    id?: string;
    product_id: string;
    material_id: string | null;
    variant_id: string | null;
    sides: 1 | 2;
    page_count: number;
    file_name: string;
    notes: string;
    quantity: string;
    width: string;
    length: string;
    selected_attributes: string[];
    design_mode: 'file_ready' | 'design_service';
    design_fee: string;
    deadline: string;
}

/** Creates a safe draft from a persisted order, preserving dimensions and selected attributes. */
function editableItem(order: Order): EditableOrderItem {
    const width = order.width ?? '1';
    const length = order.length ?? (Number(order.area) > 0 ? order.area : '1');
    const storedPageCount = Number(order.page_count ?? 1);
    const pageCount = Number.isInteger(storedPageCount) && storedPageCount >= 1
        ? storedPageCount
        : 1;

    return {
        id: order.id,
        product_id: order.product_id ?? '',
        material_id: order.material_id ?? null,
        variant_id: order.variant_id ?? null,
        sides: Number(order.sides ?? 1) === 2 ? 2 : 1,
        page_count: pageCount,
        file_name: order.file_name ?? '',
        notes: order.notes ?? '',
        quantity: String(order.quantity),
        width,
        length,
        selected_attributes: order.selected_attributes ?? [],
        design_mode: order.design_mode ?? (order.requires_design ? 'design_service' : 'file_ready'),
        design_fee: String(order.design_fee ?? '0'),
        deadline: toInputDate(order.deadline),
    };
}

/** Edits all invoice items before production and while payment remains outstanding. */
export function DesignerEditOrderPage() {
    const { id = '' } = useParams();
    const invoiceQuery = useQuery({ queryKey: ['invoice', 'detail', id], queryFn: () => api.invoice(id), enabled: id !== '' });
    const invoice = invoiceQuery.data?.invoice;

    const eligibility = invoice !== undefined ? editEligibility({ status: invoice.status, orders: invoice.orders }) : null;
    const canEdit = eligibility !== null && eligibility.editable;

    if (invoiceQuery.isLoading) {
        return <div role="status" className="flex min-h-48 items-center justify-center"><Spinner className="text-brand-primary h-6 w-6" /></div>;
    }

    if (invoiceQuery.isError || !invoice) {
        return <EmptyState title="Invoice tidak dapat dimuat" description="Periksa koneksi dan hak akses, lalu coba lagi." action={<Button variant="secondary" onClick={() => invoiceQuery.refetch()}>Coba lagi</Button>} />;
    }

    if (eligibility !== null && !canEdit) {
        return <EmptyState title="Invoice tidak dapat diubah" description={`Invoice tidak dapat diubah: ${eligibility.reason}.`} action={<Link className="text-brand-fill-hover font-semibold hover:underline" to="/designer/orders">Kembali ke pesanan</Link>} />;
    }

    return <DesignerEditOrderForm key={invoice.id} invoice={invoice} invoiceId={id} />;
}

/** Holds the editable draft after its invoice is loaded from the server. */
function DesignerEditOrderForm({ invoice, invoiceId }: { invoice: Invoice; invoiceId: string }) {
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [items, setItems] = useState<EditableOrderItem[]>(() => (invoice.orders ?? []).map(editableItem));
    const [deadline, setDeadline] = useState(toInputDate(invoice.deadline));
    const [priority, setPriority] = useState(invoice.priority ?? 1);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<string | null>(null);
    const [deliveryMethod, setDeliveryMethod] = useState<DeliveryMethod>(
        invoice.delivery_method === 'delivery' ? 'delivery' : 'pickup'
    );
    const [deliveryFee, setDeliveryFee] = useState(
        invoice.delivery_method === 'delivery' ? invoice.delivery_fee ?? '' : ''
    );
    const [deliveryAddress, setDeliveryAddress] = useState(invoice.delivery_address ?? '');
    const [deliveryCourier, setDeliveryCourier] = useState(invoice.delivery_courier ?? '');
    const [deliveryTrackingNumber, setDeliveryTrackingNumber] = useState(
        invoice.delivery_tracking_number ?? ''
    );
    const optionsQuery = useQuery({ queryKey: ['quote-options', 'edit'], queryFn: () => api.quoteOptions({ include_inactive_attributes: 1 }) });

    const lockedReasons = new Map((invoice.orders ?? [])
        .map((order) => [order.id, orderLockReason(order)] as const)
        .filter(([, reason]) => reason !== null));
    const lockedSubtotal = (invoice.orders ?? []).reduce(
        (sum, order) => sum + (lockedReasons.has(order.id) ? Number(order.subtotal ?? 0) : 0),
        0
    );
    const previewItems = items.filter((item) => item.id === undefined || !lockedReasons.has(item.id));
    const previewRequests = previewItems.map((item) => invoiceItemPreviewRequest(
        item,
        invoice.orders?.find((order) => order.id === item.id)?.attribute_quantities ?? {},
        invoice.customer?.type ?? 'Reguler'
    ));
    const previewKey = JSON.stringify(previewRequests);
    const debouncedKey = useDebouncedValue(previewKey, QUOTE_DEBOUNCE_MS);
    const previewReady = debouncedKey === previewKey
        && previewRequests.every((request) => request.product_id !== '' && request.quantity > 0);
    const previewQuery = useQuery({
        queryKey: ['invoice-items-preview', debouncedKey],
        queryFn: ({ signal }) => Promise.all(previewRequests.map((request) => api.quote(request, { signal }))),
        enabled: previewReady,
        retry: false,
    });
    const previewDesignFees = previewItems.map((item) =>
        item.design_mode === 'design_service' ? Number(item.design_fee) || 0 : 0
    );
    const previewTotal = previewQuery.data === undefined
        ? null
        : previewQuery.data.reduce(
            (sum, result, index) => sum + Number(result.quote.subtotal) + previewDesignFees[index],
            lockedSubtotal
        );
    const priorityFee = previewTotal === null
        ? 0
        : editPriorityFeeEstimate(
            previewTotal,
            priority,
            invoice,
            lockedReasons.size > 0,
            optionsQuery.data?.priority_surcharges
        );

    const deliveryFeeValue = deliveryFeeEstimate(deliveryMethod, deliveryFee);
    const isPickup = deliveryMethod !== 'delivery';

    const update = useMutation({
        mutationFn: () => {
            const delivery = buildInvoiceDeliveryPayload({
                deliveryMethod,
                deliveryFee,
                deliveryAddress,
                deliveryCourier,
                deliveryTrackingNumber,
            });

            return api.updateInvoiceItems(invoiceId, {
                deadline: deadline || null,
                priority,
                ...delivery,
                items: items.map((item) => {
                    const lockedOrder = item.id === undefined
                        ? undefined
                        : invoice.orders?.find((order) => order.id === item.id);

                    if (lockedOrder !== undefined && lockedReasons.has(lockedOrder.id)) {
                        return lockedItemSubmission(lockedOrder);
                    }

                    return {
                        ...item,
                        variant_id: item.variant_id || null,
                        sides: item.sides === 2 ? 2 : 1,
                        page_count: Math.max(1, Math.trunc(Number(item.page_count) || 1)),
                        quantity: Number(item.quantity),
                        width: Number(item.width) > 0 ? Number(item.width) : undefined,
                        length: Number(item.length) > 0 ? Number(item.length) : undefined,
                        design_mode: item.design_mode,
                        design_fee: item.design_mode === 'file_ready' ? 0 : Number(item.design_fee) || 0,
                        deadline: item.deadline || null,
                    };
                }),
            });
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['invoice', 'detail', invoiceId] });
            void queryClient.invalidateQueries({ queryKey: ['invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['designer', 'invoices'] });
            void queryClient.invalidateQueries({ queryKey: ['dashboard'] });
            navigate('/designer/orders');
        },
        onError: (error) => {
            setErrors(mapApiErrors(error));
            setNotice(errorMessage(error));
        },
    });

    /** Changes one editable order row without changing the other rows. */
    const handleItemChange = (index: number, patch: Partial<EditableOrderItem>) => {
        setItems((current) => current.map((item, itemIndex) =>
            itemIndex === index ? { ...item, ...patch } : item
        ));
    };

    /** Replaces only one selected attribute type, preserving the other option per type. */
    const handleAttributeChange = (index: number, type: string, value: string) => {
        const current = items[index];
        handleItemChange(index, {
            selected_attributes: setSelectedAttribute(
                optionsQuery.data?.attributes ?? [],
                current.selected_attributes,
                type,
                value
            ),
        });
    };

    /** Adds a new line using an existing invoice line as its starting point. */
    const handleAddItem = () => {
        const template = items[0];

        if (!template) {
            return;
        }

        const { id: _id, ...copy } = template;
        setItems((current) => [...current, { ...copy, file_name: '', notes: '', quantity: '1', deadline: '' }]);
    };

    /** Removes one line while keeping at least one line for a valid invoice. */
    const handleRemoveItem = (index: number) => {
        const target = items[index];

        // Locked lines never render a delete button; this is defense in depth.
        if (target?.id !== undefined && lockedReasons.has(target.id)) {
            return;
        }

        setItems((current) => current.length > 1
            ? current.filter((_, itemIndex) => itemIndex !== index)
            : current
        );
    };

    /** Sends all desired invoice items for server-side quote recalculation. */
    const handleSave = () => {
        setErrors({});
        setNotice(null);
        update.mutate();
    };

    if (optionsQuery.isLoading) {
        return <div role="status" className="flex min-h-48 items-center justify-center"><Spinner className="text-brand-primary h-6 w-6" /></div>;
    }

    if (optionsQuery.isError) {
        return <EmptyState title="Opsi item gagal dimuat" description="Periksa koneksi, lalu coba lagi." action={<Button variant="secondary" onClick={() => optionsQuery.refetch()}>Coba lagi</Button>} />;
    }

    const products = optionsQuery.data?.products ?? [];
    const productOptions = Array.from(new Map((invoice.orders ?? [])
        .filter((order) => order.product_id !== null)
        .map((order) => {
            const productId = order.product_id as string;
            const product = products.find((candidate) => candidate.id === productId);

            return [productId, {
                id: productId,
                label: product?.name ?? 'Konfigurasi item',
                meta: {
                    requires_material: product?.requires_material ?? true,
                    uses_attributes: product?.uses_attributes ?? true,
                    attribute_type_ids: product?.attribute_type_ids ?? [],
                    attribute_ids: product?.attribute_ids ?? [],
                    material_ids: product?.material_ids ?? [],
                    supports_double_sided: product?.supports_double_sided ?? false,
                    supports_pages: product?.supports_pages ?? false,
                    default_pages: product?.default_pages ?? 1,
                    variants: (product?.variants ?? []).filter(
                        (variant) => variant.is_active !== false
                    ),
                    attribute_types: product?.attribute_types ?? [],
                },
            }];
        })).values());
    const attributes = optionsQuery.data?.attributes ?? [];
    const attributeTypes = optionsQuery.data?.attribute_types ?? [];

    return (
        <div className="space-y-6">
            <PageBanner eyebrow="Desainer" title={`Ubah ${invoice.invoice_number}`} description="Item yang belum masuk produksi atau disetujui desainnya masih dapat diubah. Harga dan sisa tagihan dihitung ulang oleh server." />
            <Card>
                <CardHeader><h2 className="font-semibold">Detail tagihan saat ini</h2></CardHeader>
                <CardBody className="flex flex-wrap gap-x-8 gap-y-2 text-sm">
                    <span>Total: <strong>{formatMoney(invoice.grand_total)}</strong></span>
                    <span>Sudah dibayar: <strong>{formatMoney(Number(invoice.grand_total) - Number(invoice.accounts_receivable))}</strong></span>
                    <span>Sisa: <strong>{formatMoney(invoice.accounts_receivable)}</strong></span>
                </CardBody>
            </Card>
            <Card>
                <CardHeader><h2 className="font-semibold">Item pesanan</h2><Button variant="secondary" size="sm" onClick={handleAddItem}>Tambah item</Button></CardHeader>
                <CardBody className="space-y-5">
                    {items.map((item, index) => {
                        const lockReason = item.id === undefined ? undefined : lockedReasons.get(item.id);
                        const storedOrder = item.id === undefined
                            ? undefined
                            : (invoice.orders ?? []).find((order) => order.id === item.id);

                        if (lockReason && storedOrder) {
                            return (
                                <section key={storedOrder.id} className="space-y-2 border-b border-light-border pb-5 last:border-0 dark:border-surface-300">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <h3 className="font-medium">Item {index + 1}</h3>
                                        <Badge tone={lockReason === 'desain disetujui' ? 'secondary' : 'warning'}>
                                            {lockReason === 'desain disetujui' ? 'Terkunci: Desain disetujui' : 'Terkunci: Sudah diproduksi'}
                                        </Badge>
                                    </div>
                                    <p className="text-sm">
                                        {storedOrder.product ?? 'Item'}
                                        {storedOrder.material ? ` | ${storedOrder.material}` : ''}
                                        {` | ${formatQuantity(storedOrder.quantity)}`}
                                        {storedOrder.width !== null && storedOrder.length !== null
                                            ? ` | ${storedOrder.width} x ${storedOrder.length} m`
                                            : ''}
                                        {` | ${formatMoney(storedOrder.subtotal ?? '0')}`}
                                    </p>
                                    {storedOrder.file_name ? (
                                        <p className="text-light-muted text-sm dark:text-gray-400">{storedOrder.file_name}</p>
                                    ) : null}
                                    <p className="text-light-muted text-sm dark:text-gray-400">
                                        Tenggat: {formatDate(storedOrder.effective_deadline ?? storedOrder.deadline ?? invoice.deadline ?? '-')}
                                    </p>
                                </section>
                            );
                        }

                        const meta = productOptions.find((configuration) => configuration.id === item.product_id)?.meta;
                        const allowedMaterialIds = meta?.material_ids ?? [];
                        const variantOptions = (meta?.variants ?? [])
                            .filter((variant) => typeof variant.id === 'string')
                            .map((variant) => ({ id: variant.id as string, label: variant.name }));
                        const currentVariantId = item.variant_id;

                        if (currentVariantId !== null
                            && !variantOptions.some((variant) => variant.id === currentVariantId)) {
                            const storedName = storedOrder?.variant_id === currentVariantId
                                ? storedOrder.variant_name
                                : null;

                            variantOptions.push({
                                id: currentVariantId,
                                label: storedName ?? 'Varian tersimpan',
                            });
                        }

                        return (
                            <section key={item.id ?? `new-${index}`} className="space-y-3 border-b border-light-border pb-5 last:border-0 dark:border-surface-300">
                                <div className="flex items-center justify-between"><h3 className="font-medium">Item {index + 1}</h3><Button variant="ghost" size="sm" disabled={items.length <= 1} onClick={() => handleRemoveItem(index)}>Hapus</Button></div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Select label="Produk" value={item.product_id} error={errors[`items.${index}.product_id`]} onChange={(event) => {
                                        const nextProductId = event.target.value;
                                        const nextProduct = products.find((product) => product.id === nextProductId);

                                        handleItemChange(index, {
                                            product_id: nextProductId,
                                            material_id: materialForProduct(nextProduct, item.material_id),
                                            variant_id: null,
                                            sides: 1,
                                            page_count: nextProduct?.default_pages ?? 1,
                                            selected_attributes: [],
                                        });
                                    }}>
                                        {productOptions.map((configuration) => <option key={configuration.id} value={configuration.id}>{configuration.label}</option>)}
                                    </Select>
                                    {meta?.requires_material === false ? null : (
                                        <Select
                                            label="Bahan"
                                            value={item.material_id ?? ''}
                                            error={errors[`items.${index}.material_id`]}
                                            onChange={(event) => handleItemChange(index, { material_id: event.target.value || null })}
                                        >
                                            <option value="">Pilih bahan</option>
                                            {materialOptionsForEdit(
                                                optionsQuery.data?.materials ?? [],
                                                allowedMaterialIds,
                                                item.material_id === null
                                                    ? null
                                                    : {
                                                        id: item.material_id,
                                                        name: invoice.orders?.[index]?.material ?? 'Bahan tersimpan',
                                                    }
                                            ).map((material) => (
                                                <option key={material.id} value={material.id}>{material.label}</option>
                                            ))}
                                        </Select>
                                    )}
                                    {variantOptions.length > 0 ? (
                                        <Select
                                            label="Varian"
                                            value={item.variant_id ?? ''}
                                            error={errors[`items.${index}.variant_id`]}
                                            onChange={(event) => handleItemChange(index, {
                                                variant_id: event.target.value || null,
                                            })}
                                        >
                                            <option value="">Pilih varian</option>
                                            {variantOptions.map((variant) => (
                                                <option key={variant.id} value={variant.id}>
                                                    {variant.label}
                                                </option>
                                            ))}
                                        </Select>
                                    ) : null}
                                    <Input label="Nama file / item" value={item.file_name} error={errors[`items.${index}.file_name`]} onChange={(event) => handleItemChange(index, { file_name: event.target.value })} />
                                    <Input label="Jumlah" type="number" min="0.01" step="0.01" value={item.quantity} error={errors[`items.${index}.quantity`]} onChange={(event) => handleItemChange(index, { quantity: event.target.value })} />
                                    <Select label="Mode desain" value={item.design_mode} error={errors[`items.${index}.design_mode`]} onChange={(event) => {
                                        const designMode = event.target.value as EditableOrderItem['design_mode'];

                                        handleItemChange(index, {
                                            design_mode: designMode,
                                            ...(designMode === 'file_ready' ? { design_fee: '0' } : {}),
                                        });
                                    }}>
                                        <option value="design_service">Jasa desain</option>
                                        <option value="file_ready">File siap cetak</option>
                                    </Select>
                                    {item.design_mode === 'design_service' ? (
                                        <Input label="Biaya desain" type="number" min="0" step="0.01" value={item.design_fee} error={errors[`items.${index}.design_fee`]} onChange={(event) => handleItemChange(index, { design_fee: event.target.value })} />
                                    ) : null}
                                    <Input label="Lebar (m)" type="number" min="0.01" step="0.01" value={item.width} error={errors[`items.${index}.width`]} onChange={(event) => handleItemChange(index, { width: event.target.value })} />
                                    <Input label="Panjang (m)" type="number" min="0.01" step="0.01" value={item.length} error={errors[`items.${index}.length`]} onChange={(event) => handleItemChange(index, { length: event.target.value })} />
                                    {meta?.supports_double_sided === true ? (
                                        <Select
                                            label="Sisi"
                                            value={item.sides}
                                            error={errors[`items.${index}.sides`]}
                                            onChange={(event) => handleItemChange(index, {
                                                sides: event.target.value === '2' ? 2 : 1,
                                            })}
                                        >
                                            <option value={1}>1 Sisi</option>
                                            <option value={2}>2 Sisi</option>
                                        </Select>
                                    ) : null}
                                    {meta?.supports_pages === true ? (
                                        <Input
                                            label="Jumlah Halaman"
                                            type="number"
                                            min="1"
                                            step="1"
                                            value={item.page_count}
                                            error={errors[`items.${index}.page_count`]}
                                            onChange={(event) => handleItemChange(index, {
                                                page_count: Number(event.target.value),
                                            })}
                                        />
                                    ) : null}
                                    {errors[`items.${index}.selected_attributes`] ? (
                                        <p role="alert" className="text-xs text-red-600 dark:text-red-400 sm:col-span-2">
                                            {errors[`items.${index}.selected_attributes`]}
                                        </p>
                                    ) : null}
                                    {meta?.uses_attributes === false ? null : typesForSelection(
                                        attributeTypes,
                                        attributes,
                                        item.selected_attributes,
                                        true,
                                        meta?.attribute_type_ids ?? []
                                    ).map((type) => {
                                        const typeMeta = (meta?.attribute_types ?? []).find(
                                            (entry) => entry.id === type.id
                                                || (entry.slug !== undefined && entry.slug === type.slug)
                                        );
                                        const allowMultiple = typeMeta?.allow_multiple
                                            ?? type.allow_multiple
                                            ?? false;
                                        const isRequired = typeMeta?.is_required ?? false;
                                        const baseLabel = type.is_active
                                            ? type.name
                                            : `${type.name} (nonaktif)`;
                                        const label = isRequired
                                            ? `${baseLabel} (Wajib)`
                                            : baseLabel;
                                        const optionsForType = selectableAttributes(
                                            attributes,
                                            type.slug,
                                            item.selected_attributes,
                                            meta?.attribute_ids ?? []
                                        );

                                        if (allowMultiple) {
                                            return (
                                                <div key={type.slug} className="space-y-2 sm:col-span-2">
                                                    <p className="text-light-muted text-[10px] font-semibold tracking-wider uppercase dark:text-gray-400">
                                                        {label}
                                                    </p>
                                                    <div className="grid gap-2 sm:grid-cols-2">
                                                        {optionsForType.map((attribute) => (
                                                            <Checkbox
                                                                key={attribute.id}
                                                                label={`${attribute.name}${attribute.is_active ? '' : ' (nonaktif)'}`}
                                                                checked={item.selected_attributes.includes(attribute.id)}
                                                                onChange={() => handleItemChange(index, {
                                                                    selected_attributes: toggleSelectedAttribute(
                                                                        attributes,
                                                                        item.selected_attributes,
                                                                        attribute.id
                                                                    ),
                                                                })}
                                                            />
                                                        ))}
                                                    </div>
                                                </div>
                                            );
                                        }

                                        return (
                                            <Select
                                                key={type.slug}
                                                label={label}
                                                value={selectedAttributeId(attributes, item.selected_attributes, type.slug)}
                                                onChange={(event) => handleAttributeChange(index, type.slug, event.target.value)}
                                            >
                                                <option value="">Tanpa {type.name}</option>
                                                {optionsForType.map((attribute) => (
                                                    <option key={attribute.id} value={attribute.id}>
                                                        {attribute.name}{attribute.is_active ? '' : ' (nonaktif)'}
                                                    </option>
                                                ))}
                                            </Select>
                                        );
                                    })}
                                    <Input label="Catatan" value={item.notes} error={errors[`items.${index}.notes`]} onChange={(event) => handleItemChange(index, { notes: event.target.value })} />
                                    <Input label="Tenggat item (opsional)" type="date" value={item.deadline} error={errors[`items.${index}.deadline`]} onChange={(event) => handleItemChange(index, { deadline: event.target.value })} />
                                </div>
                            </section>
                        );
                    })}
                    <Input label="Tenggat" type="date" value={deadline} error={errors.deadline} onChange={(event) => setDeadline(event.target.value)} />
                    <Select
                        label="Prioritas"
                        value={priority}
                        error={errors.priority}
                        disabled={lockedReasons.size > 0}
                        hint={lockedReasons.size > 0 ? 'Prioritas tidak dapat diubah karena ada item yang sudah dikerjakan.' : undefined}
                        onChange={(event) => setPriority(Number(event.target.value))}
                    >
                        {PRIORITY_OPTIONS.map((option) => (
                            <option key={option} value={option}>{prioritySurchargeHint(option, optionsQuery.data?.priority_surcharges)}</option>
                        ))}
                    </Select>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Select
                            label="Metode Pengiriman"
                            value={deliveryMethod}
                            error={errors.delivery_method}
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
                            error={errors.delivery_fee}
                            onChange={(event) => setDeliveryFee(event.target.value)}
                        />
                        <Input
                            label="Alamat Pengiriman"
                            type="text"
                            maxLength={500}
                            className="disabled:cursor-not-allowed disabled:opacity-60"
                            disabled={isPickup}
                            value={deliveryAddress}
                            error={errors.delivery_address}
                            onChange={(event) => setDeliveryAddress(event.target.value)}
                        />
                        <Input
                            label="Kurir"
                            type="text"
                            maxLength={100}
                            className="disabled:cursor-not-allowed disabled:opacity-60"
                            disabled={isPickup}
                            value={deliveryCourier}
                            error={errors.delivery_courier}
                            onChange={(event) => setDeliveryCourier(event.target.value)}
                        />
                        <Input
                            label="No. Resi"
                            type="text"
                            maxLength={100}
                            className="disabled:cursor-not-allowed disabled:opacity-60"
                            disabled={isPickup}
                            value={deliveryTrackingNumber}
                            error={errors.delivery_tracking_number}
                            onChange={(event) => setDeliveryTrackingNumber(event.target.value)}
                        />
                    </div>
                    <div aria-live="polite" className="space-y-1 text-sm">
                        {previewQuery.isFetching && previewQuery.data === undefined ? (
                            <p className="text-light-muted-strong dark:text-gray-400">Menunggu penawaran...</p>
                        ) : previewQuery.isError ? (
                            <p role="alert" className="text-red-600 dark:text-red-400">{errorMessage(previewQuery.error)}</p>
                        ) : previewTotal !== null ? (
                            <>
                                <p className="text-light-muted-strong dark:text-gray-400">Subtotal: <strong>{formatMoney(previewTotal)}</strong></p>
                                {priorityFee > 0 ? (
                                    <p className="text-light-muted-strong dark:text-gray-400">Biaya prioritas: <strong>{formatMoney(priorityFee)}</strong></p>
                                ) : null}
                                {deliveryFeeValue > 0 ? (
                                    <p className="text-light-muted-strong dark:text-gray-400">Biaya kirim: <strong>{formatMoney(deliveryFeeValue)}</strong></p>
                                ) : null}
                                <p className="text-light-text dark:text-gray-100">Perkiraan total: <strong>{formatMoney(previewTotal + priorityFee + deliveryFeeValue)}</strong></p>
                            </>
                        ) : null}
                    </div>
                    {notice ? <p role="alert" className="text-sm text-red-600">{notice}</p> : null}
                    {errors.items ? <p role="alert" className="text-sm text-red-600">{errors.items}</p> : null}
                    <div className="flex flex-wrap gap-3"><Button variant="secondary" onClick={() => navigate('/designer/orders')}>Batal</Button><Button loading={update.isPending} onClick={handleSave}>Simpan perubahan</Button></div>
                </CardBody>
            </Card>
        </div>
    );
}
