<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use App\Modules\Catalog\Actions\BulkUpdateCatalogPrices;
use App\Modules\Catalog\Http\Requests\BulkUpdatePriceRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class BulkPriceUpdateController extends Controller
{
    public function store(BulkUpdatePriceRequest $request, BulkUpdateCatalogPrices $action): JsonResponse
    {
        Gate::authorize('bulkUpdatePrices', Product::class);

        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        return response()->json($action->execute($request->validated(), $actor));
    }
}
