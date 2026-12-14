<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\User;
use App\Modules\Inventory\Actions\ExportPurchases;
use App\Modules\Inventory\Actions\RecordPurchase;
use App\Modules\Inventory\Actions\RecordPurchasePayment;
use App\Modules\Inventory\Actions\RecordPurchaseReturn;
use App\Modules\Inventory\Actions\VoidPurchase;
use App\Modules\Inventory\Http\Requests\ExportPurchasesRequest;
use App\Modules\Inventory\Http\Requests\ListPurchasesRequest;
use App\Modules\Inventory\Http\Requests\StorePurchasePaymentRequest;
use App\Modules\Inventory\Http\Requests\StorePurchaseRequest;
use App\Modules\Inventory\Http\Requests\StorePurchaseReturnRequest;
use App\Modules\Inventory\Http\Requests\VoidPurchaseRequest;
use App\Modules\Inventory\Http\Resources\PurchasePaymentResource;
use App\Modules\Inventory\Http\Resources\PurchaseResource;
use App\Modules\Inventory\Http\Resources\PurchaseReturnResource;
use App\Modules\Inventory\Queries\PurchaseList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PurchaseController extends Controller
{
    public function index(ListPurchasesRequest $request, PurchaseList $purchases): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewAny', Purchase::class);

        $filters = $request->validated();
        $branchId = $filters['branch_id'] ?? null;
        $resolvedBranch = is_string($branchId) ? $branchId : null;

        return PurchaseResource::collection(
            $purchases->paginate($actor, $resolvedBranch, $filters)
        )->additional([
            'summary' => $purchases->summary($actor, $resolvedBranch, $filters),
        ]);
    }

    public function export(
        ExportPurchasesRequest $request,
        ExportPurchases $action
    ): StreamedResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewAny', Purchase::class);

        $filters = $request->validated();
        $format = is_string($filters['format'] ?? null) ? $filters['format'] : 'xlsx';
        unset($filters['format']);

        return $action->execute($actor, $filters, $format);
    }

    public function store(StorePurchaseRequest $request, RecordPurchase $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $result = $action->execute($request->validated(), $actor);

        return response()->json([
            'purchase' => new PurchaseResource($result['purchase']),
        ], $result['created'] ? 201 : 200);
    }

    public function pay(
        StorePurchasePaymentRequest $request,
        Purchase $purchase,
        RecordPurchasePayment $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $result = $action->execute($purchase, $request->validated(), $actor);

        return response()->json([
            'payment' => new PurchasePaymentResource($result['payment']),
            'purchase' => new PurchaseResource($result['purchase']),
        ], 201);
    }

    public function void(
        VoidPurchaseRequest $request,
        Purchase $purchase,
        VoidPurchase $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $reason = (string) $request->validated()['reason'];
        $updated = $action->execute($purchase, $reason, $actor);

        return response()->json([
            'purchase' => new PurchaseResource($updated),
        ], 200);
    }

    public function returnItems(
        StorePurchaseReturnRequest $request,
        Purchase $purchase,
        RecordPurchaseReturn $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $result = $action->execute($purchase, $request->validated(), $actor);

        return response()->json([
            'purchase' => new PurchaseResource($result['purchase']),
            'purchase_return' => new PurchaseReturnResource($result['purchase_return']),
        ], 201);
    }
}
