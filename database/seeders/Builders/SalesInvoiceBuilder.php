<?php

declare(strict_types=1);

namespace Database\Seeders\Builders;

use App\Models\Attribute;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceRefund;
use App\Models\Material;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\MaterialAvailability;
use App\Services\ProductionMaterialUsage;
use App\Services\QuotePricingService;
use App\Support\AttributeQuantities;
use App\Support\Decimal;
use App\Support\PriorityPricing;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Seeds quote-verified invoices, orders, payments, outsourced orders,
 * cancellations, and refunds following the real Sales actions.
 *
 * Line money for non-manual lines (and the quote baseline for manual
 * lines) comes from QuotePricingService::calculate(), design fees are
 * added on top for design_service lines, priority fees from
 * PriorityPricing, and stock deductions from ProductionMaterialUsage
 * written through the shared LedgerRecorder. Failed orders reverse
 * their usage and record waste through InventoryOpsBuilder::recordWaste
 * so the net stock effect is the waste only.
 *
 * Idempotent by invoice_number: an existing invoice is returned
 * untouched with no duplicate orders, payments, ledgers, status logs,
 * or audits. All writes for one spec run in one DB transaction.
 */
final class SalesInvoiceBuilder
{
    public function __construct(
        private readonly LedgerRecorder $ledger,
        private ?InventoryOpsBuilder $inventoryOps = null,
        private readonly ?AuditRecorder $auditRecorder = null,
        private readonly ?AuditLogger $auditLogger = null,
        private ?QuotePricingService $quote = null,
        private ?ProductionMaterialUsage $materialUsage = null,
    ) {}

