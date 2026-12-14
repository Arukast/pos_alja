<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Http\Requests\ResetUserPasswordRequest;
use App\Modules\Identity\Http\Requests\StoreUserRequest;
use App\Modules\Identity\Http\Requests\UpdateUserRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Services\UserService;
use App\Support\Sorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class UserController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        Gate::authorize('viewAny', User::class);

        $search = trim($request->string('search')->toString());

        $sort = Sorting::resolve(
            $request->only(['sort', 'direction']),
            $actor->role,
            ['name', 'username', 'email', 'role', 'is_active', 'branch_id', 'created_at']
        );

        $includeDeleted = $request->boolean('include_deleted') && $actor->role === 'owner';

        $query = User::query()
            ->with('branch')
            ->when($actor->role === 'manager', function (Builder $query) use ($actor): void {
                $query->where('branch_id', $actor->branch_id)
                    ->whereIn('role', ['cashier', 'designer', 'production']);
            })
            ->when(
                $includeDeleted,
                fn (Builder $query) => $query->withTrashed()
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereLike('name', "%{$search}%", false)
                        ->orWhereLike('username', "%{$search}%", false);
                });
            })
            ->when(
                $request->filled('role'),
                fn (Builder $query) => $query->where('role', $request->string('role')->toString())
            );

        if ($sort === null) {
            $query->orderBy('name');
        } else {
            Sorting::apply($query, $sort);
        }

        return UserResource::collection($query->paginate(20)->withQueryString());
    }

    public function show(User $user): JsonResponse
    {
        Gate::authorize('view', $user);

        $user->loadMissing('branch');

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    public function store(StoreUserRequest $request, UserService $service): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $created = $service->createUser($request->validated(), $actor);

        return response()->json([
            'user' => new UserResource($created->loadMissing('branch')),
        ], 201);
    }

    public function update(
        UpdateUserRequest $request,
        User $user,
        UserService $service
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $service->updateUser($user, $request->validated(), $actor);

        return response()->json([
            'user' => new UserResource($updated->loadMissing('branch')),
        ]);
    }

    public function resetPassword(
        ResetUserPasswordRequest $request,
        User $user,
        UserService $service
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $service->resetPassword(
            $user,
            (string) $request->validated('password'),
            $actor
        );

        return response()->json([
            'message' => 'Kata sandi pengguna berhasil direset.',
            'user' => new UserResource($updated->loadMissing('branch')),
        ]);
    }

    public function revokeSessions(User $user, UserService $service): JsonResponse
    {
        Gate::authorize('revokeSessions', $user);

        $actor = request()->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $service->revokeSessions($user, $actor);

        return response()->json([
            'message' => 'Semua sesi pengguna telah diakhiri.',
        ]);
    }

    public function status(User $user, UserService $service): JsonResponse
    {
        Gate::authorize('update', $user);

        $actor = request()->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $updated = $service->toggleUserStatus($user, $actor);

        return response()->json([
            'user' => new UserResource($updated->loadMissing('branch')),
        ]);
    }

    public function destroy(User $user, UserService $service): Response
    {
        Gate::authorize('delete', $user);

        $actor = request()->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $service->deleteUser($user, $actor);

        return response()->noContent();
    }

    public function restore(string $user, UserService $service): JsonResponse
    {
        $target = User::query()->withTrashed()->findOrFail($user);

        Gate::authorize('restore', $target);

        $actor = request()->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $service->restoreUser($target, $actor);

        return response()->json([
            'user' => new UserResource($target->refresh()->loadMissing('branch')),
        ]);
    }
}
