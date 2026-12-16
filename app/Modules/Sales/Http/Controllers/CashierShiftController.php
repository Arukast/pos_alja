<?php

declare(strict_types=1);

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\User;
use App\Modules\Sales\Actions\CloseCashierShift;
use App\Modules\Sales\Actions\OpenCashierShift;
use App\Modules\Sales\Http\Requests\CloseCashierShiftRequest;
use App\Modules\Sales\Http\Requests\OpenCashierShiftRequest;
use App\Modules\Sales\Http\Resources\CashierShiftResource;
use App\Modules\Sales\Queries\CashierShiftList;
use App\Rules\BranchFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CashierShiftController extends Controller
{
    public function index(Request $request, CashierShiftList $shifts): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewAny', CashierShift::class);

        if (! BranchFilter::allowsRequest($actor, $request->input('branch_id'))) {
            abort(403);
        }

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:open,closed'],
            'branch_id' => ['nullable', new BranchFilter($actor)],
            'from' => ['nullable', 'date'],
            'to' => $request->filled('from')
                ? ['nullable', 'date', 'after_or_equal:from']
                : ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $branchId = $validated['branch_id'] ?? null;
        $from = $validated['from'] ?? null;
        $to = $validated['to'] ?? null;
        $perPage = $validated['per_page'] ?? null;

        return CashierShiftResource::collection($shifts->paginate($actor, [
            'status' => is_string($validated['status'] ?? null) ? $validated['status'] : null,
            'branch_id' => is_string($branchId) ? $branchId : null,
            'from' => is_string($from) ? $from : null,
            'to' => is_string($to) ? $to : null,
            'per_page' => is_numeric($perPage) ? (int) $perPage : null,
        ]));
    }

    public function current(Request $request): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewCurrent', CashierShift::class);

        $branchId = $this->resolveCurrentBranchId($actor, $request);

        $shift = CashierShift::query()
            ->with(['branch', 'cashier', 'closedByUser'])
            ->where('branch_id', $branchId)
            ->where('status', 'open')
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'shift' => $shift !== null ? new CashierShiftResource($shift) : null,
        ]);
    }

    public function open(OpenCashierShiftRequest $request, OpenCashierShift $action): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('open', CashierShift::class);

        $shift = $action->execute($request->validated(), $actor);
        $shift->load(['branch', 'cashier', 'closedByUser']);

        return response()->json([
            'shift' => new CashierShiftResource($shift),
        ], 201);
    }

    public function close(
        CloseCashierShiftRequest $request,
        CashierShift $shift,
        CloseCashierShift $action
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('close', $shift);

        $closed = $action->execute($shift, $request->validated(), $actor);
        $closed->load(['branch', 'cashier', 'closedByUser']);

        return response()->json([
            'shift' => new CashierShiftResource($closed),
        ]);
    }

    private function resolveCurrentBranchId(User $actor, Request $request): string
    {
        if ($actor->role !== 'owner') {
            if ($actor->branch_id === null) {
                abort(403);
            }

            return $actor->branch_id;
        }

        $requested = $request->query('branch_id');

        if (! is_string($requested) || ! Str::isUuid($requested)) {
            throw ValidationException::withMessages([
                'branch_id' => 'Pilih cabang untuk melihat shift kasir aktif.',
            ]);
        }

        $branchId = strtolower($requested);

        if (! Branch::query()->whereKey($branchId)->exists()) {
            throw ValidationException::withMessages([
                'branch_id' => 'Pilih cabang untuk melihat shift kasir aktif.',
            ]);
        }

        return $branchId;
    }
}