    /**
     * Create one seeded invoice from a plain-array spec.
     *
     * Spec: {branch, invoice_number, customer, designer, cashier,
     * operator?, created_at (Carbon), deadline?, priority (1..3),
     * discount (string), delivery: {method, fee, courier,
     * tracking_number, address}, payment_method?,
     * min_dp_override_percent?/min_dp_override_reason?/min_dp_override_by?,
     * follow_up?/follow_up_note?, pickup_status?, pickup_date?,
     * status (0|1|2|3), payments?, cancel?, lines}.
     *
     * Payments: when `payments` is present it is a list of
     * {type: down_payment|settlement|partial, amount, payment_method,
     * created_at, cashier?, cashier_name?}; the effective status is
     * derived from the paid total and validated against `status`
     * (for cancelled invoices, against the pre-cancellation status).
     * Cash payments store cash_received == amount; Transfer/QRIS
     * store null. When `payments` is omitted the default derivation
     * mirrors the real actions: status 0 has no payments, status 1
     * gets one down_payment at the effective minimum DP percent, and
     * status 2 gets one direct settlement for the grand total.
     *
     * Cancel: {fault: customer_fault|shop_fault|null, refund_method?,
     * refund_amount?, refund_notes?, reason?, cancelled_at?, by?}.
     * A customer_fault cancel forfeits the paid total with no refund
     * row; a shop_fault cancel refunds via InvoiceRefund.
     *
     * Lines: list of {product, material?, variant?, quantity, width?,
     * length?, sides?, page_count?, selected_attributes,
     * attribute_quantities, design_mode?, design_fee?, design_status?,
     * file_name?, notes?, deadline?, operator?, designer?,
     * is_manual_price?, manual_unit_price|unit_price?,
     * manual_cost|cost?, manual_subtotal?, order_status?,
     * outsource?: {status: at_vendor|received|cancelled, supplier,
     * vendor_name?, cost, actual_cost?, sent_at?, received_at?,
     * notes?}, waste_on_fail?: float|list, fail_note?}.
     *
     * @param  array<string, mixed>  $spec
     */
    public function createInvoice(array $spec): Invoice
    {
        $invoiceNumber = $this->requiredString($spec['invoice_number'] ?? $spec['number'] ?? null, 'invoice_number');

        $existing = Invoice::query()->where('invoice_number', $invoiceNumber)->first();
        if ($existing !== null) {
            return $existing->load(['customer', 'branch', 'designer', 'orders', 'payments', 'refunds']);
        }

        $branch = $this->resolveBranch($spec['branch'] ?? $spec['branch_id'] ?? null);
        $customer = $this->resolveCustomer($spec['customer'] ?? $spec['customer_id'] ?? null);
        $designer = $this->resolveRequiredUser($spec['designer'] ?? $spec['designer_id'] ?? null, 'designer');
        $cashier = $this->resolveUser($spec['cashier'] ?? $spec['cashier_id'] ?? null) ?? $designer;
        $defaultOperator = $this->resolveUser($spec['operator'] ?? $spec['operator_id'] ?? null);
        $createdAt = $this->specCarbon($spec['created_at'] ?? $spec['at'] ?? $spec['createdAt'] ?? null);
        $createdDate = $createdAt->toDateString();

        $cancelSpec = is_array($spec['cancel'] ?? null) ? $spec['cancel'] : null;
        $specStatus = isset($spec['status']) && $spec['status'] !== '' && $spec['status'] !== null
            ? (int) $spec['status']
            : null;
        $isCancelled = $cancelSpec !== null || $specStatus === 3;

        $priority = (int) ($spec['priority'] ?? 1);
        if ($priority < 1 || $priority > 3) {
            throw new InvalidArgumentException('Invoice priority must be between 1 and 3.');
        }

        $discount = Decimal::money($spec['discount'] ?? '0.00');
        if ((float) $discount < 0.0) {
            throw ValidationException::withMessages([
                'discount' => 'Diskon tidak boleh bernilai negatif.',
            ]);
        }

        $minDpOverridePercent = isset($spec['min_dp_override_percent']) && $spec['min_dp_override_percent'] !== '' && $spec['min_dp_override_percent'] !== null
            ? Decimal::money($spec['min_dp_override_percent'])
            : null;
        $minDpOverrideReason = $this->normalizeOptionalText($spec['min_dp_override_reason'] ?? null);
        $minDpOverrideBy = $this->resolveUser($spec['min_dp_override_by'] ?? $spec['min_dp_override_by_id'] ?? $spec['override_by'] ?? null);
        $effectiveMinDpPercent = $minDpOverridePercent !== null
            ? (float) $minDpOverridePercent
            : (float) ($branch->min_dp_percent ?? 70.0);

        $followUp = (bool) ($spec['follow_up'] ?? false);
        $followUpNote = $this->normalizeOptionalText($spec['follow_up_note'] ?? $spec['note'] ?? null);

        $pickupStatus = (int) ($spec['pickup_status'] ?? 0);
        $pickupDate = isset($spec['pickup_date']) && $spec['pickup_date'] !== null && $spec['pickup_date'] !== ''
            ? $this->specCarbon($spec['pickup_date'], $createdAt)
            : null;
        if ($isCancelled && $pickupStatus !== 0) {
            throw ValidationException::withMessages([
                'invoice' => 'Invoice yang sudah diambil sebagian atau seluruhnya tidak dapat dibatalkan.',
            ]);
        }

        $invoiceDeadlineRaw = $spec['deadline'] ?? null;
        $invoiceDeadline = $this->normalizeDate($invoiceDeadlineRaw);

        $institution = $this->normalizeOptionalText($spec['institution'] ?? null)
            ?? $this->customerInstitution($customer);

        $linesRaw = $spec['lines'] ?? $spec['items'] ?? null;
        if (! is_array($linesRaw) || $linesRaw === []) {
            throw new InvalidArgumentException('createInvoice requires at least one line.');
        }

        /** @var list<array<string, mixed>> $preparedLines */
        $preparedLines = [];
        $itemsSubtotal = '0.00';

        foreach (array_values($linesRaw) as $index => $line) {
            if (! is_array($line)) {
                throw new InvalidArgumentException("Invoice line {$index} must be an array.");
            }

            $prepared = $this->prepareLine(
                $line,
                $index,
                $branch,
                $customer,
                $designer,
                $defaultOperator,
                $createdAt,
                $invoiceDeadline,
                $priority,
                $isCancelled,
                $pickupStatus,
                $pickupDate,
            );
            $preparedLines[] = $prepared;
            $itemsSubtotal = Decimal::add($itemsSubtotal, (string) $prepared['subtotal']);
        }

        $priorityPricing = PriorityPricing::forInvoice($branch, $priority, (float) $itemsSubtotal);
        $priorityFee = Decimal::money($priorityPricing['priority_fee']);

        $delivery = $this->resolveDelivery($spec);
        $deliveryFee = Decimal::money($delivery['fee']);

        $grossBeforeDiscount = Decimal::add($itemsSubtotal, $priorityFee);
        if (Decimal::compare($discount, $grossBeforeDiscount) > 0) {
            throw ValidationException::withMessages([
                'discount' => 'Diskon tidak boleh melebihi subtotal invoice.',
            ]);
        }

        $grandTotal = Decimal::subtract(Decimal::add($grossBeforeDiscount, $deliveryFee), $discount);

        /** @var string $totalCost */
        $totalCost = '0.00';
        foreach ($preparedLines as $prepared) {
            $totalCost = Decimal::add($totalCost, (string) $prepared['cost']);
        }
        $totalProfit = Decimal::subtract($grandTotal, $totalCost);

        $effectiveMinDpAmount = Decimal::money(round((float) $grandTotal * $effectiveMinDpPercent / 100, 2));

        [$paymentPlan, $preCancelStatus, $totalPaid] = $this->resolvePaymentPlan(
            $spec,
            $cancelSpec,
            $specStatus,
            $grandTotal,
            $effectiveMinDpPercent,
            $effectiveMinDpAmount,
            $createdAt,
            $cashier,
        );

        $dpAmount = '0.00';
        $dpDate = null;
        $paymentDate = null;
        foreach ($paymentPlan as $paymentRow) {
            if ($paymentRow['type'] === 'down_payment') {
                $dpAmount = Decimal::add($dpAmount, $paymentRow['amount']);
                $dpDate ??= $paymentRow['at']->toDateString();
            }
        }
        $derivedStatus = $this->statusForPaidTotal($totalPaid, $grandTotal);
        if ($derivedStatus === 2 && $paymentPlan !== []) {
            $paymentDate = $paymentPlan[array_key_last($paymentPlan)]['at']->toDateString();
        }

        $paymentCleared = in_array($preCancelStatus, [1, 2], true)
            || ($preCancelStatus === 0 && $effectiveMinDpPercent === 0.0);

        foreach ($preparedLines as $prepared) {
            if ($prepared['outsource'] !== null && ! $paymentCleared) {
                throw ValidationException::withMessages([
                    'invoice' => 'Pesanan belum memiliki DP atau pembayaran lunas.',
                ]);
            }
        }

        $cancelFields = $this->resolveCancellation(
            $cancelSpec,
            $specStatus,
            $isCancelled,
            $totalPaid,
            $createdAt,
            $cashier,
            $designer,
        );

        $finalStatus = $isCancelled ? 3 : $derivedStatus;
        $accountsReceivable = $isCancelled
            ? '0.00'
            : ($derivedStatus === 2 ? '0.00' : Decimal::subtract($grandTotal, $totalPaid));

        if ((int) $pickupStatus === 1) {
            if ($isCancelled || $finalStatus !== 2) {
                throw ValidationException::withMessages([
                    'invoice' => 'Hanya invoice yang sudah lunas yang dapat diambil.',
                ]);
            }
            foreach ($preparedLines as $prepared) {
                if ((int) $prepared['status'] !== 2) {
                    throw ValidationException::withMessages([
                        'invoice' => 'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.',
                    ]);
                }
            }
            $pickupDate ??= $createdAt->copy();
        }

        $source = (($spec['source'] ?? 'Offline') === 'Online') ? 1 : 0;

        /** @var Invoice $invoice */
        $invoice = DB::transaction(function () use (
            $invoiceNumber, $branch, $customer, $designer, $cashier, $defaultOperator,
            $createdAt, $createdDate, $invoiceDeadline, $institution, $priority, $priorityPricing,
            $discount, $delivery, $deliveryFee, $grandTotal, $totalCost, $totalProfit,
            $pickupStatus, $pickupDate, $source, $followUp, $followUpNote,
            $minDpOverridePercent, $minDpOverrideReason, $minDpOverrideBy,
            $preparedLines, $paymentPlan, $dpAmount, $dpDate, $paymentDate,
            $finalStatus, $preCancelStatus, $accountsReceivable, $cancelFields, $isCancelled,
        ): Invoice {
            $invoice = Invoice::create([
                'invoice_number' => $invoiceNumber,
                'branch_id' => $branch->id,
                'created_date' => $createdDate,
                'payment_date' => $paymentDate,
                'dp_date' => $dpDate,
                'customer_id' => $customer->id,
                'institution' => $institution,
                'designer_id' => $designer->id,
                'status' => $preCancelStatus,
                'discount' => $discount,
                'dp_amount' => '0.00',
                'accounts_receivable' => $grandTotal,
                'grand_total' => $grandTotal,
                'total_cost' => $totalCost,
                'total_profit' => $totalProfit,
                'deadline' => $invoiceDeadline,
                'pickup_status' => $pickupStatus,
                'pickup_date' => $pickupStatus === 1 ? ($pickupDate?->toDateTimeString()) : null,
                'source' => $source,
                'follow_up' => $followUp,
                'follow_up_note' => $followUpNote,
                'min_dp_override_percent' => $minDpOverridePercent,
                'min_dp_override_reason' => $minDpOverridePercent === null ? null : ($minDpOverrideReason ?? ''),
                'min_dp_override_by' => $minDpOverridePercent === null ? null : ($minDpOverrideBy?->id),
                'priority' => $priority,
                'priority_fee_type' => $priorityPricing['priority_fee_type'],
                'priority_fee_value' => $priorityPricing['priority_fee_value'],
                'priority_fee' => $priorityPricing['priority_fee'],
                'delivery_method' => $delivery['method'],
                'delivery_fee' => $deliveryFee,
                'delivery_address' => $delivery['address'],
                'delivery_courier' => $delivery['courier'],
                'delivery_tracking_number' => $delivery['tracking_number'],
            ]);

            $invoice->forceFill([
                'created_at' => $createdAt->toDateTimeString(),
                'updated_at' => $createdAt->toDateTimeString(),
            ])->saveQuietly();

            $createdOrders = [];
            $createdPayments = [];

            foreach ($preparedLines as $prepared) {
                /** @var Order $productOrder */
                $order = Order::create([
                    'invoice_id' => $invoice->id,
                    'product_id' => $prepared['product']->id,
                    'material_id' => $prepared['material']?->id,
                    'variant_id' => $prepared['variant']?->id,
                    'variant_name' => $prepared['variant']?->name,
                    'sides' => $prepared['sides'],
                    'page_count' => $prepared['page_count'],
                    'setup_fee' => $prepared['setup_fee'],
                    'customer_type' => $prepared['customer_type'],
                    'reseller_discount_percent' => $prepared['reseller_discount_percent'],
                    'quantity_discount_percent' => $prepared['quantity_discount_percent'],
                    'discount_amount' => $prepared['discount_amount'],
                    'operator_id' => $prepared['operator']?->id,
                    'designer_id' => $prepared['designer']?->id,
                    'file_name' => $prepared['file_name'],
                    'notes' => $prepared['notes'],
                    'area' => $prepared['area'],
                    'width' => $prepared['width'],
                    'length' => $prepared['length'],
                    'quantity' => $prepared['quantity'],
                    'selected_attributes' => $prepared['selected_attributes'],
                    'attribute_quantities' => $prepared['attribute_quantities'],
                    'unit_price' => $prepared['unit_price'],
                    'subtotal' => $prepared['subtotal'],
                    'cost' => $prepared['cost'],
                    'profit' => $prepared['profit'],
                    'ordered_at' => $createdDate,
                    'status' => $prepared['status'],
                    'pickup_status' => $prepared['pickup_status'],
                    'pickup_date' => $prepared['pickup_date'],
                    'is_manual_price' => $prepared['is_manual_price'],
                    'design_mode' => $prepared['design_mode'],
                    'design_fee' => $prepared['design_fee'],
                    'requires_design' => $prepared['requires_design'],
                    'design_status' => $prepared['design_status'],
                    'design_approved_at' => $prepared['design_approved_at'],
                    'priority' => $prepared['priority'],
                    'deadline' => $prepared['deadline'],
                    'is_outsourced' => $prepared['outsource'] !== null,
                    'outsource_status' => $prepared['outsource_status'],
                    'outsource_supplier_id' => $prepared['outsource_supplier_id'],
                    'outsource_vendor_name' => $prepared['outsource_vendor_name'],
                    'outsource_cost' => $prepared['outsource_cost'],
                    'outsource_original_cost' => $prepared['outsource_original_cost'],
                    'outsource_sent_at' => $prepared['outsource_sent_at'],
                    'outsource_received_at' => $prepared['outsource_received_at'],
                    'outsource_notes' => $prepared['outsource_notes'],
                ]);

                $order->forceFill([
                    'created_at' => $createdAt->toDateTimeString(),
                    'updated_at' => $createdAt->toDateTimeString(),
                ])->saveQuietly();

                $createdOrders[] = [$order, $prepared];

                $this->recordAudit(
                    $designer,
                    'CREATE',
                    'Membuat pesanan '.($order->file_name ?? 'item pesanan'),
                    $order,
                    $createdAt,
                    $branch->id,
                );

                if ((bool) $prepared['is_manual_price']) {
                    $this->recordAudit(
                        $designer,
                        'MANUAL_PRICE',
                        'Harga manual diterapkan pada '.($order->file_name ?? 'item pesanan'),
                        $order,
                        $createdAt,
                        $branch->id,
                    );
                }

                $orderDesigner = $prepared['designer'] ?? $designer;
                if ($prepared['design_mode'] === 'design_service' && (int) $prepared['design_status'] === 1) {
                    $this->recordAudit(
                        $orderDesigner,
                        'DESIGN_CLAIM',
                        'Mengambil desain pesanan '.($order->file_name ?? 'item pesanan'),
                        $order,
                        $createdAt,
                        $branch->id,
                    );
                } elseif ($prepared['design_mode'] === 'design_service' && (int) $prepared['design_status'] === 2) {
                    $this->recordAudit(
                        $orderDesigner,
                        'DESIGN_CLAIM',
                        'Mengambil desain pesanan '.($order->file_name ?? 'item pesanan'),
                        $order,
                        $createdAt,
                        $branch->id,
                    );
                    $this->recordAudit(
                        $orderDesigner,
                        'DESIGN_STATUS',
                        'Mengubah status desain pesanan '.($order->file_name ?? 'item pesanan'),
                        $order,
                        $createdAt,
                        $branch->id,
                    );
                }
            }

            foreach ($createdOrders as [$order, $prepared]) {
                $this->applyStockEffects($order, $prepared, $branch, $createdAt);
            }

            foreach ($paymentPlan as $paymentRow) {
                $payment = Payment::create([
                    'branch_id' => $branch->id,
                    'invoice_id' => $invoice->id,
                    'user_id' => $paymentRow['cashier']->id,
                    'amount' => $paymentRow['amount'],
                    'cash_received' => $paymentRow['cash_received'],
                    'payment_method' => $paymentRow['payment_method'],
                    'type' => $paymentRow['type'],
                    'cashier_name' => $paymentRow['cashier_name'],
                ]);

                $payment->forceFill([
                    'created_at' => $paymentRow['at']->toDateTimeString(),
                    'updated_at' => $paymentRow['at']->toDateTimeString(),
                ])->saveQuietly();

                $createdPayments[] = [$payment, $paymentRow];
            }

            if ($isCancelled && ($cancelFields['refund'] ?? null) !== null) {
                $refundPlan = $cancelFields['refund'];
                $refund = InvoiceRefund::create([
                    'invoice_id' => $invoice->id,
                    'branch_id' => $branch->id,
                    'user_id' => $refundPlan['by']->id,
                    'amount' => $refundPlan['amount'],
                    'refund_method' => $refundPlan['method'],
                    'refunded_at' => $cancelFields['cancelled_at']->toDateTimeString(),
                    'reason' => $cancelFields['reason'],
                    'notes' => $refundPlan['notes'],
                ]);
                $refund->forceFill([
                    'created_at' => $cancelFields['cancelled_at']->toDateTimeString(),
                    'updated_at' => $cancelFields['cancelled_at']->toDateTimeString(),
                ])->saveQuietly();
            }

            $invoice->fill([
                'status' => $finalStatus,
                'dp_amount' => $dpAmount,
                'accounts_receivable' => $accountsReceivable,
                'grand_total' => $grandTotal,
                'total_cost' => $totalCost,
                'total_profit' => $totalProfit,
                'dp_date' => $dpDate,
                'payment_date' => $paymentDate,
                'cancelled_at' => $cancelFields['cancelled_at']?->toDateTimeString(),
                'cancelled_by' => $cancelFields['by']?->id,
                'cancel_reason' => $cancelFields['reason'],
                'cancel_fault' => $cancelFields['fault'],
                'forfeited_amount' => $cancelFields['forfeited_amount'],
                'refunded_amount' => $cancelFields['refunded_amount'],
            ]);
            $invoice->save();

            $invoice->forceFill([
                'created_at' => $createdAt->toDateTimeString(),
                'updated_at' => $createdAt->toDateTimeString(),
            ])->saveQuietly();

            foreach ($createdOrders as [$order, $prepared]) {
                $this->seedStatusLogsForPrepared(
                    $order,
                    $prepared,
                    $designer,
                    $defaultOperator,
                    $createdAt,
                    $cancelFields['cancelled_at'],
                );
                $this->recordOrderTransitionAudits($order, $prepared, $branch->id, $createdAt);
            }

            $this->recordAudit(
                $designer,
                'CREATE',
                'Membuat invoice '.$invoiceNumber,
                $invoice,
                $createdAt,
                $branch->id,
            );

            if ($minDpOverridePercent !== null) {
                $this->recordAudit(
                    $minDpOverrideBy ?? $designer,
                    'DP_OVERRIDE',
                    'Mengatur minimal DP invoice '.$invoiceNumber.' menjadi '.Decimal::money($minDpOverridePercent).'%',
                    $invoice,
                    $createdAt,
                    $branch->id,
                );
            }

            foreach ($createdPayments as [$payment, $paymentRow]) {
                $description = $paymentRow['type'] === 'settlement'
                    ? 'Melunasi invoice '.$invoiceNumber
                    : 'Menerima down payment invoice '.$invoiceNumber;
                $this->recordAudit(
                    $paymentRow['cashier'],
                    AuditLogger::PAYMENT,
                    $description,
                    $payment,
                    $paymentRow['at'],
                    $branch->id,
                );
            }

            if ($isCancelled) {
                $this->recordAudit(
                    $cancelFields['by'] ?? $cashier,
                    'CANCEL_INVOICE',
                    'Membatalkan invoice '.$invoiceNumber,
                    $invoice,
                    $cancelFields['cancelled_at'] ?? $createdAt,
                    $branch->id,
                );
            }

            if (in_array((int) $pickupStatus, [1, 2], true)) {
                $this->recordAudit(
                    $cashier,
                    'PICKUP',
                    'Menandai invoice '.$invoiceNumber.' sudah diambil',
                    $invoice,
                    $pickupDate ?? $createdAt,
                    $branch->id,
                );
            }

            return $invoice;
        });

        return $invoice->load(['customer', 'branch', 'designer', 'orders', 'payments', 'refunds']);
    }

