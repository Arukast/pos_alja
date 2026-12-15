<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Inventory\Actions\ExportInventoryValuation;
use App\Modules\Inventory\Http\Requests\ExportInventoryValuationRequest;
use App\Modules\Inventory\Http\Requests\ListInventoryValuationRequest;
use App\Modules\Inventory\Queries\InventoryValuationQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class InventoryValuationController extends Controller
{
    public function index(
        ListInventoryValuationRequest $request,
        InventoryValuationQuery $queries
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewInventoryValuation');

        return response()->json($queries->get($actor, $request->validated()));
    }

    public function export(
        ExportInventoryValuationRequest $request,
        ExportInventoryValuation $action
    ): StreamedResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewInventoryValuation');

        $filters = $request->validated();
        $format = is_string($filters['format'] ?? null) ? $filters['format'] : 'xlsx';
        unset($filters['format']);

        return $action->execute($actor, $filters, $format);
    }
}
