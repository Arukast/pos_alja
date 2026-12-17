<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\User;
use App\Modules\Sales\Actions\ApplyInvoiceDiscount;
use App\Modules\Sales\Actions\CancelInvoice;
use App\Modules\Sales\Actions\CreateInvoice;
use App\Modules\Sales\Actions\OverrideInvoiceDp;
use App\Modules\Sales\Actions\UpdateInvoiceDelivery;
use App\Modules\Sales\Actions\UpdateInvoiceFollowUp;
use App\Modules\Sales\Actions\UpdateInvoiceItems;
use App\Modules\Sales\Http\Requests\ApplyInvoiceDiscountRequest;
use App\Modules\Sales\Http\Requests\CancelInvoiceRequest;
use App\Modules\Sales\Http\Requests\OverrideInvoiceDpRequest;
use App\Modules\Sales\Http\Requests\StoreInvoiceRequest;
use App\Modules\Sales\Http\Requests\UpdateInvoiceDeliveryRequest;
use App\Modules\Sales\Http\Requests\UpdateInvoiceFollowUpRequest;
use App\Modules\Sales\Http\Requests\UpdateInvoiceItemsRequest;
use App\Modules\Sales\Http\Resources\InvoiceResource;
use App\Modules\Sales\Http\Resources\ProductionInvoiceResource;
use App\Modules\Sales\Queries\InvoiceList;
use App\Modules\Sales\Queries\OrderPricingBreakdown;
use App\Support\SelectedAttributeNames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Manajemen pemesanan dan pembuatan invoice pelanggan (PB-02 / SCRUM-21).
 */
final class InvoiceController extends Controller
{
    /**
     * Menampilkan daftar invoice terpaginasi dengan filter cabang, status pembayaran, pickup,
     * belum lunas, tindak lanjut, dan pencarian.
     */
    public function index(Request $request, InvoiceList $invoices): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewAny', Invoice::class);

        $branchId = $request->query('branch_id');

        $validated = $request->validate([
            'branch_id' => $actor->role === 'owner' && $branchId !== 'all'
                ? ['nullable', 'uuid']
                : ['nullable', 'string'],
            'status' => ['nullable', 'integer', 'in:0,1,2,3'],
            'pickup_status' => ['nullable', Rule::in(['0', '1', '2', 'pending'])],
            'unpaid' => ['nullable', 'boolean'],
            'follow_up' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $search = trim((string) ($validated['search'] ?? ''));

        $paginator = $invoices->paginate($actor, [
            'branch_id' => is_string($branchId) ? $branchId : null,
            'status' => isset($validated['status']) ? (int) $validated['status'] : null,
            'pickup_status' => $validated['pickup_status'] ?? null,
            'unpaid' => isset($validated['unpaid']) ? (bool) $validated['unpaid'] : null,
            'follow_up' => isset($validated['follow_up']) ? (bool) $validated['follow_up'] : null,
            'search' => $search === '' ? null : $search,
            'sort' => $request->query('sort'),
            'direction' => $request->query('direction'),
        ]);

        if ($actor->role === 'production') {
            return ProductionInvoiceResource::collection($paginator);
        }

        return InvoiceResource::collection($paginator);
    }

    /**
     * Menyimpan invoice baru beserta item pesanan untuk cabang desainer yang sedang masuk.
     */
    public function store(StoreInvoiceRequest $request, CreateInvoice $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('create', Invoice::class);

        $invoice = $action->execute($request->validated(), $actor);

        return response()->json([
            'invoice' => new InvoiceResource($invoice),
        ], 201);
    }

    /** Replaces and recalculates invoice items while the invoice is editable. */
    public function updateItems(
        UpdateInvoiceItemsRequest $request,
        Invoice $invoice,
        UpdateInvoiceItems $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('update', $invoice);
        $updatedInvoice = $action->execute($invoice, $request->validated(), $actor);

        return response()->json([
            'invoice' => new InvoiceResource($updatedInvoice),
        ]);
    }

    /** Cancels an invoice, forfeiting paid DP or recording an audited refund. */
    public function cancel(
        CancelInvoiceRequest $request,
        Invoice $invoice,
        CancelInvoice $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('cancel', $invoice);

        $cancelled = $action->execute($invoice, $request->validated(), $actor);

        return response()->json([
            'invoice' => new InvoiceResource($cancelled),
        ]);
    }

    /** Sets or clears the invoice follow-up flag and note. */
    public function followUp(
        UpdateInvoiceFollowUpRequest $request,
        Invoice $invoice,
        UpdateInvoiceFollowUp $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('followUp', $invoice);

        $updated = $action->execute($invoice, $request->validated(), $actor);

        return response()->json([
            'invoice' => new InvoiceResource($updated),
        ]);
    }

    /** Sets or clears the audited per-invoice minimum DP override. */
    public function overrideDp(
        OverrideInvoiceDpRequest $request,
        Invoice $invoice,
        OverrideInvoiceDp $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('overrideDp', $invoice);

        $updated = $action->execute($invoice, $request->validated(), $actor);

        return response()->json([
            'invoice' => new InvoiceResource($updated),
        ]);
    }

    /** Sets the audited manual invoice discount for Owner/Manager. */
    public function applyDiscount(
        ApplyInvoiceDiscountRequest $request,
        Invoice $invoice,
        ApplyInvoiceDiscount $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('applyDiscount', $invoice);

        $updated = $action->execute($invoice, $request->validated(), $actor);

        return response()->json([
            'invoice' => new InvoiceResource($updated),
        ]);
    }

    /** Updates invoice delivery logistics for Owner, own-branch Manager, and own-branch Cashier. */
    public function updateDelivery(
        UpdateInvoiceDeliveryRequest $request,
        Invoice $invoice,
        UpdateInvoiceDelivery $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('updateDelivery', $invoice);

        $updated = $action->execute($invoice, $request->validated(), $actor);

        return response()->json([
            'invoice' => new InvoiceResource($updated),
        ]);
    }

    /**
     * Menampilkan detail invoice sesuai cakupan cabang dan visibilitas nilai uang per peran.
     */
    public function show(Request $request, Invoice $invoice, OrderPricingBreakdown $breakdown): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('view', $invoice);

        $relations = $actor->role === 'production'
            ? [
                'customer',
                'designer',
                'branch',
                'orders.invoice',
                'orders.product' => fn ($query) => $query->withTrashed(),
            ]
            : [
                'customer',
                'designer',
                'branch',
                'orders.invoice',
                'orders.product' => fn ($query) => $query->withTrashed(),
                'orders.material' => fn ($query) => $query->withTrashed(),
                'orders.designer',
                'payments',
                'refunds',
            ];

        $invoice->load($relations);

        if (in_array($actor->role, ['owner', 'manager', 'designer'], true)) {
            $breakdowns = $breakdown->resolveMany($invoice->orders, (string) $invoice->branch_id);

            foreach ($invoice->orders as $order) {
                $order->setAttribute('pricing_breakdown', $breakdowns[$order->id] ?? null);
            }
        }

        $resource = $actor->role === 'production'
            ? new ProductionInvoiceResource($invoice)
            : new InvoiceResource($invoice);

        return response()->json(['invoice' => $resource]);
    }