    /**
     * Seed the order status log trail for an existing order based on its
     * final status, mirroring the real production/outsource actions.
     * Re-running for an order that already has logs is a no-op.
     */
    public function seedOrderStatusLogs(Order $order, User $actor, Carbon $at): void
    {
        if ($order->statusLogs()->exists()) {
            return;
        }

        $invoice = $order->invoice;
        $createdActor = $invoice?->designer ?? $actor;
        $cancelledAt = $invoice?->cancelled_at instanceof Carbon
            ? $invoice->cancelled_at
            : ($invoice?->cancelled_at !== null ? Carbon::parse((string) $invoice->cancelled_at) : $at);
        $operator = $order->operator ?? $actor;

        /** @var list<array{status: int, notes: string, user: User, at: Carbon}> $entries */
        $entries = [
            ['status' => 0, 'notes' => 'Order created', 'user' => $createdActor, 'at' => $at->copy()],
        ];

        if ((bool) $order->is_outsourced) {
            if (in_array($order->outsource_status, ['at_vendor', 'received', 'cancelled'], true)) {
                $entries[] = [
                    'status' => 1,
                    'notes' => 'Outsource assigned',
                    'user' => $actor,
                    'at' => $order->outsource_sent_at instanceof Carbon ? $order->outsource_sent_at->copy() : $at->copy(),
                ];
            }
            if ($order->outsource_status === 'received') {
                $entries[] = [
                    'status' => 2,
                    'notes' => 'Outsource received',
                    'user' => $actor,
                    'at' => $order->outsource_received_at instanceof Carbon ? $order->outsource_received_at->copy() : $at->copy(),
                ];
            }
            if ($order->outsource_status === 'cancelled' || (int) $order->status === 4) {
                $entries[] = [
                    'status' => 4,
                    'notes' => 'Order cancelled',
                    'user' => $actor,
                    'at' => $cancelledAt->copy(),
                ];
            }
        } else {
            $status = (int) $order->status;
            if (in_array($status, [1, 2, 3], true)) {
                $entries[] = ['status' => 1, 'notes' => 'Production started', 'user' => $operator, 'at' => $at->copy()];
            }
            if ($status === 2) {
                $entries[] = ['status' => 2, 'notes' => 'Production completed', 'user' => $operator, 'at' => $at->copy()];
            } elseif ($status === 3) {
                $entries[] = ['status' => 3, 'notes' => 'Print failure', 'user' => $operator, 'at' => $at->copy()];
            } elseif ($status === 4) {
                $entries[] = ['status' => 4, 'notes' => 'Order cancelled', 'user' => $actor, 'at' => $cancelledAt->copy()];
            }
        }

        $this->writeStatusLogs($order, $entries);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function prepareLine(
        array $line,
        int $index,
        Branch $branch,
        Customer $customer,
        User $designer,
        ?User $defaultOperator,
        Carbon $createdAt,
        ?string $invoiceDeadline,
        int $priority,
        bool $isCancelled,
        int $pickupStatus,
        ?Carbon $pickupDate,
    ): array {
        $product = $this->resolveProduct($line['product'] ?? $line['product_id'] ?? null, $branch);
        if ($product->branch_id !== $branch->id) {
            throw ValidationException::withMessages([
                "items.{$index}.product_id" => 'Produk tidak tersedia di cabang ini.',
            ]);
        }

        $material = null;
        if ((bool) $product->requires_material) {
            $material = $this->resolveMaterial($line['material'] ?? $line['material_id'] ?? null);
            if ($material === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.material_id" => 'Bahan wajib dipilih untuk produk ini.',
                ]);
            }
            if (! (new MaterialAvailability)->isAvailable($material, $branch->id)) {
                throw ValidationException::withMessages([
                    "items.{$index}.material_id" => 'Bahan tidak aktif atau tidak tersedia di cabang ini.',
                ]);
            }
        }

