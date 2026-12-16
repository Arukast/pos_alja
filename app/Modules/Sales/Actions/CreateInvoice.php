<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Exceptions\InvalidAttributeSelectionException;
use App\Exceptions\InvalidMaterialSelectionException;
use App\Exceptions\InvalidProductAttributeSelectionException;
use App\Exceptions\InvalidVariantSelectionException;
use App\Models\Branch;
use App\Models\Customer;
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

/**
 * Membuat invoice baru beserta item pesanan, log status awal, dan jejak audit dalam satu transaksi.
 */
final class CreateInvoice
{
    /**
     * Membuat instance aksi pembuatan invoice.
     */
    public function __construct(
        private readonly CalculateQuote $quote,
        private readonly MaterialAvailability $availability,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Menghitung ulang harga dari server, menyimpan invoice beserta item pesanan, dan menyiarkan pembaruan.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function execute(array $data, User $designer): Invoice
    {
        $branchId = $designer->branch_id;

        if ($branchId === null) {
            throw ValidationException::withMessages([
                'branch_id' => 'Desainer harus ditugaskan ke cabang.',
            ]);
        }

        $invoice = DB::transaction(function () use ($data, $designer, $branchId): Invoice {
            $now = now();
            $today = $now->toDateString();
            $customer = Customer::findOrFail($data['customer_id']);
            $customerType = $customer->type ?: 'Reguler';
            $allowed = $customer->institutions ?: [$customer->institution];
            $requested = $data['institution'] ?? null;

            if ($requested !== null && ! in_array($requested, $allowed, true)) {
                throw ValidationException::withMessages([
                    'institution' => 'Institusi tidak termasuk pilihan pelanggan ini.',
                ]);
            }

            $snapshot = $requested ?? $allowed[0];

            // Serialize invoice numbering per branch.
            $branch = Branch::query()->whereKey($branchId)->lockForUpdate()->first();

            $lines = [];
            $orderIds = [];
            $subtotal = 0.0;
            $totalCost = 0.0;

            foreach ($data['items'] as $index => $item) {
                $product = Product::query()->with(['category'])->findOrFail($item['product_id']);

                if ($product->branch_id !== $branchId) {
                    throw ValidationException::withMessages([
                        "items.{$index}.product_id" => 'Produk tidak tersedia di cabang ini.',
                    ]);
                }

                $materialId = $item['material_id'] ?? null;

                if ($materialId !== null) {
                    $material = Material::query()->withTrashed()->findOrFail($materialId);

                    if (! $this->availability->isAvailable($material, $branchId)) {
                        throw ValidationException::withMessages([
                            "items.{$index}.material_id" => 'Bahan tidak aktif atau tidak tersedia di cabang ini.',
                        ]);
                    }
                }

                $quantities = AttributeQuantities::normalize(
                    $item['attribute_quantities'] ?? [],
                    $item['selected_attributes'] ?? []
                );

                try {
                    $quote = $this->quote->execute([
                        'product_id' => $item['product_id'],
                        'material_id' => $materialId,
                        'variant_id' => $item['variant_id'] ?? null,
                        'sides' => $item['sides'] ?? null,
                        'page_count' => $item['page_count'] ?? null,
                        'selected_attributes' => $item['selected_attributes'] ?? [],
                        'attribute_quantities' => $quantities,
                        'quantity' => $item['quantity'],
                        'width' => $item['width'] ?? null,
                        'length' => $item['length'] ?? null,
                        'customer_type' => $customerType,
                        'branch_id' => $branchId,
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

                $isManual = (bool) ($item['is_manual_price'] ?? false);

                if ($isManual) {
                    if (! isset($item['unit_price'], $item['cost'])) {
                        throw ValidationException::withMessages([
                            "items.{$index}.unit_price" => 'Harga manual memerlukan harga satuan dan biaya.',
                        ]);
                    }

                    $factor = $product->selling_unit === 'm2'
                        ? (float) $quote['area']
                        : 1.0;

                    $unitPrice = round((float) $item['unit_price'], 2);
                    $unitCost = round((float) $item['cost'], 2);

                    if ($unitPrice <= 0 || $unitCost < 0 || $unitCost > $unitPrice) {
                        throw ValidationException::withMessages([
                            "items.{$index}.unit_price" => 'Harga manual memerlukan harga positif dan biaya tidak melebihi harga.',
                        ]);
                    }
                    $lineSubtotal = round($unitPrice * (float) $quote['quantity'] * $factor, 2);
                    $lineCost = round($unitCost * (float) $quote['quantity'] * $factor, 2);

                    $quote = array_merge($quote, [
                        'unit_price' => $unitPrice,
                        'unit_cost' => $unitCost,
                        'subtotal' => $lineSubtotal,
                        'cost' => $lineCost,
                        'profit' => round($lineSubtotal - $lineCost, 2),
                        'discount_amount' => '0.00',
                        'reseller_discount_percent' => '0.00',
                        'quantity_discount_percent' => '0.00',
                    ]);
                }

                $designMode = is_string($item['design_mode'] ?? null)
                    ? $item['design_mode']
                    : ((bool) $product->requires_design ? 'design_service' : 'file_ready');

                if (! in_array($designMode, ['file_ready', 'design_service'], true)) {
                    $designMode = (bool) $product->requires_design ? 'design_service' : 'file_ready';
                }

                // A file-ready line never charges a design fee.
                $designFee = $designMode === 'design_service'
                    ? round(max(0.0, (float) ($item['design_fee'] ?? 0)), 2)
                    : 0.0;

                $lineSubtotal = round((float) $quote['subtotal'] + $designFee, 2);
                $lineProfit = round($lineSubtotal - (float) $quote['cost'], 2);

                $lines[] = [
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
                    'file_name' => $this->normalizeOptionalText($item['file_name'] ?? null),
                    'notes' => $this->normalizeOptionalText($item['notes'] ?? null),
                    'area' => $quote['area'],
                    'width' => $item['width'] ?? null,
                    'length' => $item['length'] ?? null,
                    'selected_attributes' => $this->normalizeAttributeIds($item['selected_attributes'] ?? []),
                    'attribute_quantities' => $quantities,
                    'quantity' => $quote['quantity'],
                    'unit_price' => $quote['unit_price'],
                    'subtotal' => Decimal::money($lineSubtotal),
                    'cost' => $quote['cost'],
                    'profit' => Decimal::money($lineProfit),
                    'is_manual_price' => $isManual,
                    'design_mode' => $designMode,
                    'design_fee' => Decimal::money($designFee),
                    'requires_design' => $designMode === 'design_service',
                    'design_status' => $designMode === 'design_service' ? 0 : 2,
                    'design_approved_at' => null,
                    'deadline' => $this->normalizeOptionalDate($item['deadline'] ?? null),
                ];

                $subtotal += $lineSubtotal;
                $totalCost += (float) $quote['cost'];
            }

            $priority = (int) ($data['priority'] ?? 1);
            $itemsSubtotal = round($subtotal, 2);
            $priorityPricing = $branch !== null
                ? PriorityPricing::forInvoice($branch, $priority, $itemsSubtotal)
                : ['priority_fee_type' => null, 'priority_fee_value' => '0.00', 'priority_fee' => '0.00'];
            $priorityFee = round((float) $priorityPricing['priority_fee'], 2);

            $deliveryMethod = is_string($data['delivery_method'] ?? null)
                && in_array($data['delivery_method'], ['pickup', 'delivery'], true)
                ? $data['delivery_method']
                : 'pickup';

            if ($deliveryMethod === 'pickup') {
                $deliveryFee = 0.0;
                $deliveryAddress = null;
                $deliveryCourier = null;
                $deliveryTracking = null;
            } else {
                $deliveryFee = round(max(0.0, (float) ($data['delivery_fee'] ?? 0)), 2);
                $deliveryAddress = $this->normalizeOptionalText($data['delivery_address'] ?? null);
                $deliveryCourier = $this->normalizeOptionalText($data['delivery_courier'] ?? null);
                $deliveryTracking = $this->normalizeOptionalText($data['delivery_tracking_number'] ?? null);
            }

            $grossTotal = round($itemsSubtotal + $priorityFee, 2);

            $discount = round((float) ($data['discount'] ?? 0), 2);

            if ($discount < 0) {
                throw ValidationException::withMessages([
                    'discount' => 'Diskon tidak boleh bernilai negatif.',
                ]);
            }

            if ($discount > $grossTotal) {
                throw ValidationException::withMessages([
                    'discount' => 'Diskon tidak boleh melebihi subtotal invoice.',
                ]);
            }

            $grandTotal = round($grossTotal + $deliveryFee - $discount, 2);
            $totalProfit = round($grandTotal - $totalCost, 2);
            $cleanedCode = $branch?->code !== null
                ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $branch->code) ?? '')
                : '';
            $prefix = $cleanedCode !== '' ? $cleanedCode : $this->branchPrefix($branch?->name);
            $count = Invoice::query()
                ->where('created_date', $today)
                ->where('branch_id', $branchId)
                ->count();
            $invoiceNumber = 'INV-'.$prefix.'-'.$now->format('Ymd').'-'.str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT);

            $invoice = Invoice::create([
                'invoice_number' => $invoiceNumber,
                'branch_id' => $branchId,
                'created_date' => $today,
                'customer_id' => $customer->id,
                'institution' => $snapshot,
                'designer_id' => $designer->id,
                'status' => 0,
                'discount' => $discount,
                'dp_amount' => 0,
                'accounts_receivable' => $grandTotal,
                'grand_total' => $grandTotal,
                'total_cost' => $totalCost,
                'total_profit' => $totalProfit,
                'deadline' => $data['deadline'] ?? null,
                'pickup_status' => 0,
                'source' => ($data['source'] ?? 'Offline') === 'Online' ? 1 : 0,
                'priority' => $priority,
                'priority_fee_type' => $priorityPricing['priority_fee_type'],
                'priority_fee_value' => $priorityPricing['priority_fee_value'],
                'priority_fee' => $priorityPricing['priority_fee'],
                'delivery_method' => $deliveryMethod,
                'delivery_fee' => Decimal::money($deliveryFee),
                'delivery_address' => $deliveryAddress,
                'delivery_courier' => $deliveryCourier,
                'delivery_tracking_number' => $deliveryTracking,
            ]);

            foreach ($lines as $line) {
                $order = Order::create([
                    'invoice_id' => $invoice->id,
                    'product_id' => $line['product_id'],
                    'material_id' => $line['material_id'],
                    'variant_id' => $line['variant_id'],
                    'variant_name' => $line['variant_name'],
                    'sides' => $line['sides'],
                    'page_count' => $line['page_count'],
                    'setup_fee' => $line['setup_fee'],
                    'customer_type' => $line['customer_type'],
                    'reseller_discount_percent' => $line['reseller_discount_percent'],
                    'quantity_discount_percent' => $line['quantity_discount_percent'],
                    'discount_amount' => $line['discount_amount'],
                    'operator_id' => null,
                    'designer_id' => null,
                    'file_name' => $line['file_name'],
                    'notes' => $line['notes'],
                    'area' => $line['area'],
                    'width' => $line['width'],
                    'length' => $line['length'],
                    'quantity' => $line['quantity'],
                    'selected_attributes' => $line['selected_attributes'],
                    'attribute_quantities' => $line['attribute_quantities'],
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                    'cost' => $line['cost'],
                    'profit' => $line['profit'],
                    'ordered_at' => $today,
                    'status' => 0,
                    'pickup_status' => 0,
                    'is_manual_price' => $line['is_manual_price'],
                    'design_mode' => $line['design_mode'],
                    'design_fee' => $line['design_fee'],
                    'requires_design' => $line['requires_design'],
                    'design_status' => $line['design_status'],
                    'design_approved_at' => $line['design_approved_at'],
                    'priority' => $priority,
                    'deadline' => $line['deadline'],
                ]);

                $orderIds[] = $order->id;

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => 0,
                    'user_id' => $designer->id,
                    'user_name' => $designer->name,
                    'notes' => 'Order created',
                ]);

                $this->audit->record(
                    $designer,
                    'CREATE',
                    'Membuat pesanan '.($line['file_name'] ?? 'item pesanan'),
                    $order,
                    [
                        'invoice_id' => $order->invoice_id,
                        'file_name' => $order->file_name,
                        'width' => $order->width,
                        'length' => $order->length,
                        'area' => $order->area,
                        'quantity' => $order->quantity,
                        'variant_id' => $order->variant_id,
                        'variant_name' => $order->variant_name,
                        'sides' => (int) $order->sides,
                        'page_count' => (int) $order->page_count,
                    ],
                    $branchId,
                );

                if ($line['is_manual_price']) {
                    $this->audit->record(
                        $designer,
                        'MANUAL_PRICE',
                        'Harga manual diterapkan pada '.($line['file_name'] ?? 'item pesanan'),
                        $order,
                        [
                            'unit_price' => Decimal::money($line['unit_price']),
                            'cost' => Decimal::money($line['cost']),
                            'subtotal' => Decimal::money($line['subtotal']),
                            'discount_amount' => Decimal::money($line['discount_amount']),
                        ],
                        $branchId,
                    );
                }
            }

            $this->audit->record(
                $designer,
                'CREATE',
                'Membuat invoice '.$invoiceNumber,
                $invoice,
                [
                    'invoice_number' => $invoiceNumber,
                    'grand_total' => Decimal::money($grandTotal),
                    'total_cost' => Decimal::money($totalCost),
                    'total_profit' => Decimal::money($totalProfit),
                    'discount' => Decimal::money($discount),
                    'priority' => $priority,
                    'priority_fee' => $priorityPricing['priority_fee'],
                    'delivery_method' => $deliveryMethod,
                    'delivery_fee' => Decimal::money($deliveryFee),
                    'delivery_address' => $deliveryAddress,
                    'delivery_courier' => $deliveryCourier,
                    'delivery_tracking_number' => $deliveryTracking,
                    'order_ids' => $orderIds,
                ],
                $branchId,
            );

            return $invoice->load(['customer', 'branch', 'designer', 'orders.invoice', 'payments']);
        });

        SafeBroadcast::orderUpdated($branchId, $designer);

        return $invoice;
    }

    /**
     * Menghasilkan awalan dua huruf dari nama cabang saat kode cabang belum tersedia.
     */
    private function branchPrefix(?string $name): string
    {
        if ($name === null || $name === '') {
            return 'BR';
        }

        $cleaned = preg_replace('/[^A-Za-z0-9 ]/', '', $name) ?? '';
        $words = array_values(array_filter(explode(' ', $cleaned)));

        if (count($words) >= 2) {
            return strtoupper(substr($words[0], 0, 1).substr($words[1], 0, 1));
        }

        return strtoupper(substr($cleaned, 0, 2)) ?: 'BR';
    }

    /**
     * @return list<string>
     */
    private function normalizeAttributeIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_map(
            static fn (mixed $id): string => is_string($id) ? strtolower($id) : '',
            $value
        ));
    }

    /**
     * Merapikan teks opsional agar spasi kosong disimpan sebagai null.
     */
    private function normalizeOptionalText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Merapikan tenggat item opsional menjadi tanggal YYYY-MM-DD.
     */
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
