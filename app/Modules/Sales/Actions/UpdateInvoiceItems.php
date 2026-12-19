<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Exceptions\InvalidAttributeSelectionException;
use App\Exceptions\InvalidMaterialSelectionException;
use App\Exceptions\InvalidProductAttributeSelectionException;
use App\Exceptions\InvalidVariantSelectionException;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Material;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Product;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\MaterialAvailability;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use App\Support\PriorityPricing;
use App\Support\SafeBroadcast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Replaces invoice order items and recalculates balances before production starts. */
final class UpdateInvoiceItems
{
    /** Injects the server-side quote calculator. */
    public function __construct(
        private readonly CalculateQuote $quote,
        private readonly MaterialAvailability $availability,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Reprices all submitted items, preserves payment rows, and records the change atomically.
     *
     * @param  array{deadline?: string|null, priority?: int|string, delivery_method?: string|null, delivery_fee?: numeric|null, delivery_address?: string|null, delivery_courier?: string|null, delivery_tracking_number?: string|null, items: array<int, array<string, mixed>>}  $data
     *
     * @throws ValidationException
     * @throws HttpException
     */
    public function execute(Invoice $invoice, array $data, User $designer): Invoice
    {
        $branchId = $designer->branch_id;

        if ($branchId === null) {
            throw ValidationException::withMessages([
                'branch_id' => 'Desainer harus ditugaskan ke cabang.',
            ]);
        }

        $updatedInvoice = DB::transaction(function () use ($invoice, $data, $designer, $branchId): Invoice {
            // Locked for the fee snapshot so a concurrent branch rate change cannot interleave.
            $branch = Branch::query()
                ->whereKey($branchId)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedInvoice = Invoice::query()
                ->whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();
            $existingOrders = $lockedInvoice->orders()
                ->with(['product', 'material', 'variant'])
                ->lockForUpdate()
                ->get();

            if ($designer->role === 'designer') {
                $existingOrders->load('designer');
            }

            // Invoice-wide allowance: any attribute already stored on this invoice may be kept.
            $invoiceAttributeIds = $existingOrders
                ->flatMap(static fn (Order $order): array => is_array($order->selected_attributes)
                    ? $order->selected_attributes
                    : [])
                ->unique()
                ->values()
                ->all();

            if ($lockedInvoice->status === 3) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice sudah dibatalkan.',
                ]);
            }

            if ($lockedInvoice->status === 2) {
                throw new HttpException(409, 'Invoice lunas tidak dapat diubah.');
            }

            if ($existingOrders->contains(
                static fn (Order $order): bool => (bool) $order->is_manual_price
            )) {
                throw new HttpException(409, 'Invoice dengan harga manual tidak dapat diubah.');
            }

            $storedDeliveryMethod = (string) ($lockedInvoice->delivery_method ?: 'pickup');
            $submittedDeliveryMethod = $data['delivery_method'] ?? null;
            $deliveryMethod = is_string($submittedDeliveryMethod)
                && in_array($submittedDeliveryMethod, ['pickup', 'delivery'], true)
                ? $submittedDeliveryMethod
                : $storedDeliveryMethod;

            if ($deliveryMethod === 'pickup') {
                $deliveryFee = 0.0;
                $deliveryAddress = null;
                $deliveryCourier = null;
                $deliveryTracking = null;
            } else {
                $deliveryFee = array_key_exists('delivery_fee', $data)
                    ? round(max(0.0, (float) ($data['delivery_fee'] ?? 0)), 2)
                    : round((float) ($lockedInvoice->delivery_fee ?? 0), 2);
                $deliveryAddress = array_key_exists('delivery_address', $data)
                    ? $this->normalizeText($data['delivery_address'])
                    : $lockedInvoice->delivery_address;
                $deliveryCourier = array_key_exists('delivery_courier', $data)
                    ? $this->normalizeText($data['delivery_courier'])
                    : $lockedInvoice->delivery_courier;
                $deliveryTracking = array_key_exists('delivery_tracking_number', $data)
                    ? $this->normalizeText($data['delivery_tracking_number'])
                    : $lockedInvoice->delivery_tracking_number;
            }

            $lockedOrders = $existingOrders->filter($this->isLocked(...));

            $storedPriority = (int) $lockedInvoice->priority;
            $newPriority = array_key_exists('priority', $data)
                ? (int) $data['priority']
                : $storedPriority;
            $priorityChanged = $newPriority !== $storedPriority;

            if ($priorityChanged && $lockedOrders->isNotEmpty()) {
                throw new HttpException(
                    409,
                    'Prioritas invoice tidak dapat diubah karena terdapat item yang sudah dikerjakan.'
                );
            }

            $allowedMaterialIds = $existingOrders
                ->map(static fn (Order $order): ?string => $order->material_id)
                ->filter()
                ->unique()
                ->all();

            $customerType = $lockedInvoice->customer()->value('type') ?: 'Reguler';
            $lines = [];
            $subtotal = 0.0;
            $totalCost = 0.0;
            $retainedIds = [];

            foreach ($data['items'] as $index => $item) {
                $materialId = $item['material_id'] ?? null;
                $material = null;

                $selectedAttributes = is_array($item['selected_attributes'] ?? null)
                    ? array_values($item['selected_attributes'])
                    : [];

                $existingOrder = null;

                if (isset($item['id'])) {
                    $existingOrder = $existingOrders->firstWhere('id', $item['id']);

                    if (! $existingOrder instanceof Order) {
                        throw ValidationException::withMessages([
                            "items.{$index}.id" => 'Item tidak termasuk dalam invoice ini.',
                        ]);
                    }

                    $retainedIds[] = $existingOrder->id;
                }

                $storedQuantities = $existingOrder instanceof Order
                    ? ($existingOrder->attribute_quantities ?? [])
                    : [];
                $quantities = array_key_exists('attribute_quantities', $item)
                    ? AttributeQuantities::normalize($item['attribute_quantities'], $selectedAttributes)
                    : AttributeQuantities::normalize($storedQuantities, $selectedAttributes);
                $existingQuantities = AttributeQuantities::normalize($storedQuantities, $selectedAttributes);

                $storedDesignMode = $existingOrder instanceof Order
                    ? (string) ($existingOrder->design_mode ?: 'design_service')
                    : null;
                $storedDesignFee = $existingOrder instanceof Order
                    ? round((float) $existingOrder->design_fee, 2)
                    : 0.0;

                $designModeSupplied = is_string($item['design_mode'] ?? null) && $item['design_mode'] !== '';
                $designFeeSupplied = array_key_exists('design_fee', $item)
                    && $item['design_fee'] !== null
                    && $item['design_fee'] !== '';

                $suppliedDesignMode = $designModeSupplied ? $item['design_mode'] : $storedDesignMode;
                $suppliedDesignFee = $designFeeSupplied
                    ? round((float) $item['design_fee'], 2)
                    : $storedDesignFee;

                if ($suppliedDesignMode === 'file_ready') {
                    $suppliedDesignFee = 0.0;
                }

                // C2: only a whole unchanged line is grandfathered; no client flag widens this.
                $unchanged = $existingOrder instanceof Order
                    && strtolower($existingOrder->product_id ?? '') === strtolower((string) $item['product_id'])
                    && strtolower($existingOrder->material_id ?? '') === strtolower((string) ($item['material_id'] ?? ''))
                    && $this->sameNullableUuid($existingOrder->variant_id, $item['variant_id'] ?? null)
                    && (int) ($existingOrder->sides ?? 1) === (int) ($item['sides'] ?? 1)
                    && (int) ($existingOrder->page_count ?? 1) === (int) ($item['page_count'] ?? 1)
                    && $this->normalizeAttributeSet($existingOrder->selected_attributes)
                        === $this->normalizeAttributeSet($selectedAttributes)
                    && $existingQuantities === $quantities
                    && Decimal::money($existingOrder->quantity) === Decimal::money($item['quantity'])
                    && $this->sameNullableNumber($existingOrder->width, $item['width'] ?? null)
                    && $this->sameNullableNumber($existingOrder->length, $item['length'] ?? null)
                    && $this->normalizeText($existingOrder->file_name) === $this->normalizeText($item['file_name'] ?? null)
                    && $this->normalizeText($existingOrder->notes) === $this->normalizeText($item['notes'] ?? null)
                    && $this->sameNullableDate($existingOrder->getAttribute('deadline'), $item['deadline'] ?? null)
                    && $suppliedDesignMode === $storedDesignMode
                    && $suppliedDesignFee === $storedDesignFee;

                // A line already in production or with an approved design is preserved verbatim.
                if ($existingOrder instanceof Order
                    && $lockedOrders->contains(
                        static fn (Order $order): bool => $order->id === $existingOrder->id
                    )) {
                    if (! $unchanged) {
                        throw new HttpException(
                            409,
                            'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat diubah.'
                        );
                    }

                    $subtotal += (float) $existingOrder->subtotal;
                    $totalCost += (float) $existingOrder->cost;

                    continue;
                }

                if (! $unchanged
                    && $designer->role === 'designer'
                    && $existingOrder instanceof Order
                    && $existingOrder->designer_id !== null
                    && $existingOrder->designer_id !== $designer->id) {
                    throw new HttpException(
                        409,
                        'Desain sudah diambil oleh '.(optional($existingOrder->designer)->name ?? 'desainer lain').'.'
                    );
                }

                if ($materialId !== null) {
                    $material = Material::query()->withTrashed()->findOrFail($materialId);
                }

                $product = Product::query()->find($item['product_id']);

                if (! $product instanceof Product || $product->branch_id !== $branchId) {
                    throw ValidationException::withMessages([
                        "items.{$index}.product_id" => 'Produk tidak tersedia di cabang ini.',
                    ]);
                }

                if ($materialId !== null
                    && ! $this->availability->isAvailable($material, $branchId)
                    && ($material->trashed()
                        || ! in_array($material->id, $allowedMaterialIds, true))) {
                    throw ValidationException::withMessages([
                        "items.{$index}.material_id" => 'Bahan tidak aktif atau tidak tersedia di cabang ini.',
                    ]);
                }

                try {
                    $quote = $this->quote->execute([
                        'product_id' => $item['product_id'],
                        'material_id' => $materialId,
                        'variant_id' => $item['variant_id'] ?? null,
                        'sides' => $item['sides'] ?? null,
                        'page_count' => $item['page_count'] ?? null,
                        'selected_attributes' => $selectedAttributes,
                        'attribute_quantities' => $quantities,
                        'quantity' => $item['quantity'],
                        'width' => $item['width'] ?? null,
                        'length' => $item['length'] ?? null,
                        'customer_type' => $customerType,
                        'branch_id' => $branchId,
                        'inactive_attribute_allowance' => $unchanged ? $invoiceAttributeIds : [],
                        'inactive_variant_allowance' => $unchanged
                            && $existingOrder->variant_id !== null
                            ? [$existingOrder->variant_id]
                            : [],
                        'skip_product_capability_checks' => $unchanged,
                    ]);
                } catch (InvalidVariantSelectionException $exception) {
                    throw ValidationException::withMessages([
                        "items.{$index}.variant_id" => $exception->getMessage(),
                    ]);
                } catch (InvalidMaterialSelectionException $exception) {
                    throw ValidationException::withMessages([
                        "items.{$index}.material_id" => $exception->getMessage(),
                    ]);
                } catch (InvalidAttributeSelectionException|InvalidProductAttributeSelectionException $exception) {
                    throw ValidationException::withMessages([
                        "items.{$index}.selected_attributes" => $exception->getMessage(),
                    ]);
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages([
                        "items.{$index}.product_id" => $exception->getMessage(),
                    ]);
                }

                if ((float) $quote['area'] > 999999.99) {
                    throw ValidationException::withMessages([
                        "items.{$index}.width" => 'Luas yang dihitung melebihi batas invoice.',
                    ]);
                }

                if ($designModeSupplied) {
                    $designMode = (string) $item['design_mode'];
                } elseif ($unchanged) {
                    $designMode = $storedDesignMode;
                } else {
                    $designMode = (bool) $product->requires_design ? 'design_service' : 'file_ready';
                }

                if (! in_array($designMode, ['file_ready', 'design_service'], true)) {
                    $designMode = (bool) $product->requires_design ? 'design_service' : 'file_ready';
                }

                if ($designMode === 'file_ready') {
                    $designFee = 0.0;
                } elseif ($designFeeSupplied) {
                    $designFee = round(max(0.0, (float) $item['design_fee']), 2);
                } elseif ($unchanged) {
                    $designFee = $storedDesignFee;
                } else {
                    $designFee = 0.0;
                }

                $lineSubtotal = round((float) $quote['subtotal'] + $designFee, 2);
                $lineProfit = round($lineSubtotal - (float) $quote['cost'], 2);

                $lines[] = [
                    'existing' => $existingOrder,
                    'product_id' => $quote['product_id'],
                    'material_id' => $quote['material_id'],
                    'variant_id' => is_string($quote['variant_id']) ? $quote['variant_id'] : null,
                    'variant_name' => is_string($quote['variant_name']) ? $quote['variant_name'] : null,
                    'sides' => (int) $quote['sides'],
                    'page_count' => (int) $quote['page_count'],
                    'setup_fee' => Decimal::money($quote['setup_fee']),
                    'customer_type' => $quote['customer_type'],
                    'reseller_discount_percent' => $quote['reseller_discount_percent'],
                    'quantity_discount_percent' => $quote['quantity_discount_percent'],
                    'discount_amount' => $quote['discount_amount'],
                    'file_name' => $this->normalizeText($item['file_name'] ?? null),
                    'notes' => $this->normalizeText($item['notes'] ?? null),
                    'deadline' => $this->normalizeOptionalDate($item['deadline'] ?? null),
                    'area' => $quote['area'],
                    'width' => $item['width'] ?? null,
                    'length' => $item['length'] ?? null,
                    'selected_attributes' => $selectedAttributes,
                    'attribute_quantities' => $quantities,
                    'quantity' => $quote['quantity'],
                    'unit_price' => $quote['unit_price'],
                    'subtotal' => Decimal::money($lineSubtotal),
                    'cost' => $quote['cost'],
                    'profit' => Decimal::money($lineProfit),
                    'design_mode' => $designMode,
                    'design_fee' => Decimal::money($designFee),
                    'requires_design' => $unchanged
                        ? (bool) $existingOrder->requires_design
                        : $designMode === 'design_service',
                    'design_status' => $unchanged
                        ? (int) $existingOrder->design_status
                        : ($designMode === 'design_service' ? 0 : 2),
                    'designer_id' => $unchanged ? $existingOrder->designer_id : null,
                    'design_approved_at' => $unchanged ? $existingOrder->design_approved_at : null,
                    'priority' => $priorityChanged || ! $existingOrder instanceof Order
                        ? $newPriority
                        : (int) $existingOrder->priority,
                ];
                $subtotal += $lineSubtotal;
                $totalCost += (float) $quote['cost'];
            }

            if ($lockedOrders->contains(
                static fn (Order $order): bool => ! in_array($order->id, $retainedIds, true)
            )) {
                throw new HttpException(
                    409,
                    'Item yang sudah masuk produksi atau desainnya disetujui tidak dapat dihapus.'
                );
            }

            $itemsSubtotal = round($subtotal, 2);

            if (! $priorityChanged && $lockedInvoice->priority_fee_type !== null && $lockedOrders->isNotEmpty()) {
                // A pinned invoice keeps the rates it was created with while production is underway.
                $priorityPricing = PriorityPricing::pinned(
                    (string) $lockedInvoice->priority_fee_type,
                    (string) $lockedInvoice->priority_fee_value,
                    $itemsSubtotal,
                );
            } elseif (! $priorityChanged && $lockedInvoice->priority_fee_type === null) {
                // Legacy invoice: never start charging a fee the customer did not agree to.
                $priorityPricing = ['priority_fee_type' => null, 'priority_fee_value' => '0.00', 'priority_fee' => '0.00'];
            } else {
                $priorityPricing = PriorityPricing::forInvoice($branch, $newPriority, $itemsSubtotal);
            }

            $priorityFee = round((float) $priorityPricing['priority_fee'], 2);
            $discountCap = round($itemsSubtotal + $priorityFee, 2);
            $discount = round((float) $lockedInvoice->discount, 2);

            if ($discount > $discountCap) {
                throw ValidationException::withMessages([
                    'discount' => 'Diskon invoice melebihi subtotal item yang baru.',
                ]);
            }

            $grandTotal = round($discountCap + $deliveryFee - $discount, 2);
            $totalPaid = round((float) $lockedInvoice->payments()->sum('amount'), 2);

            if ($totalPaid > $grandTotal) {
                throw ValidationException::withMessages([
                    'items' => 'Total baru tidak boleh lebih kecil dari pembayaran yang sudah diterima.',
                ]);
            }

            $before = [
                'grand_total' => Decimal::money($lockedInvoice->grand_total),
                'accounts_receivable' => Decimal::money($lockedInvoice->accounts_receivable),
                'priority' => $storedPriority,
                'priority_fee' => Decimal::money($lockedInvoice->priority_fee),
                'delivery_method' => $storedDeliveryMethod,
                'delivery_fee' => Decimal::money($lockedInvoice->delivery_fee ?? 0),
                'delivery_address' => $lockedInvoice->delivery_address,
                'delivery_courier' => $lockedInvoice->delivery_courier,
                'delivery_tracking_number' => $lockedInvoice->delivery_tracking_number,
                'orders' => $existingOrders->map(static fn (Order $order): array => [
                    'id' => $order->id,
                    'product_id' => $order->product_id,
                    'material_id' => $order->material_id,
                    'variant_id' => $order->variant_id,
                    'variant_name' => $order->variant_name,
                    'sides' => (int) ($order->sides ?? 1),
                    'page_count' => (int) ($order->page_count ?? 1),
                    'file_name' => $order->file_name,
                    'notes' => $order->notes,
                    'deadline' => $order->getAttribute('deadline'),
                    'quantity' => (string) $order->quantity,
                    'width' => $order->width,
                    'length' => $order->length,
                    'selected_attributes' => $order->selected_attributes ?? [],
                    'attribute_quantities' => $order->attribute_quantities ?? [],
                ])->all(),
            ];

            if ($designer->role === 'designer') {
                foreach ($existingOrders as $order) {
                    if (! in_array($order->id, $retainedIds, true)
                        && $order->designer_id !== null
                        && $order->designer_id !== $designer->id) {
                        throw new HttpException(
                            409,
                            'Desain sudah diambil oleh '.(optional($order->designer)->name ?? 'desainer lain').'.'
                        );
                    }
                }
            }

            foreach ($existingOrders as $existingOrder) {
                if (! in_array($existingOrder->id, $retainedIds, true)) {
                    $existingOrder->delete();
                }
            }

            foreach ($lines as $line) {
                /** @var Order|null $existingOrder */
                $existingOrder = $line['existing'];
                unset($line['existing']);
                $orderData = [
                    ...$line,
                    'invoice_id' => $lockedInvoice->id,
                    'operator_id' => $existingOrder?->operator_id,
                    'ordered_at' => $existingOrder->ordered_at ?? now()->toDateString(),
                    'status' => 0,
                    'pickup_status' => 0,
                    'is_manual_price' => false,
                ];

                if ($existingOrder instanceof Order) {
                    $existingOrder->update($orderData);
                    $order = $existingOrder->refresh();
                    $statusNote = 'Order item updated';
                } else {
                    $order = Order::create($orderData);
                    $statusNote = 'Order item added during invoice update';
                }

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => 0,
                    'user_id' => $designer->id,
                    'user_name' => $designer->name,
                    'notes' => $statusNote,
                ]);
            }

            $receivable = round($grandTotal - $totalPaid, 2);

            if (array_key_exists('deadline', $data)) {
                $lockedInvoice->deadline = $data['deadline'];
            }

            $lockedInvoice->grand_total = $grandTotal;
            $lockedInvoice->total_cost = round($totalCost, 2);
            $lockedInvoice->total_profit = round($grandTotal - $totalCost, 2);
            $lockedInvoice->accounts_receivable = $receivable;
            $lockedInvoice->priority = $newPriority;
            $lockedInvoice->priority_fee_type = $priorityPricing['priority_fee_type'];
            $lockedInvoice->priority_fee_value = $priorityPricing['priority_fee_value'];
            $lockedInvoice->priority_fee = $priorityPricing['priority_fee'];
            $lockedInvoice->delivery_method = $deliveryMethod;
            $lockedInvoice->delivery_fee = Decimal::money($deliveryFee);
            $lockedInvoice->delivery_address = $deliveryAddress;
            $lockedInvoice->delivery_courier = $deliveryCourier;
            $lockedInvoice->delivery_tracking_number = $deliveryTracking;
            $lockedInvoice->dp_amount = round((float) $lockedInvoice->payments()
                ->where('type', 'down_payment')->sum('amount'), 2);
            $lockedInvoice->status = $receivable === 0.0 ? 2 : ($totalPaid > 0 ? 1 : 0);
            if ($receivable === 0.0) {
                $lockedInvoice->payment_date = $lockedInvoice->payment_date ?: now()->toDateString();
            }
            $lockedInvoice->save();

            $this->audit->record(
                $designer,
                'UPDATE',
                'Memperbarui item invoice '.$lockedInvoice->invoice_number,
                $lockedInvoice,
                [
                    'before' => $before,
                    'after' => [
                        'grand_total' => Decimal::money($grandTotal),
                        'accounts_receivable' => Decimal::money($receivable),
                        'priority' => $newPriority,
                        'priority_fee' => $priorityPricing['priority_fee'],
                        'delivery_method' => $deliveryMethod,
                        'delivery_fee' => Decimal::money($deliveryFee),
                        'delivery_address' => $deliveryAddress,
                        'delivery_courier' => $deliveryCourier,
                        'delivery_tracking_number' => $deliveryTracking,
                        'orders' => $lockedInvoice->orders()->get()->map(static fn (Order $order): array => [
                            'id' => $order->id,
                            'product_id' => $order->product_id,
                            'material_id' => $order->material_id,
                            'variant_id' => $order->variant_id,
                            'variant_name' => $order->variant_name,
                            'sides' => (int) ($order->sides ?? 1),
                            'page_count' => (int) ($order->page_count ?? 1),
                            'file_name' => $order->file_name,
                            'notes' => $order->notes,
                            'deadline' => $order->getAttribute('deadline'),
                            'quantity' => (string) $order->quantity,
                            'width' => $order->width,
                            'length' => $order->length,
                            'selected_attributes' => $order->selected_attributes ?? [],
                            'attribute_quantities' => $order->attribute_quantities ?? [],
                            'design_mode' => $order->design_mode,
                            'design_fee' => Decimal::money($order->design_fee),
                        ])->all(),
                    ],
                ],
                $branchId,
            );

            return $lockedInvoice->load(['customer', 'branch', 'designer', 'orders.invoice', 'payments']);
        });

        SafeBroadcast::orderUpdated($branchId, $designer);

        return $updatedInvoice;
    }

    /**
     * A line is locked once production started or its design is approved by the customer.
     */
    private function isLocked(Order $order): bool
    {
        return (int) $order->status !== 0
            || $order->design_approved_at !== null
            || ((bool) $order->requires_design && (int) $order->design_status === 2)
            || (bool) $order->is_outsourced;
    }

    /** Compares nullable dimensions so an omitted value only matches a stored null. */
    private function sameNullableNumber(mixed $stored, mixed $submitted): bool
    {
        if ($stored === null || $stored === '') {
            return $submitted === null || $submitted === '';
        }

        if ($submitted === null || $submitted === '') {
            return false;
        }

        return round((float) $stored, 2) === round((float) $submitted, 2);
    }

    /**
     * @return list<string>
     */
    private function normalizeAttributeSet(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): ?string => is_string($id) && $id !== '' ? strtolower($id) : null,
            $value
        ))));

        sort($ids);

        return $ids;
    }

    /** Compares nullable UUIDs case-insensitively so null/omitted/empty are equal. */
    private function sameNullableUuid(mixed $stored, mixed $submitted): bool
    {
        $normalize = static function (mixed $value): ?string {
            if (! is_string($value)) {
                return null;
            }

            $trimmed = strtolower(trim($value));

            return $trimmed === '' ? null : $trimmed;
        };

        return $normalize($stored) === $normalize($submitted);
    }

    /** Trims optional text, storing empty values as null. */
    private function normalizeText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /** Compares optional dates after normalizing both sides to YYYY-MM-DD. */
    private function sameNullableDate(mixed $stored, mixed $submitted): bool
    {
        return $this->normalizeOptionalDate($stored) === $this->normalizeOptionalDate($submitted);
    }

    /** Normalizes an optional date value to a YYYY-MM-DD string. */
    private function normalizeOptionalDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : Carbon::parse($trimmed)->toDateString();
    }
}