        $variant = $this->resolveVariant($line['variant'] ?? $line['variant_id'] ?? null, $product);

        [$selectedAttributeIds, $attributeQuantities] = $this->resolveAttributes($line, $branch);

        $quantity = (float) ($line['quantity'] ?? $line['qty'] ?? 1);
        if ($quantity <= 0.0) {
            throw new InvalidArgumentException("Invoice line {$index} quantity must be positive.");
        }

        $width = $line['width'] ?? null;
        $length = $line['length'] ?? null;
        $sides = isset($line['sides']) && $line['sides'] !== null && $line['sides'] !== '' ? (int) $line['sides'] : null;
        $pageCount = isset($line['page_count']) && $line['page_count'] !== null && $line['page_count'] !== ''
            ? (int) $line['page_count']
            : (isset($line['pages']) && $line['pages'] !== null && $line['pages'] !== '' ? (int) $line['pages'] : null);

        $quote = $this->quoteService()->calculate([
            'product_id' => $product->id,
            'material_id' => $material?->id,
            'branch_id' => $branch->id,
            'customer_type' => $customer->type ?: 'Reguler',
            'quantity' => $quantity,
            'width' => (float) ($width ?? 0),
            'length' => (float) ($length ?? 0),
            'selected_attributes' => $selectedAttributeIds,
            'attribute_quantities' => $attributeQuantities,
            'variant_id' => $variant?->id,
            'sides' => $sides,
            'page_count' => $pageCount,
        ]);

        $isManual = (bool) ($line['is_manual_price'] ?? $line['manual_price'] ?? false);

        $designMode = is_string($line['design_mode'] ?? null) ? $line['design_mode'] : null;
        if (! in_array($designMode, ['file_ready', 'design_service'], true)) {
            $designMode = (bool) $product->requires_design ? 'design_service' : 'file_ready';
        }

        $designFee = $designMode === 'design_service'
            ? Decimal::money(max(0.0, round((float) ($line['design_fee'] ?? 0), 2)))
            : '0.00';

        $unitPrice = Decimal::money($quote['unit_price'] ?? 0);
        $lineCost = Decimal::money($quote['cost'] ?? 0);
        $lineSubtotalBeforeDesign = Decimal::money($quote['subtotal'] ?? 0);
        $resellerPercent = Decimal::money($quote['reseller_discount_percent'] ?? '0.00');
        $quantityPercent = Decimal::money($quote['quantity_discount_percent'] ?? '0.00');
        $discountAmount = Decimal::money($quote['discount_amount'] ?? '0.00');

        if ($isManual) {
            $factor = $product->selling_unit === 'm2' ? (float) ($quote['area'] ?? 0) : 1.0;
            $quoteQuantity = (float) ($quote['quantity'] ?? $quantity);
            $manualUnitPrice = $line['manual_unit_price'] ?? $line['unit_price'] ?? null;
            $manualCost = $line['manual_cost'] ?? $line['manual_unit_cost'] ?? $line['cost'] ?? null;
            $manualSubtotal = $line['manual_subtotal'] ?? null;

            if ($manualSubtotal !== null && $manualSubtotal !== '') {
                $lineSubtotalBeforeDesign = Decimal::money($manualSubtotal);
                $denominator = $quoteQuantity * $factor;
                $unitPrice = $denominator > 0.0
                    ? Decimal::money(round((float) $lineSubtotalBeforeDesign / $denominator, 2))
                    : '0.00';
                if ($manualCost !== null && $manualCost !== '') {
                    $lineCost = Decimal::money(round((float) $manualCost * $quoteQuantity * $factor, 2));
                }
            } else {
                if ($manualUnitPrice === null || $manualCost === null) {
                    throw ValidationException::withMessages([
                        "items.{$index}.unit_price" => 'Harga manual memerlukan harga satuan dan biaya.',
                    ]);
                }
                $unitPrice = Decimal::money(round((float) $manualUnitPrice, 2));
                $unitCost = Decimal::money(round((float) $manualCost, 2));
                if ((float) $unitPrice <= 0.0 || (float) $unitCost < 0.0 || (float) $unitCost > (float) $unitPrice) {
                    throw ValidationException::withMessages([
                        "items.{$index}.unit_price" => 'Harga manual memerlukan harga positif dan biaya tidak melebihi harga.',
                    ]);
                }
                $lineSubtotalBeforeDesign = Decimal::money(round((float) $unitPrice * $quoteQuantity * $factor, 2));
                $lineCost = Decimal::money(round((float) $unitCost * $quoteQuantity * $factor, 2));
            }

            $resellerPercent = '0.00';
            $quantityPercent = '0.00';
            $discountAmount = '0.00';
        }

        $subtotal = Decimal::add($lineSubtotalBeforeDesign, $designFee);

        $designStatus = isset($line['design_status']) && $line['design_status'] !== null && $line['design_status'] !== ''
            ? (int) $line['design_status']
            : ($designMode === 'design_service' ? 0 : 2);
        if ($designStatus < 0 || $designStatus > 2) {
            throw new InvalidArgumentException("Invoice line {$index} design_status must be between 0 and 2.");
        }

        $designApprovedAt = null;
        if ($designStatus === 2) {
            $designApprovedAt = isset($line['design_approved_at']) && $line['design_approved_at'] !== null && $line['design_approved_at'] !== ''
                ? $this->specCarbon($line['design_approved_at'], $createdAt)->toDateTimeString()
                : $createdAt->toDateTimeString();
        }

        $explicitDesigner = $this->resolveUser($line['designer'] ?? $line['designer_id'] ?? null);
        $lineDesigner = $explicitDesigner ?? ($designStatus >= 1 ? $designer : null);

        $requestedStatus = isset($line['order_status']) && $line['order_status'] !== null && $line['order_status'] !== ''
            ? (int) $line['order_status']
            : (isset($line['status']) && $line['status'] !== null && $line['status'] !== '' ? (int) $line['status'] : 0);
        if ($requestedStatus < 0 || $requestedStatus > 4) {
            throw new InvalidArgumentException("Invoice line {$index} order_status must be between 0 and 4.");
        }

        $outsourceSpec = is_array($line['outsource'] ?? null) ? $line['outsource'] : null;
        $outsourceStatus = null;
        $outsourceSupplierId = null;
        $outsourceVendorName = null;
        $outsourceCost = null;
        $outsourceOriginalCost = null;
        $outsourceSentAt = null;
        $outsourceReceivedAt = null;
        $outsourceNotes = null;
        $finalCost = $lineCost;
        $finalProfit = Decimal::subtract($subtotal, $lineCost);
        $finalStatus = $requestedStatus;

        if ($outsourceSpec !== null) {
            $outsourceStatus = is_string($outsourceSpec['status'] ?? null) && $outsourceSpec['status'] !== ''
                ? $outsourceSpec['status']
                : 'at_vendor';
            if (! in_array($outsourceStatus, ['at_vendor', 'received', 'cancelled'], true)) {
                throw new InvalidArgumentException("Invoice line {$index} outsource status [{$outsourceStatus}] is invalid.");
            }

            $supplierRaw = $outsourceSpec['supplier'] ?? $outsourceSpec['supplier_id'] ?? null;
            $supplier = $this->resolveSupplier($supplierRaw);
            $outsourceSupplierId = $supplier?->id;
            $outsourceVendorName = $supplier?->name
                ?? $this->normalizeOptionalText($outsourceSpec['vendor_name'] ?? null)
                ?? (is_string($supplierRaw) && ! $this->isUuidString($supplierRaw) ? trim($supplierRaw) : null);

            if (! array_key_exists('cost', $outsourceSpec) && ! array_key_exists('outsource_cost', $outsourceSpec)) {
                throw new InvalidArgumentException("Invoice line {$index} outsource requires a cost.");
            }
            $outsourceCost = Decimal::money($outsourceSpec['cost'] ?? $outsourceSpec['outsource_cost'] ?? 0);
            if ($outsourceStatus === 'received' && isset($outsourceSpec['actual_cost']) && $outsourceSpec['actual_cost'] !== null && $outsourceSpec['actual_cost'] !== '') {
                $outsourceCost = Decimal::money($outsourceSpec['actual_cost']);
            }

            $outsourceOriginalCost = $lineCost;
            $outsourceSentAt = isset($outsourceSpec['sent_at']) && $outsourceSpec['sent_at'] !== null && $outsourceSpec['sent_at'] !== ''
                ? $this->specCarbon($outsourceSpec['sent_at'], $createdAt)->toDateTimeString()
                : $createdAt->toDateTimeString();
            $outsourceReceivedAt = null;
            if ($outsourceStatus === 'received') {
                $outsourceReceivedAt = isset($outsourceSpec['received_at']) && $outsourceSpec['received_at'] !== null && $outsourceSpec['received_at'] !== ''
                    ? $this->specCarbon($outsourceSpec['received_at'], $createdAt)->toDateTimeString()
                    : $createdAt->toDateTimeString();
            }
            $outsourceNotes = $this->normalizeOptionalText($outsourceSpec['notes'] ?? null);

            $finalCost = $outsourceCost;
            $finalProfit = Decimal::subtract($subtotal, $outsourceCost);
            $finalStatus = match ($outsourceStatus) {
                'at_vendor' => 1,
                'received' => 2,
                default => 4,
            };
        } elseif ($isCancelled) {
            $finalStatus = 4;
        }

