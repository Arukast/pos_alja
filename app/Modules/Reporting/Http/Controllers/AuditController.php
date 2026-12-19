<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Modules\Audit\Actions\ExportAuditLogs;
use App\Modules\Audit\Http\Requests\ExportAuditLogsRequest;
use App\Modules\Audit\Http\Requests\ListAuditLogsRequest;
use App\Modules\Audit\Queries\AuditLogList;
use App\Modules\Reporting\Http\Resources\ActivityLogResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AuditController extends Controller
{
    public function index(ListAuditLogsRequest $request, AuditLogList $logs): AnonymousResourceCollection
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        $filters = array_merge(
            $request->validated(),
            $request->only(['sort', 'direction']),
        );

        $perPage = (int) ($filters['per_page'] ?? 20);

        $paginator = $logs->paginate($filters, $actor, $perPage);

        // ResourceCollection passes the collection key as the second constructor argument.
        $paginator->through(
            static fn (ActivityLog $log): ActivityLogResource => new ActivityLogResource($log),
        );

        return ActivityLogResource::collection($paginator);
    }

    public function export(ExportAuditLogsRequest $request, ExportAuditLogs $export): StreamedResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            abort(401);
        }

        return $export->execute($actor, $request->validated());
    }

    public function show(ActivityLog $activityLog): JsonResponse
    {
        Gate::authorize('view', $activityLog);

        return response()->json([
            'activity_log' => new ActivityLogResource(
                $activityLog->loadMissing(['branch', 'user']),
                detailed: true,
            ),
        ]);
    }
}
