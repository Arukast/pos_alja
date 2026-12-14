<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use App\Modules\Identity\Http\Requests\UpdateOwnBranchSettingsRequest;
use App\Modules\Identity\Http\Resources\BranchResource;
use App\Services\BranchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class BranchSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('manageOwnSettings', Branch::class);

        $branch = $this->ownBranch($actor);

        return response()->json([
            'branch' => new BranchResource($branch),
        ]);
    }

    public function update(UpdateOwnBranchSettingsRequest $request, BranchService $service): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('manageOwnSettings', Branch::class);

        $branch = $this->ownBranch($actor);

        $updated = $service->updateBranchSettings($branch, $request->validated(), $actor);

        return response()->json([
            'branch' => new BranchResource($updated),
        ]);
    }

    private function ownBranch(User $actor): Branch
    {
        return Branch::query()->findOrFail($actor->branch_id);
    }
}