        $usageStatus = 0;
        if ($outsourceSpec === null) {
            if (in_array($finalStatus, [1, 2, 3], true)) {
                $usageStatus = $finalStatus;
            } elseif ($isCancelled && in_array($requestedStatus, [1, 2, 3], true)) {
                $usageStatus = $requestedStatus;
            }
        }

        $explicitOperator = $this->resolveUser($line['operator'] ?? $line['operator_id'] ?? null);
        $lineOperator = $explicitOperator
            ?? ($usageStatus > 0 || $outsourceSpec !== null ? $defaultOperator : null);

        $failNote = $this->normalizeOptionalText($line['fail_note'] ?? $line['failure_note'] ?? null) ?? 'Print failure';

        $linePickupStatus = isset($line['pickup_status']) && $line['pickup_status'] !== null && $line['pickup_status'] !== ''
            ? (int) $line['pickup_status']
            : ((int) $pickupStatus === 1 && $finalStatus === 2 ? 1 : 0);
        if ($isCancelled) {
            $linePickupStatus = 0;
        }
        if ($linePickupStatus === 1 && $finalStatus !== 2) {
            throw ValidationException::withMessages([
                'invoice' => 'Semua pesanan pada invoice harus selesai diproduksi sebelum diambil.',
            ]);
        }
        $linePickupDate = null;
        if ($linePickupStatus === 1) {
            $linePickupDate = isset($line['pickup_date']) && $line['pickup_date'] !== null && $line['pickup_date'] !== ''
                ? $this->specCarbon($line['pickup_date'], $pickupDate ?? $createdAt)->toDateTimeString()
                : ($pickupDate ?? $createdAt)->toDateTimeString();
        }

        return [
            'product' => $product,
            'material' => $material,
            'variant' => $variant,
            'sides' => (int) ($quote['sides'] ?? $sides ?? 1),
            'page_count' => (int) ($quote['page_count'] ?? $pageCount ?? 1),
            'setup_fee' => Decimal::money($quote['setup_fee'] ?? '0.00'),
            'customer_type' => (string) ($quote['customer_type'] ?? ($customer->type ?: 'Reguler')),
            'reseller_discount_percent' => $resellerPercent,
            'quantity_discount_percent' => $quantityPercent,
            'discount_amount' => $discountAmount,
            'file_name' => $this->normalizeOptionalText($line['file_name'] ?? $line['file'] ?? null),
            'notes' => $this->normalizeOptionalText($line['notes'] ?? null),
            'area' => $quote['area'] ?? 0,
            'width' => $width,
            'length' => $length,
            'quantity' => $quote['quantity'] ?? $quantity,
            'selected_attributes' => $selectedAttributeIds,
            'attribute_quantities' => $attributeQuantities,
            'unit_price' => $unitPrice,
            'subtotal' => $subtotal,
            'cost' => $finalCost,
            'profit' => $finalProfit,
            'is_manual_price' => $isManual,
            'design_mode' => $designMode,
            'design_fee' => $designFee,
            'requires_design' => $designMode === 'design_service',
            'design_status' => $designStatus,
            'design_approved_at' => $designApprovedAt,
            'priority' => isset($line['priority']) && $line['priority'] !== null && $line['priority'] !== ''
                ? (int) $line['priority']
                : $priority,
            'deadline' => $this->normalizeDate($line['deadline'] ?? null) ?? $invoiceDeadline,
            'status' => $finalStatus,
            'usage_status' => $usageStatus,
            'requested_status' => $requestedStatus,
            'operator' => $lineOperator,
            'designer' => $lineDesigner,
            'pickup_status' => $linePickupStatus,
            'pickup_date' => $linePickupDate,
            'outsource' => $outsourceSpec,
            'outsource_status' => $outsourceStatus,
            'outsource_supplier_id' => $outsourceSupplierId,
            'outsource_vendor_name' => $outsourceVendorName,
            'outsource_cost' => $outsourceCost,
            'outsource_original_cost' => $outsourceOriginalCost,
            'outsource_sent_at' => $outsourceSentAt,
            'outsource_received_at' => $outsourceReceivedAt,
            'outsource_notes' => $outsourceNotes,
            'waste_on_fail' => $line['waste_on_fail'] ?? $line['waste'] ?? null,
            'fail_note' => $failNote,
        ];
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function applyStockEffects(Order $order, array $orderData, Branch $branch, Carbon $createdAt): void
    {
        $usageStatus = (int) $orderData['usage_status'];
        if ($usageStatus < 1 || $usageStatus > 3 || $orderData['outsource'] !== null) {
            return;
        }

        $order->loadMissing(['product.bomItems', 'product.compatibleAttributes', 'variant']);
        $usageLines = $this->materialUsageService()->usageLines($order, $branch->id);

        /** @var array<string, float> $usageByMaterial */
        $usageByMaterial = [];

        foreach ($usageLines as $usageLine) {
            $quantity = Decimal::money($usageLine['quantity']);
            if ((float) $quantity <= 0.0) {
                continue;
            }
            $usageByMaterial[(string) $usageLine['material_id']] = (float) $quantity;
            $label = rtrim(rtrim(number_format((float) $quantity, 2, '.', ''), '0'), '.');
            $this->ledger->record(
                $branch->id,
                (string) $usageLine['material_id'],
                'usage',
                '',
                'order',
                (string) $order->id,
                $createdAt,
                0.0,
                (float) $quantity,
                0.0,
                "Printed order item stock deduction: -{$label}",
            );
        }

        if ($usageStatus !== 3) {
            return;
        }

        $failNote = (string) $orderData['fail_note'];

        foreach ($usageByMaterial as $materialId => $quantity) {
            $this->ledger->record(
                $branch->id,
                $materialId,
                'usage_reversal',
                '',
                'order',
                (string) $order->id,
                $createdAt,
                $quantity,
                0.0,
                0.0,
                $failNote,
            );
        }

        $wasteEntries = $this->wasteEntries($orderData['waste_on_fail'] ?? null, $order->material_id, $usageByMaterial);
        foreach ($wasteEntries as $entry) {
            if ($entry['quantity'] <= 0.0) {
                continue;
            }
            $available = $usageByMaterial[$entry['material_id']] ?? 0.0;
            if ($entry['quantity'] > $available + 0.001) {
                throw ValidationException::withMessages([
                    'waste_on_fail' => 'Jumlah limbah melebihi pemakaian bahan pesanan ini.',
                ]);
            }

            $operator = $orderData['operator'] instanceof User ? $orderData['operator'] : null;
            $designer = $orderData['designer'] instanceof User ? $orderData['designer'] : null;

            $this->inventoryOps()->recordWaste([
                'branch' => $branch,
                'material' => $entry['material_id'],
                'quantity' => $entry['quantity'],
                'logged_at' => $createdAt->copy(),
                'actor' => $operator ?? $designer,
                'operator' => $operator,
                'designer' => $designer,
                'order' => $order,
                'notes' => $failNote,
            ]);
        }
    }