    /**
     * Menampilkan tiket kerja produksi bebas informasi finansial untuk invoice terkait.
     */
    public function ticket(Request $request, Invoice $invoice): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('ticket', $invoice);

        $invoice->load([
            'customer',
            'designer',
            'branch',
            'orders.invoice',
            'orders.product' => fn ($query) => $query->withTrashed(),
            'orders.material' => fn ($query) => $query->withTrashed(),
            'orders.operator',
        ]);

        $selectedAttributes = [];

        foreach ($invoice->orders as $order) {
            $selectedAttributes[$order->id] = $order->selected_attributes ?? [];
        }

        $namesByOrder = SelectedAttributeNames::resolveMany($selectedAttributes);

        foreach ($invoice->orders as $order) {
            $order->setAttribute('attribute_names', $namesByOrder[$order->id] ?? []);
            $order->setAttribute('ticket_visibility', true);
        }

        return response()->json([
            'invoice' => new ProductionInvoiceResource($invoice),
        ]);
    }

    /**
     * Menampilkan data nota pembayaran invoice untuk peran yang berwenang (non-produksi).
     */
    public function receipt(Request $request, Invoice $invoice, OrderPricingBreakdown $breakdown): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('receipt', $invoice);

        $invoice->load([
            'customer',
            'designer',
            'branch',
            'orders.invoice',
            'orders.product' => fn ($query) => $query->withTrashed(),
            'orders.material' => fn ($query) => $query->withTrashed(),
            'orders.designer',
            'payments',
            'refunds',
        ]);

        $selectedAttributes = [];

        foreach ($invoice->orders as $order) {
            $selectedAttributes[$order->id] = $order->selected_attributes ?? [];
        }

        $namesByOrder = SelectedAttributeNames::resolveMany($selectedAttributes);
        $breakdowns = $breakdown->resolveMany($invoice->orders, (string) $invoice->branch_id);

        foreach ($invoice->orders as $order) {
            $order->setAttribute('attribute_names', $namesByOrder[$order->id] ?? []);
            $order->setAttribute('receipt_sell_visibility', true);
            $order->setAttribute('pricing_breakdown', $breakdowns[$order->id] ?? null);
        }

        return response()->json([
            'invoice' => new InvoiceResource($invoice),
        ]);
    }
}