    /**
     * @param  array<string, float>  $usageByMaterial
     * @return list<array{material_id: string, quantity: float}>
     */
    private function wasteEntries(mixed $waste, ?string $primaryMaterialId, array $usageByMaterial): array
    {
        if ($waste === null || $waste === '' || $waste === false) {
            return [];
        }

        if (is_numeric($waste)) {
            if ($primaryMaterialId === null || $primaryMaterialId === '') {
                $first = array_key_first($usageByMaterial);

                return $first === null ? [] : [['material_id' => $first, 'quantity' => (float) $waste]];
            }

            return [['material_id' => $primaryMaterialId, 'quantity' => (float) $waste]];
        }

        if (! is_array($waste)) {
            return [];
        }

        $entries = [];
        $isMap = $waste !== [] && array_keys($waste) !== range(0, count($waste) - 1);

        if ($isMap) {
            foreach ($waste as $materialKey => $quantityValue) {
                if (! is_numeric($quantityValue)) {
                    continue;
                }
                $material = $this->resolveMaterial((string) $materialKey);
                if ($material !== null) {
                    $entries[] = ['material_id' => (string) $material->id, 'quantity' => (float) $quantityValue];
                }
            }

            return $entries;
        }

        foreach ($waste as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $material = $this->resolveMaterial($entry['material'] ?? $entry['material_id'] ?? null);
            if ($material === null) {
                continue;
            }
            $entries[] = [
                'material_id' => (string) $material->id,
                'quantity' => (float) ($entry['quantity'] ?? $entry['qty'] ?? 0),
            ];
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>|null  $cancelSpec
     * @return array{0: list<array{type: string, amount: string, payment_method: string, cash_received: ?string, cashier: User, cashier_name: string, at: Carbon}>, 1: int, 2: string}
     */
    private function resolvePaymentPlan(
        array $spec,
        ?array $cancelSpec,
        ?int $specStatus,
        string $grandTotal,
        float $effectiveMinDpPercent,
        string $effectiveMinDpAmount,
        Carbon $createdAt,
        User $defaultCashier,
    ): array {
        $defaultMethod = $this->validatedPaymentMethod($spec['payment_method'] ?? $spec['paymentMethod'] ?? 'Cash');

        if (array_key_exists('payments', $spec) && is_array($spec['payments'])) {
            $plan = [];
            $totalPaid = '0.00';

            foreach (array_values($spec['payments']) as $index => $paymentRow) {
                if (! is_array($paymentRow)) {
                    throw new InvalidArgumentException("Payment plan item {$index} must be an array.");
                }
                $type = is_string($paymentRow['type'] ?? null) && $paymentRow['type'] !== ''
                    ? $paymentRow['type']
                    : 'down_payment';
                if (! in_array($type, ['down_payment', 'settlement', 'partial'], true)) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.type" => 'Jenis pembayaran tidak valid.',
                    ]);
                }
                $amount = Decimal::money($paymentRow['amount'] ?? 0);
                if ((float) $amount <= 0.0) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.amount" => 'Jumlah pembayaran harus lebih besar dari nol.',
                    ]);
                }
                $method = $this->validatedPaymentMethod($paymentRow['payment_method'] ?? $paymentRow['method'] ?? $defaultMethod);
                $cashier = $this->resolveUser($paymentRow['cashier'] ?? $paymentRow['cashier_id'] ?? $paymentRow['user'] ?? $paymentRow['user_id'] ?? null) ?? $defaultCashier;
                $at = $this->specCarbon($paymentRow['created_at'] ?? $paymentRow['at'] ?? null, $createdAt);
                $plan[] = [
                    'type' => $type,
                    'amount' => $amount,
                    'payment_method' => $method,
                    'cash_received' => $method === 'Cash' ? $amount : null,
                    'cashier' => $cashier,
                    'cashier_name' => is_string($paymentRow['cashier_name'] ?? null) && $paymentRow['cashier_name'] !== ''
                        ? $paymentRow['cashier_name']
                        : $cashier->name,
                    'at' => $at,
                ];
                $totalPaid = Decimal::add($totalPaid, $amount);
            }

            if (Decimal::compare($totalPaid, $grandTotal) > 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Pembayaran tidak boleh melebihi sisa tagihan.',
                ]);
            }

            if ($plan !== [] && $effectiveMinDpPercent > 0.0 && $plan[0]['type'] !== 'settlement') {
                if (Decimal::compare($plan[0]['amount'], $effectiveMinDpAmount) < 0) {
                    $rateLabel = rtrim(rtrim(number_format($effectiveMinDpPercent, 2, '.', ''), '0'), '.');
                    throw ValidationException::withMessages([
                        'amount' => 'DP pertama minimal '.$rateLabel.'% dari total pesanan.',
                    ]);
                }
            }

            $derived = $this->statusForPaidTotal($totalPaid, $grandTotal);

            if ($cancelSpec === null && $specStatus !== null && $specStatus !== 3 && $specStatus !== $derived) {
                throw ValidationException::withMessages([
                    'status' => 'Status invoice tidak sesuai dengan rencana pembayaran.',
                ]);
            }

            return [$plan, $derived, $totalPaid];
        }

        $isCancelled = $cancelSpec !== null || $specStatus === 3;
        $fault = $cancelSpec !== null ? ($cancelSpec['fault'] ?? null) : null;

        if ($cancelSpec !== null && $specStatus !== null && $specStatus !== 3) {
            $preStatus = $specStatus;
        } elseif ($isCancelled) {
            $preStatus = in_array($fault, ['customer_fault', 'shop_fault'], true) ? 1 : 0;
        } else {
            $preStatus = $specStatus ?? 0;
        }

        if ($preStatus < 0 || $preStatus > 2) {
            throw new InvalidArgumentException('Invoice status must be between 0 and 2 (or 3 when cancelled).');
        }

        $plan = [];
        $cashier = $this->resolveUser($spec['cashier'] ?? $spec['cashier_id'] ?? null) ?? $defaultCashier;

        if ($preStatus === 1) {
            $amount = isset($spec['dp_amount']) && $spec['dp_amount'] !== null && $spec['dp_amount'] !== ''
                ? Decimal::money($spec['dp_amount'])
                : $effectiveMinDpAmount;
            if ((float) $amount <= 0.0) {
                throw ValidationException::withMessages([
                    'amount' => 'Jumlah pembayaran harus lebih besar dari nol.',
                ]);
            }
            if ($effectiveMinDpPercent > 0.0 && Decimal::compare($amount, $effectiveMinDpAmount) < 0) {
                $rateLabel = rtrim(rtrim(number_format($effectiveMinDpPercent, 2, '.', ''), '0'), '.');
                throw ValidationException::withMessages([
                    'amount' => 'DP pertama minimal '.$rateLabel.'% dari total pesanan.',
                ]);
            }
            $plan[] = $this->defaultPaymentRow('down_payment', $amount, $defaultMethod, $cashier, $createdAt);
        } elseif ($preStatus === 2) {
            $plan[] = $this->defaultPaymentRow('settlement', $grandTotal, $defaultMethod, $cashier, $createdAt);
        }

        $totalPaid = '0.00';
        foreach ($plan as $row) {
            $totalPaid = Decimal::add($totalPaid, $row['amount']);
        }

        return [$plan, $preStatus, $totalPaid];
    }

    /**
     * @return array{type: string, amount: string, payment_method: string, cash_received: ?string, cashier: User, cashier_name: string, at: Carbon}
     */
    private function defaultPaymentRow(string $type, string $amount, string $method, User $cashier, Carbon $at): array
    {
        return [
            'type' => $type,
            'amount' => $amount,
            'payment_method' => $method,
            'cash_received' => $method === 'Cash' ? $amount : null,
            'cashier' => $cashier,
            'cashier_name' => $cashier->name,
            'at' => $at->copy(),
        ];
    }

    private function statusForPaidTotal(string $totalPaid, string $grandTotal): int
    {
        if ((float) $totalPaid <= 0.0) {
            return 0;
        }

        return Decimal::compare($totalPaid, $grandTotal) >= 0 ? 2 : 1;
    }

    /**
     * @param  array<string, mixed>|null  $cancelSpec
     * @return array{fault: ?string, reason: string, cancelled_at: ?Carbon, by: ?User, forfeited_amount: string, refunded_amount: string, refund: ?array{amount: string, method: string, notes: ?string, by: User}}
     */
    private function resolveCancellation(
        ?array $cancelSpec,
        ?int $specStatus,
        bool $isCancelled,
        string $totalPaid,
        Carbon $createdAt,
        User $cashier,
        User $designer,
    ): array {
        $empty = [
            'fault' => null,
            'reason' => '',
            'cancelled_at' => null,
            'by' => null,
            'forfeited_amount' => '0.00',
            'refunded_amount' => '0.00',
            'refund' => null,
        ];

        if (! $isCancelled) {
            return $empty;
        }

        $cancel = $cancelSpec ?? [];
        $faultRaw = $cancel['fault'] ?? null;
        $fault = is_string($faultRaw) && $faultRaw !== '' ? $faultRaw : null;
        if ($fault !== null && ! in_array($fault, ['customer_fault', 'shop_fault'], true)) {
            throw ValidationException::withMessages([
                'fault' => 'Pilih pihak penyebab pembatalan untuk invoice yang sudah dibayar.',
            ]);
        }

        $cancelledAt = isset($cancel['cancelled_at']) && $cancel['cancelled_at'] !== null && $cancel['cancelled_at'] !== ''
            ? $this->specCarbon($cancel['cancelled_at'], $createdAt)
            : $createdAt->copy();
        $cancelledBy = $this->resolveUser($cancel['by'] ?? $cancel['cancelled_by'] ?? $cancel['user'] ?? $cancel['user_id'] ?? null) ?? $cashier ?? $designer;
        $reason = is_string($cancel['reason'] ?? null) ? $cancel['reason'] : '';
        $hasRefundAmount = array_key_exists('refund_amount', $cancel) && $cancel['refund_amount'] !== null && $cancel['refund_amount'] !== '';
        $hasRefundMethod = array_key_exists('refund_method', $cancel) && $cancel['refund_method'] !== null && $cancel['refund_method'] !== '';

        if ((float) $totalPaid <= 0.0) {
            if ($fault !== null) {
                throw ValidationException::withMessages([
                    'fault' => 'Pilih pihak penyebab pembatalan untuk invoice yang sudah dibayar.',
                ]);
            }
            if ($hasRefundAmount || $hasRefundMethod) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'DP tidak dapat dikembalikan jika pembatalan disebabkan oleh pelanggan.',
                ]);
            }

            return [
                'fault' => null,
                'reason' => $reason,
                'cancelled_at' => $cancelledAt,
                'by' => $cancelledBy,
                'forfeited_amount' => '0.00',
                'refunded_amount' => '0.00',
                'refund' => null,
            ];
        }

        if ($fault === null) {
            throw ValidationException::withMessages([
                'fault' => 'Pilih pihak penyebab pembatalan untuk invoice yang sudah dibayar.',
            ]);
        }

        if ($fault === 'customer_fault') {
            if ($hasRefundAmount || $hasRefundMethod) {
                throw ValidationException::withMessages([
                    'refund_amount' => 'DP tidak dapat dikembalikan jika pembatalan disebabkan oleh pelanggan.',
                ]);
            }

            return [
                'fault' => $fault,
                'reason' => $reason,
                'cancelled_at' => $cancelledAt,
                'by' => $cancelledBy,
                'forfeited_amount' => Decimal::money($totalPaid),
                'refunded_amount' => '0.00',
                'refund' => null,
            ];
        }

        $method = is_string($cancel['refund_method'] ?? null) && trim($cancel['refund_method']) !== ''
            ? trim($cancel['refund_method'])
            : 'Transfer';
        if (! in_array($method, ['Cash', 'Transfer', 'QRIS'], true)) {
            throw ValidationException::withMessages([
                'refund_method' => 'Metode pengembalian dana wajib dipilih.',
            ]);
        }

        $refundAmount = $hasRefundAmount ? Decimal::money($cancel['refund_amount']) : Decimal::money($totalPaid);
        if ((float) $refundAmount <= 0.0 || Decimal::compare($refundAmount, Decimal::money($totalPaid)) > 0) {
            throw ValidationException::withMessages([
                'refund_amount' => 'Jumlah pengembalian tidak boleh melebihi total pembayaran.',
            ]);
        }

        return [
            'fault' => $fault,
            'reason' => $reason,
            'cancelled_at' => $cancelledAt,
            'by' => $cancelledBy,
            'forfeited_amount' => Decimal::money(max(0.0, (float) $totalPaid - (float) $refundAmount)),
            'refunded_amount' => $refundAmount,
            'refund' => [
                'amount' => $refundAmount,
                'method' => $method,
                'notes' => isset($cancel['refund_notes']) ? (string) $cancel['refund_notes'] : null,
                'by' => $cancelledBy,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $prepared
     */
    private function recordOrderTransitionAudits(Order $order, array $prepared, string $branchId, Carbon $createdAt): void
    {
        $operator = $prepared['operator'] instanceof User ? $prepared['operator'] : ($order->operator ?? $order->designer);

        if ($prepared['outsource'] !== null) {
            $this->recordAudit(
                $operator,
                'ORDER_OUTSOURCE',
                'Mengirim pesanan '.($order->file_name ?? 'item pesanan').' ke makloon',
                $order,
                isset($prepared['outsource_sent_at']) && is_string($prepared['outsource_sent_at'])
                    ? Carbon::parse($prepared['outsource_sent_at'])
                    : $createdAt,
                $branchId,
            );
            if ($prepared['outsource_status'] === 'received') {
                $this->recordAudit(
                    $operator,
                    'ORDER_OUTSOURCE_RECEIVE',
                    'Menerima pesanan '.($order->file_name ?? 'item pesanan').' dari makloon',
                    $order,
                    isset($prepared['outsource_received_at']) && is_string($prepared['outsource_received_at'])
                        ? Carbon::parse($prepared['outsource_received_at'])
                        : $createdAt,
                    $branchId,
                );
            }

            return;
        }

        $usageStatus = (int) $prepared['usage_status'];
        if ($usageStatus >= 1) {
            $this->recordAudit(
                $operator,
                'ORDER_START',
                'Memulai produksi pesanan '.$order->file_name,
                $order,
                $createdAt,
                $branchId,
            );
        }
        if ((int) $prepared['status'] === 2) {
            $this->recordAudit(
                $operator,
                'ORDER_COMPLETE',
                'Menyelesaikan produksi pesanan '.$order->file_name,
                $order,
                $createdAt,
                $branchId,
            );
        }
        if ((int) $prepared['status'] === 3) {
            $this->recordAudit(
                $operator,
                'ORDER_FAIL',
                'Menandai produksi pesanan '.$order->file_name.' gagal',
                $order,
                $createdAt,
                $branchId,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $prepared
     */
    private function seedStatusLogsForPrepared(
        Order $order,
        array $prepared,
        User $designer,
        ?User $defaultOperator,
        Carbon $createdAt,
        ?Carbon $cancelledAt,
    ): void {
        if ($order->statusLogs()->exists()) {
            return;
        }

        $operator = $prepared['operator'] instanceof User ? $prepared['operator'] : ($defaultOperator ?? $designer);
        $cancelledTime = $cancelledAt ?? $createdAt;

        /** @var list<array{status: int, notes: string, user: User, at: Carbon}> $entries */
        $entries = [
            ['status' => 0, 'notes' => 'Order created', 'user' => $designer, 'at' => $createdAt->copy()],
        ];

        if ($prepared['outsource'] !== null) {
            $sentAt = isset($prepared['outsource_sent_at']) && is_string($prepared['outsource_sent_at'])
                ? Carbon::parse($prepared['outsource_sent_at'])
                : $createdAt->copy();
            $entries[] = ['status' => 1, 'notes' => 'Outsource assigned', 'user' => $operator, 'at' => $sentAt];

            if ($prepared['outsource_status'] === 'received') {
                $receivedAt = isset($prepared['outsource_received_at']) && is_string($prepared['outsource_received_at'])
                    ? Carbon::parse($prepared['outsource_received_at'])
                    : $createdAt->copy();
                $entries[] = ['status' => 2, 'notes' => 'Outsource received', 'user' => $operator, 'at' => $receivedAt];
            }
            if ($prepared['outsource_status'] === 'cancelled' || (int) $prepared['status'] === 4) {
                $entries[] = ['status' => 4, 'notes' => 'Order cancelled', 'user' => $operator, 'at' => $cancelledTime->copy()];
            }
        } else {
            $finalStatus = (int) $prepared['status'];
            if (in_array($finalStatus, [1, 2, 3], true) || (int) $prepared['usage_status'] >= 1) {
                $entries[] = ['status' => 1, 'notes' => 'Production started', 'user' => $operator, 'at' => $createdAt->copy()];
            }
            if ($finalStatus === 2) {
                $entries[] = ['status' => 2, 'notes' => 'Production completed', 'user' => $operator, 'at' => $createdAt->copy()];
            } elseif ($finalStatus === 3) {
                $entries[] = ['status' => 3, 'notes' => (string) $prepared['fail_note'], 'user' => $operator, 'at' => $createdAt->copy()];
            } elseif ($finalStatus === 4) {
                $entries[] = ['status' => 4, 'notes' => 'Order cancelled', 'user' => $operator, 'at' => $cancelledTime->copy()];
            }
        }

        $this->writeStatusLogs($order, $entries);
    }

    /**
     * @param  list<array{status: int, notes: string, user: User, at: Carbon}>  $entries
     */
    private function writeStatusLogs(Order $order, array $entries): void
    {
        foreach ($entries as $entry) {
            $exists = OrderStatusLog::query()
                ->where('order_id', $order->id)
                ->where('status', $entry['status'])
                ->where('user_id', $entry['user']->id)
                ->where('notes', $entry['notes'])
                ->exists();

            if ($exists) {
                continue;
            }

            $log = OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => $entry['status'],
                'user_id' => $entry['user']->id,
                'user_name' => $entry['user']->name,
                'notes' => $entry['notes'],
            ]);

            $log->forceFill([
                'created_at' => $entry['at']->toDateTimeString(),
                'updated_at' => $entry['at']->toDateTimeString(),
            ])->saveQuietly();
        }
    }

    private function recordAudit(?User $actor, string $action, string $description, Model $subject, Carbon $timestamp, ?string $branchId): void
    {
        ($this->auditRecorder ?? new AuditRecorder)->recordIfMissing(
            $this->auditLogger ?? new AuditLogger,
            $actor,
            $action,
            $description,
            $subject,
            $timestamp,
            $branchId,
        );
    }

    private function inventoryOps(): InventoryOpsBuilder
    {
        $this->inventoryOps ??= new InventoryOpsBuilder($this->ledger, $this->auditRecorder, $this->auditLogger);

        return $this->inventoryOps;
    }

    private function quoteService(): QuotePricingService
    {
        $this->quote ??= new QuotePricingService;

        return $this->quote;
    }

    private function materialUsageService(): ProductionMaterialUsage
    {
        $this->materialUsage ??= new ProductionMaterialUsage(new MaterialAvailability);

        return $this->materialUsage;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{method: string, fee: string, address: ?string, courier: ?string, tracking_number: ?string}
     */
    private function resolveDelivery(array $spec): array
    {
        $deliverySpec = is_array($spec['delivery'] ?? null) ? $spec['delivery'] : [];
        $method = $deliverySpec['method'] ?? $deliverySpec['delivery_method'] ?? $spec['delivery_method'] ?? 'pickup';
        $method = is_string($method) && in_array($method, ['pickup', 'delivery'], true) ? $method : 'pickup';

        if ($method === 'pickup') {
            return [
                'method' => $method,
                'fee' => '0.00',
                'address' => null,
                'courier' => null,
                'tracking_number' => null,
            ];
        }

        return [
            'method' => $method,
            'fee' => Decimal::money($deliverySpec['fee'] ?? $deliverySpec['delivery_fee'] ?? $spec['delivery_fee'] ?? 0),
            'address' => $this->normalizeOptionalText($deliverySpec['address'] ?? $deliverySpec['delivery_address'] ?? $spec['delivery_address'] ?? null),
            'courier' => $this->normalizeOptionalText($deliverySpec['courier'] ?? $deliverySpec['delivery_courier'] ?? $spec['delivery_courier'] ?? null),
            'tracking_number' => $this->normalizeOptionalText($deliverySpec['tracking_number'] ?? $deliverySpec['tracking'] ?? $deliverySpec['delivery_tracking_number'] ?? $spec['delivery_tracking_number'] ?? null),
        ];
    }

    private function resolveBranch(mixed $value): Branch
    {
        if ($value instanceof Branch) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $branch = $this->isUuidString($value)
                ? Branch::withTrashed()->find($value)
                : Branch::withTrashed()->where('code', $value)->first();
            if ($branch instanceof Branch) {
                return $branch;
            }
        }

        throw new InvalidArgumentException('A valid branch is required.');
    }

    private function resolveCustomer(mixed $value): Customer
    {
        if ($value instanceof Customer) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $customer = $this->isUuidString($value)
                ? Customer::withTrashed()->find($value)
                : Customer::withTrashed()->where('name', $value)->first();
            if ($customer instanceof Customer) {
                return $customer;
            }
        }

        throw new InvalidArgumentException('A valid customer is required.');
    }

    private function customerInstitution(Customer $customer): ?string
    {
        $institutions = $customer->institutions;
        if (is_array($institutions) && $institutions !== []) {
            $first = $institutions[0];

            return is_string($first) && trim($first) !== '' ? trim($first) : null;
        }

        return $this->normalizeOptionalText($customer->institution);
    }

    private function resolveProduct(mixed $value, Branch $branch): Product
    {
        if ($value instanceof Product) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $product = $this->isUuidString($value)
                ? Product::query()->find($value)
                : Product::query()->where('branch_id', $branch->id)->where('name', $value)->first();
            if ($product instanceof Product) {
                return $product;
            }
        }

        throw new InvalidArgumentException('A valid product is required.');
    }

    private function resolveMaterial(mixed $value): ?Material
    {
        if ($value instanceof Material) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $material = $this->isUuidString($value)
                ? Material::withTrashed()->find($value)
                : Material::withTrashed()->where('name', $value)->first();
            if ($material instanceof Material) {
                return $material;
            }
        }

        return null;
    }

    private function resolveVariant(mixed $value, Product $product): ?ProductVariant
    {
        if ($value instanceof ProductVariant) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $variant = $this->isUuidString($value)
                ? ProductVariant::query()->where('product_id', $product->id)->whereKey($value)->first()
                : ProductVariant::query()->where('product_id', $product->id)->where('name', $value)->first();
            if ($variant instanceof ProductVariant) {
                return $variant;
            }
        }

        return null;
    }

    private function resolveSupplier(mixed $value): ?Supplier
    {
        if ($value instanceof Supplier) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $supplier = $this->isUuidString($value)
                ? Supplier::withTrashed()->find($value)
                : Supplier::withTrashed()
                    ->where('name', $value)
                    ->orWhere('code', $value)
                    ->first();
            if ($supplier instanceof Supplier) {
                return $supplier;
            }
        }

        return null;
    }

    private function resolveUser(mixed $value): ?User
    {
        if ($value instanceof User) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $user = $this->isUuidString($value)
                ? User::query()->find($value)
                : User::query()->where('username', $value)->first();
            if ($user instanceof User) {
                return $user;
            }
        }

        return null;
    }

    private function resolveRequiredUser(mixed $value, string $field): User
    {
        $user = $this->resolveUser($value);
        if ($user === null) {
            throw new InvalidArgumentException("A valid {$field} is required.");
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{0: list<string>, 1: array<string, int>}
     */
    private function resolveAttributes(array $line, Branch $branch): array
    {
        $selectedRaw = $line['selected_attributes'] ?? $line['attributes'] ?? [];
        $selectedRaw = is_array($selectedRaw) ? $selectedRaw : [];

        /** @var list<Attribute> $attributes */
        $attributes = [];
        /** @var array<string, int> $quantitiesByKey */
        $quantitiesByKey = [];

        $quantitiesRaw = $line['attribute_quantities'] ?? $line['attributeQuantities'] ?? [];
        if (is_array($quantitiesRaw)) {
            foreach ($quantitiesRaw as $key => $count) {
                if (is_string($key) && is_int($count)) {
                    $quantitiesByKey[$key] = $count;
                } elseif (is_string($key) && is_numeric($count)) {
                    $quantitiesByKey[$key] = (int) $count;
                }
            }
        }

        foreach ($selectedRaw as $key => $entry) {
            if (is_string($key) && ! is_int($key) && is_int($entry)) {
                $quantitiesByKey[$key] = $entry;
                $entry = $key;
            }

            $attribute = $this->resolveAttribute($entry, $branch);
            if ($attribute !== null && ! in_array($attribute, $attributes, true)) {
                $attributes[] = $attribute;
            }
        }

        $selectedIds = array_map(static fn (Attribute $attribute): string => (string) $attribute->id, $attributes);

        $byLowerId = [];
        $byName = [];
        foreach ($attributes as $attribute) {
            $byLowerId[strtolower((string) $attribute->id)] = (string) $attribute->id;
            $byName[$attribute->name] = (string) $attribute->id;
        }

        $converted = [];
        foreach ($quantitiesByKey as $key => $count) {
            $resolvedKey = $byLowerId[strtolower($key)] ?? $byName[$key] ?? null;
            if ($resolvedKey !== null) {
                $converted[$resolvedKey] = $count;
            }
        }

        return [
            array_values(array_unique($selectedIds)),
            AttributeQuantities::normalize($converted, $selectedIds),
        ];
    }

    private function resolveAttribute(mixed $value, Branch $branch): ?Attribute
    {
        if ($value instanceof Attribute) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $attribute = $this->isUuidString($value)
                ? Attribute::query()->find($value)
                : Attribute::query()->where('branch_id', $branch->id)->where('name', $value)->first();
            if ($attribute instanceof Attribute) {
                return $attribute;
            }
        }

        return null;
    }

    private function validatedPaymentMethod(mixed $value): string
    {
        $method = is_string($value) && $value !== '' ? $value : 'Cash';
        if (! in_array($method, ['Cash', 'Transfer', 'QRIS'], true)) {
            throw ValidationException::withMessages([
                'payment_method' => 'Metode pembayaran tidak valid.',
            ]);
        }

        return $method;
    }

    private function requiredString(mixed $value, string $field): string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        throw new InvalidArgumentException("A valid {$field} is required.");
    }

    private function normalizeOptionalText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return Carbon::parse((string) $value)->toDateString();
    }

    private function specCarbon(mixed $value, ?Carbon $fallback = null): Carbon
    {
        if ($value instanceof Carbon) {
            return $value->copy();
        }
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }
        if (is_string($value) && $value !== '') {
            return Carbon::parse($value);
        }
        if ($fallback !== null) {
            return $fallback->copy();
        }

        throw new InvalidArgumentException('A valid timestamp is required.');
    }

    private function isUuidString(string $value): bool
    {
        return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) === 1;
    }
}
